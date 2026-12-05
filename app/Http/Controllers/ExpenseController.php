<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\Expense;
use App\Models\User;
use App\Services\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpenseController extends Controller
{
    private const RELATIONS = [
        'branch:id,name,code',
        'bankAccount:id,branch_id,bank_name,account_number,account_name,currency,current_balance',
        'creator:id,name',
    ];

    public function index(Request $request)
    {
        $branchFilter = $request->query('branch_id');
        $query = Expense::with(self::RELATIONS)
            ->orderByDesc('expense_date')
            ->orderByDesc('id');

        if ($branchFilter === 'shared' || $branchFilter === 'unassigned') {
            BranchScope::requireGlobalAdmin($request->user());
            $query->whereNull('branch_id');
        } elseif (($scopedBranchIds = BranchScope::filterBranchIds($request->user(), $branchFilter)) !== null) {
            $query->whereIn('branch_id', $scopedBranchIds);
        }

        if ($request->filled('category')) {
            $query->where('category', trim((string) $request->query('category')));
        }
        if ($request->filled('payment_method')) {
            $query->where('payment_method', strtoupper(trim((string) $request->query('payment_method'))));
        }
        if ($request->filled('date_from')) {
            $query->whereDate('expense_date', '>=', $request->query('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->whereDate('expense_date', '<=', $request->query('date_to'));
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->where('expense_number', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('reference_no', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        return response()->json(['success' => true, 'data' => $query->get()]);
    }

    private function validateInput(Request $request, ?Expense $existing = null): array
    {
        return $request->validate([
            'request_key' => 'sometimes|uuid',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'expense_date' => ($existing ? 'sometimes' : 'nullable') . '|date',
            'category' => ($existing ? 'sometimes|required' : 'required') . '|string|max:100',
            'title' => ($existing ? 'sometimes|required' : 'required') . '|string|max:255',
            'payment_method' => ($existing ? 'sometimes|required' : 'required') . '|in:CASH,BANK,CHEQUE,OTHER',
            'bank_account_id' => 'nullable|integer|exists:bank_accounts,id',
            'amount' => ($existing ? 'sometimes|required' : 'required') . '|numeric|min:0.01|decimal:0,2',
            'reference_no' => 'nullable|string|max:150',
            'notes' => 'nullable|string|max:5000',
        ]);
    }

    /** Apply bank balance deltas inside an active transaction, locking accounts in deterministic order. */
    private function syncBankBalances(
        ?int $previousBankId,
        int $previousCents,
        ?int $nextBankId,
        int $nextCents,
        ?User $user,
        ?int $branchId
    ): void {
        $deltas = [];
        if ($previousBankId && $previousCents > 0) {
            $deltas[$previousBankId] = ($deltas[$previousBankId] ?? 0) + $previousCents;
        }
        if ($nextBankId && $nextCents > 0) {
            $deltas[$nextBankId] = ($deltas[$nextBankId] ?? 0) - $nextCents;
        }
        if ($deltas === []) {
            return;
        }

        $accounts = BankAccount::whereIn('id', array_keys($deltas))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($deltas as $accountId => $delta) {
            $account = $accounts->get($accountId);
            if (!$account) {
                throw ValidationException::withMessages(['bank_account_id' => 'The selected bank account does not exist.']);
            }
            if ($accountId === $nextBankId) {
                BranchScope::ensureBranch($user, $account->branch_id, 'You can only use bank accounts in your assigned branch.');
                if ($account->branch_id !== null && $branchId !== null && (int) $account->branch_id !== $branchId) {
                    throw ValidationException::withMessages(['bank_account_id' => 'Select a bank account assigned to the selected branch.']);
                }
                if ($accountId !== $previousBankId && !$account->is_active) {
                    throw ValidationException::withMessages(['bank_account_id' => 'Select an active bank account.']);
                }
                if ($account->currency !== 'LKR') {
                    throw ValidationException::withMessages(['bank_account_id' => 'Use an active LKR bank account.']);
                }
            }
            if ($delta === 0) {
                continue;
            }
            $newBalance = (int) round((float) $account->current_balance * 100) + $delta;
            if ($delta < 0 && $newBalance < 0) {
                throw ValidationException::withMessages([
                    'bank_account_id' => "Insufficient balance in {$account->bank_name} for this expense.",
                ]);
            }
            $account->update(['current_balance' => number_format($newBalance / 100, 2, '.', '')]);
        }
    }

    public function store(Request $request)
    {
        $data = $this->validateInput($request);
        $user = $request->user();
        $scopedBranchIds = BranchScope::branchIds($user);

        if ($scopedBranchIds !== null) {
            $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : $scopedBranchIds[0];
            BranchScope::ensureBranch($user, $branchId);
            $data['branch_id'] = $branchId;
        } else {
            $data['branch_id'] = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        }

        $method = strtoupper((string) $data['payment_method']);
        $bankId = in_array($method, ['BANK', 'CHEQUE'], true)
            ? (isset($data['bank_account_id']) ? (int) $data['bank_account_id'] : null)
            : null;
        if (in_array($method, ['BANK', 'CHEQUE'], true) && !$bankId) {
            throw ValidationException::withMessages(['bank_account_id' => 'Select a bank account for bank or cheque expenses.']);
        }
        if (!in_array($method, ['BANK', 'CHEQUE'], true) && !empty($data['bank_account_id'])) {
            throw ValidationException::withMessages(['bank_account_id' => 'A bank account is only valid for bank or cheque expenses.']);
        }

        $expense = DB::transaction(function () use ($data, $user, $method, $bankId) {
            if (!empty($data['request_key'])) {
                User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $hash = hash('sha256', json_encode([$user->id, $data], JSON_THROW_ON_ERROR));
                $existing = Expense::where('request_key', $data['request_key'])->first();
                if ($existing) {
                    if ($existing->request_hash !== $hash) {
                        throw ValidationException::withMessages(['request_key' => 'This request key belongs to a different expense.']);
                    }
                    return $existing->load(self::RELATIONS);
                }
                $data['request_hash'] = $hash;
            }

            $amountCents = (int) round((float) $data['amount'] * 100);
            $this->syncBankBalances(null, 0, $bankId, $amountCents, $user, $data['branch_id']);

            $expense = Expense::create([
                'expense_number' => 'EXP-' . strtoupper(bin2hex(random_bytes(5))),
                'request_key' => $data['request_key'] ?? null,
                'request_hash' => $data['request_hash'] ?? null,
                'branch_id' => $data['branch_id'],
                'expense_date' => $data['expense_date'] ?? now()->toDateString(),
                'category' => trim((string) $data['category']),
                'title' => trim((string) $data['title']),
                'payment_method' => $method,
                'bank_account_id' => $bankId,
                'amount' => round((float) $data['amount'], 2),
                'reference_no' => isset($data['reference_no']) && trim((string) $data['reference_no']) !== ''
                    ? trim((string) $data['reference_no'])
                    : null,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== ''
                    ? trim((string) $data['notes'])
                    : null,
                'created_by' => $user->id,
            ]);

            return $expense->load(self::RELATIONS);
        }, 3);

        return response()->json(['success' => true, 'data' => $expense], 201);
    }

    public function update(Request $request, int $id)
    {
        $user = $request->user();
        $data = $this->validateInput($request, Expense::findOrFail($id));
        unset($data['request_key']);

        $updated = DB::transaction(function () use ($id, $data, $user) {
            $expense = Expense::whereKey($id)->lockForUpdate()->firstOrFail();
            BranchScope::ensureBranch($user, $expense->branch_id);

            $nextBranchId = array_key_exists('branch_id', $data)
                ? ($data['branch_id'] !== null ? (int) $data['branch_id'] : null)
                : $expense->branch_id;
            if ($nextBranchId !== null) {
                BranchScope::ensureBranch($user, $nextBranchId);
            } elseif (BranchScope::branchIds($user) !== null) {
                throw ValidationException::withMessages(['branch_id' => 'Select one of your assigned branches.']);
            }

            $prevMethod = strtoupper((string) $expense->payment_method);
            $prevBankId = in_array($prevMethod, ['BANK', 'CHEQUE'], true) ? $expense->bank_account_id : null;
            $prevCents = (int) round((float) $expense->amount * 100);

            $nextMethod = strtoupper((string) ($data['payment_method'] ?? $expense->payment_method));
            $nextBankId = in_array($nextMethod, ['BANK', 'CHEQUE'], true)
                ? (array_key_exists('bank_account_id', $data)
                    ? ($data['bank_account_id'] !== null ? (int) $data['bank_account_id'] : null)
                    : $expense->bank_account_id)
                : null;
            if (in_array($nextMethod, ['BANK', 'CHEQUE'], true) && !$nextBankId) {
                throw ValidationException::withMessages(['bank_account_id' => 'Select a bank account for bank or cheque expenses.']);
            }
            $nextAmount = round((float) ($data['amount'] ?? $expense->amount), 2);
            $nextCents = (int) round($nextAmount * 100);

            $this->syncBankBalances($prevBankId, $prevCents, $nextBankId, $nextCents, $user, $nextBranchId);

            $expense->update([
                'branch_id' => $nextBranchId,
                'expense_date' => $data['expense_date'] ?? $expense->expense_date,
                'category' => isset($data['category']) ? trim((string) $data['category']) : $expense->category,
                'title' => isset($data['title']) ? trim((string) $data['title']) : $expense->title,
                'payment_method' => $nextMethod,
                'bank_account_id' => $nextBankId,
                'amount' => $nextAmount,
                'reference_no' => array_key_exists('reference_no', $data)
                    ? (trim((string) ($data['reference_no'] ?? '')) ?: null)
                    : $expense->reference_no,
                'notes' => array_key_exists('notes', $data)
                    ? (trim((string) ($data['notes'] ?? '')) ?: null)
                    : $expense->notes,
            ]);

            return $expense->fresh(self::RELATIONS);
        }, 3);

        return response()->json(['success' => true, 'data' => $updated]);
    }

    public function destroy(Request $request, int $id)
    {
        $user = $request->user();
        DB::transaction(function () use ($id, $user) {
            $expense = Expense::whereKey($id)->lockForUpdate()->firstOrFail();
            BranchScope::ensureBranch($user, $expense->branch_id);

            $bankId = in_array(strtoupper((string) $expense->payment_method), ['BANK', 'CHEQUE'], true)
                ? $expense->bank_account_id
                : null;
            $amountCents = (int) round((float) $expense->amount * 100);

            $this->syncBankBalances($bankId, $amountCents, null, 0, $user, $expense->branch_id);
            $expense->delete();
        }, 3);

        return response()->json(['success' => true]);
    }
}
