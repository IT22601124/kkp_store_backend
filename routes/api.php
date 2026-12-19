<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\NotificationBroadcastController;
use App\Http\Controllers\v1\MobileNotificationController;
use App\Http\Controllers\BankAccountController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\BranchAdminController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\RepController;
use App\Http\Controllers\RouteController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\ShopCreditLimitRequestController;
use App\Http\Controllers\ShopGpsLocationController;
use App\Http\Controllers\DsrTripController;
use App\Http\Controllers\TargetController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\RepAdvanceController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\RepStockController;
use App\Http\Controllers\StockMovementController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\StockRequestController;
use App\Http\Controllers\StockAdjustmentController;
use App\Http\Controllers\GrnController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\v1\MobileRepAuthController;
use App\Http\Controllers\v1\MobileItemController;
use App\Http\Controllers\v1\MobileShopController;
use App\Http\Controllers\v1\UserShopController;
use App\Http\Controllers\v1\MobileSaleController;
use App\Http\Controllers\BankTransferController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Public Endpoints
Route::get('/health', [HealthController::class, 'checkHealth']);
Route::post('/login', [AuthController::class, 'login'])->name('login');
Route::get('/login', function() { return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401); });

// Mobile Rep Authentication Routes (v1 & standard)
Route::post('/v1/mobile/rep/login', [MobileRepAuthController::class, 'login']);
Route::post('/v1/rep/login', [MobileRepAuthController::class, 'login']);
Route::get('/v1/mobile/rep/health', [MobileRepAuthController::class, 'checkHealth']);
Route::get('/v1/bank-accounts/active', [BankAccountController::class, 'getActiveAccounts']);

// Authenticated Routes
Route::middleware(['auth:sanctum', \App\Http\Middleware\ActiveApiUser::class])->group(function () {
    Route::get('/v1/mobile/bank-accounts/active', [BankAccountController::class, 'getActiveAccounts']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/notification-broadcasts', [NotificationBroadcastController::class, 'index']);
    Route::post('/notification-broadcasts', [NotificationBroadcastController::class, 'store'])->middleware('throttle:6,1');
    Route::get('/v1/mobile/notifications', [MobileNotificationController::class, 'index']);
    Route::post('/v1/mobile/notifications/read-all', [MobileNotificationController::class, 'markAllRead']);
    Route::post('/v1/mobile/notifications/{notification}/read', [MobileNotificationController::class, 'markRead'])->whereNumber('notification');
    Route::get('/check-token', [AuthController::class, 'checkToken']);
    Route::post('/check-token', [AuthController::class, 'checkToken']);

    // Mobile Rep Authenticated Routes
    Route::get('/v1/mobile/rep/me', [MobileRepAuthController::class, 'me']);
    Route::post('/v1/mobile/rep/avatar', [MobileRepAuthController::class, 'updateAvatar']);
    Route::post('/v1/mobile/rep/logout', [MobileRepAuthController::class, 'logout']);
    Route::get('/v1/mobile/rep/check-token', [MobileRepAuthController::class, 'checkToken']);
    Route::post('/v1/mobile/rep/check-token', [MobileRepAuthController::class, 'checkToken']);
    Route::post('/v1/mobile/rep/fcm-token', [MobileRepAuthController::class, 'updateFcmToken']);
    Route::post('/v1/fcm-token', [MobileRepAuthController::class, 'updateFcmToken']);

    // Mobile Rep Item Routes
    Route::get('/v1/mobile/items', [MobileItemController::class, 'index']);
    Route::get('/v1/mobile/items/{id}', [MobileItemController::class, 'show']);

    // Fetch Shops By created_by Route (Uses Authorization Bearer Token)
    Route::get('/v1/shops/created-by', [UserShopController::class, 'getShopsByCreatedBy']);

    // Fetch Shops By Route (Uses query route_id / URL parameter or assigned_route_id of rep)
    Route::get('/v1/shops/route', [MobileShopController::class, 'getShopsByRoute']);
    Route::get('/v1/mobile/shops/route', [MobileShopController::class, 'getShopsByRoute']);
    
    // Mobile Shop Routes (v1 & standard)
    Route::get('/v1/mobile/shops/today-sales', [MobileShopController::class, 'getTodaySalesWithShops']);
    Route::get('/v1/shops/today-sales', [MobileShopController::class, 'getTodaySalesWithShops']);
    Route::get('/v1/mobile/shops/{id}/today-sales', [MobileShopController::class, 'getShopTodaySales']);
    Route::get('/v1/shops/{id}/today-sales', [MobileShopController::class, 'getShopTodaySales']);
    Route::get('/v1/mobile/shops/today-visited', [MobileShopController::class, 'getTodayVisitedShops']);
    Route::get('/v1/shops/today-visited', [MobileShopController::class, 'getTodayVisitedShops']);
    Route::get('/v1/mobile/shops/credit', [MobileShopController::class, 'getCreditShops']);
    Route::get('/v1/shops/credit', [MobileShopController::class, 'getCreditShops']);
    Route::post('/v1/mobile/shops/{id}/settle-credit', [ShopController::class, 'settleCredit']);
    Route::get('/v1/mobile/shops', [MobileShopController::class, 'index']);
    Route::post('/v1/mobile/shops', [MobileShopController::class, 'store']);
    Route::get('/v1/mobile/shops/{id}', [MobileShopController::class, 'show']);
    Route::match(['put', 'patch'], '/v1/mobile/shops/{id}', [MobileShopController::class, 'update']);
    Route::delete('/v1/mobile/shops/{id}', [MobileShopController::class, 'destroy']);

    Route::get('/v1/shops', [MobileShopController::class, 'index']);
    Route::post('/v1/shops', [MobileShopController::class, 'store']);
    Route::get('/v1/shops/{id}', [MobileShopController::class, 'show']);
    Route::match(['put', 'patch'], '/v1/shops/{id}', [MobileShopController::class, 'update']);
    Route::delete('/v1/shops/{id}', [MobileShopController::class, 'destroy']);

    Route::apiResource('shops', ShopController::class);
    Route::post('/shops/{id}/settle-credit', [ShopController::class, 'settleCredit']);

    // Shop Credit Limit Change Request & Admin Approval Routes
    Route::get('/credit-limit-requests', [ShopCreditLimitRequestController::class, 'index']);
    Route::get('/v1/credit-limit-requests', [ShopCreditLimitRequestController::class, 'index']);
    Route::get('/v1/mobile/credit-limit-requests', [ShopCreditLimitRequestController::class, 'index']);
    Route::post('/shops/{id}/credit-limit-requests', [ShopCreditLimitRequestController::class, 'store']);
    Route::post('/v1/shops/{id}/credit-limit-requests', [ShopCreditLimitRequestController::class, 'store']);
    Route::post('/v1/mobile/shops/{id}/credit-limit-requests', [ShopCreditLimitRequestController::class, 'store']);
    Route::post('/credit-limit-requests/{id}/approve', [ShopCreditLimitRequestController::class, 'approve']);
    Route::post('/v1/credit-limit-requests/{id}/approve', [ShopCreditLimitRequestController::class, 'approve']);
    Route::post('/credit-limit-requests/{id}/reject', [ShopCreditLimitRequestController::class, 'reject']);
    Route::post('/v1/credit-limit-requests/{id}/reject', [ShopCreditLimitRequestController::class, 'reject']);

    // GPS Location Routes
    Route::apiResource('gps-locations', ShopGpsLocationController::class);
    Route::get('/shops/{id}/gps-location', [ShopGpsLocationController::class, 'getByShop']);
    Route::post('/shops/{id}/gps-location', [ShopGpsLocationController::class, 'updateForShop']);

    // Operational Resources
    Route::apiResource('dsr-trips', DsrTripController::class);
    Route::apiResource('targets', TargetController::class);
    Route::get('/v1/mobile/target', [TargetController::class, 'mobileCurrent']);
    Route::match(['get', 'put'], '/payroll-settings', [PayrollController::class, 'settings']);
    Route::apiResource('payroll', PayrollController::class);
    Route::apiResource('rep-advances', RepAdvanceController::class)->only(['index', 'store', 'destroy']);
    Route::apiResource('expenses', ExpenseController::class)->except(['show']);

    // Agent Bank Account Management Routes
    Route::get('/bank-accounts-summary', [BankAccountController::class, 'getAccountSummary']);
    Route::get('/v1/bank-accounts-summary', [BankAccountController::class, 'getAccountSummary']);
    Route::match(['patch', 'post'], '/bank-accounts/{id}/toggle-status', [BankAccountController::class, 'toggleStatus']);
    Route::match(['patch', 'post'], '/v1/bank-accounts/{id}/toggle-status', [BankAccountController::class, 'toggleStatus']);
    Route::match(['patch', 'post'], '/bank-accounts/{id}/set-default', [BankAccountController::class, 'setDefault']);
    Route::match(['patch', 'post'], '/v1/bank-accounts/{id}/set-default', [BankAccountController::class, 'setDefault']);
    foreach (['/bank-deposits', '/v1/bank-deposits'] as $depositPrefix) {
        Route::get($depositPrefix, [\App\Http\Controllers\BankLedgerController::class, 'deposits']);
        Route::post($depositPrefix.'/{id}/status', [\App\Http\Controllers\BankLedgerController::class, 'verifyDeposit']);
    }
    Route::get('/v1/fund-transfers', [\App\Http\Controllers\BankLedgerController::class, 'transfers']);
    Route::post('/v1/fund-transfers', [\App\Http\Controllers\BankLedgerController::class, 'transfer']);
    Route::post('/bank-deposits', [BankAccountController::class, 'recordDeposit']);
    Route::post('/v1/bank-deposits', [BankAccountController::class, 'recordDeposit']);
    Route::apiResource('bank-accounts', BankAccountController::class);
    Route::get('/v1/bank-accounts', [BankAccountController::class, 'index']);
    Route::post('/v1/bank-accounts', [BankAccountController::class, 'store']);
    Route::get('/v1/bank-accounts/{id}', [BankAccountController::class, 'show']);
    Route::put('/v1/bank-accounts/{id}', [BankAccountController::class, 'update']);
    Route::delete('/v1/bank-accounts/{id}', [BankAccountController::class, 'destroy']);

    Route::apiResource('branches', BranchController::class);
    Route::apiResource('branch-admins', BranchAdminController::class)->except(['show']);
    Route::apiResource('v1/branch-admins', BranchAdminController::class)->except(['show'])->names('v1.branch-admins');
    Route::apiResource('reps', RepController::class);
    Route::apiResource('categories', CategoryController::class);
    Route::apiResource('items', ItemController::class);
    Route::apiResource('routes', RouteController::class);
    Route::get('/v1/routes', [RouteController::class, 'index']);
    Route::get('/v1/mobile/routes', [RouteController::class, 'index']);

    // Stock & Inventory Management Routes
    Route::get('/v1/branch-stock-transfers', [\App\Http\Controllers\BranchStockTransferController::class, 'index']);
    Route::post('/v1/branch-stock-transfers', [\App\Http\Controllers\BranchStockTransferController::class, 'store']);
    Route::get('/stocks', [StockController::class, 'index']);
    Route::get('/stocks/branch', [StockController::class, 'fetchStockByBranch']);
    Route::get('/stocks/{id}', [StockController::class, 'show']);
    Route::get('/v1/stocks', [StockController::class, 'index']);
    Route::get('/v1/stocks/branch', [StockController::class, 'fetchStockByBranch']);
    Route::get('/v1/stocks/{id}', [StockController::class, 'show']);
    Route::get('/rep-stocks', [RepStockController::class, 'index']);
    Route::get('/rep-stocks/available', [RepStockController::class, 'getAllRepsAvailableStock']);
    Route::get('/rep-stocks/rep/{repId}', [RepStockController::class, 'getByRep']);
    Route::get('/rep-stocks/{id}', [RepStockController::class, 'show']);
    Route::get('/v1/rep-stocks', [RepStockController::class, 'index']);
    Route::get('/v1/rep-stocks/available', [RepStockController::class, 'getAllRepsAvailableStock']);
    Route::get('/v1/rep-stocks/rep/{repId}', [RepStockController::class, 'getByRep']);
    Route::get('/v1/rep-stocks/{id}', [RepStockController::class, 'show']);
    Route::post('/rep-stocks/issue-stock', [RepStockController::class, 'issueStockForRep']);
    Route::post('/v1/rep-stocks/issue-stock', [RepStockController::class, 'issueStockForRep']);
    Route::get('/stock-movements', [StockMovementController::class, 'index']);
    Route::apiResource('stock-transfers', StockTransferController::class);
    Route::apiResource('v1/stock-transfers', StockTransferController::class)->names('v1.stock-transfers');
    Route::get('/stock-requests', [StockRequestController::class, 'index']);
    Route::post('/stock-requests', [StockRequestController::class, 'store']);
    Route::get('/stock-requests/{stockRequest}', [StockRequestController::class, 'show']);
    Route::post('/stock-requests/status', [StockRequestController::class, 'updateStatus']);
    Route::post('/stock-requests/update-status', [StockRequestController::class, 'updateStatus']);
    Route::get('/v1/stock-requests', [StockRequestController::class, 'index']);
    Route::post('/v1/stock-requests', [StockRequestController::class, 'store']);
    Route::get('/v1/stock-requests/{stockRequest}', [StockRequestController::class, 'show']);
    Route::post('/v1/stock-requests/update-status', [StockRequestController::class, 'updateStatus']);
    Route::apiResource('stock-adjustments', StockAdjustmentController::class);
    Route::apiResource('grn', GrnController::class);

    // Sales & Sales Items Routes
    Route::post('/v1/mobile/cash-deposits', [MobileSaleController::class, 'storeCashDeposit']);
    Route::delete('/v1/mobile/cash-deposits/{id}', [MobileSaleController::class, 'destroyCashDeposit'])->whereNumber('id');
    Route::get('/v1/mobile/daily-settlement/history', [MobileSaleController::class, 'getDailySettlementHistory']);
    Route::get('/v1/mobile/daily-settlement', [MobileSaleController::class, 'getDailySettlementSheet']);
    Route::post('/v1/mobile/daily-settlement', [MobileSaleController::class, 'storeDailySettlementSheet']);
    Route::get('/v1/daily-settlement', [MobileSaleController::class, 'getDailySettlementSheet']);
    Route::post('/v1/daily-settlement', [MobileSaleController::class, 'storeDailySettlementSheet']);
    Route::get('/v1/daily-settlements', [MobileSaleController::class, 'getAllDailySettlements']);
    Route::post('/v1/daily-settlements/{id}/status', [MobileSaleController::class, 'updateDailySettlementStatus']);
    Route::put('/v1/daily-settlements/{id}/status', [MobileSaleController::class, 'updateDailySettlementStatus']);
    Route::get('/v1/mobile/shops/{id}/credit-sales', [MobileSaleController::class, 'getShopCreditSales']);
    Route::get('/v1/shops/{id}/credit-sales', [MobileSaleController::class, 'getShopCreditSales']);
    Route::get('/v1/mobile/sales/today', [MobileSaleController::class, 'getTodaySales']);
    Route::get('/v1/sales/today', [MobileSaleController::class, 'getTodaySales']);
    Route::get('/v1/mobile/sales', [MobileSaleController::class, 'index']);
    Route::post('/v1/mobile/sales', [MobileSaleController::class, 'store']);
    Route::get('/v1/mobile/sales/{id}', [MobileSaleController::class, 'show']);

    Route::get('/v1/sales', [SaleController::class, 'index']);
    Route::post('/v1/sales', [SaleController::class, 'store']);
    Route::post('/v1/sales/manual-route', [SaleController::class, 'storeManualRoute']);
    Route::get('/v1/sales/{id}', [SaleController::class, 'show']);
    Route::apiResource('sales', SaleController::class);

    // Mobile Bank Slip Upload & Attachment Routes
    Route::post('/v1/mobile/upload-bank-slip', [BankTransferController::class, 'uploadSlip']);
    Route::post('/v1/upload-bank-slip', [BankTransferController::class, 'uploadSlip']);
    Route::post('/upload-bank-slip', [BankTransferController::class, 'uploadSlip']);
    Route::post('/v1/mobile/sales/{id}/bank-slip', [BankTransferController::class, 'attachSlipToSale']);
    Route::post('/v1/sales/{id}/bank-slip', [BankTransferController::class, 'attachSlipToSale']);
    Route::post('/sales/{id}/bank-slip', [BankTransferController::class, 'attachSlipToSale']);
    Route::post('/v1/mobile/payments/{id}/bank-slip', [BankTransferController::class, 'attachSlipToPayment']);
    Route::post('/v1/payments/{id}/bank-slip', [BankTransferController::class, 'attachSlipToPayment']);
    Route::post('/payments/{id}/bank-slip', [BankTransferController::class, 'attachSlipToPayment']);

    // Agent & Web Bank Transfer Verification Routes
    Route::get('/bank-transfers', [BankTransferController::class, 'index']);
    Route::get('/v1/bank-transfers', [BankTransferController::class, 'index']);
    Route::get('/bank-transfers/{id}', [BankTransferController::class, 'show']);
    Route::get('/v1/bank-transfers/{id}', [BankTransferController::class, 'show']);
    Route::match(['post', 'put'], '/bank-transfers/{id}/verify', [BankTransferController::class, 'verify']);
    Route::match(['post', 'put'], '/v1/bank-transfers/{id}/verify', [BankTransferController::class, 'verify']);

    // System Activity Logs
    Route::get('/activity-logs', [ActivityLogController::class, 'index']);
    Route::get('/v1/activity-logs', [ActivityLogController::class, 'index']);

});
