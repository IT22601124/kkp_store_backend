<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\Branch;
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
    private const STAFF_RELATIONS = [
        'referrer:id,name,phone,secondary_phone,role,branch_id',
        'referrer.dsrProfile:id,user_id,rep_code,branch_id',
        'referrer.branch:id,name,code',
        'referrer.branches:id,name,code',
        'paymentBranch:id,name,code',
        'bankAccount:id,bank_name,account_number,branch_id',
    ];

    private const DISBURSEMENT_INPUT_KEYS = [
        'payment_status',
        'payment_method',
        'payment_branch_id',
        'branch_id',
        'bank_account_id',
        'payment_reference',
        'payment_notes',
    ];

    private function ensurePayrollAccess(Request $request, SalaryPayroll $payroll): void
    {
        $payroll->loadMissing(self::STAFF_RELATIONS);
        $target = $payroll->referrer;
        if ($target && $target->role === 'BRANCH_ADMIN') {
            BranchScope::requireGlobalAdmin($request->user(), 'Only central administrators can manage branch admin payroll.');
            return;
        }
        BranchScope::ensureBranch($request->user(), $target?->dsrProfile?->branch_id);
    }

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
        $payrolls = SalaryPayroll::with(self::STAFF_RELATIONS)
            ->when($scopedBranchIds !== null, fn ($q) => $q->whereHas('referrer.dsrProfile', fn ($pq) => $pq->whereIn('branch_id', $scopedBranchIds)))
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
            'payment_method' => 'sometimes|nullable|in:CASH,BANK,CHEQUE,OTHER',
            'payment_branch_id' => 'sometimes|nullable|integer|exists:branches,id',
            'bank_account_id' => 'sometimes|nullable|integer|exists:bank_accounts,id',
            'payment_reference' => 'sometimes|nullable|string|max:150',
            'payment_notes' => 'sometimes|nullable|string|max:1000',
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
        $target = User::with(['dsrProfile', 'branches'])->findOrFail($values['referrer_id']);
        if (!in_array($target->role, ['DSR_REP', 'BRANCH_ADMIN'], true)) {
            throw ValidationException::withMessages(['referrer_id' => 'Select a sales representative or branch admin.']);
        }
        if ($target->role === 'BRANCH_ADMIN') {
            BranchScope::requireGlobalAdmin($request->user(), 'Only central administrators can manage branch admin payroll.');
        } else {
            BranchScope::ensureRep($request->user(), (int) $target->id);
        }

        return array_intersect_key($values, array_flip((new SalaryPayroll)->getFillable()));
    }

    public function store(Request $request)
    {
        $data = $this->input($request);
        $data['payment_status'] = 'DRAFT';
        $payroll = DB::transaction(function () use ($data) {
            User::whereKey($data['referrer_id'])->lockForUpdate()->firstOrFail();
            if (SalaryPayroll::where('referrer_id', $data['referrer_id'])->where('pay_period', $data['pay_period'])->exists()) {
                throw ValidationException::withMessages(['pay_period' => 'A payroll already exists for this staff member and period.']);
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

        return response()->json(['success' => true, 'data' => $payroll->fresh(self::STAFF_RELATIONS)], 201);
    }

    public function show(Request $request, int $id)
    {
        $payroll = SalaryPayroll::with(self::STAFF_RELATIONS)->findOrFail($id);
        $this->ensurePayrollAccess($request, $payroll);
        return response()->json(['success' => true, 'data' => $payroll]);
    }

    public function update(Request $request, int $id)
    {
        $payroll = DB::transaction(function () use ($request, $id) {
            $payroll = SalaryPayroll::with(self::STAFF_RELATIONS)->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->ensurePayrollAccess($request, $payroll);
            $data = $this->input($request, $payroll);
            if ((int) $data['referrer_id'] !== (int) $payroll->referrer_id || $data['pay_period'] !== $payroll->pay_period) {
                throw ValidationException::withMessages(['pay_period' => 'Create a separate draft for a different staff member or pay period.']);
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
            if ($payroll->payment_status === 'APPROVED' && count($request->except(self::DISBURSEMENT_INPUT_KEYS)) > 0) {
                throw ValidationException::withMessages(['payroll' => 'Approved payroll amounts cannot be edited.']);
            }
            if ($request->has('advance_recovery') && (float) $request->input('advance_recovery') !== (float) $payroll->advance_recovery) {
                throw ValidationException::withMessages(['advance_recovery' => 'Delete and recreate the draft payroll to change advance recovery.']);
            }
            if ($status !== 'DISBURSED') {
                unset($data['payment_method'], $data['payment_branch_id'], $data['bank_account_id'], $data['payment_reference'], $data['payment_notes']);
            } else {
                $method = strtoupper((string) ($data['payment_method'] ?? 'OTHER'));
                if (!in_array($method, ['CASH', 'BANK', 'CHEQUE', 'OTHER'], true)) {
                    throw ValidationException::withMessages(['payment_method' => 'Select a valid payment method.']);
                }
                $staff = $payroll->referrer;
                $rawBranchInput = $data['payment_branch_id'] ?? $request->input('branch_id');
                $hasExplicitBranch = $rawBranchInput !== null && $rawBranchInput !== '';
                $resolvedBranchId = $hasExplicitBranch
                    ? (int) $rawBranchInput
                    : ($staff?->dsrProfile?->branch_id
                        ?? ($staff && $staff->isBranchAdmin() ? ($staff->assignedBranchIds()[0] ?? $staff->branch_id) : $staff?->branch_id));

                if ($method === 'CASH') {
                    if (!$resolvedBranchId || !Branch::whereKey($resolvedBranchId)->exists()) {
                        throw ValidationException::withMessages(['payment_branch_id' => 'Select a branch to deduct cash in hand from.']);
                    }
                    BranchScope::ensureBranch($request->user(), $resolvedBranchId, 'You can only disburse cash from your assigned branch.');
                    $data['payment_branch_id'] = $resolvedBranchId;
                    $data['bank_account_id'] = null;
                } elseif (in_array($method, ['BANK', 'CHEQUE'], true)) {
                    $bankId = isset($data['bank_account_id']) ? (int) $data['bank_account_id'] : null;
                    if (!$bankId) {
                        throw ValidationException::withMessages(['bank_account_id' => 'Select a bank account for bank or cheque salary disbursement.']);
                    }
                    $account = BankAccount::whereKey($bankId)->lockForUpdate()->first();
                    if (!$account) {
                        throw ValidationException::withMessages(['bank_account_id' => 'The selected bank account does not exist.']);
                    }
                    BranchScope::ensureBranch($request->user(), $account->branch_id, 'You can only use bank accounts in your assigned branch.');
                    if ($hasExplicitBranch && $account->branch_id !== null && (int) $account->branch_id !== (int) $resolvedBranchId) {
                        throw ValidationException::withMessages(['bank_account_id' => 'Select a bank account assigned to the selected branch.']);
                    }
                    if (!$account->is_active || $account->currency !== 'LKR') {
                        throw ValidationException::withMessages(['bank_account_id' => 'Select an active LKR bank account.']);
                    }
                    $netCents = (int) round((float) $payroll->net_payable * 100);
                    $newBalanceCents = (int) round((float) $account->current_balance * 100) - $netCents;
                    if ($netCents > 0 && $newBalanceCents < 0) {
                        throw ValidationException::withMessages([
                            'bank_account_id' => "Insufficient balance in {$account->bank_name} to disburse this salary.",
                        ]);
                    }
                    if ($netCents > 0) {
                        $account->update(['current_balance' => number_format($newBalanceCents / 100, 2, '.', '')]);
                    }
                    $data['payment_branch_id'] = $hasExplicitBranch ? (int) $resolvedBranchId : ($account->branch_id ? (int) $account->branch_id : null);
                    $data['bank_account_id'] = $account->id;
                } else {
                    $data['payment_branch_id'] = $resolvedBranchId ? (int) $resolvedBranchId : null;
                    $data['bank_account_id'] = null;
                }

                $data['payment_method'] = $method;
                $data['payment_reference'] = isset($data['payment_reference']) && trim((string) $data['payment_reference']) !== ''
                    ? trim((string) $data['payment_reference'])
                    : null;
                $data['payment_notes'] = isset($data['payment_notes']) && trim((string) $data['payment_notes']) !== ''
                    ? trim((string) $data['payment_notes'])
                    : null;
                $data['payment_date'] = now()->toDateString();
            }
            $payroll->update($data);
            return $payroll->fresh(self::STAFF_RELATIONS);
        });

        return response()->json(['success' => true, 'data' => $payroll]);
    }

    public function destroy(Request $request, int $id)
    {
        DB::transaction(function () use ($request, $id) {
            $payroll = SalaryPayroll::with(self::STAFF_RELATIONS)->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->ensurePayrollAccess($request, $payroll);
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
