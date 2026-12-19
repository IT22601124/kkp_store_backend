<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Services\BranchScope;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless(
            $user && ($user->isGlobalAdmin() || $user->isBranchAdmin()),
            403,
            'Only administrators and authorized branch admins can view the system activity log.'
        );

        $validated = $request->validate([
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:5|max:100',
            'module' => 'nullable|string|max:60',
            'action' => 'nullable|string|max:60',
            'actor_id' => 'nullable|integer|min:1',
            'actor_role' => 'nullable|string|max:40',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'search' => 'nullable|string|max:150',
        ]);

        $query = ActivityLog::with(['branch:id,name,code']);

        $scopedBranchIds = BranchScope::branchIds($user);
        if ($scopedBranchIds !== null) {
            $query->where(function ($q) use ($scopedBranchIds, $user) {
                $q->whereIn('branch_id', $scopedBranchIds)
                    ->orWhere('actor_id', $user->id);
            });
        }

        if (!empty($validated['branch_id'])) {
            $branchId = (int) $validated['branch_id'];
            BranchScope::ensureBranch($user, $branchId);
            $query->where('branch_id', $branchId);
        }

        if (!empty($validated['module']) && strtoupper($validated['module']) !== 'ALL') {
            $query->where('module', strtoupper($validated['module']));
        }

        if (!empty($validated['action']) && strtoupper($validated['action']) !== 'ALL') {
            $query->where('action', strtoupper($validated['action']));
        }

        if (!empty($validated['actor_id'])) {
            $query->where('actor_id', (int) $validated['actor_id']);
        }

        if (!empty($validated['actor_role']) && strtoupper($validated['actor_role']) !== 'ALL') {
            $query->where('actor_role', strtoupper($validated['actor_role']));
        }

        if (!empty($validated['date_from'])) {
            $query->whereDate('created_at', '>=', $validated['date_from']);
        }

        if (!empty($validated['date_to'])) {
            $query->whereDate('created_at', '<=', $validated['date_to']);
        }

        if (!empty($validated['search'])) {
            $term = trim((string) $validated['search']);
            $query->where(function ($q) use ($term) {
                $q->where('description', 'like', "%{$term}%")
                    ->orWhere('actor_name', 'like', "%{$term}%")
                    ->orWhere('subject_label', 'like', "%{$term}%")
                    ->orWhere('subject_type', 'like', "%{$term}%")
                    ->orWhere('path', 'like', "%{$term}%")
                    ->orWhere('ip_address', 'like', "%{$term}%");
            });
        }

        $perPage = (int) ($validated['per_page'] ?? 30);
        $paginated = $query->orderByDesc('id')->paginate($perPage);

        $todayQuery = ActivityLog::query()->whereDate('created_at', now()->toDateString());
        if ($scopedBranchIds !== null) {
            $todayQuery->where(function ($q) use ($scopedBranchIds, $user) {
                $q->whereIn('branch_id', $scopedBranchIds)
                    ->orWhere('actor_id', $user->id);
            });
        }

        return response()->json([
            'success' => true,
            'data' => $paginated->items(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'today_count' => $todayQuery->count(),
            ],
        ]);
    }
}
