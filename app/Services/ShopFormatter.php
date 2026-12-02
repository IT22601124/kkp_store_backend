<?php

namespace App\Services;

use App\Models\Shop;

class ShopFormatter
{
    public static function format(Shop $shop): array
    {
        $shop->loadMissing([
            'route:id,branch_id,route_name,assigned_referrer_id',
            'route.branch:id,name',
            'unpaidCreditSales:id,shop_id,rep_id,payment_due_date',
            'pendingCreditLimitRequest',
        ]);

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
            'current_credit_balance' => (float) $shop->current_credit_balance,
            'currentCreditBalance' => (float) $shop->current_credit_balance,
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
