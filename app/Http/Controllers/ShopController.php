<?php

namespace App\Http\Controllers;

use App\Models\Shop;
use App\Models\Route;
use App\Models\ShopGpsLocation;
use Illuminate\Http\Request;
use App\Services\RepAccess;
use App\Services\ShopFormatter;
use App\Models\Sale;
use App\Models\SalePayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ShopController extends Controller
{
    private function formatShop(Shop $shop): array
    {
        return ShopFormatter::format($shop);
    }

    public function index(Request $request)
    {
        return app(\App\Http\Controllers\v1\MobileShopController::class)->index($request);
    }

    public function store(Request $request)
    {
        return app(\App\Http\Controllers\v1\MobileShopController::class)->store($request);
    }

    public function show(Request $request, $id)
    {
        return app(\App\Http\Controllers\v1\MobileShopController::class)->show($request, (int) $id);
    }

    public function update(Request $request, $id)
    {
        return app(\App\Http\Controllers\v1\MobileShopController::class)->update($request, (int) $id);
    }

    public function destroy(Request $request, $id)
    {
        return app(\App\Http\Controllers\v1\MobileShopController::class)->destroy($request, (int) $id);
    }

    public function settleCredit(Request $request, $id)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01|decimal:0,2',
            'request_key' => 'nullable|uuid',
        ]);
        $requestKey = isset($data['request_key']) ? trim((string) $data['request_key']) : null;
        $shop = RepAccess::shop($request->user(), (int) $id);
        DB::transaction(function () use ($shop, $request, $data, $requestKey) {
            $shop = Shop::whereKey($shop->id)->lockForUpdate()->firstOrFail();
            if ($requestKey) {
                $existingPayments = SalePayment::where('request_key', $requestKey)->get();
                if ($existingPayments->isNotEmpty()) {
                    $belongsToSameRep = $existingPayments->every(fn ($p) => (int) $p->collected_by === (int) $request->user()->id);
                    if (!$belongsToSameRep) {
                        throw ValidationException::withMessages(['request_key' => 'This request key belongs to another collection.']);
                    }
                    return;
                }
            }
            $isDsrCollection = $request->user()?->role === 'DSR_REP';
            $invoices = Sale::where('shop_id', $shop->id)->where('status', 'COMPLETED')->where('due_amount', '>', 0)
                ->when($isDsrCollection, fn ($q) => $q->where('rep_id', $request->user()->id))
                ->orderBy('sale_date')->orderBy('id')->lockForUpdate()->get();

            $pendingCollectionsBySale = SalePayment::whereIn('sale_id', $invoices->pluck('id')->all())
                ->where('ledger_status', 'PENDING_SETTLEMENT')
                ->where('notes', 'Credit collection')
                ->where('status', '!=', 'REJECTED')
                ->groupBy('sale_id')
                ->selectRaw('sale_id, SUM(amount) as total_pending')
                ->pluck('total_pending', 'sale_id');

            $effectiveDueBySale = [];
            $effectiveDueTotalCents = 0;
            foreach ($invoices as $sale) {
                $pendingForSale = (float) ($pendingCollectionsBySale[$sale->id] ?? 0);
                $availCents = max(0, (int) round(((float) $sale->due_amount - $pendingForSale) * 100));
                $effectiveDueBySale[$sale->id] = $availCents;
                $effectiveDueTotalCents += $availCents;
            }

            $pendingCreditIssued = (float) Sale::where('shop_id', $shop->id)
                ->where('status', 'COMPLETED')
                ->where('ledger_status', 'PENDING_SETTLEMENT')
                ->sum('due_amount');
            $pendingCreditCollected = (float) SalePayment::whereHas('sale', fn ($q) => $q->where('shop_id', $shop->id))
                ->where('ledger_status', 'PENDING_SETTLEMENT')
                ->where('notes', 'Credit collection')
                ->where('status', '!=', 'REJECTED')
                ->sum('amount');
            $effectiveShopBalanceCents = max(0, (int) round(((float) $shop->current_credit_balance + $pendingCreditIssued - $pendingCreditCollected) * 100));

            $remaining = (int) round((float) $data['amount'] * 100);
            if ($remaining > $effectiveDueTotalCents || $remaining > $effectiveShopBalanceCents) {
                throw ValidationException::withMessages(['amount' => 'Amount exceeds your collectible invoice balance. Legacy shop debt needs reconciliation before collection.']);
            }

            $collectionLedgerStatus = $isDsrCollection ? 'PENDING_SETTLEMENT' : 'POSTED';
            $collectionPostedAt = $isDsrCollection ? null : now();

            foreach ($invoices as $sale) {
                $availCents = $effectiveDueBySale[$sale->id] ?? 0;
                if ($availCents <= 0) {
                    continue;
                }
                $taken = min($remaining, $availCents);
                SalePayment::create([
                    'sale_id' => $sale->id,
                    'request_key' => $requestKey,
                    'collected_by' => $request->user()->id,
                    'payment_type' => 'CASH', 'amount' => $taken / 100,
                    'payment_date' => now(), 'status' => 'CONFIRMED', 'notes' => 'Credit collection',
                    'ledger_status' => $collectionLedgerStatus,
                    'posted_at' => $collectionPostedAt,
                ]);
                if (!$isDsrCollection) {
                    $sale->update(['paid_amount' => round((float) $sale->paid_amount + $taken / 100, 2),
                        'due_amount' => round((float) $sale->due_amount - $taken / 100, 2)]);
                }
                $remaining -= $taken;
                if ($remaining === 0) {
                    break;
                }
            }
            if (!$isDsrCollection) {
                $shop->decrement('current_credit_balance', (float) $data['amount']);
            }
        });
        return response()->json(['success' => true, 'message' => 'Collection applied to oldest unpaid invoices', 'data' => $this->formatShop($shop->fresh())]);
    }
}
