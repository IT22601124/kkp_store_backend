<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class ActiveApiUser
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if ($request->route()->getActionMethod() === 'logout') {
            return $next($request);
        }
        if (strtoupper($user->status) !== 'ACTIVE') {
            return response()->json(['success' => false, 'code' => 'ACCOUNT_INACTIVE', 'message' => 'Your account is inactive.'], 403);
        }
        if ($user->role === 'BRANCH_ADMIN') {
            if ($user->assignedBranchIds() === []) {
                return response()->json(['success' => false, 'code' => 'BRANCH_UNASSIGNED', 'message' => 'Your branch admin account is not assigned to a branch.'], 403);
            }
            if ($user->permissions !== null) {
                $this->enforceBranchAdminPermissions($request, $user);
            }
        }
        if ($user->role === 'DSR_REP') {
            abort_if($user->dsrProfile && $user->dsrProfile->dsr_status === 'INACTIVE', 403, 'Your rep profile is inactive.');
            // A mobile token must not gain agent privileges through the general API aliases.
            $actions = [
                'AuthController' => ['checkToken'],
                'v1\\MobileRepAuthController' => ['me', 'updateAvatar', 'logout', 'checkToken', 'updateFcmToken'],
                'v1\\MobileItemController' => ['index', 'show'],
                'v1\\MobileShopController' => ['index', 'show', 'store', 'update', 'destroy', 'getShopsByRoute', 'getTodaySalesWithShops', 'getShopTodaySales', 'getTodayVisitedShops', 'getCreditShops'],
                'v1\\UserShopController' => ['getShopsByCreatedBy'],
                'ShopController' => ['index', 'show', 'store', 'update', 'destroy', 'settleCredit'],
                'ShopCreditLimitRequestController' => ['index', 'store'],
                'SaleController' => ['index', 'show', 'store'],
                'v1\\MobileSaleController' => ['index', 'show', 'store', 'getTodaySales', 'getShopCreditSales', 'getDailySettlementSheet', 'getDailySettlementHistory', 'storeDailySettlementSheet', 'storeCashDeposit', 'destroyCashDeposit'],
                'StockRequestController' => ['index', 'show', 'store'],
                'RepStockController' => ['index', 'show', 'getByRep'],
                'StockController' => ['fetchStockByBranch'],
                'RouteController' => ['index'],
                'TargetController' => ['mobileCurrent'],
                'BankAccountController' => ['getActiveAccounts'],
                'BankTransferController' => ['uploadSlip', 'attachSlipToSale', 'attachSlipToPayment'],
                'v1\\MobileNotificationController' => ['index', 'markRead', 'markAllRead'],
            ];
            [$controller, $method] = explode('@', $request->route()->getActionName()) + [null, null];
            $controller = str_replace('App\\Http\\Controllers\\', '', $controller);
            abort_unless(in_array($method, $actions[$controller] ?? [], true), 403, 'This action requires an agent or administrator account.');
        }

        return $next($request);
    }

    private function enforceBranchAdminPermissions(Request $request, \App\Models\User $user): void
    {
        $actionName = $request->route()?->getActionName() ?? '';
        [$controller, $method] = explode('@', $actionName) + [null, null];
        $controller = str_replace('App\\Http\\Controllers\\', '', (string) $controller);
        $isRead = in_array($request->method(), ['GET', 'HEAD'], true);

        $rules = [
            'NotificationBroadcastController' => ['read' => ['notifications'], 'write' => ['notifications']],
            'PayrollController' => ['read' => ['payroll', 'reports'], 'write' => ['payroll']],
            'RepAdvanceController' => ['read' => ['payroll', 'reports'], 'write' => ['payroll']],
            'TargetController' => ['read' => ['targets', 'reports'], 'write' => ['targets']],
            'GrnController' => ['read' => ['grn', 'reports'], 'write' => ['grn']],
            'BankAccountController' => [
                'read' => ['cash-bank', 'expenses', 'payroll', 'grn', 'cash-sheet', 'reports'],
                'write' => ['cash-bank'],
            ],
            'BankLedgerController' => ['read' => ['cash-bank', 'dsr-audit', 'reports'], 'write' => ['cash-bank', 'dsr-audit']],
            'BankTransferController' => ['read' => ['cash-bank', 'dsr-audit', 'reports'], 'write' => ['cash-bank', 'dsr-audit']],
            'ExpenseController' => ['read' => ['expenses', 'cash-bank', 'reports'], 'write' => ['expenses']],
            'BranchStockTransferController' => ['read' => ['stock-transfers', 'dashboard', 'reports'], 'write' => ['stock-transfers']],
            'StockTransferController' => ['read' => ['stock-transfers', 'dashboard', 'reports', 'targets'], 'write' => ['stock-transfers']],
            'StockAdjustmentController' => ['read' => ['stock-transfers', 'reports'], 'write' => ['stock-transfers']],
            'StockRequestController' => ['write' => ['stock-transfers']],
            'RepStockController' => ['write' => ['stock-transfers']],
            'CategoryController' => ['write' => ['items']],
            'ItemController' => ['write' => ['items']],
            'RepController' => ['write' => ['referrers']],
            'RouteController' => ['write' => ['routes']],
            'ShopController' => ['write' => ['shops-routes']],
            'ShopCreditLimitRequestController' => ['write' => ['shops-routes']],
            'DsrTripController' => ['write' => ['dsr-audit']],
            'v1\\MobileSaleController' => [
                'write' => ['dsr-audit', 'shops-routes'],
            ],
            'SaleController' => ['write' => ['dsr-audit', 'shops-routes', 'cash-bank']],
            'ActivityLogController' => ['read' => ['activity-logs']],
        ];

        $bucket = $rules[$controller][$isRead ? 'read' : 'write'] ?? null;
        if ($bucket === null) {
            return;
        }

        // Exclude read-only GET routes on StockRequestController/RepStockController from write check
        if ($controller === 'StockRequestController' && $method === 'index') {
            return;
        }

        abort_unless($user->hasSectionPermission($bucket), 403, 'You do not have permission to access this portal section.');
    }
}
