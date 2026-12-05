<?php

namespace App\Http\Controllers;

use App\Http\Traits\ApiResponse;
use App\Models\Branch;
use App\Services\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class BranchController extends Controller
{
    use ApiResponse;

    /**
     * Display a listing of branches.
     */
    public function index(Request $request)
    {
        try {
            $scopedBranchIds = BranchScope::branchIds($request->user());
            $branches = Branch::with(['stocks' => function ($q) {
                $q->whereNull('referrer_id');
            }])
                ->when($scopedBranchIds !== null, fn ($q) => $q->whereIn('id', $scopedBranchIds))
                ->latest()->get()->map(function ($branch) {
                $actualStockSum = (float) $branch->stocks->sum(function ($s) {
                    return (float) ($s->total_value ?? ($s->quantity * $s->unit_cost));
                });
                $branch->total_warehouse_stock_value = $actualStockSum;
                $branch->warehouse_items_count = $branch->stocks->count();
                $branch->warehouse_total_units = (int) $branch->stocks->sum('quantity');
                unset($branch->stocks);
                return $branch;
            });

            return $this->successResponse(
                $branches,
                'Branches retrieved successfully',
                200
            );
        } catch (Throwable $th) {
            return $this->errorResponse(
                'Failed to retrieve branches',
                500,
                $th->getMessage()
            );
        }
    }

    /**
     * Store a newly created branch.
     */
    public function store(Request $request)
    {
        BranchScope::requireGlobalAdmin($request->user());
        try {
            if (!$request->has('opening_cash_in_hand') && $request->has('openingCashInHand')) {
                $request->merge(['opening_cash_in_hand' => $request->input('openingCashInHand')]);
            }
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'code' => 'required|string|max:50|unique:branches,code',
                'address' => 'nullable|string',
                'opening_cash_in_hand' => 'nullable|numeric|min:0|decimal:0,2',
            ]);
            $validated['opening_cash_in_hand'] = round((float) ($validated['opening_cash_in_hand'] ?? 0), 2);

            $branch = Branch::create($validated);

            return $this->successResponse(
                $branch,
                'Branch created successfully',
                201
            );
        } catch (ValidationException $ve) {
            return $this->errorResponse(
                'Validation failed',
                422,
                $ve->errors()
            );
        } catch (Throwable $th) {
            return $this->errorResponse(
                'Failed to create branch',
                500,
                $th->getMessage()
            );
        }
    }

    /**
     * Display the specified branch.
     */
    public function show(Request $request, $id)
    {
        BranchScope::ensureBranch($request->user(), $id);
        try {
            $branch = Branch::with(['stocks' => function ($q) {
                $q->whereNull('referrer_id')->with('item.category');
            }])->find($id);

            if (!$branch) {
                return $this->errorResponse(
                    'Branch not found',
                    404
                );
            }

            $actualStockSum = (float) $branch->stocks->sum(function ($s) {
                return (float) ($s->total_value ?? ($s->quantity * $s->unit_cost));
            });
            $branch->total_warehouse_stock_value = $actualStockSum;
            $branch->warehouse_items_count = $branch->stocks->count();
            $branch->warehouse_total_units = (int) $branch->stocks->sum('quantity');

            return $this->successResponse(
                $branch,
                'Branch details retrieved successfully',
                200
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $he) {
            throw $he;
        } catch (Throwable $th) {
            return $this->errorResponse(
                'Failed to retrieve branch',
                500,
                $th->getMessage()
            );
        }
    }

    /**
     * Update the specified branch.
     */
    public function update(Request $request, $id)
    {
        BranchScope::requireGlobalAdmin($request->user());
        try {
            $branch = Branch::find($id);

            if (!$branch) {
                return $this->errorResponse(
                    'Branch not found',
                    404
                );
            }

            if (!$request->has('opening_cash_in_hand') && $request->has('openingCashInHand')) {
                $request->merge(['opening_cash_in_hand' => $request->input('openingCashInHand')]);
            }

            $validated = $request->validate([
                'name' => 'sometimes|required|string|max:255',
                'code' => [
                    'sometimes',
                    'required',
                    'string',
                    'max:50',
                    Rule::unique('branches', 'code')->ignore($branch->id),
                ],
                'address' => 'nullable|string',
                'opening_cash_in_hand' => 'nullable|numeric|min:0|decimal:0,2',
            ]);
            if (array_key_exists('opening_cash_in_hand', $validated)) {
                $validated['opening_cash_in_hand'] = round((float) ($validated['opening_cash_in_hand'] ?? 0), 2);
            }

            $branch->update($validated);

            return $this->successResponse(
                $branch,
                'Branch updated successfully',
                200
            );
        } catch (ValidationException $ve) {
            return $this->errorResponse(
                'Validation failed',
                422,
                $ve->errors()
            );
        } catch (Throwable $th) {
            return $this->errorResponse(
                'Failed to update branch',
                500,
                $th->getMessage()
            );
        }
    }

    /**
     * Remove the specified branch.
     */
    public function destroy(Request $request, $id)
    {
        BranchScope::requireGlobalAdmin($request->user());
        try {
            $branch = Branch::find($id);

            if (!$branch) {
                return $this->errorResponse(
                    'Branch not found',
                    404
                );
            }

            $branch->delete();

            return $this->successResponse(
                null,
                'Branch deleted successfully',
                200
            );
        } catch (Throwable $th) {
            return $this->errorResponse(
                'Failed to delete branch',
                500,
                $th->getMessage()
            );
        }
    }
}
