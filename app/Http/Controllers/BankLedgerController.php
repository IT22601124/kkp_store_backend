<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\BankFundTransfer;
use App\Models\DsrBankDeposit;
use App\Models\User;
use App\Services\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BankLedgerController extends Controller
{
    public function deposits(Request $request)
    {
        abort_unless($request->user()?->hasSectionPermission(['cash-bank:bank-transfers', 'dsr-audit', 'reports']), 403, 'You do not have permission to view bank deposits.');
        $scopedBranchIds = BranchScope::branchIds($request->user());
        $rows = DsrBankDeposit::with(['bankAccount', 'branch:id,name,code', 'rep.dsrProfile'])
            ->when($scopedBranchIds !== null, fn ($q) => $q->where(function ($sub) use ($scopedBranchIds) {
                $sub->whereIn('branch_id', $scopedBranchIds)
                    ->orWhereHas('bankAccount', fn ($bq) => $bq->whereIn('branch_id', $scopedBranchIds))
                    ->orWhereHas('rep.dsrProfile', fn ($pq) => $pq->whereIn('branch_id', $scopedBranchIds));
            }))
            ->latest('id')->get();
        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function verifyDeposit(Request $request, int $id)
    {
        abort_unless($request->user()?->hasSectionPermission(['cash-bank:verify-slips', 'dsr-audit']), 403, 'You do not have permission to verify bank slips.');
        $data = $request->validate(['status' => 'required|in:VERIFIED,REJECTED', 'notes' => 'nullable|string|max:2000']);
        $deposit = DB::transaction(function () use ($request, $id, $data) {
            $deposit = DsrBankDeposit::with(['bankAccount', 'rep.dsrProfile'])->findOrFail($id);
            BranchScope::ensureBranch(
                $request->user(),
                $deposit->branch_id ?? $deposit->bankAccount?->branch_id ?? $deposit->rep?->dsrProfile?->branch_id
            );
            // Serialize with settlement replacement, which also locks this owner first.
            if ($deposit->rep_id) {
                User::whereKey($deposit->rep_id)->lockForUpdate()->first();
            }
            $deposit = DsrBankDeposit::whereKey($id)->lockForUpdate()->firstOrFail();
            $account = BankAccount::whereKey($deposit->bank_account_id)->lockForUpdate()->firstOrFail();
            // Only deposits already posted to ledger have touched current_balance.
            // Pending-settlement deposits stay staged until Agent settlement approval.
            if ($deposit->ledger_status === 'POSTED') {
                $wasCredited = $deposit->status !== 'REJECTED';
                $willBeCredited = $data['status'] !== 'REJECTED';
                if ($wasCredited !== $willBeCredited) {
                    $account->increment('current_balance', ($willBeCredited ? 1 : -1) * (float) $deposit->amount);
                }
            }
            $deposit->update(['status' => $data['status'], 'verified_by' => $request->user()->id,
                'verified_at' => now(), 'notes' => $data['notes'] ?? $deposit->notes]);

            return $deposit->load(['bankAccount', 'rep']);
        }, 3);

        return response()->json(['success' => true, 'data' => $deposit]);
    }

    public function transfers(Request $request)
    {
        abort_unless($request->user()?->hasSectionPermission(['cash-bank:bank-transfers', 'cash-bank:transfer', 'reports']), 403, 'You do not have permission to view bank transfers.');
        $scopedBranchIds = BranchScope::branchIds($request->user());
        $rows = BankFundTransfer::with(['fromAccount', 'toAccount'])
            ->when($scopedBranchIds !== null, fn ($q) => $q->where(function ($sub) use ($scopedBranchIds) {
                $sub->whereHas('fromAccount', fn ($bq) => $bq->whereIn('branch_id', $scopedBranchIds))
                    ->orWhereHas('toAccount', fn ($bq) => $bq->whereIn('branch_id', $scopedBranchIds));
            }))
            ->latest('id')->get();
        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function transfer(Request $request)
    {
        abort_unless($request->user()?->hasSectionPermission('cash-bank:transfer'), 403, 'You do not have permission to perform inter-bank fund transfers.');
        $data = $request->validate([
            'request_key' => 'required|uuid',
            'from_bank_account_id' => 'required|integer|exists:bank_accounts,id',
            'to_bank_account_id' => 'required|integer|different:from_bank_account_id|exists:bank_accounts,id',
            'amount' => 'required|numeric|min:0.01|decimal:0,2',
            'reference' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:2000',
        ]);
        $transfer = DB::transaction(function () use ($data, $request) {
            $accounts = BankAccount::whereIn('id', [$data['from_bank_account_id'], $data['to_bank_account_id']])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $existing = BankFundTransfer::where('request_key', $data['request_key'])->first();
            if ($existing) {
                if ($existing->created_by !== $request->user()->id
                    || (int) $existing->from_bank_account_id !== (int) $data['from_bank_account_id']
                    || (int) $existing->to_bank_account_id !== (int) $data['to_bank_account_id']
                    || (int) round((float) $existing->amount * 100) !== (int) round((float) $data['amount'] * 100)
                    || $existing->reference !== ($data['reference'] ?? null)
                    || $existing->notes !== ($data['notes'] ?? null)) {
                    throw ValidationException::withMessages(['request_key' => 'This request key belongs to a different transfer.']);
                }

                return $existing;
            }
            $from = $accounts[$data['from_bank_account_id']];
            $to = $accounts[$data['to_bank_account_id']];
            BranchScope::ensureBranch($request->user(), $from->branch_id, 'You can only transfer from accounts in your assigned branch.');
            BranchScope::ensureBranch($request->user(), $to->branch_id, 'You can only transfer to accounts in your assigned branch.');
            if (!$from->is_active || !$to->is_active || $from->currency !== $to->currency) {
                throw ValidationException::withMessages(['accounts' => 'Use active accounts in the same currency.']);
            }
            if ((int) round((float) $from->current_balance * 100) < (int) round((float) $data['amount'] * 100)) {
                throw ValidationException::withMessages(['amount' => 'Insufficient source account balance.']);
            }
            $from->decrement('current_balance', (float) $data['amount']);
            $to->increment('current_balance', (float) $data['amount']);

            return BankFundTransfer::create($data + ['created_by' => $request->user()->id]);
        }, 3);

        return response()->json(['success' => true, 'data' => $transfer->load(['fromAccount', 'toAccount'])], 201);
    }
}
