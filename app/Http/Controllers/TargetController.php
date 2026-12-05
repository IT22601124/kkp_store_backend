<?php

namespace App\Http\Controllers;

use App\Models\MonthlyTarget;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\User;
use App\Services\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class TargetController extends Controller
{
    private function formatTarget(MonthlyTarget $target): array
    {
        $rep = $target->referrer;

        // Auto-calculate achieved sales from sales table if achieved_amount is 0
        $salesAchieved = (float)$target->achieved_amount;
        $unitsAchieved = (float)$target->achieved_units;

        try {
            $date = Carbon::parse($target->target_month);
            $year = $date->year;
            $month = $date->month;

            $salesQuery = Sale::where('rep_id', $target->referrer_id)
                ->where('status', 'COMPLETED')->whereYear('sale_date', $year)
                ->whereMonth('sale_date', $month);

            $calculatedSales = (float)$salesQuery->sum('total_amount');
            if ($calculatedSales > 0 && $salesAchieved == 0) {
                $salesAchieved = $calculatedSales;
            }

            $calculatedUnits = (float) SaleItem::whereHas('sale', function ($q) use ($target, $year, $month) {
                $q->where('rep_id', $target->referrer_id)
                    ->where('status', 'COMPLETED')
                    ->whereYear('sale_date', $year)
                    ->whereMonth('sale_date', $month);
            })->sum('quantity');
            if ($calculatedUnits > 0 && $unitsAchieved == 0) {
                $unitsAchieved = $calculatedUnits;
            }
        } catch (\Throwable $e) {
            // ignore date parsing issues
        }

        $targetAmt = (float)$target->target_amount;
        $pct = $targetAmt > 0 ? round(($salesAchieved / $targetAmt) * 100, 1) : 0;

        return [
            'id' => (int)$target->id,
            'referrer_id' => (int)$target->referrer_id,
            'referrerId' => (int)$target->referrer_id,
            'rep_name' => $rep?->name ?? 'DSR Representative',
            'rep_code' => $rep?->rep_code ?? $rep?->code ?? ($target->referrer_id ? "DSR-{$target->referrer_id}" : ''),
            'rep_phone' => $rep?->phone ?? '',
            'rep_email' => $rep?->email ?? '',
            'target_month' => $target->target_month,
            'targetMonth' => $target->target_month,
            'target_amount' => $targetAmt,
            'targetAmount' => $targetAmt,
            'achieved_amount' => $salesAchieved,
            'achievedAmount' => $salesAchieved,
            'target_units' => (float)$target->target_units,
            'targetUnits' => (float)$target->target_units,
            'achieved_units' => $unitsAchieved,
            'achievedUnits' => $unitsAchieved,
            'commission_rate_percent' => (float)$target->commission_rate_percent,
            'commissionRatePercent' => (float)$target->commission_rate_percent,
            'achievement_percentage' => $pct,
            'achievementPercentage' => $pct,
            'status' => $target->status ?: 'ACTIVE',
            'created_at' => $target->created_at,
            'updated_at' => $target->updated_at
        ];
    }

    public function index(Request $request)
    {
        $scopedBranchIds = BranchScope::branchIds($request->user());
        $query = MonthlyTarget::with('referrer')
            ->when($scopedBranchIds !== null, fn ($q) => $q->whereHas('referrer.dsrProfile', fn ($pq) => $pq->whereIn('branch_id', $scopedBranchIds)))
            ->orderBy('target_month', 'desc')->orderBy('id', 'desc');

        if ($request->has('referrer_id')) {
            $query->where('referrer_id', $request->query('referrer_id'));
        }

        if ($request->has('target_month')) {
            $query->where('target_month', $request->query('target_month'));
        }

        $targets = $query->get();
        return response()->json(['success' => true, 'data' => $targets->map(fn($t) => $this->formatTarget($t))]);
    }

    /** Return the logged-in DSR's target and live goals progress for the requested month. */
    public function mobileCurrent(Request $request)
    {
        abort_unless($request->user()?->role === 'DSR_REP', 403);

        $user = $request->user();
        $month = $request->query('target_month', now()->format('Y-m'));
        $request->validate(['target_month' => 'nullable|date_format:Y-m']);
        $target = MonthlyTarget::with('referrer')
            ->where('referrer_id', $user->id)
            ->where('target_month', $month)
            ->first();

        $monthDate = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $daysInMonth = max(1, (int) $monthDate->daysInMonth);
        $today = now();
        $isCurrentMonth = $today->format('Y-m') === $month;

        $monthSalesQuery = Sale::where('rep_id', $user->id)
            ->where('status', 'COMPLETED')
            ->whereYear('sale_date', $monthDate->year)
            ->whereMonth('sale_date', $monthDate->month);

        $monthlyLiveRevenue = round((float) (clone $monthSalesQuery)->sum('total_amount'), 2);
        $monthlyBillsCount = (int) (clone $monthSalesQuery)->count();
        $monthlyLiveUnits = (float) SaleItem::whereHas('sale', function ($q) use ($user, $monthDate) {
            $q->where('rep_id', $user->id)
                ->where('status', 'COMPLETED')
                ->whereYear('sale_date', $monthDate->year)
                ->whereMonth('sale_date', $monthDate->month);
        })->sum('quantity');

        $todaySalesQuery = Sale::where('rep_id', $user->id)
            ->where('status', 'COMPLETED')
            ->whereDate('sale_date', $today->format('Y-m-d'));

        $todayAchievedAmount = round((float) (clone $todaySalesQuery)->sum('total_amount'), 2);
        $todayBillsCount = (int) (clone $todaySalesQuery)->count();
        $visitedShopsToday = (int) (clone $todaySalesQuery)
            ->whereNotNull('shop_id')
            ->distinct('shop_id')
            ->count('shop_id');

        $assignedRouteId = $user->dsrProfile?->assigned_route_id;
        $routeShopsCount = $assignedRouteId
            ? (int) Shop::where('route_id', $assignedRouteId)->count()
            : 0;

        $categoryBreakdown = DB::table('sales_items')
            ->join('sales', 'sales.id', '=', 'sales_items.sale_id')
            ->join('items', 'items.id', '=', 'sales_items.item_id')
            ->leftJoin('categories', 'categories.id', '=', 'items.category_id')
            ->where('sales.rep_id', $user->id)
            ->where('sales.status', 'COMPLETED')
            ->whereYear('sales.sale_date', $monthDate->year)
            ->whereMonth('sales.sale_date', $monthDate->month)
            ->groupBy('items.category_id', 'categories.name')
            ->selectRaw("COALESCE(categories.name, 'Uncategorized') as category_name, SUM(sales_items.quantity) as units_sold, SUM(sales_items.subtotal) as revenue")
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($row) => [
                'category_name' => (string) $row->category_name,
                'units_sold' => (int) $row->units_sold,
                'revenue' => round((float) $row->revenue, 2),
            ])
            ->values();

        $formattedTarget = $target ? $this->formatTarget($target) : null;
        $monthlyTargetAmount = $formattedTarget ? (float) $formattedTarget['target_amount'] : 0.0;
        $monthlyAchievedAmount = $formattedTarget
            ? max((float) $formattedTarget['achieved_amount'], $monthlyLiveRevenue)
            : $monthlyLiveRevenue;
        $monthlyTargetUnits = $formattedTarget ? (float) $formattedTarget['target_units'] : 0.0;
        $monthlyAchievedUnits = $formattedTarget
            ? max((float) $formattedTarget['achieved_units'], $monthlyLiveUnits)
            : $monthlyLiveUnits;
        $commissionRate = $formattedTarget ? (float) $formattedTarget['commission_rate_percent'] : 0.0;
        $dailyTargetAmount = $monthlyTargetAmount > 0 ? round($monthlyTargetAmount / $daysInMonth, 2) : 0.0;
        $weeklyTargetAmount = $monthlyTargetAmount > 0 ? round(($monthlyTargetAmount / $daysInMonth) * 7, 2) : 0.0;
        $estimatedCommission = round($monthlyAchievedAmount * ($commissionRate / 100), 2);

        return response()->json([
            'success' => true,
            'data' => $formattedTarget,
            'goals' => [
                'target_month' => $month,
                'has_target' => $formattedTarget !== null,
                'status' => $formattedTarget['status'] ?? 'UNASSIGNED',
                'days_in_month' => $daysInMonth,
                'is_current_month' => $isCurrentMonth,
                'monthly_target_amount' => $monthlyTargetAmount,
                'monthly_achieved_amount' => $monthlyAchievedAmount,
                'daily_target_amount' => $dailyTargetAmount,
                'weekly_target_amount' => $weeklyTargetAmount,
                'today_achieved_amount' => $todayAchievedAmount,
                'today_bills_count' => $todayBillsCount,
                'monthly_bills_count' => $monthlyBillsCount,
                'monthly_target_units' => $monthlyTargetUnits,
                'monthly_achieved_units' => $monthlyAchievedUnits,
                'route_shops_count' => $routeShopsCount,
                'visited_shops_today' => $visitedShopsToday,
                'commission_rate_percent' => $commissionRate,
                'estimated_commission' => $estimatedCommission,
                'category_breakdown' => $categoryBreakdown,
            ],
        ]);
    }

    private function input(Request $request, bool $partial = false): array
    {
        foreach (['referrerId'=>'referrer_id', 'targetMonth'=>'target_month', 'targetAmount'=>'target_amount',
            'achievedAmount'=>'achieved_amount', 'targetUnits'=>'target_units', 'achievedUnits'=>'achieved_units',
            'commissionRatePercent'=>'commission_rate_percent'] as $alias=>$key) {
            if (!$request->has($key) && $request->has($alias)) $request->merge([$key=>$request->input($alias)]);
        }
        $presence = $partial ? 'sometimes' : 'required';
        $data = $request->validate(['referrer_id'=>$presence.'|integer|exists:users,id',
            'target_month'=>$presence.'|date_format:Y-m', 'target_amount'=>$presence.'|numeric|min:0',
            'achieved_amount'=>'sometimes|numeric|min:0', 'target_units'=>'sometimes|integer|min:0',
            'achieved_units'=>'sometimes|integer|min:0', 'commission_rate_percent'=>'sometimes|numeric|between:0,100',
            'status'=>'sometimes|in:ACTIVE,ACHIEVED,INACTIVE']);
        if (isset($data['referrer_id']) && User::findOrFail($data['referrer_id'])->role !== 'DSR_REP') {
            throw \Illuminate\Validation\ValidationException::withMessages(['referrer_id'=>'Select a sales representative.']);
        }
        if (isset($data['referrer_id'])) {
            BranchScope::ensureRep($request->user(), (int) $data['referrer_id']);
        }
        return $data;
    }

    public function store(Request $request)
    {
        $data = $this->input($request);
        $target = MonthlyTarget::updateOrCreate(['referrer_id'=>$data['referrer_id'], 'target_month'=>$data['target_month']], $data);
        return response()->json(['success'=>true, 'data'=>$this->formatTarget($target->load('referrer'))], 201);
    }

    public function show(Request $request, $id)
    {
        $target = MonthlyTarget::with('referrer.dsrProfile')->find($id);
        if (!$target) return response()->json(['success' => false, 'message' => 'Target not found'], 404);
        BranchScope::ensureBranch($request->user(), $target->referrer?->dsrProfile?->branch_id);
        return response()->json(['success' => true, 'data' => $this->formatTarget($target)]);
    }

    public function update(Request $request, $id)
    {
        $target = MonthlyTarget::with('referrer.dsrProfile')->find($id);
        if (!$target) return response()->json(['success' => false, 'message' => 'Target not found'], 404);
        BranchScope::ensureBranch($request->user(), $target->referrer?->dsrProfile?->branch_id);

        $payload = $this->input($request, true);
        if (isset($payload['referrer_id']) || isset($payload['target_month'])) {
            $duplicate = MonthlyTarget::where('referrer_id', $payload['referrer_id'] ?? $target->referrer_id)
                ->where('target_month', $payload['target_month'] ?? $target->target_month)->where('id', '!=', $target->id)->exists();
            if ($duplicate) throw \Illuminate\Validation\ValidationException::withMessages(['target_month'=>'A target already exists for this representative and month.']);
        }
        $target->update($payload);
        $target->load('referrer');

        return response()->json(['success' => true, 'message' => 'Monthly target updated successfully', 'data' => $this->formatTarget($target)]);
    }

    public function destroy(Request $request, $id)
    {
        $target = MonthlyTarget::with('referrer.dsrProfile')->find($id);
        if ($target) {
            BranchScope::ensureBranch($request->user(), $target->referrer?->dsrProfile?->branch_id);
            $target->delete();
        }
        return response()->json(['success' => true, 'message' => 'Target deleted successfully']);
    }
}
