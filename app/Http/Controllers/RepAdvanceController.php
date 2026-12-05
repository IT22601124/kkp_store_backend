<?php

namespace App\Http\Controllers;

use App\Models\RepAdvance;
use App\Models\User;
use App\Services\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RepAdvanceController extends Controller
{
    private const STAFF_RELATIONS = [
        'referrer:id,name,phone,secondary_phone,role,branch_id',
        'referrer.dsrProfile:id,user_id,rep_code,branch_id',
        'referrer.branches:id,name,code',
        'branch:id,name,code',
        'issuer:id,name',
    ];

    public function index(Request $request)
    {
        $scopedBranchIds = BranchScope::branchIds($request->user());
        $query = RepAdvance::with(self::STAFF_RELATIONS)
            ->when($scopedBranchIds !== null, fn ($q) => $q
                ->whereHas('referrer', fn ($uq) => $uq->where('role', 'DSR_REP'))
                ->where(function ($sub) use ($scopedBranchIds) {
                    $sub->whereIn('branch_id', $scopedBranchIds)
                        ->orWhereHas('referrer.dsrProfile', fn ($pq) => $pq->whereIn('branch_id', $scopedBranchIds));
                }))
            ->orderByDesc('advance_date')
            ->orderByDesc('id');

        if ($request->filled('referrer_id') && is_numeric($request->query('referrer_id'))) {
            $query->where('referrer_id', (int) $request->query('referrer_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', strtoupper(trim((string) $request->query('status'))));
        }

        return response()->json(['success' => true, 'data' => $query->get()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'referrer_id' => 'required|integer|exists:users,id',
            'advance_date' => 'nullable|date',
            'amount' => 'required|numeric|min:0.01|decimal:0,2',
            'description' => 'nullable|string|max:500',
        ]);

        $target = User::with(['dsrProfile', 'branches'])->findOrFail((int) $data['referrer_id']);
        if (!in_array($target->role, ['DSR_REP', 'BRANCH_ADMIN'], true)) {
            throw ValidationException::withMessages(['referrer_id' => 'Select a valid sales representative or branch admin.']);
        }
        if ($target->role === 'BRANCH_ADMIN') {
            BranchScope::requireGlobalAdmin($request->user(), 'Only central administrators can issue salary advances to branch admins.');
            $branchId = $target->assignedBranchIds()[0] ?? $target->branch_id;
        } else {
            BranchScope::ensureRep($request->user(), $target->id);
            $branchId = $target->dsrProfile?->branch_id;
        }

        $advance = RepAdvance::create([
            'referrer_id' => $target->id,
            'branch_id' => $branchId,
            'advance_date' => $data['advance_date'] ?? now()->toDateString(),
            'amount' => round((float) $data['amount'], 2),
            'recovered_amount' => 0,
            'status' => 'OUTSTANDING',
            'description' => isset($data['description']) && trim($data['description']) !== ''
                ? trim($data['description'])
                : 'Salary advance',
            'issued_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'data' => $advance->load(self::STAFF_RELATIONS),
        ], 201);
    }

    public function destroy(Request $request, int $id)
    {
        $advance = RepAdvance::with(['referrer.dsrProfile', 'referrer.branches'])->findOrFail($id);
        if ($advance->referrer?->role === 'BRANCH_ADMIN') {
            BranchScope::requireGlobalAdmin($request->user(), 'Only central administrators can delete branch admin salary advances.');
        } else {
            BranchScope::ensureBranch($request->user(), $advance->branch_id ?? $advance->referrer?->dsrProfile?->branch_id);
        }

        if ((float) $advance->recovered_amount > 0) {
            throw ValidationException::withMessages([
                'advance' => 'Cannot delete an advance that already has payroll recoveries.',
            ]);
        }

        $advance->delete();

        return response()->json(['success' => true]);
    }
}
