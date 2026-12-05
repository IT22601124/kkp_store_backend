<?php

namespace App\Http\Controllers;

use App\Models\RepAdvance;
use App\Models\User;
use App\Services\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RepAdvanceController extends Controller
{
    public function index(Request $request)
    {
        $scopedBranchIds = BranchScope::branchIds($request->user());
        $query = RepAdvance::with([
            'referrer:id,name,phone',
            'referrer.dsrProfile:id,user_id,rep_code,branch_id',
            'branch:id,name,code',
            'issuer:id,name',
        ])
            ->when($scopedBranchIds !== null, fn ($q) => $q->where(function ($sub) use ($scopedBranchIds) {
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

        $rep = User::with('dsrProfile')->findOrFail((int) $data['referrer_id']);
        if ($rep->role !== 'DSR_REP') {
            throw ValidationException::withMessages(['referrer_id' => 'Select a valid sales representative.']);
        }
        BranchScope::ensureRep($request->user(), $rep->id);

        $advance = RepAdvance::create([
            'referrer_id' => $rep->id,
            'branch_id' => $rep->dsrProfile?->branch_id,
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
            'data' => $advance->load([
                'referrer:id,name,phone',
                'referrer.dsrProfile:id,user_id,rep_code,branch_id',
                'branch:id,name,code',
                'issuer:id,name',
            ]),
        ], 201);
    }

    public function destroy(Request $request, int $id)
    {
        $advance = RepAdvance::with('referrer.dsrProfile')->findOrFail($id);
        BranchScope::ensureBranch($request->user(), $advance->branch_id ?? $advance->referrer?->dsrProfile?->branch_id);

        if ((float) $advance->recovered_amount > 0) {
            throw ValidationException::withMessages([
                'advance' => 'Cannot delete an advance that already has payroll recoveries.',
            ]);
        }

        $advance->delete();

        return response()->json(['success' => true]);
    }
}
