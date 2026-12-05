<?php

namespace App\Http\Controllers;

use App\Models\RepAdvance;
use App\Models\RepAdvanceRecovery;
use App\Models\SalaryPayroll;
use App\Models\User;
use App\Services\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayrollController extends Controller
{
    public function settings(Request $request)
    {
        if ($request->isMethod('PUT')) {
            BranchScope::requireGlobalAdmin($request->user());
            $data = $request->validate(['itemRules' => 'required|array', 'itemRules.*.itemId' => 'required|integer|distinct|exists:items,id',
                'itemRules.*.type' => 'required|in:PERCENTAGE,FIXED_PER_UNIT', 'itemRules.*.rateValue' => 'required|numeric|min:0',
                'targetBonusAmount' => 'required|numeric|min:0']);
            foreach ($data['itemRules'] as $rule) {
                if ($rule['type'] === 'PERCENTAGE' && $rule['rateValue'] > 100) {
                    throw ValidationException::withMessages(['itemRules' => 'Percentage rates cannot exceed 100.']);
                }
            }
            DB::table('system_settings')->updateOrInsert(['key' => 'payroll_commission'], ['value' => json_encode($data), 'updated_at' => now(), 'created_at' => now()]);
        }
        $stored = DB::table('system_settings')->where('key', 'payroll_commission')->value('value');
        return response()->json(['success' => true, 'data' => $stored ? json_decode($stored, true) : ['itemRules' => [], 'targetBonusAmount' => 0]]);
    }

    public function index(Request $request)
    {
        $scopedBranchIds = BranchScope::branchIds($request->user());
        $payrolls = SalaryPayroll::when($scopedBranchIds !== null, fn ($q) => $q->whereHas('referrer.dsrProfile', fn ($pq) => $pq->whereIn('branch_id', $scopedBranchIds)))
            ->latest('id')->get();
        return response()->json(['success' => true, 'data' => $payrolls]);
    }

    private function input(Request $request, ?SalaryPayroll $existing = null): array
    {
        $data = $request->validate([
            'referrer_id' => ($existing ? 'sometimes' : 'required').'|integer|exists:users,id',
            'pay_period' => ($existing ? 'sometimes' : 'required').'|date_format:Y-m',
            'basic_salary' => 'sometimes|numeric|min:0', 'bike_allowance' => 'sometimes|numeric|min:0',
            'fuel_allowance' => 'sometimes|numeric|min:0', 'earned_commission' => 'sometimes|numeric|min:0',
            'additional_additions' => 'sometimes|numeric|min:0', 'additional_deductions' => 'sometimes|numeric|min:0',
            'fuel_advances' => 'sometimes|numeric|min:0', 'advance_recovery' => 'sometimes|numeric|min:0|decimal:0,2',
            'epf_etf_deduction' => 'sometimes|numeric|min:0',
            'total_deductions' => 'sometimes|numeric|min:0', 'commission_breakdown' => 'nullable|array',
            'commission_breakdown.*' => 'numeric|min:0', 'adjustments' => 'nullable|array',
            'adjustments.*.type' => 'required|in:INCREASE,DECREASE',
            'adjustments.*.description' => 'required|string|max:255',
            'adjustments.*.amount' => 'required|numeric|min:0',
            'payment_status' => 'sometimes|in:DRAFT,APPROVED,DISBURSED',
        ]);
        if (array_key_exists('adjustments', $data)) {
            $normalizedAdjustments = array_values(array_filter(array_map(function ($row) {
                return [
                    'type' => strtoupper((string) $row['type']),
                    'description' => trim((string) $row['description']),
                    'amount' => round((float) $row['amount'], 2),
                ];
            }, $data['adjustments'] ?? []), fn ($row) => $row['amount'] > 0 && $row['description'] !== ''));
            $data['adjustments'] = $normalizedAdjustments;
            $data['additional_additions'] = round(collect($normalizedAdjustments)->where('type', 'INCREASE')->sum('amount'), 2);
            $data['additional_deductions'] = round(collect($normalizedAdjustments)->where('type', 'DECREASE')->sum('amount'), 2);
        }
        $values = array_merge($existing?->toArray() ?? [], $data);
        foreach (['basic_salary', 'bike_allowance', 'fuel_allowance', 'earned_commission', 'additional_additions', 'fuel_advances', 'advance_recovery', 'epf_etf_deduction', 'additional_deductions'] as $key) {
            $values[$key] = round((float) ($values[$key] ?? 0), 2);
        }
        if (array_key_exists('fuel_advances', $data) || array_key_exists('advance_recovery', $data) || array_key_exists('epf_etf_deduction', $data) || array_key_exists('additional_deductions', $data) || array_key_exists('adjustments', $data) || !$existing) {
            $values['total_deductions'] = round($values['fuel_advances'] + $values['advance_recovery'] + $values['epf_etf_deduction'] + $values['additional_deductions'], 2);
        }
        $values['net_payable'] = round($values['basic_salary'] + $values['bike_allowance'] + $values['fuel_allowance']
            + $values['earned_commission'] + $values['additional_additions'] - (float) ($values['total_deductions'] ?? 0), 2);
        if ($values['net_payable'] < 0) {
            throw ValidationException::withMessages(['total_deductions' => 'Deductions exceed earnings.']);
        }
        if (User::findOrFail($values['referrer_id'])->role !== 'DSR_REP') {
            throw ValidationException::withMessages(['referrer_id' => 'Select a sales representative.']);
        }
        BranchScope::ensureRep($request->user(), (int) $values['referrer_id']);

        return array_intersect_key($values, array_flip((new SalaryPayroll)->getFillable()));
    }

    public function store(Request $request)
    {
        $data = $this->input($request);
        $data['payment_status'] = 'DRAFT';
        $payroll = DB::transaction(function () use ($data) {
            User::whereKey($data['referrer_id'])->lockForUpdate()->firstOrFail();
            if (SalaryPayroll::where('referrer_id', $data['referrer_id'])->where('pay_period', $data['pay_period'])->exists()) {
                throw ValidationException::withMessages(['pay_period' => 'A payroll already exists for this representative and period.']);
            }
            $remainingToRecover = round((float) ($data['advance_recovery'] ?? 0), 2);
            $openAdvances = collect();
            if ($remainingToRecover > 0) {
                $openAdvances = RepAdvance::where('referrer_id', $data['referrer_id'])
                    ->whereRaw('amount > recovered_amount')
                    ->orderBy('advance_date')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $availableBalance = round((float) $openAdvances->sum(fn ($adv) => max(0, (float) $adv->amount - (float) $adv->recovered_amount)), 2);
                if ($remainingToRecover - $availableBalance > 0.005) {
                    throw ValidationException::withMessages([
                        'advance_recovery' => 'Advance recovery exceeds the representative\'s outstanding advance balance (LKR ' . number_format($availableBalance, 2) . ').',
                    ]);
                }
            }

            $payroll = SalaryPayroll::create($data);

            if ($remainingToRecover > 0) {
                foreach ($openAdvances as $adv) {
                    if ($remainingToRecover <= 0) {
                        break;
                    }
                    $advRemaining = round((float) $adv->amount - (float) $adv->recovered_amount, 2);
                    if ($advRemaining <= 0) {
                        continue;
                    }
                    $apply = round(min($remainingToRecover, $advRemaining), 2);
                    RepAdvanceRecovery::create([
                        'rep_advance_id' => $adv->id,
                        'payroll_id' => $payroll->id,
                        'amount' => $apply,
                    ]);
                    $newRecovered = round((float) $adv->recovered_amount + $apply, 2);
                    $adv->update([
                        'recovered_amount' => $newRecovered,
                        'status' => ($adv->amount - $newRecovered) <= 0.005 ? 'RECOVERED' : 'PARTIAL',
                    ]);
                    $remainingToRecover = round($remainingToRecover - $apply, 2);
                }
            }

            return $payroll;
        });

        return response()->json(['success' => true, 'data' => $payroll], 201);
    }

    public function show(Request $request, int $id)
    {
        $payroll = SalaryPayroll::with('referrer.dsrProfile')->findOrFail($id);
        BranchScope::ensureBranch($request->user(), $payroll->referrer?->dsrProfile?->branch_id);
        return response()->json(['success' => true, 'data' => $payroll]);
    }

    public function update(Request $request, int $id)
    {
        $payroll = DB::transaction(function () use ($request, $id) {
            $payroll = SalaryPayroll::with('referrer.dsrProfile')->whereKey($id)->lockForUpdate()->firstOrFail();
            BranchScope::ensureBranch($request->user(), $payroll->referrer?->dsrProfile?->branch_id);
            $data = $this->input($request, $payroll);
            if ((int) $data['referrer_id'] !== (int) $payroll->referrer_id || $data['pay_period'] !== $payroll->pay_period) {
                throw ValidationException::withMessages(['pay_period' => 'Create a separate draft for a different representative or pay period.']);
            }
            $status = $data['payment_status'] ?? $payroll->payment_status;
            if ($payroll->payment_status === 'DISBURSED') {
                if ($status !== 'DISBURSED' || count($request->except('payment_status')) > 0) {
                    throw ValidationException::withMessages(['payment_status' => 'Disbursed payrolls cannot be edited.']);
                }
                return $payroll;
            }
            if ($status !== $payroll->payment_status && !in_array($payroll->payment_status.':'.$status, ['DRAFT:APPROVED', 'APPROVED:DISBURSED'])) {
                throw ValidationException::withMessages(['payment_status' => 'Approve a draft before disbursing it.']);
            }
            if ($payroll->payment_status === 'APPROVED' && count($request->except('payment_status')) > 0) {
                throw ValidationException::withMessages(['payroll' => 'Approved payroll amounts cannot be edited.']);
            }
            if ($request->has('advance_recovery') && (float) $request->input('advance_recovery') !== (float) $payroll->advance_recovery) {
                throw ValidationException::withMessages(['advance_recovery' => 'Delete and recreate the draft payroll to change advance recovery.']);
            }
            if ($status === 'DISBURSED') {
                $data['payment_date'] = now()->toDateString();
            }
            $payroll->update($data);
            return $payroll;
        });

        return response()->json(['success' => true, 'data' => $payroll]);
    }

    public function destroy(Request $request, int $id)
    {
        DB::transaction(function () use ($request, $id) {
            $payroll = SalaryPayroll::with('referrer.dsrProfile')->whereKey($id)->lockForUpdate()->firstOrFail();
            BranchScope::ensureBranch($request->user(), $payroll->referrer?->dsrProfile?->branch_id);
            if ($payroll->payment_status !== 'DRAFT') {
                throw ValidationException::withMessages(['payroll' => 'Only draft payrolls can be deleted.']);
            }
            $recoveries = RepAdvanceRecovery::where('payroll_id', $payroll->id)->get();
            foreach ($recoveries as $rec) {
                $adv = RepAdvance::whereKey($rec->rep_advance_id)->lockForUpdate()->first();
                if ($adv) {
                    $newRecovered = round(max(0, (float) $adv->recovered_amount - (float) $rec->amount), 2);
                    $adv->update([
                        'recovered_amount' => $newRecovered,
                        'status' => $newRecovered <= 0.005 ? 'OUTSTANDING' : (($adv->amount - $newRecovered) <= 0.005 ? 'RECOVERED' : 'PARTIAL'),
                    ]);
                }
                $rec->delete();
            }
            $payroll->delete();
        });

        return response()->json(['success' => true]);
    }
}
