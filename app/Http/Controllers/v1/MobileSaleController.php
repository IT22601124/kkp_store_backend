<?php

namespace App\Http\Controllers\v1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Jobs\SendRepBroadcastNotification;
use App\Models\BankAccount;
use App\Models\DailySettlement;
use App\Models\DailySettlementItem;
use App\Models\DsrBankDeposit;
use App\Models\NotificationBroadcast;
use App\Models\NotificationDelivery;
use App\Models\RepNotification;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Shop;
use App\Models\User;
use App\Services\BranchScope;
use App\Services\RepAccess;
use App\Services\SettlementFinancialPoster;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

class MobileSaleController extends Controller
{
    use ApiResponse;

    /** List sales belonging to the authenticated rep. */
    public function index(Request $request)
    {
        try {
            $rep = $request->user();
            $query = Sale::with(['shop', 'salesItems.item', 'payments.bankAccount'])
                ->where('rep_id', $rep->id);

            if ($request->has('date')) {
                $dateVal = $request->query('date');
                if ($dateVal === 'today') {
                    $dateVal = now()->format('Y-m-d');
                }
                $query->whereDate('sale_date', $dateVal);
            }

            if ($request->filled('start_date') || $request->filled('date_from')) {
                $query->whereDate('sale_date', '>=', $request->query('start_date') ?? $request->query('date_from'));
            }
            if ($request->filled('end_date') || $request->filled('date_to')) {
                $query->whereDate('sale_date', '<=', $request->query('end_date') ?? $request->query('date_to'));
            }
            if ($request->has('shop_id')) {
                $query->where('shop_id', $request->query('shop_id'));
            }

            if ($request->has('payment_type')) {
                $query->where('payment_type', $request->query('payment_type'));
            }

            if ($request->has('status')) {
                $query->where('status', $request->query('status'));
            }

            $sales = $query->orderBy('id', 'desc')->get();

            return $this->successResponse($sales, 'Mobile sales retrieved successfully');
        } catch (\Illuminate\Validation\ValidationException | \Illuminate\Database\Eloquent\ModelNotFoundException | \Symfony\Component\HttpKernel\Exception\HttpException $th) {
            throw $th;
        } catch (Throwable $th) {
            return $this->errorResponse('Failed to retrieve mobile sales', 500, $th->getMessage());
        }
    }

    /** Get today's sales for the authenticated rep with summary metrics. */
    public function getTodaySales(Request $request)
    {
        try {
            $user = $request->user();
            $repId = $user ? $user->id : $request->query('rep_id');
            $date = $request->query('date', now()->format('Y-m-d'));
            if ($date === 'today') {
                $date = now()->format('Y-m-d');
            }

            $query = Sale::with(['shop', 'salesItems.item', 'payments.bankAccount'])
                ->whereDate('sale_date', $date);

            if ($repId) {
                $query->where('rep_id', $repId);
            }

            if ($request->filled('start_date') || $request->filled('date_from')) {
                $query->whereDate('sale_date', '>=', $request->query('start_date') ?? $request->query('date_from'));
            }
            if ($request->filled('end_date') || $request->filled('date_to')) {
                $query->whereDate('sale_date', '<=', $request->query('end_date') ?? $request->query('date_to'));
            }
            if ($request->has('shop_id')) {
                $query->where('shop_id', $request->query('shop_id'));
            }

            if ($request->has('payment_type')) {
                $query->where('payment_type', $request->query('payment_type'));
            }

            if ($request->has('status')) {
                $query->where('status', $request->query('status'));
            }

            $sales = $query->orderBy('id', 'desc')->get();

            $summary = [
                'total_sales_count' => $sales->count(),
                'totalSalesCount' => $sales->count(),
                'total_sales_amount' => (float) $sales->sum('total_amount'),
                'totalSalesAmount' => (float) $sales->sum('total_amount'),
                'total_paid_amount' => (float) $sales->sum('paid_amount'),
                'totalPaidAmount' => (float) $sales->sum('paid_amount'),
                'total_due_amount' => (float) $sales->sum('due_amount'),
                'totalDueAmount' => (float) $sales->sum('due_amount'),
                'unique_shops_count' => $sales->pluck('shop_id')->filter()->unique()->count(),
                'uniqueShopsCount' => $sales->pluck('shop_id')->filter()->unique()->count(),
            ];

            return $this->successResponse([
                'date' => $date,
                'summary' => $summary,
                'sales' => $sales,
            ], 'Today sales retrieved successfully', 200);
        } catch (\Illuminate\Validation\ValidationException | \Illuminate\Database\Eloquent\ModelNotFoundException | \Symfony\Component\HttpKernel\Exception\HttpException $th) {
            throw $th;
        } catch (Throwable $th) {
            return $this->errorResponse('Failed to retrieve today sales', 500, $th->getMessage());
        }
    }

    /** Store a new sale created by mobile rep with optional split payments. */
    public function store(Request $request)
    {
        abort_unless($request->user()->role === 'DSR_REP', 403);
        return app(\App\Http\Controllers\SaleController::class)->store($request);
    }

    /** Show single mobile sale details. */
    public function show(Request $request, int $id)
    {
        try {
            $rep = $request->user();
            $sale = Sale::with(['shop', 'salesItems.item', 'payments.bankAccount', 'payments.verifiedBy'])
                ->where('rep_id', $rep->id)
                ->find($id);

            if (!$sale) {
                return $this->errorResponse('Sale not found', 404);
            }

            return $this->successResponse($sale, 'Mobile sale retrieved successfully');
        } catch (\Illuminate\Validation\ValidationException | \Illuminate\Database\Eloquent\ModelNotFoundException | \Symfony\Component\HttpKernel\Exception\HttpException $th) {
            throw $th;
        } catch (Throwable $th) {
            return $this->errorResponse('Failed to retrieve mobile sale', 500, $th->getMessage());
        }
    }

    /** Get credit sales with due amounts for a specific shop. */
    public function getShopCreditSales(Request $request, $shopId)
    {
        try {
            RepAccess::shop($request->user(), (int) $shopId);
            $sales = Sale::with(['salesItems.item', 'payments', 'rep:id,name'])
                ->where('shop_id', $shopId)
                ->where('status', 'COMPLETED')
                ->when($request->user()->role === 'DSR_REP', fn ($q) => $q->where('rep_id', $request->user()->id))
                ->where('due_amount', '>', 0)
                ->orderBy('id', 'desc')
                ->get();

            $pendingBySale = $sales->isEmpty()
                ? collect()
                : SalePayment::whereIn('sale_id', $sales->pluck('id')->all())
                    ->where('ledger_status', 'PENDING_SETTLEMENT')
                    ->where('notes', 'Credit collection')
                    ->where('status', '!=', 'REJECTED')
                    ->groupBy('sale_id')
                    ->selectRaw('sale_id, SUM(amount) as total_pending')
                    ->pluck('total_pending', 'sale_id');

            $effectiveSales = $sales->map(function (Sale $sale) use ($pendingBySale) {
                $pendingCollected = round((float) ($pendingBySale[$sale->id] ?? 0.0), 2);
                $postedDue = round((float) $sale->due_amount, 2);
                $effectiveDue = max(0.0, round($postedDue - $pendingCollected, 2));
                if ($effectiveDue <= 0.0001) {
                    return null;
                }

                $effectivePaid = min(
                    round((float) $sale->total_amount, 2),
                    round((float) $sale->paid_amount + $pendingCollected, 2)
                );

                $row = $sale->toArray();
                $row['posted_due_amount'] = $postedDue;
                $row['pending_collected_amount'] = $pendingCollected;
                $row['effective_due_amount'] = $effectiveDue;
                $row['paid_amount'] = $effectivePaid;
                $row['due_amount'] = $effectiveDue;

                return $row;
            })->filter()->values();

            return $this->successResponse($effectiveSales, 'Shop credit sales retrieved successfully');
        } catch (\Illuminate\Validation\ValidationException | \Illuminate\Database\Eloquent\ModelNotFoundException | \Symfony\Component\HttpKernel\Exception\HttpException $th) {
            throw $th;
        } catch (Throwable $th) {
            return $this->errorResponse('Failed to retrieve shop credit sales', 500, $th->getMessage());
        }
    }

    /** Get daily settlement sheet calculation or stored sheet for sales & collections. */
    public function getDailySettlementSheet(Request $request)
    {
        try {
            $user = $request->user();
            $repId = $user->role === 'DSR_REP' ? $user->id : (int) $request->query('rep_id', $user->id);
            $request->validate(['date' => 'nullable|date_format:Y-m-d', 'rep_id' => 'nullable|integer|exists:users,id']);
            if ($user->isBranchAdmin() && $repId) {
                BranchScope::ensureRep($user, (int) $repId);
            }
            $date = $request->query('date', now()->format('Y-m-d'));

            // Check if settlement sheet is already submitted & stored in database for this date and rep
            $savedSettlement = null;
            if ($repId) {
                $savedSettlement = DailySettlement::with(['items', 'rep', 'dsrTrip', 'bankDeposits.bankAccount'])
                    ->where('rep_id', $repId)
                    ->whereDate('settlement_date', $date)
                    ->first();
            }

            $dayDeposits = $repId
                ? DsrBankDeposit::with('bankAccount')
                    ->where('rep_id', $repId)
                    ->where(function ($q) use ($date, $savedSettlement) {
                        $q->whereDate('deposit_date', $date);
                        if ($savedSettlement) {
                            $q->orWhere('daily_settlement_id', $savedSettlement->id);
                        }
                    })
                    ->orderBy('id', 'asc')
                    ->get()
                : collect();

            $depositedToBank = round((float) $dayDeposits->where('status', '!=', 'REJECTED')->sum('amount'), 2);

            if ($savedSettlement && (!$request->boolean('live') || $savedSettlement->status === 'APPROVED')) {
                $itemsMatrix = $savedSettlement->items->map(function ($it) {
                    return [
                        'item_id' => $it->item_id,
                        'name' => $it->item_name,
                        'code' => $it->item_code,
                        'sold_qty' => (int) $it->sold_quantity,
                        'opening_day_quantity' => (int) $it->opening_day_quantity,
                        'current_quantity' => (int) $it->current_quantity,
                        'total_revenue' => (float) $it->total_revenue,
                    ];
                })->toArray();

                $totalCashAvailable = round((float) $savedSettlement->total_cash_collected + (float) $savedSettlement->total_credit_collected, 2);
                $remainingCashInHand = round(max(0.0, $totalCashAvailable - $depositedToBank), 2);

                return $this->successResponse([
                    'id' => $savedSettlement->id,
                    'settlement_code' => $savedSettlement->settlement_code,
                    'date' => $savedSettlement->settlement_date->format('Y-m-d'),
                    'status' => $savedSettlement->status,
                    'submitted_at' => $savedSettlement->submitted_at ? $savedSettlement->submitted_at->toIso8601String() : null,
                    'shops_visited_count' => (int) $savedSettlement->shops_visited_count,
                    'total_sales_value' => (float) $savedSettlement->total_sales_value,
                    'total_cash_collected' => (float) $savedSettlement->total_cash_collected,
                    'total_cheques_collected' => (float) $savedSettlement->total_cheques_collected,
                    'total_online_collected' => (float) $savedSettlement->total_online_collected,
                    'total_credit_issued' => (float) $savedSettlement->total_credit_issued,
                    'ending_shop_credit' => (float) $savedSettlement->ending_shop_credit,
                    'items_matrix' => $itemsMatrix,
                    'opening_products' => ($openingProducts = app(\App\Services\SettlementSummary::class)
                        ->openingProducts((int) $repId, $date)),
                    'opening_inventory_value' => round(collect($openingProducts)->sum('opening_value'), 2),
                    'day_started' => null,
                    'day_start_status' => 'Not recorded',
                    'bank_deposits' => $dayDeposits->values(),
                    'total_cash_deposited_to_bank' => $depositedToBank,
                    'remaining_cash_in_hand' => $remainingCashInHand,
                    'notes' => $savedSettlement->notes,
                    'cash_counted' => $savedSettlement->cash_counted,
                    'total_credit_collected' => (float) $savedSettlement->total_credit_collected,
                    'is_saved' => true,
                ], 'Stored daily settlement sheet retrieved successfully');
            }

            $summary = app(\App\Services\SettlementSummary::class)->forRep((int) $repId, $date);
            $totalCashAvailable = round((float) ($summary['total_cash_collected'] ?? 0) + (float) ($summary['total_credit_collected'] ?? 0), 2);
            $summary['bank_deposits'] = $dayDeposits->values();
            $summary['total_cash_deposited_to_bank'] = $depositedToBank;
            $summary['remaining_cash_in_hand'] = round(max(0.0, $totalCashAvailable - $depositedToBank), 2);
            if ($savedSettlement) {
                $summary['status'] = $savedSettlement->status;
                $summary['id'] = $savedSettlement->id;
                $summary['submitted_at'] = $savedSettlement->submitted_at?->toIso8601String();
            }

            return $this->successResponse($summary, 'Live daily settlement preview retrieved successfully');
        } catch (\Illuminate\Validation\ValidationException | \Illuminate\Database\Eloquent\ModelNotFoundException | \Symfony\Component\HttpKernel\Exception\HttpException $th) {
            throw $th;
        } catch (Throwable $th) {
            return $this->errorResponse('Failed to retrieve daily settlement sheet', 500, $th->getMessage());
        }
    }

    /** Store & Submit daily settlement sheet into database. */
    public function storeDailySettlementSheet(Request $request)
    {
        try {
            $user = $request->user();
            $repId = $user->role === 'DSR_REP' ? $user->id : (int) $request->input('rep_id', $user->id);
            $request->validate([
                'rep_id' => 'nullable|integer|exists:users,id',
                'manual_entry' => 'nullable|boolean',
            ]);

            $manualEntry = in_array($user->role, ['AGENT', 'SYSTEM_ADMIN', 'BRANCH_ADMIN'], true) && $request->boolean('manual_entry');
            if ($user->isBranchAdmin() && $repId) {
                BranchScope::ensureRep($user, (int) $repId);
            }

            if (!$repId) {
                return $this->errorResponse('Rep ID is required to submit settlement sheet', 422);
            }

            $validator = Validator::make($request->all(), [
                'date' => 'required|date_format:Y-m-d',
                'cash_counted' => 'nullable|numeric|min:0|decimal:0,2',
                'shops_visited_count' => 'nullable|integer|min:0',
                'total_sales_value' => 'nullable|numeric|min:0',
                'total_cash_collected' => 'nullable|numeric|min:0',
                'total_cheques_collected' => 'nullable|numeric|min:0',
                'total_online_collected' => 'nullable|numeric|min:0',
                'total_credit_issued' => 'nullable|numeric|min:0',
                'ending_shop_credit' => 'nullable|numeric|min:0',
                'dsr_trip_id' => 'nullable|integer',
                'notes' => 'nullable|string',
                'manual_entry' => 'nullable|boolean',
                'items' => $manualEntry ? 'required|array|min:1' : 'nullable|array',
                'items.*.item_id' => 'required|integer|exists:items,id',
                'items.*.sold_qty' => ($manualEntry ? 'required' : 'nullable') . '|integer|min:0',
                'items.*.sold_quantity' => 'nullable|integer|min:0',
                'items.*.total_revenue' => ($manualEntry ? 'required' : 'nullable') . '|numeric|min:0',
                'bank_deposits' => 'nullable|array',
                'bank_deposits.*.bank_account_id' => 'required_with:bank_deposits|integer|exists:bank_accounts,id',
                'bank_deposits.*.amount' => 'required_with:bank_deposits|numeric|min:0.01',
                'bank_deposits.*.slip_reference' => 'nullable|string',
                'bank_deposits.*.notes' => 'nullable|string',
                'bank_deposits.*.deposit_slip_image' => 'nullable|string|max:2048',
                'bank_deposits.*.slip_image' => 'nullable|string|max:2048',
            ]);

            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, $validator->errors());
            }

            $date = $request->input('date', now()->format('Y-m-d'));

            $settlement = DB::transaction(function () use ($request, $repId, $date, $manualEntry) {
                $rep = \App\Models\User::whereKey($repId)->lockForUpdate()->firstOrFail();
                if ($rep->role !== 'DSR_REP') {
                    throw \Illuminate\Validation\ValidationException::withMessages(['rep_id' => 'Select a sales representative.']);
                }
                // Both mobile and web/manual submissions must use the same
                // server-side snapshot. The browser only records POS sales;
                // it must not be able to submit stale or fabricated totals.
                $snapshot = app(\App\Services\SettlementSummary::class)->forRep((int) $repId, $date);
                $snapshot['items'] = $snapshot['items_matrix'];
                unset($snapshot['status']);
                $request->merge($snapshot);
                $settlementRecord = DailySettlement::where('rep_id', $repId)
                    ->whereDate('settlement_date', $date)
                    ->first();

                $settlementCode = $settlementRecord
                    ? $settlementRecord->settlement_code
                    : ('SETTLE-' . now()->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(8))));

                if ($settlementRecord && ($settlementRecord->status === 'APPROVED' || $settlementRecord->financial_posted_at !== null)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['status' => 'Approved settlements cannot be edited.']);
                }
                if ($settlementRecord) {
                    $settlementRecord->update([
                        'shops_visited_count' => $request->input('shops_visited_count', 0),
                        'total_sales_value' => $request->input('total_sales_value', 0),
                        'total_cash_collected' => $request->input('total_cash_collected', 0),
                        'total_cheques_collected' => $request->input('total_cheques_collected', 0),
                        'total_online_collected' => $request->input('total_online_collected', 0),
                        'total_credit_issued' => $request->input('total_credit_issued', 0),
                        'ending_shop_credit' => $request->input('ending_shop_credit', 0),
                        'dsr_trip_id' => $request->input('dsr_trip_id'),
                        'notes' => $request->input('notes'),
                        'cash_counted' => $request->input('cash_counted'),
                        'total_credit_collected' => $request->input('total_credit_collected', 0),
                        'status' => 'SUBMITTED',
                        'audited_by' => null,
                        'audited_at' => null,
                        'entry_source' => $manualEntry ? 'MANUAL' : 'MOBILE',
                        'submitted_at' => now(),
                    ]);
                } else {
                    $settlementRecord = DailySettlement::create([
                        'settlement_code' => $settlementCode,
                        'rep_id' => $repId,
                        'dsr_trip_id' => $request->input('dsr_trip_id'),
                        'settlement_date' => $date,
                        'shops_visited_count' => $request->input('shops_visited_count', 0),
                        'total_sales_value' => $request->input('total_sales_value', 0),
                        'total_cash_collected' => $request->input('total_cash_collected', 0),
                        'total_cheques_collected' => $request->input('total_cheques_collected', 0),
                        'total_online_collected' => $request->input('total_online_collected', 0),
                        'total_credit_issued' => $request->input('total_credit_issued', 0),
                        'ending_shop_credit' => $request->input('ending_shop_credit', 0),
                        'status' => 'SUBMITTED',
                        'audited_by' => null,
                        'audited_at' => null,
                        'entry_source' => $manualEntry ? 'MANUAL' : 'MOBILE',
                        'notes' => $request->input('notes'),
                        'cash_counted' => $request->input('cash_counted'),
                        'total_credit_collected' => $request->input('total_credit_collected', 0),
                        'submitted_at' => now(),
                    ]);
                }

                // Sync items
                DailySettlementItem::where('daily_settlement_id', $settlementRecord->id)->delete();

                $openingByItem = collect($snapshot['opening_products'] ?? [])->keyBy('item_id');
                $itemsInput = collect($request->input('items', []))
                    ->keyBy('item_id');
                foreach ($openingByItem as $itemId => $opening) {
                    $item = $itemsInput->get($itemId, []);
                    $itemsInput->put($itemId, array_merge([
                        'item_id' => $itemId,
                        'name' => $opening['item_name'] ?? 'Item',
                        'code' => $opening['item_code'] ?? null,
                        'sold_qty' => 0,
                        'total_revenue' => 0,
                    ], $item, [
                        'opening_day_quantity' => (int) ($opening['opening_quantity'] ?? 0),
                        'current_quantity' => (int) ($opening['current_quantity'] ?? 0),
                    ]));
                }
                $itemsInput = $itemsInput->values()->all();
                foreach ($itemsInput as $it) {
                    DailySettlementItem::create([
                        'daily_settlement_id' => $settlementRecord->id,
                        'item_id' => $it['item_id'] ?? null,
                        'item_name' => $it['name'] ?? ($it['item_name'] ?? 'Item'),
                        'item_code' => $it['code'] ?? ($it['item_code'] ?? null),
                        'sold_quantity' => $it['sold_qty'] ?? ($it['sold_quantity'] ?? 0),
                        'opening_day_quantity' => $it['opening_day_quantity'] ?? 0,
                        'current_quantity' => $it['current_quantity'] ?? 0,
                        'total_revenue' => $it['total_revenue'] ?? 0,
                    ]);
                }

                // Treat supplied deposits as a snapshot; a retry must not credit the bank again.
                $repBranchId = $rep->dsrProfile?->branch_id ?? $rep->branch_id;
                if ($request->has('bank_deposits') && is_array($request->input('bank_deposits'))) {
                    $normalize = fn ($bd) => [
                        'bank_account_id' => (int) $bd['bank_account_id'],
                        'amount' => number_format((float) $bd['amount'], 2, '.', ''),
                        'slip_reference' => $bd['slip_reference'] ?? null,
                        'deposit_slip_image' => $bd['deposit_slip_image'] ?? $bd['slip_image'] ?? null,
                        'notes' => $bd['notes'] ?? null,
                    ];
                    $old = $settlementRecord->bankDeposits()->orderBy('id')->lockForUpdate()->get();
                    $incoming = array_map($normalize, $request->input('bank_deposits'));
                    $previous = $old->map(fn ($bd) => $normalize($bd->toArray()))->all();
                    if ($incoming !== $previous) {
                        if ($old->contains(fn ($deposit) => in_array($deposit->status, ['VERIFIED', 'REJECTED']))) {
                            throw \Illuminate\Validation\ValidationException::withMessages(['bank_deposits' => 'Reviewed deposits cannot be replaced.']);
                        }
                        // Stable bank-lock order prevents conflicting settlement edits from deadlocking.
                        $lockedAccounts = BankAccount::whereIn('id', array_unique(array_merge(array_column($previous, 'bank_account_id'), array_column($incoming, 'bank_account_id'))))
                            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                        foreach ($old as $bd) {
                            if ($bd->ledger_status === 'POSTED') {
                                BankAccount::whereKey($bd->bank_account_id)->decrement('current_balance', (float) $bd->amount);
                            }
                        }
                        $settlementRecord->bankDeposits()->delete();
                        foreach ($incoming as $bd) {
                            $targetAccount = $lockedAccounts->get($bd['bank_account_id']);
                            DsrBankDeposit::create($bd + [
                                'rep_id' => $repId,
                                'branch_id' => $repBranchId ?: $targetAccount?->branch_id,
                                'daily_settlement_id' => $settlementRecord->id,
                                'dsr_trip_id' => $request->input('dsr_trip_id'),
                                'deposit_date' => $date,
                                'status' => 'CONFIRMED',
                                'ledger_status' => 'PENDING_SETTLEMENT',
                                'posted_at' => null,
                            ]);
                        }
                    }
                } else {
                    // Attach any standalone cash-to-bank deposits made by the rep earlier today
                    $attachData = ['daily_settlement_id' => $settlementRecord->id];
                    if ($request->filled('dsr_trip_id')) {
                        $attachData['dsr_trip_id'] = (int) $request->input('dsr_trip_id');
                    }
                    DsrBankDeposit::where('rep_id', $repId)
                        ->whereDate('deposit_date', $date)
                        ->whereNull('daily_settlement_id')
                        ->update($attachData);
                }

                // Link any day sales & payments for this rep & date to the settlement record
                $daySaleIds = Sale::where('rep_id', $repId)
                    ->whereDate('sale_date', $date)
                    ->pluck('id')
                    ->all();
                if ($daySaleIds !== []) {
                    Sale::whereIn('id', $daySaleIds)
                        ->whereNull('daily_settlement_id')
                        ->update(['daily_settlement_id' => $settlementRecord->id]);
                    SalePayment::whereIn('sale_id', $daySaleIds)
                        ->whereNull('daily_settlement_id')
                        ->update(['daily_settlement_id' => $settlementRecord->id]);
                }
                SalePayment::where('collected_by', $repId)
                    ->whereDate('payment_date', $date)
                    ->whereNull('daily_settlement_id')
                    ->update(['daily_settlement_id' => $settlementRecord->id]);

                return $settlementRecord->load(['items', 'rep', 'dsrTrip', 'bankDeposits.bankAccount', 'auditor:id,name,role', 'agentApprover:id,name,role']);
            });

            return $this->successResponse($settlement, 'Daily settlement sheet submitted and saved to database successfully', 201);
        } catch (\Illuminate\Validation\ValidationException | \Illuminate\Database\Eloquent\ModelNotFoundException | \Symfony\Component\HttpKernel\Exception\HttpException $th) {
            throw $th;
        } catch (Throwable $th) {
            return $this->errorResponse('Failed to store daily settlement sheet: ' . $th->getMessage(), 500);
        }
    }

    /**
     * Transfer collected cash in hand to a branch bank account (before or with daily settlement).
     */
    public function storeCashDeposit(Request $request)
    {
        abort_unless($request->user()->role === 'DSR_REP', 403);

        $validated = $request->validate([
            'request_key' => 'nullable|uuid',
            'bank_account_id' => 'required|integer|exists:bank_accounts,id',
            'amount' => 'required|numeric|min:0.01|decimal:0,2',
            'date' => 'nullable|date_format:Y-m-d',
            'deposit_date' => 'nullable|date_format:Y-m-d',
            'slip_reference' => 'nullable|string|max:255',
            'deposit_slip_image' => 'nullable',
            'slip_image' => 'nullable',
            'bank_slip' => 'nullable',
            'notes' => 'nullable|string|max:2000',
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

        $rep = $request->user();
        $date = $validated['date'] ?? $validated['deposit_date'] ?? now()->format('Y-m-d');
        $amount = round((float) $validated['amount'], 2);

        $result = DB::transaction(function () use ($rep, $validated, $date, $amount, $slipPath) {
            $lockedRep = User::with('dsrProfile')->whereKey($rep->id)->lockForUpdate()->firstOrFail();
            $account = BankAccount::whereKey($validated['bank_account_id'])->lockForUpdate()->firstOrFail();

            if (!empty($validated['request_key'])) {
                $existing = DsrBankDeposit::with('bankAccount')
                    ->where('request_key', $validated['request_key'])
                    ->first();
                if ($existing) {
                    if ((int) $existing->rep_id !== (int) $lockedRep->id
                        || (int) $existing->bank_account_id !== (int) $account->id
                        || (int) round((float) $existing->amount * 100) !== (int) round($amount * 100)) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'request_key' => 'This request key belongs to a different cash deposit.',
                        ]);
                    }
                    $summary = app(\App\Services\SettlementSummary::class)->forRep((int) $lockedRep->id, $date);
                    $totalCash = round((float) ($summary['total_cash_collected'] ?? 0) + (float) ($summary['total_credit_collected'] ?? 0), 2);
                    $deposited = round((float) DsrBankDeposit::where('rep_id', $lockedRep->id)
                        ->whereDate('deposit_date', $date)
                        ->where('status', '!=', 'REJECTED')
                        ->sum('amount'), 2);
                    return [
                        'deposit' => $existing,
                        'updated_balance' => (float) $account->current_balance,
                        'total_cash_deposited_to_bank' => $deposited,
                        'remaining_cash_in_hand' => round(max(0.0, $totalCash - $deposited), 2),
                    ];
                }
            }

            if (!$account->is_active) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'bank_account_id' => 'Please select an active bank account.',
                ]);
            }

            $repBranchId = $lockedRep->dsrProfile?->branch_id ?? $lockedRep->branch_id;
            if ($repBranchId !== null && $account->branch_id !== null && (int) $account->branch_id !== (int) $repBranchId) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'bank_account_id' => 'You can only deposit cash into your assigned branch bank account.',
                ]);
            }

            $existingSettlement = DailySettlement::where('rep_id', $lockedRep->id)
                ->whereDate('settlement_date', $date)
                ->lockForUpdate()
                ->first();

            if ($existingSettlement && $existingSettlement->status === 'APPROVED') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'status' => 'Cannot record a cash deposit after the daily settlement has been approved.',
                ]);
            }

            $summary = app(\App\Services\SettlementSummary::class)->forRep((int) $lockedRep->id, $date);
            $totalCashAvailable = round((float) ($summary['total_cash_collected'] ?? 0) + (float) ($summary['total_credit_collected'] ?? 0), 2);
            $alreadyDeposited = round((float) DsrBankDeposit::where('rep_id', $lockedRep->id)
                ->whereDate('deposit_date', $date)
                ->where('status', '!=', 'REJECTED')
                ->lockForUpdate()
                ->sum('amount'), 2);
            $remainingCash = round(max(0.0, $totalCashAvailable - $alreadyDeposited), 2);

            if ((int) round($amount * 100) > (int) round($remainingCash * 100)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'amount' => 'Deposit amount exceeds available cash in hand (LKR ' . number_format($remainingCash, 2) . ').',
                ]);
            }

            $deposit = DsrBankDeposit::create([
                'request_key' => $validated['request_key'] ?? null,
                'bank_account_id' => $account->id,
                'branch_id' => $repBranchId ?: $account->branch_id,
                'rep_id' => $lockedRep->id,
                'daily_settlement_id' => $existingSettlement?->id,
                'deposit_date' => $date,
                'amount' => $amount,
                'slip_reference' => $validated['slip_reference'] ?? null,
                'deposit_slip_image' => $slipPath,
                'status' => 'CONFIRMED',
                'ledger_status' => 'PENDING_SETTLEMENT',
                'posted_at' => null,
                'notes' => $validated['notes'] ?? null,
            ]);

            $newDeposited = round($alreadyDeposited + $amount, 2);

            return [
                'deposit' => $deposit->load('bankAccount'),
                'updated_balance' => (float) $account->current_balance,
                'ledger_status' => 'PENDING_SETTLEMENT',
                'total_cash_deposited_to_bank' => $newDeposited,
                'remaining_cash_in_hand' => round(max(0.0, $totalCashAvailable - $newDeposited), 2),
            ];
        }, 3);

        return $this->successResponse($result, 'Cash in hand transferred to bank successfully', 201);
    }

    /**
     * Remove an unreviewed rep cash-to-bank deposit before settlement approval.
     */
    public function destroyCashDeposit(Request $request, int $id)
    {
        abort_unless($request->user()->role === 'DSR_REP', 403);

        $rep = $request->user();

        $result = DB::transaction(function () use ($rep, $id) {
            User::whereKey($rep->id)->lockForUpdate()->firstOrFail();

            $deposit = DsrBankDeposit::whereKey($id)
                ->where('rep_id', $rep->id)
                ->lockForUpdate()
                ->first();

            if (!$deposit) {
                abort(404, 'Cash deposit record not found.');
            }

            if (in_array($deposit->status, ['VERIFIED', 'REJECTED'], true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'status' => 'Reviewed deposits cannot be removed.',
                ]);
            }

            $depositDate = $deposit->deposit_date?->format('Y-m-d') ?? now()->format('Y-m-d');
            $settlement = $deposit->daily_settlement_id
                ? DailySettlement::whereKey($deposit->daily_settlement_id)->lockForUpdate()->first()
                : DailySettlement::where('rep_id', $rep->id)->whereDate('settlement_date', $depositDate)->lockForUpdate()->first();

            if ($settlement && ($settlement->status === 'APPROVED' || $settlement->financial_posted_at !== null)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'status' => 'Deposits linked to an approved settlement cannot be removed.',
                ]);
            }

            $account = BankAccount::whereKey($deposit->bank_account_id)->lockForUpdate()->firstOrFail();
            if ($deposit->ledger_status === 'POSTED') {
                $account->decrement('current_balance', (float) $deposit->amount);
            }
            $deposit->delete();

            $summary = app(\App\Services\SettlementSummary::class)->forRep((int) $rep->id, $depositDate);
            $totalCash = round((float) ($summary['total_cash_collected'] ?? 0) + (float) ($summary['total_credit_collected'] ?? 0), 2);
            $deposited = round((float) DsrBankDeposit::where('rep_id', $rep->id)
                ->whereDate('deposit_date', $depositDate)
                ->where('status', '!=', 'REJECTED')
                ->sum('amount'), 2);

            return [
                'updated_balance' => (float) $account->fresh()->current_balance,
                'total_cash_deposited_to_bank' => $deposited,
                'remaining_cash_in_hand' => round(max(0.0, $totalCash - $deposited), 2),
            ];
        }, 3);

        return $this->successResponse($result, 'Cash deposit removed and cash in hand restored');
    }

    /** List stored settlement sheets belonging to the authenticated rep. */
    public function getDailySettlementHistory(Request $request)
    {
        $filters = $request->validate([
            'date' => 'nullable|date_format:Y-m-d',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d',
            'status' => 'nullable|string|in:SUBMITTED,APPROVED,REJECTED,PENDING',
        ]);

        $query = DailySettlement::with(['items.item', 'dsrTrip', 'bankDeposits.bankAccount', 'auditor:id,name,role', 'agentApprover:id,name,role'])
            ->where('rep_id', $request->user()->id);

        if (!empty($filters['date'])) {
            $query->whereDate('settlement_date', $filters['date']);
        }
        if (!empty($filters['start_date'])) {
            $query->whereDate('settlement_date', '>=', $filters['start_date']);
        }
        if (!empty($filters['end_date'])) {
            $query->whereDate('settlement_date', '<=', $filters['end_date']);
        }
        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $settlements = $query->orderBy('settlement_date', 'desc')->orderBy('id', 'desc')->get()
            ->map(function (DailySettlement $settlement) {
                // Field names consumed by the mobile settlement history screen.
                $settlement->setAttribute('date', $settlement->settlement_date->format('Y-m-d'));
                $settlement->setAttribute('cash_collected', (float) $settlement->total_cash_collected);
                $settlement->setAttribute('cheque_collected', (float) $settlement->total_cheques_collected);
                $settlement->setAttribute('online_collected', (float) $settlement->total_online_collected);
                $settlement->setAttribute('credit_issued', (float) $settlement->total_credit_issued);
                $deposited = round((float) $settlement->bankDeposits->where('status', '!=', 'REJECTED')->sum('amount'), 2);
                $totalCash = round((float) $settlement->total_cash_collected + (float) $settlement->total_credit_collected, 2);
                $settlement->setAttribute('total_cash_deposited_to_bank', $deposited);
                $settlement->setAttribute('remaining_cash_in_hand', round(max(0.0, $totalCash - $deposited), 2));

                return $settlement;
            });

        return $this->successResponse($settlements, 'Daily settlement history retrieved successfully');
    }

    /** List all daily settlement sheets for admin/supervisor audit. */
    public function getAllDailySettlements(Request $request)
    {
        abort_unless(in_array($request->user()->role, ['AGENT', 'SYSTEM_ADMIN', 'BRANCH_ADMIN']), 403);
        try {
            $scopedBranchIds = BranchScope::branchIds($request->user());
            $query = DailySettlement::with(['items.item', 'rep.dsrProfile', 'dsrTrip.route', 'bankDeposits.bankAccount', 'auditor:id,name,role', 'agentApprover:id,name,role'])
                ->when($scopedBranchIds !== null, fn ($q) => $q->whereHas('rep.dsrProfile', fn ($pq) => $pq->whereIn('branch_id', $scopedBranchIds)));

            if ($request->has('rep_id')) {
                $query->where('rep_id', $request->query('rep_id'));
            }

            if ($request->has('status')) {
                $query->where('status', $request->query('status'));
            }

            if ($request->has('date')) {
                $query->whereDate('settlement_date', $request->query('date'));
            }

            $settlements = $query->orderBy('settlement_date', 'desc')->orderBy('id', 'desc')->get();

            foreach ($settlements as $settlement) {
                $openingProducts = app(\App\Services\SettlementSummary::class)
                    ->openingProducts((int) $settlement->rep_id, $settlement->settlement_date->format('Y-m-d'));
                $settlement->setAttribute('opening_products', $openingProducts);
                $settlement->setAttribute('opening_inventory_value', round(collect($openingProducts)->sum('opening_value'), 2));
                $settlement->setAttribute('day_started', null);
                $settlement->setAttribute('day_start_status', 'Not recorded');
                $settlement->setAttribute('sale_payments', SalePayment::with('bankAccount')
                    ->whereDate('payment_date', $settlement->settlement_date->format('Y-m-d'))
                    ->whereHas('sale', fn ($q) => $q->where('rep_id', $settlement->rep_id)->where('status', 'COMPLETED'))
                    ->where(function ($q) { $q->whereNotNull('bank_account_id')->orWhereNotNull('slip_image')->orWhereIn('payment_type', ['ONLINE', 'BANK_TRANSFER', 'TRANSFER']); })
                    ->get());
            }
            return $this->successResponse($settlements, 'Daily settlements list retrieved successfully');
        } catch (\Illuminate\Validation\ValidationException | \Illuminate\Database\Eloquent\ModelNotFoundException | \Symfony\Component\HttpKernel\Exception\HttpException $th) {
            throw $th;
        } catch (Throwable $th) {
            return $this->errorResponse('Failed to retrieve daily settlements: ' . $th->getMessage(), 500);
        }
    }

    /** Update daily settlement approval status. */
    public function updateDailySettlementStatus(Request $request, $id)
    {
        abort_unless(in_array($request->user()->role, ['AGENT', 'SYSTEM_ADMIN', 'BRANCH_ADMIN']), 403);
        try {
            $settlement = DailySettlement::with(['items.item', 'rep.dsrProfile', 'dsrTrip', 'bankDeposits.bankAccount', 'auditor:id,name,role', 'agentApprover:id,name,role'])->find($id);

            if (!$settlement) {
                return $this->errorResponse('Daily settlement record not found', 404);
            }
            BranchScope::ensureBranch($request->user(), $settlement->rep?->dsrProfile?->branch_id);

            $validator = Validator::make($request->all(), [
                'status' => 'required|string|in:SUBMITTED,APPROVED,REJECTED,PENDING',
                'notes' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return $this->errorResponse('Validation failed', 422, $validator->errors()->first());
            }

            [$settlement, $deliveryIds] = DB::transaction(function () use ($request, $settlement) {
                User::whereKey($settlement->rep_id)->lockForUpdate()->first();
                $settlement->refresh()->load(['auditor:id,name,role', 'agentApprover:id,name,role']);
                $previousStatus = $settlement->status;
                $nextStatus = $request->input('status');
                $actor = $request->user();
                $deliveryIds = [];

                if ($settlement->financial_posted_at !== null && $nextStatus !== 'APPROVED') {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'status' => 'Settlements already approved and financially posted by a Central Agent cannot be reverted.',
                    ]);
                }

                $isAgentSignOffOnBranchApproved =
                    $previousStatus === 'APPROVED'
                    && $nextStatus === 'APPROVED'
                    && $actor->isGlobalAdmin()
                    && $settlement->auditor?->role === 'BRANCH_ADMIN';

                if (in_array($nextStatus, ['APPROVED', 'REJECTED'], true)) {
                    if ($previousStatus !== $nextStatus || !$settlement->audited_by || $isAgentSignOffOnBranchApproved) {
                        $settlement->audited_by = $actor->id;
                        $settlement->audited_at = now();
                    }
                } elseif ($previousStatus !== $nextStatus) {
                    $settlement->audited_by = null;
                    $settlement->audited_at = null;
                }
                $settlement->status = $nextStatus;
                if ($request->filled('notes')) {
                    $settlement->notes = $request->input('notes');
                }
                if ($nextStatus === 'APPROVED' && $actor->isGlobalAdmin()) {
                    if (!$settlement->agent_approved_by) {
                        $settlement->agent_approved_by = $actor->id;
                        $settlement->agent_approved_at = now();
                    }
                }
                $settlement->save();

                // Post DSR Cash, Bank, Credit & Cheque ledgers ONLY when approved by Central Agent.
                if ($nextStatus === 'APPROVED' && $actor->isGlobalAdmin()) {
                    $settlement = app(SettlementFinancialPoster::class)->post($settlement);
                }

                // Notify only when the status actually changes. The inbox
                // record is always saved; an FCM delivery is queued when the
                // DSR has a registered device token.
                if ($previousStatus !== $nextStatus) {
                    $rep = User::findOrFail($settlement->rep_id);
                    $date = $settlement->settlement_date->format('Y-m-d');
                    $title = match ($nextStatus) {
                        'APPROVED' => 'Daily settlement approved',
                        'REJECTED' => 'Daily settlement needs revision',
                        'SUBMITTED' => 'Daily settlement submitted',
                        default => 'Daily settlement status updated',
                    };
                    $body = match ($nextStatus) {
                        'APPROVED' => "Your DSR settlement for {$date} has been approved.",
                        'REJECTED' => "Your DSR settlement for {$date} was rejected and needs revision.",
                        'SUBMITTED' => "Your DSR settlement for {$date} has been submitted for audit.",
                        default => "Your DSR settlement for {$date} is now {$nextStatus}.",
                    };
                    if ($nextStatus === 'REJECTED' && $settlement->notes) {
                        $body .= ' Note: ' . $settlement->notes;
                    }

                    $token = is_string($rep->fcm_token) ? trim($rep->fcm_token) : '';
                    $broadcast = NotificationBroadcast::create([
                        'created_by' => $request->user()->id,
                        'title' => $title,
                        'body' => $body,
                        'status' => $token === '' ? 'completed' : 'queued',
                        'total_reps' => 1,
                        'skipped_reps' => $token === '' ? 1 : 0,
                        'targeted_devices' => $token === '' ? 0 : 1,
                    ]);
                    RepNotification::create([
                        'broadcast_id' => $broadcast->id,
                        'user_id' => $rep->id,
                    ]);

                    if ($token !== '') {
                        $deliveryIds[] = NotificationDelivery::create([
                            'broadcast_id' => $broadcast->id,
                            'device_token' => $token,
                        ])->id;
                    }
                }

                return [$settlement, $deliveryIds];
            });

            foreach ($deliveryIds as $deliveryId) {
                // Approval is an interactive audit action. Send this push
                // before returning the response so it does not depend on a
                // separately running database queue worker.
                SendRepBroadcastNotification::dispatchSync($deliveryId);
            }

            $settlement->load(['auditor:id,name,role', 'agentApprover:id,name,role']);

            return $this->successResponse($settlement, 'Daily settlement status updated successfully');
        } catch (\Illuminate\Validation\ValidationException | \Illuminate\Database\Eloquent\ModelNotFoundException | \Symfony\Component\HttpKernel\Exception\HttpException $th) {
            throw $th;
        } catch (Throwable $th) {
            return $this->errorResponse('Failed to update settlement status: ' . $th->getMessage(), 500);
        }
    }
}
