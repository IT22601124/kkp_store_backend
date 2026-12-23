<?php

namespace App\Http\Controllers;

use App\Http\Traits\ApiResponse;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\DailySettlement;
use App\Models\DsrBankDeposit;
use App\Models\DsrTrip;
use App\Models\Expense;
use App\Models\SalaryPayroll;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Services\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class BankAccountController extends Controller
{
    use ApiResponse;

    /**
     * Display a listing of agent bank accounts.
     */
    public function index(Request $request)
    {
        try {
            $query = BankAccount::with('branch:id,name,code')->withCount(['salePayments', 'dsrBankDeposits']);

            if ($request->has('active') && ($request->active === '1' || $request->active === 'true')) {
                $query->where('is_active', true);
            }

            if (($scopedBranchIds = BranchScope::branchIds($request->user())) !== null) {
                $branchFilter = $request->query('branch_id');
                if ($branchFilter !== null && is_numeric($branchFilter)) {
                    BranchScope::ensureBranch($request->user(), $branchFilter);
                    $query->where('branch_id', (int) $branchFilter);
                } else {
                    $query->whereIn('branch_id', $scopedBranchIds);
                }
            } elseif ($request->filled('branch_id')) {
                $branchFilter = (string) $request->query('branch_id');
                if ($branchFilter === 'shared' || $branchFilter === 'unassigned') {
                    $query->whereNull('branch_id');
                } elseif (is_numeric($branchFilter)) {
                    $query->where('branch_id', (int) $branchFilter);
                }
            }

            if ($request->filled('search')) {
                $search = $request->query('search');
                $query->where(function ($q) use ($search) {
                    $q->where('bank_name', 'like', "%{$search}%")
                        ->orWhere('account_number', 'like', "%{$search}%")
                        ->orWhere('account_name', 'like', "%{$search}%")
                        ->orWhere('branch_name', 'like', "%{$search}%");
                });
            }

            $accounts = $query->orderBy('is_default', 'desc')
                ->orderBy('id', 'asc')
                ->get();

            return $this->successResponse(
                $accounts,
                'Agent bank accounts retrieved successfully',
                200
            );
        } catch (Throwable $th) {
            return $this->errorResponse(
                'Failed to retrieve bank accounts',
                500,
                $th->getMessage()
            );
        }
    }

    /**
     * Get active bank accounts for quick dropdown selection (e.g., mobile apps & POS).
     */
    public function getActiveAccounts(Request $request)
    {
        try {
            $user = $request->user() ?? $request->user('sanctum');
            $query = BankAccount::with('branch:id,name,code')
                ->where('is_active', true);

            $scopedBranchIds = BranchScope::branchIds($user);
            if ($scopedBranchIds === null && $user && $user->role === 'DSR_REP') {
                $repBranchId = $user->dsrProfile?->branch_id ?? $user->branch_id;
                if ($repBranchId !== null) {
                    $scopedBranchIds = [(int) $repBranchId];
                }
            }

            if ($scopedBranchIds !== null) {
                $branchFilter = $request->query('branch_id');
                if ($user && $user->isBranchAdmin() && $branchFilter !== null && is_numeric($branchFilter) && in_array((int) $branchFilter, $scopedBranchIds, true)) {
                    $query->where('branch_id', (int) $branchFilter);
                } else {
                    $query->whereIn('branch_id', $scopedBranchIds);
                }
            } elseif ($request->filled('branch_id')) {
                $branchFilter = (string) $request->query('branch_id');
                if ($branchFilter === 'shared' || $branchFilter === 'unassigned') {
                    $query->whereNull('branch_id');
                } elseif (is_numeric($branchFilter)) {
                    $query->where('branch_id', (int) $branchFilter);
                }
            }

            $accounts = $query->orderBy('is_default', 'desc')
                ->orderBy('bank_name', 'asc')
                ->get(['id', 'branch_id', 'bank_name', 'account_number', 'account_name', 'branch_name', 'is_default', 'current_balance']);

            return $this->successResponse(
                $accounts,
                'Active agent bank accounts retrieved successfully',
                200
            );
        } catch (Throwable $th) {
            return $this->errorResponse(
                'Failed to retrieve active bank accounts',
                500,
                $th->getMessage()
            );
        }
    }

    /**
     * Store a newly created agent bank account.
     */
    public function store(Request $request)
    {
        abort_unless($request->user()?->hasSectionPermission('cash-bank:manage-accounts'), 403, 'You do not have permission to manage bank accounts.');
        try {
            $validated = $request->validate([
                'branch_id'       => 'nullable|integer|exists:branches,id',
                'bank_name'       => 'required|string|max:255',
                'account_number'  => 'required|string|max:100|unique:bank_accounts,account_number',
                'account_name'    => 'required|string|max:255',
                'branch_name'     => 'nullable|string|max:255',
                'account_type'    => 'nullable|string|in:CURRENT,SAVINGS,OTHER',
                'currency'        => 'nullable|string|max:10',
                'opening_balance' => 'nullable|numeric|min:0',
                'current_balance' => 'nullable|numeric|min:0',
                'is_default'      => 'nullable|boolean',
                'is_active'       => 'nullable|boolean',
                'notes'           => 'nullable|string',
            ]);

            DB::beginTransaction();

            $isDefault = $request->boolean('is_default', false);
            if ($isDefault) {
                BankAccount::query()->update(['is_default' => false]);
            }

            $user = $request->user();
            if (($scopedBranchIds = BranchScope::branchIds($user)) !== null) {
                if (isset($validated['branch_id'])) {
                    BranchScope::ensureBranch($user, $validated['branch_id'], 'You can only create bank accounts for your assigned branch.');
                    $validated['branch_id'] = (int) $validated['branch_id'];
                } else {
                    $validated['branch_id'] = $scopedBranchIds[0];
                }
            } else {
                $validated['branch_id'] = $request->filled('branch_id') ? (int) $request->input('branch_id') : null;
            }
            $validated['user_id'] = $user ? $user->id : null;
            $validated['is_default'] = $isDefault;
            $validated['is_active'] = $request->boolean('is_active', true);
            $validated['current_balance'] = $request->input('current_balance', $request->input('opening_balance', 0.00));
            $validated['account_type'] = $request->input('account_type', 'CURRENT');
            $validated['currency'] = $request->input('currency', 'LKR');

            $account = BankAccount::create($validated);

            DB::commit();

            return $this->successResponse(
                $account->load('branch:id,name,code'),
                'Agent bank account created successfully',
                201
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $he) {
            throw $he;
        } catch (ValidationException $ve) {
            Log::info($ve->getMessage());
            DB::rollBack();
            return $this->errorResponse(
                'Validation failed',
                422,
                $ve->errors()
            );
        } catch (Throwable $th) {
            DB::rollBack();
            return $this->errorResponse(
                'Failed to create bank account',
                500,
                $th->getMessage()
            );
        }
    }

    /**
     * Display the specified bank account with details & summary.
     */
    public function show(Request $request, $id)
    {
        try {
            $account = BankAccount::with([
                'branch:id,name,code',
                'salePayments' => function ($q) {
                    $q->with('sale.shop')->latest()->limit(15);
                },
                'dsrBankDeposits' => function ($q) {
                    $q->with('rep:id,name,phone')->latest()->limit(15);
                }
            ])->find($id);

            if (!$account) {
                return $this->errorResponse(
                    'Bank account not found',
                    404
                );
            }
            BranchScope::ensureBranch($request->user(), $account->branch_id);

            $totalSalePayments = (float) $account->salePayments()
                ->where('status', '!=', 'REJECTED')
                ->where('ledger_status', 'POSTED')
                ->sum('amount');
            $totalDsrDeposits = (float) $account->dsrBankDeposits()
                ->where('status', '!=', 'REJECTED')
                ->where('ledger_status', 'POSTED')
                ->sum('amount');

            return $this->successResponse([
                'account' => $account,
                'metrics' => [
                    'total_sale_payments_received' => $totalSalePayments,
                    'total_dsr_deposits_received'  => $totalDsrDeposits,
                    'total_transactions_count'     => $account->salePayments()->count() + $account->dsrBankDeposits()->count(),
                ]
            ], 'Bank account retrieved successfully');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $he) {
            throw $he;
        } catch (Throwable $th) {
            return $this->errorResponse(
                'Failed to retrieve bank account',
                500,
                $th->getMessage()
            );
        }
    }

    /**
     * Update the specified bank account.
     */
    public function update(Request $request, $id)
    {
        abort_unless($request->user()?->hasSectionPermission('cash-bank:manage-accounts'), 403, 'You do not have permission to manage bank accounts.');
        try {
            $account = BankAccount::find($id);

            if (!$account) {
                return $this->errorResponse(
                    'Bank account not found',
                    404
                );
            }
            BranchScope::ensureBranch($request->user(), $account->branch_id);

            $validated = $request->validate([
                'branch_id'       => 'nullable|integer|exists:branches,id',
                'bank_name'       => 'sometimes|required|string|max:255',
                'account_number'  => [
                    'sometimes',
                    'required',
                    'string',
                    'max:100',
                    Rule::unique('bank_accounts', 'account_number')->ignore($account->id),
                ],
                'account_name'    => 'sometimes|required|string|max:255',
                'branch_name'     => 'nullable|string|max:255',
                'account_type'    => 'nullable|string|in:CURRENT,SAVINGS,OTHER',
                'currency'        => 'nullable|string|max:10',
                'opening_balance' => 'nullable|numeric|min:0',
                'current_balance' => 'nullable|numeric|min:0',
                'is_default'      => 'nullable|boolean',
                'is_active'       => 'nullable|boolean',
                'notes'           => 'nullable|string',
            ]);

            foreach (['current_balance', 'opening_balance'] as $balanceField) {
                if ($request->has($balanceField) && (int) round((float) $request->input($balanceField) * 100) !== (int) round((float) $account->$balanceField * 100)) {
                    throw ValidationException::withMessages([$balanceField => 'Use ledger deposits or transfers to change bank balances.']);
                }
            }
            unset($validated['current_balance'], $validated['opening_balance']);
            if ($request->has('branch_id')) {
                if (BranchScope::branchIds($request->user()) !== null) {
                    BranchScope::ensureBranch($request->user(), $request->input('branch_id'), 'You cannot move a bank account to another branch.');
                    $validated['branch_id'] = (int) $request->input('branch_id');
                } else {
                    $validated['branch_id'] = $request->filled('branch_id') ? (int) $request->input('branch_id') : null;
                }
            }
            DB::beginTransaction();

            if ($request->has('is_default') && $request->boolean('is_default')) {
                BankAccount::where('id', '!=', $account->id)->update(['is_default' => false]);
            }

            $account->update($validated);

            DB::commit();

            return $this->successResponse(
                $account->load('branch:id,name,code'),
                'Bank account updated successfully'
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $he) {
            throw $he;
        } catch (ValidationException $ve) {
            DB::rollBack();
            return $this->errorResponse(
                'Validation failed',
                422,
                $ve->errors()
            );
        } catch (Throwable $th) {
            DB::rollBack();
            return $this->errorResponse(
                'Failed to update bank account',
                500,
                $th->getMessage()
            );
        }
    }

    /**
     * Remove the specified bank account.
     */
    public function destroy(Request $request, $id)
    {
        abort_unless($request->user()?->hasSectionPermission('cash-bank:manage-accounts'), 403, 'You do not have permission to manage bank accounts.');
        try {
            $account = BankAccount::find($id);

            if (!$account) {
                return $this->errorResponse(
                    'Bank account not found',
                    404
                );
            }
            BranchScope::ensureBranch($request->user(), $account->branch_id);

            $paymentsCount = $account->salePayments()->count();
            $depositsCount = $account->dsrBankDeposits()->count();

            if (\App\Models\GoodsReceivedNote::where('bank_account_id', $account->id)->exists()) {
                return $this->errorResponse('Accounts linked to goods received notes must be deactivated instead of deleted.', 422);
            }

            $hasTransfers = \App\Models\BankFundTransfer::where('from_bank_account_id', $account->id)
                ->orWhere('to_bank_account_id', $account->id)->exists();
            if ($hasTransfers || (int) round((float) $account->current_balance * 100) !== 0) {
                return $this->errorResponse('Accounts with balances or fund-transfer history must be deactivated instead of deleted.', 422);
            }

            if ($paymentsCount > 0 || $depositsCount > 0) {
                return $this->errorResponse(
                    "Cannot delete bank account because it has {$paymentsCount} linked payment(s) and {$depositsCount} deposit record(s). Please deactivate the account instead.",
                    400
                );
            }

            $account->delete();

            return $this->successResponse(
                null,
                'Bank account deleted successfully'
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $he) {
            throw $he;
        } catch (Throwable $th) {
            return $this->errorResponse(
                'Failed to delete bank account',
                500,
                $th->getMessage()
            );
        }
    }

    /**
     * Toggle the active status of the bank account.
     */
    public function toggleStatus(Request $request, $id)
    {
        abort_unless($request->user()?->hasSectionPermission('cash-bank:manage-accounts'), 403, 'You do not have permission to manage bank accounts.');
        try {
            $account = BankAccount::find($id);

            if (!$account) {
                return $this->errorResponse(
                    'Bank account not found',
                    404
                );
            }
            BranchScope::ensureBranch($request->user(), $account->branch_id);

            $newStatus = $request->has('is_active')
                ? $request->boolean('is_active')
                : !$account->is_active;

            $account->update(['is_active' => $newStatus]);

            return $this->successResponse(
                $account,
                'Bank account status updated to ' . ($newStatus ? 'ACTIVE' : 'INACTIVE')
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $he) {
            throw $he;
        } catch (Throwable $th) {
            return $this->errorResponse(
                'Failed to toggle bank account status',
                500,
                $th->getMessage()
            );
        }
    }

    /**
     * Set a bank account as default.
     */
    public function setDefault(Request $request, $id)
    {
        abort_unless($request->user()?->hasSectionPermission('cash-bank:manage-accounts'), 403, 'You do not have permission to manage bank accounts.');
        try {
            $account = BankAccount::find($id);

            if (!$account) {
                return $this->errorResponse(
                    'Bank account not found',
                    404
                );
            }
            BranchScope::ensureBranch($request->user(), $account->branch_id);

            DB::beginTransaction();

            if ($account->branch_id) {
                BankAccount::where('branch_id', $account->branch_id)->update(['is_default' => false]);
            } else {
                BankAccount::query()->update(['is_default' => false]);
            }
            $account->update([
                'is_default' => true,
                'is_active'  => true, // Default account must be active
            ]);

            DB::commit();

            return $this->successResponse(
                $account,
                "{$account->bank_name} ({$account->account_number}) is now set as default"
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $he) {
            DB::rollBack();
            throw $he;
        } catch (Throwable $th) {
            DB::rollBack();
            return $this->errorResponse(
                'Failed to set default bank account',
                500,
                $th->getMessage()
            );
        }
    }

    /**
     * Summary overview of all agent bank accounts and balances.
     */
    public function getAccountSummary(Request $request)
    {
        try {
            $scopedBranchIds = BranchScope::branchIds($request->user());
            $accounts = BankAccount::with('branch:id,name,code')->withCount(['salePayments', 'dsrBankDeposits'])
                ->when($scopedBranchIds !== null, fn ($q) => $q->whereIn('branch_id', $scopedBranchIds))
                ->get();

            $totalBalance = (float) $accounts->sum('current_balance');
            $activeCount = $accounts->where('is_active', true)->count();
            $defaultAccount = $accounts->firstWhere('is_default', true);

            $grnCashByBranch = DB::table('grn_payment_postings')
                ->join('goods_received_notes', 'goods_received_notes.id', '=', 'grn_payment_postings.goods_received_note_id')
                ->where('grn_payment_postings.payment_method', 'CASH')
                ->when($scopedBranchIds !== null, fn ($q) => $q->whereIn('goods_received_notes.branch_id', $scopedBranchIds))
                ->groupBy('goods_received_notes.branch_id')
                ->select('goods_received_notes.branch_id', DB::raw('SUM(grn_payment_postings.amount) as total_amount'))
                ->get()
                ->mapWithKeys(fn ($row) => [(string) $row->branch_id => round((float) $row->total_amount, 2)]);

            $branches = Branch::when($scopedBranchIds !== null, fn ($q) => $q->whereIn('id', $scopedBranchIds))
                ->orderBy('id', 'asc')->get(['id', 'name', 'code', 'opening_cash_in_hand']);

            $cashSalesByBranch = [];
            $creditCashByBranch = [];
            $chequesByBranch = [];
            $saleDatesWithRecords = [];

            $pendingCashByBranch = [];
            $pendingCreditCashByBranch = [];
            $pendingChequesByBranch = [];
            $pendingCreditIssuedByBranch = [];
            $pendingBankTransfersByBranch = [];
            $pendingBankDepositsByBranch = [];
            $pendingSaleDatesWithRecords = [];

            $completedSales = Sale::with([
                'rep.dsrProfile:user_id,branch_id',
                'shop.route:id,branch_id',
                'payments' => fn ($q) => $q->where('status', '!=', 'REJECTED'),
            ])->where('status', 'COMPLETED')->get(['id', 'branch_id', 'rep_id', 'shop_id', 'sale_date', 'payment_type', 'paid_amount', 'due_amount', 'ledger_status']);

            foreach ($completedSales as $sale) {
                $saleBranchId = (int) ($sale->branch_id ?: $sale->rep?->dsrProfile?->branch_id ?: $sale->shop?->route?->branch_id ?: 0);
                if ($scopedBranchIds !== null && !in_array($saleBranchId, $scopedBranchIds, true)) {
                    continue;
                }
                $branchKey = (string) ($saleBranchId ?: 'unassigned');
                $saleDateStr = $sale->sale_date ? $sale->sale_date->format('Y-m-d') : null;

                if ($sale->ledger_status === 'POSTED') {
                    if ($sale->rep_id && $saleDateStr) {
                        $saleDatesWithRecords[$sale->rep_id . '|' . $saleDateStr] = true;
                    }
                    $postedPayments = $sale->payments->where('ledger_status', 'POSTED');
                    if ($postedPayments->isNotEmpty()) {
                        $cashSalesByBranch[$branchKey] = ($cashSalesByBranch[$branchKey] ?? 0.0)
                            + (float) $postedPayments->where('payment_type', 'CASH')->where('notes', '!=', 'Credit collection')->sum('amount');
                        $creditCashByBranch[$branchKey] = ($creditCashByBranch[$branchKey] ?? 0.0)
                            + (float) $postedPayments->where('payment_type', 'CASH')->where('notes', 'Credit collection')->sum('amount');
                        $chequesByBranch[$branchKey] = ($chequesByBranch[$branchKey] ?? 0.0)
                            + (float) $postedPayments->where('payment_type', 'CHEQUE')->sum('amount');
                    } elseif ($sale->payments->isEmpty()) {
                        $salePayType = strtoupper((string) $sale->payment_type);
                        if ($salePayType === 'CASH' && (float) $sale->paid_amount > 0) {
                            $cashSalesByBranch[$branchKey] = ($cashSalesByBranch[$branchKey] ?? 0.0) + (float) $sale->paid_amount;
                        } elseif ($salePayType === 'CHEQUE' && (float) $sale->paid_amount > 0) {
                            $chequesByBranch[$branchKey] = ($chequesByBranch[$branchKey] ?? 0.0) + (float) $sale->paid_amount;
                        }
                    }

                    // Posted credit sales may still have pending-settlement credit collections from today
                    $pendingCollectionsOnPosted = $sale->payments
                        ->where('ledger_status', 'PENDING_SETTLEMENT')
                        ->where('notes', 'Credit collection');
                    if ($pendingCollectionsOnPosted->isNotEmpty()) {
                        $pendingCreditCashByBranch[$branchKey] = ($pendingCreditCashByBranch[$branchKey] ?? 0.0)
                            + (float) $pendingCollectionsOnPosted->sum('amount');
                    }
                } else {
                    if ($sale->rep_id && $saleDateStr) {
                        $pendingSaleDatesWithRecords[$sale->rep_id . '|' . $saleDateStr] = true;
                    }
                    $pendingCreditIssuedByBranch[$branchKey] = ($pendingCreditIssuedByBranch[$branchKey] ?? 0.0) + (float) ($sale->due_amount ?? 0);
                    if ($sale->payments->isNotEmpty()) {
                        $pendingCashByBranch[$branchKey] = ($pendingCashByBranch[$branchKey] ?? 0.0)
                            + (float) $sale->payments->where('payment_type', 'CASH')->where('notes', '!=', 'Credit collection')->sum('amount');
                        $pendingCreditCashByBranch[$branchKey] = ($pendingCreditCashByBranch[$branchKey] ?? 0.0)
                            + (float) $sale->payments->where('payment_type', 'CASH')->where('notes', 'Credit collection')->sum('amount');
                        $pendingChequesByBranch[$branchKey] = ($pendingChequesByBranch[$branchKey] ?? 0.0)
                            + (float) $sale->payments->where('payment_type', 'CHEQUE')->sum('amount');
                        $pendingBankTransfersByBranch[$branchKey] = ($pendingBankTransfersByBranch[$branchKey] ?? 0.0)
                            + (float) $sale->payments->whereIn('payment_type', ['ONLINE', 'CARD', 'BANK_TRANSFER', 'TRANSFER'])->sum('amount');
                    } else {
                        $salePayType = strtoupper((string) $sale->payment_type);
                        if ($salePayType === 'CASH') {
                            $pendingCashByBranch[$branchKey] = ($pendingCashByBranch[$branchKey] ?? 0.0) + (float) ($sale->paid_amount ?? 0);
                        } elseif ($salePayType === 'CHEQUE') {
                            $pendingChequesByBranch[$branchKey] = ($pendingChequesByBranch[$branchKey] ?? 0.0) + (float) ($sale->paid_amount ?? 0);
                        } elseif (in_array($salePayType, ['ONLINE', 'CARD', 'BANK_TRANSFER', 'TRANSFER'], true)) {
                            $pendingBankTransfersByBranch[$branchKey] = ($pendingBankTransfersByBranch[$branchKey] ?? 0.0) + (float) ($sale->paid_amount ?? 0);
                        }
                    }
                }
            }

            // Include standalone posted credit collection payments made on older invoices on days without new sales
            $creditSettlementDates = SalePayment::with('sale:id,rep_id')
                ->where('status', '!=', 'REJECTED')
                ->where('ledger_status', 'POSTED')
                ->where('payment_type', 'CASH')
                ->where('notes', 'Credit collection')
                ->whereNotNull('payment_date')
                ->get(['id', 'sale_id', 'collected_by', 'payment_date']);
            foreach ($creditSettlementDates as $cp) {
                $cpDate = $cp->payment_date->format('Y-m-d');
                if ($cp->collected_by) {
                    $saleDatesWithRecords[$cp->collected_by . '|' . $cpDate] = true;
                }
                if ($cp->sale?->rep_id) {
                    $saleDatesWithRecords[$cp->sale->rep_id . '|' . $cpDate] = true;
                }
            }

            // Fallback ONLY for Agent-approved & financially posted settlement snapshots without underlying Sale rows
            $postedSettlements = DailySettlement::with('rep.dsrProfile:user_id,branch_id')
                ->whereNotNull('financial_posted_at')
                ->get(['id', 'rep_id', 'settlement_date', 'total_cash_collected', 'total_credit_collected', 'total_cheques_collected']);
            foreach ($postedSettlements as $settlement) {
                $dsBranchId = (int) ($settlement->rep?->dsrProfile?->branch_id ?: 0);
                if ($scopedBranchIds !== null && !in_array($dsBranchId, $scopedBranchIds, true)) {
                    continue;
                }
                $dateKey = $settlement->rep_id . '|' . $settlement->settlement_date->format('Y-m-d');
                if (isset($saleDatesWithRecords[$dateKey])) {
                    continue;
                }
                $branchKey = (string) ($dsBranchId ?: 'unassigned');
                $cashSalesByBranch[$branchKey] = ($cashSalesByBranch[$branchKey] ?? 0.0) + (float) ($settlement->total_cash_collected ?? 0);
                $creditCashByBranch[$branchKey] = ($creditCashByBranch[$branchKey] ?? 0.0) + (float) ($settlement->total_credit_collected ?? 0);
                $chequesByBranch[$branchKey] = ($chequesByBranch[$branchKey] ?? 0.0) + (float) ($settlement->total_cheques_collected ?? 0);
            }

            // Track pending settlement sheets count & manual snapshots awaiting Agent approval
            $pendingSheetsCount = 0;
            $pendingSheetsByBranch = [];
            $unpostedSettlements = DailySettlement::with('rep.dsrProfile:user_id,branch_id')
                ->whereNull('financial_posted_at')
                ->where('status', '!=', 'REJECTED')
                ->get(['id', 'rep_id', 'settlement_date', 'total_cash_collected', 'total_credit_collected', 'total_cheques_collected', 'total_online_collected', 'total_credit_issued']);
            foreach ($unpostedSettlements as $settlement) {
                $dsBranchId = (int) ($settlement->rep?->dsrProfile?->branch_id ?: 0);
                if ($scopedBranchIds !== null && !in_array($dsBranchId, $scopedBranchIds, true)) {
                    continue;
                }
                $branchKey = (string) ($dsBranchId ?: 'unassigned');
                $pendingSheetsCount++;
                $pendingSheetsByBranch[$branchKey] = ($pendingSheetsByBranch[$branchKey] ?? 0) + 1;
                $dateKey = $settlement->rep_id . '|' . $settlement->settlement_date->format('Y-m-d');
                if (!isset($pendingSaleDatesWithRecords[$dateKey]) && !isset($saleDatesWithRecords[$dateKey])) {
                    $pendingCashByBranch[$branchKey] = ($pendingCashByBranch[$branchKey] ?? 0.0) + (float) ($settlement->total_cash_collected ?? 0);
                    $pendingCreditCashByBranch[$branchKey] = ($pendingCreditCashByBranch[$branchKey] ?? 0.0) + (float) ($settlement->total_credit_collected ?? 0);
                    $pendingChequesByBranch[$branchKey] = ($pendingChequesByBranch[$branchKey] ?? 0.0) + (float) ($settlement->total_cheques_collected ?? 0);
                    $pendingBankTransfersByBranch[$branchKey] = ($pendingBankTransfersByBranch[$branchKey] ?? 0.0) + (float) ($settlement->total_online_collected ?? 0);
                    $pendingCreditIssuedByBranch[$branchKey] = ($pendingCreditIssuedByBranch[$branchKey] ?? 0.0) + (float) ($settlement->total_credit_issued ?? 0);
                }
            }

            $cashDepositedByBranch = [];
            $cashDeposits = DsrBankDeposit::with(['bankAccount:id,branch_id', 'rep.dsrProfile:user_id,branch_id'])
                ->where('status', '!=', 'REJECTED')
                ->get(['id', 'bank_account_id', 'branch_id', 'rep_id', 'amount', 'ledger_status']);
            foreach ($cashDeposits as $deposit) {
                $depBranchId = (int) ($deposit->branch_id ?: $deposit->rep?->dsrProfile?->branch_id ?: $deposit->bankAccount?->branch_id ?: 0);
                if ($scopedBranchIds !== null && !in_array($depBranchId, $scopedBranchIds, true)) {
                    continue;
                }
                $branchKey = (string) ($depBranchId ?: 'unassigned');
                if ($deposit->ledger_status === 'POSTED') {
                    $cashDepositedByBranch[$branchKey] = ($cashDepositedByBranch[$branchKey] ?? 0.0) + (float) $deposit->amount;
                } else {
                    $pendingBankDepositsByBranch[$branchKey] = ($pendingBankDepositsByBranch[$branchKey] ?? 0.0) + (float) $deposit->amount;
                }
            }

            $expenseCashByBranch = [];
            $cashExpenses = Expense::where('payment_method', 'CASH')
                ->when($scopedBranchIds !== null, fn ($q) => $q->whereIn('branch_id', $scopedBranchIds))
                ->get(['id', 'branch_id', 'amount']);
            foreach ($cashExpenses as $expense) {
                $expBranchId = (int) ($expense->branch_id ?: 0);
                $branchKey = (string) ($expBranchId ?: 'unassigned');
                $expenseCashByBranch[$branchKey] = round(($expenseCashByBranch[$branchKey] ?? 0.0) + (float) $expense->amount, 2);
            }

            $payrollCashByBranch = [];
            $cashPayrolls = SalaryPayroll::with('referrer.dsrProfile:id,user_id,branch_id')
                ->where('payment_status', 'DISBURSED')
                ->where('payment_method', 'CASH')
                ->get(['id', 'referrer_id', 'payment_branch_id', 'net_payable']);
            foreach ($cashPayrolls as $cashPayroll) {
                $payBranchId = (int) ($cashPayroll->payment_branch_id ?: $cashPayroll->referrer?->dsrProfile?->branch_id ?: 0);
                if ($scopedBranchIds !== null && !in_array($payBranchId, $scopedBranchIds, true)) {
                    continue;
                }
                $branchKey = (string) ($payBranchId ?: 'unassigned');
                $payrollCashByBranch[$branchKey] = round(($payrollCashByBranch[$branchKey] ?? 0.0) + (float) $cashPayroll->net_payable, 2);
            }

            $currentCashByBranch = [];
            $branchSummary = $branches->map(function ($branch) use (
                $accounts,
                $grnCashByBranch,
                $cashSalesByBranch,
                $creditCashByBranch,
                $chequesByBranch,
                $cashDepositedByBranch,
                $expenseCashByBranch,
                $payrollCashByBranch,
                $pendingCashByBranch,
                $pendingCreditCashByBranch,
                $pendingChequesByBranch,
                $pendingCreditIssuedByBranch,
                $pendingBankTransfersByBranch,
                $pendingBankDepositsByBranch,
                $pendingSheetsByBranch,
                &$currentCashByBranch
            ) {
                $branchAccounts = $accounts->where('branch_id', $branch->id);
                $key = (string) $branch->id;
                $openingCash = round((float) ($branch->opening_cash_in_hand ?? 0), 2);
                $cashSales = round((float) ($cashSalesByBranch[$key] ?? 0), 2);
                $creditCash = round((float) ($creditCashByBranch[$key] ?? 0), 2);
                $chequesCollected = round((float) ($chequesByBranch[$key] ?? 0), 2);
                $grnCash = round((float) ($grnCashByBranch->get($key) ?? 0), 2);
                $depositedToBank = round((float) ($cashDepositedByBranch[$key] ?? 0), 2);
                $expenseCash = round((float) ($expenseCashByBranch[$key] ?? 0), 2);
                $payrollCash = round((float) ($payrollCashByBranch[$key] ?? 0), 2);
                $cashInHand = round($openingCash + $cashSales + $creditCash - $grnCash - $depositedToBank - $expenseCash - $payrollCash, 2);
                $currentCashByBranch[$key] = $cashInHand;

                return [
                    'branch_id'                => $branch->id,
                    'branch_name'              => $branch->name,
                    'branch_code'              => $branch->code,
                    'bank_accounts_count'      => $branchAccounts->count(),
                    'bank_balance'             => round((float) $branchAccounts->sum('current_balance'), 2),
                    'opening_cash_in_hand'     => $openingCash,
                    'cash_sales_collected'     => $cashSales,
                    'credit_cash_collected'    => $creditCash,
                    'cheques_collected'        => $chequesCollected,
                    'grn_cash_payments'        => $grnCash,
                    'cash_deposited_to_bank'   => $depositedToBank,
                    'expense_cash_payments'    => $expenseCash,
                    'payroll_cash_payments'    => $payrollCash,
                    'current_cash_in_hand'     => $cashInHand,
                    'pending_cash_collected'   => round((float) ($pendingCashByBranch[$key] ?? 0) + (float) ($pendingCreditCashByBranch[$key] ?? 0), 2),
                    'pending_cheques_collected'=> round((float) ($pendingChequesByBranch[$key] ?? 0), 2),
                    'pending_credit_issued'    => round((float) ($pendingCreditIssuedByBranch[$key] ?? 0), 2),
                    'pending_bank_inflow'      => round((float) ($pendingBankTransfersByBranch[$key] ?? 0) + (float) ($pendingBankDepositsByBranch[$key] ?? 0), 2),
                    'pending_sheets_count'     => (int) ($pendingSheetsByBranch[$key] ?? 0),
                ];
            })->values();

            $unassignedCashInHand = round(
                (float) ($cashSalesByBranch['unassigned'] ?? 0)
                + (float) ($creditCashByBranch['unassigned'] ?? 0)
                - (float) ($cashDepositedByBranch['unassigned'] ?? 0)
                - (float) ($expenseCashByBranch['unassigned'] ?? 0)
                - (float) ($payrollCashByBranch['unassigned'] ?? 0),
                2
            );
            $totalCashInHand = round(collect($currentCashByBranch)->sum() + $unassignedCashInHand, 2);
            $totalChequesCollected = round((float) array_sum($chequesByBranch), 2);

            $unassignedAccounts = $accounts->whereNull('branch_id');

            $accountDetails = $accounts->map(function ($acc) {
                $salePaymentsSum = (float) $acc->salePayments()->where('status', '!=', 'REJECTED')->where('ledger_status', 'POSTED')->sum('amount');
                $dsrDepositsSum = (float) $acc->dsrBankDeposits()->where('status', '!=', 'REJECTED')->where('ledger_status', 'POSTED')->sum('amount');
                $pendingSalesSum = (float) $acc->salePayments()->where('status', '!=', 'REJECTED')->where('ledger_status', 'PENDING_SETTLEMENT')->sum('amount');
                $pendingDepositsSum = (float) $acc->dsrBankDeposits()->where('status', '!=', 'REJECTED')->where('ledger_status', 'PENDING_SETTLEMENT')->sum('amount');

                return [
                    'id'                     => $acc->id,
                    'branch_id'              => $acc->branch_id,
                    'branch'                 => $acc->branch,
                    'bank_name'              => $acc->bank_name,
                    'account_number'         => $acc->account_number,
                    'account_name'           => $acc->account_name,
                    'branch_name'            => $acc->branch_name,
                    'account_type'           => $acc->account_type,
                    'currency'               => $acc->currency,
                    'current_balance'        => (float) $acc->current_balance,
                    'is_default'             => $acc->is_default,
                    'is_active'              => $acc->is_active,
                    'total_sales_received'   => $salePaymentsSum,
                    'total_dsr_deposits'     => $dsrDepositsSum,
                    'total_inflow'           => $salePaymentsSum + $dsrDepositsSum,
                    'pending_sales_received' => $pendingSalesSum,
                    'pending_dsr_deposits'   => $pendingDepositsSum,
                    'pending_inflow'         => $pendingSalesSum + $pendingDepositsSum,
                ];
            });

            return $this->successResponse([
                'total_accounts_count'           => $accounts->count(),
                'active_accounts_count'          => $activeCount,
                'total_balance'                  => $totalBalance,
                'grn_cash_payments'              => (float) $grnCashByBranch->sum(),
                'grn_cash_payments_by_branch'    => $grnCashByBranch->toArray(),
                'expense_cash_payments'          => round((float) array_sum($expenseCashByBranch), 2),
                'expense_cash_payments_by_branch'=> $expenseCashByBranch,
                'payroll_cash_payments'          => round((float) array_sum($payrollCashByBranch), 2),
                'payroll_cash_payments_by_branch'=> $payrollCashByBranch,
                'current_cash_in_hand'           => $totalCashInHand,
                'current_cash_in_hand_by_branch' => $currentCashByBranch,
                'cheques_collected'              => $totalChequesCollected,
                'cheques_collected_by_branch'    => $chequesByBranch,
                'pending_settlement_totals'      => [
                    'sheets_count'   => $pendingSheetsCount,
                    'cash'           => round((float) array_sum($pendingCashByBranch), 2),
                    'credit_collected'=> round((float) array_sum($pendingCreditCashByBranch), 2),
                    'bank_deposits'  => round((float) array_sum($pendingBankDepositsByBranch), 2),
                    'bank_transfers' => round((float) array_sum($pendingBankTransfersByBranch), 2),
                    'credit_issued'  => round((float) array_sum($pendingCreditIssuedByBranch), 2),
                    'cheques'        => round((float) array_sum($pendingChequesByBranch), 2),
                ],
                'unassigned_cash_in_hand'        => $unassignedCashInHand,
                'unassigned_bank_accounts_count' => $unassignedAccounts->count(),
                'unassigned_bank_balance'        => round((float) $unassignedAccounts->sum('current_balance'), 2),
                'branch_summary'                 => $branchSummary,
                'currency'                       => 'LKR',
                'default_account'                => $defaultAccount,
                'accounts'                       => $accountDetails,
            ], 'Agent bank accounts summary retrieved successfully');
        } catch (Throwable $th) {
            return $this->errorResponse(
                'Failed to retrieve bank accounts summary',
                500,
                $th->getMessage()
            );
        }
    }

    /**
     * Record a direct bank deposit into an agent bank account (from DSR trip, settlement, or manual).
     */
    public function recordDeposit(Request $request)
    {
        abort_unless($request->user()?->hasSectionPermission('cash-bank:deposit'), 403, 'You do not have permission to record cash deposits.');
        try {
            if (!$request->has('branch_id')) {
                $aliasBranchId = $request->input('source_branch_id') ?? $request->input('sourceBranchId') ?? $request->input('branchId');
                if ($aliasBranchId !== null && $aliasBranchId !== '') {
                    $request->merge(['branch_id' => $aliasBranchId]);
                }
            }
            $validated = $request->validate([
                'request_key' => 'nullable|uuid',
                'bank_account_id'      => 'required|integer|exists:bank_accounts,id',
                'branch_id'            => 'nullable|integer|exists:branches,id',
                'amount'               => 'required|numeric|min:0.01',
                'deposit_date'         => 'nullable|date',
                'slip_reference'       => 'nullable|string|max:255',
                'deposit_slip_image'   => 'nullable',
                'bank_slip'            => 'nullable',
                'slip_image'           => 'nullable',
                'dsr_trip_id'          => 'nullable|integer|exists:dsr_trips,id',
                'daily_settlement_id'  => 'nullable|integer|exists:daily_settlements,id',
                'notes'                => 'nullable|string',
            ]);

            $slipPath = null;
            $file = $request->file('deposit_slip_image')
                ?? $request->file('bank_slip')
                ?? $request->file('slip_image');

            if ($file && $file->isValid()) {
                $slipPath = $file->store('bank_slips', 'public');
            } else {
                $slipInput = $request->input('deposit_slip_image')
                    ?? $request->input('bank_slip')
                    ?? $request->input('slip_image');
                if (is_string($slipInput) && trim($slipInput) !== '') {
                    $slipPath = trim($slipInput);
                }
            }

            DB::beginTransaction();

            $account = BankAccount::whereKey($validated['bank_account_id'])->lockForUpdate()->firstOrFail();
            BranchScope::ensureBranch($request->user(), $account->branch_id);
            if (!empty($validated['branch_id'])) {
                BranchScope::ensureBranch($request->user(), $validated['branch_id']);
            }
            if (!$account->is_active) {
                throw ValidationException::withMessages(['bank_account_id' => 'Use an active bank account.']);
            }
            if (!empty($validated['request_key'])) {
                $existing = DsrBankDeposit::where('request_key', $validated['request_key'])->first();
                if ($existing) {
                    if ($existing->rep_id !== $request->user()->id || (int) $existing->bank_account_id !== (int) $account->id
                        || (int) round((float) $existing->amount * 100) !== (int) round((float) $validated['amount'] * 100)) {
                        throw ValidationException::withMessages(['request_key' => 'This request key belongs to another deposit.']);
                    }
                    DB::commit();
                    return $this->successResponse(['deposit' => $existing->load(['bankAccount', 'branch']), 'updated_balance' => (float) $account->current_balance], 'Deposit already recorded', 201);
                }
            }
            $user = $request->user();
            $sourceBranchId = !empty($validated['branch_id'])
                ? (int) $validated['branch_id']
                : ($account->branch_id ? (int) $account->branch_id : BranchScope::branchId($user));

            $deposit = DsrBankDeposit::create([
                'request_key' => $validated['request_key'] ?? null,
                'bank_account_id'     => $account->id,
                'branch_id'           => $sourceBranchId,
                'rep_id'              => $user ? $user->id : null,
                'dsr_trip_id'         => $validated['dsr_trip_id'] ?? null,
                'daily_settlement_id' => $validated['daily_settlement_id'] ?? null,
                'deposit_date'        => $validated['deposit_date'] ?? now()->format('Y-m-d'),
                'amount'              => (float) $validated['amount'],
                'slip_reference'      => $validated['slip_reference'] ?? null,
                'deposit_slip_image'  => $slipPath,
                'status'              => 'CONFIRMED',
                'ledger_status'       => 'POSTED',
                'posted_at'           => now(),
                'notes'               => $validated['notes'] ?? null,
            ]);

            // Increment current balance of the account
            $account->increment('current_balance', (float) $validated['amount']);

            // If linked to DSR Trip, recalculate total_bank_deposits
            if (!empty($validated['dsr_trip_id'])) {
                $trip = DsrTrip::find($validated['dsr_trip_id']);
                if ($trip) {
                    $totalTripDeposits = DsrBankDeposit::where('dsr_trip_id', $trip->id)->sum('amount');
                    $trip->update(['total_bank_deposits' => $totalTripDeposits]);
                }
            }

            DB::commit();

            return $this->successResponse([
                'deposit'         => $deposit->load(['bankAccount', 'branch']),
                'updated_balance' => (float) $account->fresh()->current_balance,
            ], 'Deposit recorded successfully into ' . $account->bank_name, 201);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $he) {
            throw $he;
        } catch (ValidationException $ve) {
            DB::rollBack();
            return $this->errorResponse('Validation failed', 422, $ve->errors());
        } catch (Throwable $th) {
            DB::rollBack();
            return $this->errorResponse('Failed to record bank deposit', 500, $th->getMessage());
        }
    }
}
