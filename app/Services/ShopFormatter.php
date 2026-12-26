<?php

namespace App\Services;

use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Shop;
use Illuminate\Support\Collection;

class ShopFormatter
{
    /**
     * Compute pending (unposted) DSR credit issued and credit collected per shop in two aggregate queries.
     *
     * @param  array<int>  $shopIds
     * @return array{issued: array<int, float>, collected: array<int, float>}
     */
    public static function pendingCreditTotalsForShops(array $shopIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $shopIds))));
        if ($ids === []) {
            return ['issued' => [], 'collected' => []];
        }

        $issued = Sale::whereIn('shop_id', $ids)
            ->where('status', 'COMPLETED')
            ->where('ledger_status', 'PENDING_SETTLEMENT')
            ->where('due_amount', '>', 0)
            ->groupBy('shop_id')
            ->selectRaw('shop_id, SUM(due_amount) as total')
            ->pluck('total', 'shop_id')
            ->map(fn ($v) => round((float) $v, 2))
            ->all();

        $collected = SalePayment::query()
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->whereIn('sales.shop_id', $ids)
            ->where('sales.status', 'COMPLETED')
            ->where('sale_payments.ledger_status', 'PENDING_SETTLEMENT')
            ->where('sale_payments.notes', 'Credit collection')
            ->where('sale_payments.status', '!=', 'REJECTED')
            ->groupBy('sales.shop_id')
            ->selectRaw('sales.shop_id as shop_id, SUM(sale_payments.amount) as total')
            ->pluck('total', 'shop_id')
            ->map(fn ($v) => round((float) $v, 2))
            ->all();

        return [
            'issued' => $issued,
            'collected' => $collected,
        ];
    }

    /**
     * Format a collection of shops efficiently with batched pending credit totals.
     */
    public static function formatCollection(Collection $shops): Collection
    {
        if ($shops->isEmpty()) {
            return collect();
        }

        $pendingTotals = self::pendingCreditTotalsForShops(
            $shops->pluck('id')->map(fn ($id) => (int) $id)->all()
        );

        return $shops->map(fn (Shop $shop) => self::format($shop, $pendingTotals));
    }

    public static function format(Shop $shop, ?array $pendingTotals = null): array
    {
        $shop->loadMissing([
            'route:id,branch_id,route_name,assigned_referrer_id',
            'route.branch:id,name',
            'unpaidCreditSales:id,shop_id,rep_id,payment_due_date',
            'pendingCreditLimitRequest',
        ]);

        if ($pendingTotals === null) {
            $pendingTotals = self::pendingCreditTotalsForShops([(int) $shop->id]);
        }

        $postedCreditBalance = round((float) $shop->current_credit_balance, 2);
        $pendingCreditIssued = round((float) ($pendingTotals['issued'][$shop->id] ?? 0.0), 2);
        $pendingCreditCollected = round((float) ($pendingTotals['collected'][$shop->id] ?? 0.0), 2);
        $effectiveCreditBalance = max(
            0.0,
            round($postedCreditBalance + $pendingCreditIssued - $pendingCreditCollected, 2)
        );

        $creditRepIds = $shop->unpaidCreditSales
            ->pluck('rep_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $nextDueDate = $shop->unpaidCreditSales
            ->pluck('payment_due_date')
            ->filter()
            ->map(fn ($date) => $date instanceof \Carbon\CarbonInterface ? $date->format('Y-m-d') : substr((string) $date, 0, 10))
            ->sort()
            ->first();

        $primaryRepId = $creditRepIds[0]
            ?? ($shop->route?->assigned_referrer_id ? (int) $shop->route->assigned_referrer_id : null)
            ?? ($shop->created_by ? (int) $shop->created_by : null);

        $pendingReq = $shop->pendingCreditLimitRequest;
        $pendingReqPayload = $pendingReq ? [
            'id' => (int) $pendingReq->id,
            'requested_credit_limit' => (float) $pendingReq->requested_credit_limit,
            'requestedCreditLimit' => (float) $pendingReq->requested_credit_limit,
            'reason' => $pendingReq->reason ?? '',
            'status' => strtoupper($pendingReq->status ?? 'PENDING'),
            'created_at' => $pendingReq->created_at?->toIso8601String(),
            'createdAt' => $pendingReq->created_at?->toIso8601String(),
        ] : null;

        return [
            'id' => (int) $shop->id,
            'route_id' => $shop->route_id ? (int) $shop->route_id : 1,
            'routeId' => $shop->route_id ? (int) $shop->route_id : 1,
            'route_name' => $shop->route?->route_name,
            'routeName' => $shop->route?->route_name,
            'branch_id' => $shop->route?->branch_id ? (int) $shop->route->branch_id : null,
            'branchId' => $shop->route?->branch_id ? (int) $shop->route->branch_id : null,
            'branch_name' => $shop->route?->branch?->name,
            'branchName' => $shop->route?->branch?->name,
            'rep_id' => $primaryRepId,
            'repId' => $primaryRepId,
            'credit_rep_ids' => $creditRepIds,
            'creditRepIds' => $creditRepIds,
            'due_date' => $nextDueDate,
            'dueDate' => $nextDueDate,
            'payment_due_date' => $nextDueDate,
            'paymentDueDate' => $nextDueDate,
            'shop_code' => $shop->shop_code,
            'shopCode' => $shop->shop_code,
            'shop_name' => $shop->shop_name,
            'shopName' => $shop->shop_name,
            'owner_name' => $shop->owner_name ?? '',
            'ownerName' => $shop->owner_name ?? '',
            'phone' => $shop->phone ?? '',
            'address' => $shop->address ?? '',
            'latitude' => $shop->latitude !== null ? (float) $shop->latitude : null,
            'longitude' => $shop->longitude !== null ? (float) $shop->longitude : null,
            'credit_limit' => (float) $shop->credit_limit,
            'creditLimit' => (float) $shop->credit_limit,
            'current_credit_balance' => $effectiveCreditBalance,
            'currentCreditBalance' => $effectiveCreditBalance,
            'effective_credit_balance' => $effectiveCreditBalance,
            'effectiveCreditBalance' => $effectiveCreditBalance,
            'posted_credit_balance' => $postedCreditBalance,
            'postedCreditBalance' => $postedCreditBalance,
            'pending_credit_issued' => $pendingCreditIssued,
            'pendingCreditIssued' => $pendingCreditIssued,
            'pending_credit_collected' => $pendingCreditCollected,
            'pendingCreditCollected' => $pendingCreditCollected,
            'pending_credit_limit_request' => $pendingReqPayload,
            'pendingCreditLimitRequest' => $pendingReqPayload,
            'status' => strtoupper($shop->status ?? 'GOOD'),
            'created_by' => $shop->created_by ? (int) $shop->created_by : null,
            'createdBy' => $shop->created_by ? (int) $shop->created_by : null,
            'created_at' => $shop->created_at,
            'updated_at' => $shop->updated_at,
        ];
    }
}
