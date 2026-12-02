<?php

namespace App\Http\Controllers;

use App\Http\Traits\ApiResponse;
use App\Http\Traits\FirebaseNotification;
use App\Models\Shop;
use App\Models\ShopCreditLimitRequest;
use App\Services\BranchScope;
use App\Services\RepAccess;
use App\Services\ShopFormatter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class ShopCreditLimitRequestController extends Controller
{
    use ApiResponse;
    use FirebaseNotification;

    private const EAGER_RELATIONS = [
        'shop:id,route_id,shop_code,shop_name,owner_name,phone,credit_limit,current_credit_balance,status',
        'shop.route:id,branch_id,route_name',
        'shop.route.branch:id,name',
        'branch:id,name',
        'requester:id,name,email,phone',
        'requester.dsrProfile:id,user_id,rep_code',
        'reviewer:id,name',
    ];

    private function formatRequest(ShopCreditLimitRequest $req): array
    {
        $req->loadMissing(self::EAGER_RELATIONS);

        $shop = $req->shop;
        $branchId = $req->branch_id ?? $shop?->route?->branch_id;
        $branchName = $req->branch?->name ?? $shop?->route?->branch?->name;

        return [
            'id' => (int) $req->id,
            'shop_id' => (int) $req->shop_id,
            'shopId' => (int) $req->shop_id,
            'shop_code' => $shop?->shop_code ?? '',
            'shopCode' => $shop?->shop_code ?? '',
            'shop_name' => $shop?->shop_name ?? "Shop #{$req->shop_id}",
            'shopName' => $shop?->shop_name ?? "Shop #{$req->shop_id}",
            'owner_name' => $shop?->owner_name ?? '',
            'ownerName' => $shop?->owner_name ?? '',
            'phone' => $shop?->phone ?? '',
            'route_id' => $shop?->route_id ? (int) $shop->route_id : null,
            'routeId' => $shop?->route_id ? (int) $shop->route_id : null,
            'route_name' => $shop?->route?->route_name,
            'routeName' => $shop?->route?->route_name,
            'branch_id' => $branchId ? (int) $branchId : null,
            'branchId' => $branchId ? (int) $branchId : null,
            'branch_name' => $branchName,
            'branchName' => $branchName,
            'current_credit_balance' => (float) ($shop?->current_credit_balance ?? 0),
            'currentCreditBalance' => (float) ($shop?->current_credit_balance ?? 0),
            'shop_live_credit_limit' => (float) ($shop?->credit_limit ?? $req->current_credit_limit),
            'shopLiveCreditLimit' => (float) ($shop?->credit_limit ?? $req->current_credit_limit),
            'requested_by' => (int) $req->requested_by,
            'requestedBy' => (int) $req->requested_by,
            'requester_name' => $req->requester?->name ?? "Rep #{$req->requested_by}",
            'requesterName' => $req->requester?->name ?? "Rep #{$req->requested_by}",
            'requester_rep_code' => $req->requester?->dsrProfile?->rep_code,
            'requesterRepCode' => $req->requester?->dsrProfile?->rep_code,
            'current_credit_limit' => (float) $req->current_credit_limit,
            'currentCreditLimit' => (float) $req->current_credit_limit,
            'requested_credit_limit' => (float) $req->requested_credit_limit,
            'requestedCreditLimit' => (float) $req->requested_credit_limit,
            'approved_credit_limit' => $req->approved_credit_limit !== null ? (float) $req->approved_credit_limit : null,
            'approvedCreditLimit' => $req->approved_credit_limit !== null ? (float) $req->approved_credit_limit : null,
            'reason' => $req->reason ?? '',
            'status' => strtoupper($req->status ?? 'PENDING'),
            'reviewed_by' => $req->reviewed_by ? (int) $req->reviewed_by : null,
            'reviewedBy' => $req->reviewed_by ? (int) $req->reviewed_by : null,
            'reviewer_name' => $req->reviewer?->name,
            'reviewerName' => $req->reviewer?->name,
            'reviewed_at' => $req->reviewed_at?->toIso8601String(),
            'reviewedAt' => $req->reviewed_at?->toIso8601String(),
            'review_notes' => $req->review_notes ?? '',
            'reviewNotes' => $req->review_notes ?? '',
            'created_at' => $req->created_at?->toIso8601String(),
            'createdAt' => $req->created_at?->toIso8601String(),
            'updated_at' => $req->updated_at?->toIso8601String(),
            'updatedAt' => $req->updated_at?->toIso8601String(),
        ];
    }

    /** List credit limit requests scoped by role (Rep sees own, Branch Admin sees branch, Central Admin sees all). */
    public function index(Request $request)
    {
        $user = $request->user();
        $query = ShopCreditLimitRequest::with(self::EAGER_RELATIONS)
            ->orderByRaw("CASE WHEN status = 'PENDING' THEN 0 ELSE 1 END")
            ->orderByDesc('id');

        if ($user->role === 'DSR_REP') {
            $query->where('requested_by', $user->id);
        } elseif (($scopedBranchId = BranchScope::branchId($user)) !== null) {
            $query->where(function ($q) use ($scopedBranchId) {
                $q->where('branch_id', $scopedBranchId)
                    ->orWhereHas('shop.route', fn ($rq) => $rq->where('branch_id', $scopedBranchId));
            });
        } elseif ($request->filled('branch_id') && is_numeric($request->query('branch_id'))) {
            $branchId = (int) $request->query('branch_id');
            $query->where(function ($q) use ($branchId) {
                $q->where('branch_id', $branchId)
                    ->orWhereHas('shop.route', fn ($rq) => $rq->where('branch_id', $branchId));
            });
        }

        if ($request->filled('shop_id') && is_numeric($request->query('shop_id'))) {
            $query->where('shop_id', (int) $request->query('shop_id'));
        }

        if ($request->filled('status')) {
            $status = strtoupper(trim((string) $request->query('status')));
            if (in_array($status, ['PENDING', 'APPROVED', 'REJECTED'], true)) {
                $query->where('status', $status);
            }
        }

        $items = $query->get()->map(fn (ShopCreditLimitRequest $r) => $this->formatRequest($r));

        return $this->successResponse($items, 'Credit limit requests retrieved successfully');
    }

    /** Submit a new credit limit change request for a shop. */
    public function store(Request $request, $shopId)
    {
        if (!$request->has('requested_credit_limit') && $request->has('requestedCreditLimit')) {
            $request->merge(['requested_credit_limit' => $request->input('requestedCreditLimit')]);
        }

        $validated = $request->validate([
            'requested_credit_limit' => ['required', 'numeric', 'min:0', 'max:999999999.99'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = $request->user();
        $accessibleShop = RepAccess::shop($user, (int) $shopId);
        $requestedLimit = round((float) $validated['requested_credit_limit'], 2);

        $creditRequest = DB::transaction(function () use ($accessibleShop, $user, $requestedLimit, $validated) {
            $shop = Shop::with('route:id,branch_id')
                ->whereKey($accessibleShop->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (abs($requestedLimit - round((float) $shop->credit_limit, 2)) < 0.005) {
                throw ValidationException::withMessages([
                    'requested_credit_limit' => 'Requested credit limit must be different from the current credit limit.',
                ]);
            }

            $hasPending = ShopCreditLimitRequest::where('shop_id', $shop->id)
                ->where('status', 'PENDING')
                ->lockForUpdate()
                ->exists();

            if ($hasPending) {
                throw ValidationException::withMessages([
                    'shop_id' => 'This shop already has a pending credit limit request awaiting admin approval.',
                ]);
            }

            return ShopCreditLimitRequest::create([
                'shop_id' => $shop->id,
                'branch_id' => $shop->route?->branch_id,
                'requested_by' => $user->id,
                'current_credit_limit' => round((float) $shop->credit_limit, 2),
                'requested_credit_limit' => $requestedLimit,
                'reason' => isset($validated['reason']) ? trim((string) $validated['reason']) : null,
                'status' => 'PENDING',
            ]);
        });

        return $this->successResponse(
            $this->formatRequest($creditRequest),
            'Credit limit change request submitted for admin approval',
            201
        );
    }

    /** Admin accepts/approves a pending credit limit request and applies the new limit to the shop. */
    public function approve(Request $request, $id)
    {
        $user = $request->user();
        abort_if($user->role === 'DSR_REP', 403, 'Only administrators can approve credit limit requests.');

        if (!$request->has('approved_credit_limit') && $request->has('approvedCreditLimit')) {
            $request->merge(['approved_credit_limit' => $request->input('approvedCreditLimit')]);
        }
        if (!$request->has('review_notes') && $request->has('reviewNotes')) {
            $request->merge(['review_notes' => $request->input('reviewNotes')]);
        }

        $validated = $request->validate([
            'approved_credit_limit' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'review_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        [$creditRequest, $shop] = DB::transaction(function () use ($id, $user, $validated) {
            $creditRequest = ShopCreditLimitRequest::with('shop.route:id,branch_id')
                ->whereKey((int) $id)
                ->lockForUpdate()
                ->firstOrFail();

            $targetBranchId = $creditRequest->branch_id ?? $creditRequest->shop?->route?->branch_id;
            BranchScope::ensureBranch($user, $targetBranchId, 'You can only review credit limit requests for your assigned branch.');

            if ($creditRequest->status !== 'PENDING') {
                throw ValidationException::withMessages([
                    'status' => 'This credit limit request has already been processed.',
                ]);
            }

            $shop = Shop::whereKey($creditRequest->shop_id)->lockForUpdate()->firstOrFail();
            $finalLimit = array_key_exists('approved_credit_limit', $validated) && $validated['approved_credit_limit'] !== null
                ? round((float) $validated['approved_credit_limit'], 2)
                : round((float) $creditRequest->requested_credit_limit, 2);

            $shop->update(['credit_limit' => $finalLimit]);

            $creditRequest->update([
                'status' => 'APPROVED',
                'approved_credit_limit' => $finalLimit,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'review_notes' => isset($validated['review_notes']) ? trim((string) $validated['review_notes']) : null,
            ]);

            return [$creditRequest->fresh(), $shop->fresh()];
        });

        $this->notifyRequester($creditRequest, true);

        return $this->successResponse([
            'request' => $this->formatRequest($creditRequest),
            'shop' => ShopFormatter::format($shop),
        ], 'Credit limit request approved and shop credit limit updated');
    }

    /** Admin rejects a pending credit limit request without modifying the shop credit limit. */
    public function reject(Request $request, $id)
    {
        $user = $request->user();
        abort_if($user->role === 'DSR_REP', 403, 'Only administrators can reject credit limit requests.');

        if (!$request->has('review_notes') && $request->has('reviewNotes')) {
            $request->merge(['review_notes' => $request->input('reviewNotes')]);
        }

        $validated = $request->validate([
            'review_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $creditRequest = DB::transaction(function () use ($id, $user, $validated) {
            $creditRequest = ShopCreditLimitRequest::with('shop.route:id,branch_id')
                ->whereKey((int) $id)
                ->lockForUpdate()
                ->firstOrFail();

            $targetBranchId = $creditRequest->branch_id ?? $creditRequest->shop?->route?->branch_id;
            BranchScope::ensureBranch($user, $targetBranchId, 'You can only review credit limit requests for your assigned branch.');

            if ($creditRequest->status !== 'PENDING') {
                throw ValidationException::withMessages([
                    'status' => 'This credit limit request has already been processed.',
                ]);
            }

            $creditRequest->update([
                'status' => 'REJECTED',
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'review_notes' => isset($validated['review_notes']) ? trim((string) $validated['review_notes']) : null,
            ]);

            return $creditRequest->fresh();
        });

        $this->notifyRequester($creditRequest, false);

        return $this->successResponse([
            'request' => $this->formatRequest($creditRequest),
        ], 'Credit limit request rejected');
    }

    private function notifyRequester(ShopCreditLimitRequest $creditRequest, bool $approved): void
    {
        try {
            $creditRequest->loadMissing(['requester:id,name,fcm_token', 'shop:id,shop_name']);
            $fcmToken = $creditRequest->requester?->fcm_token;
            if (empty($fcmToken)) {
                return;
            }

            $shopName = $creditRequest->shop?->shop_name ?? "Shop #{$creditRequest->shop_id}";
            if ($approved) {
                $limitFormatted = number_format((float) ($creditRequest->approved_credit_limit ?? $creditRequest->requested_credit_limit), 2);
                $title = 'Credit Limit Approved';
                $body = "{$shopName} credit limit updated to LKR {$limitFormatted}.";
                $type = 'shop_credit_limit_approved';
            } else {
                $title = 'Credit Limit Request Rejected';
                $reason = $creditRequest->review_notes ? " Reason: {$creditRequest->review_notes}" : '';
                $body = "Credit limit request for {$shopName} was rejected.{$reason}";
                $type = 'shop_credit_limit_rejected';
            }

            $this->sendFirebaseNotification($fcmToken, $title, $body, [
                'type' => $type,
                'shop_id' => (string) $creditRequest->shop_id,
                'request_id' => (string) $creditRequest->id,
                'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
            ]);
        } catch (Throwable $th) {
            Log::warning('[ShopCreditLimitRequestController] Firebase notification error: '.$th->getMessage());
        }
    }
}
