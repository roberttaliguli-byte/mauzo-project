<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;

use App\Http\Controllers\Api\AuthApiController;
use App\Http\Controllers\Api\SalesApiController;
use App\Http\Controllers\Api\OrdersApiController;
use App\Http\Controllers\Api\DevicesApiController;
use App\Http\Controllers\Api\CustomersApiController;
use App\Http\Controllers\Api\ExpensesApiController;
use App\Http\Controllers\Api\EmployeesApiController;
use App\Http\Controllers\Api\ReportsApiController;
use App\Http\Controllers\Api\PurchasesApiController;
use App\Http\Controllers\Api\DebtsApiController;
use App\Http\Controllers\Api\ProductsApiController;
use App\Http\Controllers\Api\ShiftApiController;
use App\Http\Controllers\Api\BranchesApiController;
use App\Http\Controllers\Api\AppVersionApiController;
use App\Http\Controllers\MengineyoController;
use App\Http\Controllers\UzalishajiController;
use App\Http\Controllers\StockTakeController;
use App\Http\Controllers\UserReportController;
// use App\Http\Controllers\Api\CatalogApiController; // ← removed (no longer used)

/*
|--------------------------------------------------------------------------
| Public (unauthenticated)
|--------------------------------------------------------------------------
*/

Route::get('/package-info', function () {
    $company = null;

    if (Auth::check()) {
        $company = Auth::user()->company;
    } elseif (Auth::guard('mfanyakazi')->check()) {
        $company = Auth::guard('mfanyakazi')->user()->company;
    }

    if (!$company) {
        return response()->json([
            'success' => false,
            'message' => 'No company found',
        ]);
    }

    $daysLeft = 0;
    if ($company->package_end) {
        $daysLeft = max(0, ceil(now()->diffInDays(
            \Carbon\Carbon::parse($company->package_end),
            false
        )));
    }

    return response()->json([
        'success'      => true,
        'days_left'    => $daysLeft,
        'package_name' => $company->package ?? 'Free Trial',
        'end_date'     => $company->package_end
            ? \Carbon\Carbon::parse($company->package_end)->format('d/m/Y')
            : 'N/A',
    ]);
});

Route::post('/login', [AuthApiController::class, 'login']);

// Public app-release info for the in-app updater (same data as the
// deployed downloads/mauzosheet-update.json manifest).
Route::get('/app/version', [AppVersionApiController::class, 'show'])->middleware('throttle:60,1');

/*
|--------------------------------------------------------------------------
| Authenticated (Sanctum)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:sanctum', 'branch.resolve'])->group(function () {
    Route::apiResource('masaplaya', \App\Http\Controllers\MasaplayaController::class)
        ->names('api.masaplaya');

    // Boss-only: publish an app-release manifest (APK binaries are
    // deployed by the release pipeline, not through this endpoint).
    Route::post('/app/version/publish', [AppVersionApiController::class, 'publish'])->middleware('throttle:10,1');


    // ── Auth ────────────────────────────────────────────────
    Route::post('/logout', [AuthApiController::class, 'logout']);
    Route::get('/me',      [AuthApiController::class, 'me']);

    // ── Devices (FCM push tokens) ───────────────────────────
    Route::prefix('devices')->group(function () {
        Route::post('/register',   [DevicesApiController::class, 'register']);
        Route::post('/unregister', [DevicesApiController::class, 'unregister']);
    });

    // ── Branches (matawi) ───────────────────────────────────
    Route::prefix('branches')->group(function () {
        // Unganisha Biashara Zilizopo (email-based merging)
        Route::post('/merge-requests/identify', [BranchesApiController::class, 'identifyMerge'])->middleware('throttle:10,1');
        Route::get('/merge-requests',           [BranchesApiController::class, 'mergeRequests']);
        Route::get('/merge-requests/incoming',  [BranchesApiController::class, 'mergeIncoming']);
        Route::post('/merge-requests',          [BranchesApiController::class, 'storeMergeRequest'])->middleware('throttle:10,1');
        Route::post('/merge-requests/{id}/approve', [BranchesApiController::class, 'approveMergeRequest'])->whereNumber('id');
        Route::post('/merge-requests/{id}/reject',  [BranchesApiController::class, 'rejectMergeRequest'])->whereNumber('id');
        Route::post('/merge-requests/{id}/cancel',  [BranchesApiController::class, 'cancelMergeRequest'])->whereNumber('id');
        Route::post('/merge-requests/{id}/confirm', [BranchesApiController::class, 'confirmMergeRequest'])->whereNumber('id');

        Route::get('/',                  [BranchesApiController::class, 'index']);
        Route::get('/trashed',           [BranchesApiController::class, 'trashed']);
        Route::post('/',                 [BranchesApiController::class, 'store']);
        Route::get('/combined',          [BranchesApiController::class, 'combined']);
        Route::get('/comparison',        [BranchesApiController::class, 'comparison']);
        Route::post('/{id}/switch',      [BranchesApiController::class, 'switchBranch'])
            ->where('id', 'all|[0-9]+');
        Route::get('/{id}',              [BranchesApiController::class, 'show'])->whereNumber('id');
        Route::put('/{id}',              [BranchesApiController::class, 'update'])->whereNumber('id');
        Route::patch('/{id}',            [BranchesApiController::class, 'update'])->whereNumber('id');
        Route::delete('/{id}',           [BranchesApiController::class, 'destroy'])->whereNumber('id');
        Route::post('/{id}/restore',     [BranchesApiController::class, 'restore'])->whereNumber('id');
        Route::post('/{id}/activate',    [BranchesApiController::class, 'activate'])->whereNumber('id');
        Route::post('/{id}/deactivate',  [BranchesApiController::class, 'deactivate'])->whereNumber('id');
    });

    // ── Shift Yangu (same behaviour as the web shift widget) ─
    Route::prefix('shift')->group(function () {
        Route::get('/current',  [ShiftApiController::class, 'current']);
        Route::post('/start',   [ShiftApiController::class, 'start']);
        Route::post('/close',   [ShiftApiController::class, 'close']);
        Route::get('/sessions', [ShiftApiController::class, 'index']);
        Route::get('/{id}/report', [ShiftApiController::class, 'report'])->whereNumber('id');
        Route::post('/{id}/send-report', [ShiftApiController::class, 'sendReport'])->whereNumber('id');
    });

    // ── Products (bidhaa) ───────────────────────────────────
    Route::prefix('bidhaa')->group(function () {
        Route::get('/',          [ProductsApiController::class, 'index']);
        Route::post('/',         [ProductsApiController::class, 'store']);
        Route::get('/import-template', [ProductsApiController::class, 'importTemplate']);
        Route::get('/catalogue-link',  [ProductsApiController::class, 'catalogueLink']);
        Route::get('/{id}',      [ProductsApiController::class, 'show'])
            ->whereNumber('id');
        Route::patch('/{id}/quick-update', [ProductsApiController::class, 'quickUpdate'])->whereNumber('id');
        Route::put('/{id}/quick-update',   [ProductsApiController::class, 'quickUpdate'])->whereNumber('id');
        Route::put('/{id}',      [ProductsApiController::class, 'update'])
            ->whereNumber('id');
        Route::delete('/{id}',   [ProductsApiController::class, 'destroy'])
            ->whereNumber('id');
        Route::get('/{id}/sales-summary', [ProductsApiController::class, 'salesSummary'])
            ->whereNumber('id');
        Route::post('/upload-excel', [ProductsApiController::class, 'uploadExcel']);
    });

    // ── Sales (mauzo) ───────────────────────────────────────
    Route::prefix('mauzo')->group(function () {
        Route::get('/',       [SalesApiController::class, 'index']);
        Route::post('/',      [SalesApiController::class, 'store']);
        Route::post('/kopesha', [SalesApiController::class, 'storeLoan']);
        // Kikapu: one customer buying many products in a single
        // transaction (one shared receipt_no for paid baskets).
        Route::post('/kikapu', [SalesApiController::class, 'storeKikapu']);
        Route::post('/kikapu/kopesha', [SalesApiController::class, 'storeKikapuLoan']);
        // Risiti: full receipt for one receipt_no (single sale,
        // kikapu basket, or a paid order number).
        Route::get('/receipt/{receiptNo}', [SalesApiController::class, 'receipt']);
    });

    // ── Orders (oda: ndani + nje/showcase) ───────────────────
    Route::prefix('orders')->group(function () {
        Route::get('/',              [OrdersApiController::class, 'index']);
        Route::get('/stats',         [OrdersApiController::class, 'stats']);
        Route::post('/',             [OrdersApiController::class, 'store']);
        Route::get('/{id}',          [OrdersApiController::class, 'show'])->whereNumber('id');
        Route::post('/{id}/status',  [OrdersApiController::class, 'updateStatus'])->whereNumber('id');
        Route::delete('/{id}',       [OrdersApiController::class, 'destroy'])->whereNumber('id');
    });

    // ── Customers (wateja) ──────────────────────────────────
    Route::prefix('wateja')->group(function () {
        Route::get('/',      [CustomersApiController::class, 'index']);
        Route::get('/{id}',  [CustomersApiController::class, 'show'])
            ->whereNumber('id');
        Route::post('/',     [CustomersApiController::class, 'store']);
        Route::put('/{id}',  [CustomersApiController::class, 'update'])
            ->whereNumber('id');
        Route::delete('/{id}', [CustomersApiController::class, 'destroy'])
            ->whereNumber('id');
    });

    // ── Expenses (matumizi) ─────────────────────────────────
    Route::prefix('matumizi')->group(function () {
        Route::get('/',        [ExpensesApiController::class, 'index']);
        Route::post('/',       [ExpensesApiController::class, 'store']);
        Route::put('/{id}',    [ExpensesApiController::class, 'update'])
            ->whereNumber('id');
        Route::delete('/{id}', [ExpensesApiController::class, 'destroy'])
            ->whereNumber('id');

        Route::get('/aina',         [ExpensesApiController::class, 'listTypes']);
        Route::post('/aina',        [ExpensesApiController::class, 'storeType']);
        Route::delete('/aina/{id}', [ExpensesApiController::class, 'destroyType'])
            ->whereNumber('id');

        Route::get('/report', [ExpensesApiController::class, 'report']);
    });

    // ── Employees (wafanyakazi) ─────────────────────────────
    Route::prefix('wafanyakazi')->group(function () {
        Route::get('/',        [EmployeesApiController::class, 'index']);
        Route::post('/',       [EmployeesApiController::class, 'store']);
        Route::get('/{id}',    [EmployeesApiController::class, 'show'])->whereNumber('id');
        Route::put('/{id}',    [EmployeesApiController::class, 'update'])->whereNumber('id');
        Route::delete('/{id}', [EmployeesApiController::class, 'destroy'])->whereNumber('id');

        Route::post('/{id}/salary', [EmployeesApiController::class, 'updateSalary'])->whereNumber('id');

        Route::post('/{id}/deductions',          [EmployeesApiController::class, 'addDeduction'])->whereNumber('id');
        Route::post('/deductions/{id}/approve',  [EmployeesApiController::class, 'approveDeduction'])->whereNumber('id');
        Route::post('/deductions/{id}/reject',   [EmployeesApiController::class, 'rejectDeduction'])->whereNumber('id');

        Route::post('/{id}/counter-access', [EmployeesApiController::class, 'toggleCounterAccess'])->whereNumber('id');
        Route::put('/{id}/branches',        [EmployeesApiController::class, 'setBranches'])->whereNumber('id');
    });

    // ── Reports (uchambuzi) ─────────────────────────────────
    Route::prefix('uchambuzi')->group(function () {
        Route::get('/graphs',      [ReportsApiController::class, 'graphs']);
        Route::get('/mwenendo',    [ReportsApiController::class, 'mwenendo']);
        Route::get('/kampuni',     [ReportsApiController::class, 'kampuni']);
        Route::get('/historia',    [ReportsApiController::class, 'historia']);
        Route::get('/app-users',   [ReportsApiController::class, 'appUsers']);
        // Company Registered — platform admin only (enforced in controller).
        Route::get('/companies',   [ReportsApiController::class, 'registeredCompanies']);
        Route::get('/wauzaji',     [ReportsApiController::class, 'wauzaji']);
        Route::get('/user-report', [ReportsApiController::class, 'userReport']);
        // Business report generator (Ripoti za Biashara) — same controller
        // and calculations as the web user.reports.generate endpoint.
        Route::post('/business-report', [UserReportController::class, 'generate']);
    });

    // ── Purchases (manunuzi) ────────────────────────────────
    Route::prefix('manunuzi')->group(function () {
        Route::get('/',        [PurchasesApiController::class, 'index']);
        Route::post('/',       [PurchasesApiController::class, 'store']);
        Route::post('/bulk-delete', [PurchasesApiController::class, 'bulkDestroy']);
        Route::get('/{id}',    [PurchasesApiController::class, 'show'])->whereNumber('id');
        Route::put('/{id}',    [PurchasesApiController::class, 'update'])->whereNumber('id');
        Route::delete('/{id}', [PurchasesApiController::class, 'destroy'])->whereNumber('id');
        Route::post('/{id}/payment', [PurchasesApiController::class, 'recordPayment'])->whereNumber('id');

        Route::get('/drafts',                [PurchasesApiController::class, 'listDrafts']);
        Route::post('/drafts',               [PurchasesApiController::class, 'saveDraft']);
        Route::post('/drafts/bulk-delete',   [PurchasesApiController::class, 'bulkDeleteDrafts']);
        Route::get('/drafts/{token}',        [PurchasesApiController::class, 'loadDraft']);
        Route::delete('/drafts/{token}',     [PurchasesApiController::class, 'deleteDraft']);
        Route::post('/drafts/{token}/finalize', [PurchasesApiController::class, 'finalizeDraft']);
    });

    // ── Mengineyo (mapato mengine + banking) ───────────────
    Route::prefix('mengineyo')->group(function () {
        Route::get('/',              [MengineyoController::class, 'index']);
        Route::post('/',             [MengineyoController::class, 'storeMengineyo']);
        Route::put('/{id}',          [MengineyoController::class, 'updateMengineyo'])->whereNumber('id');
        Route::delete('/{id}',       [MengineyoController::class, 'destroyMengineyo'])->whereNumber('id');
        Route::get('/banking',       [MengineyoController::class, 'index']);
        Route::post('/banking',      [MengineyoController::class, 'storeBanking']);
        Route::put('/banking/{id}',  [MengineyoController::class, 'updateBanking'])->whereNumber('id');
        Route::delete('/banking/{id}', [MengineyoController::class, 'destroyBanking'])->whereNumber('id');
    });

    // ── Uzalisha (production, boss only — mirrors web) ──────
    Route::prefix('uzalishaji')->group(function () {
        Route::get('/',              [UzalishajiController::class, 'index']);
        Route::post('/',             [UzalishajiController::class, 'store']);
        Route::get('/reports',       [UzalishajiController::class, 'reports']);
        Route::get('/{id}',          [UzalishajiController::class, 'show'])->whereNumber('id');
        Route::get('/{id}/summary',  [UzalishajiController::class, 'getSummary'])->whereNumber('id');
        Route::put('/{id}',          [UzalishajiController::class, 'update'])->whereNumber('id');
        Route::delete('/{id}',       [UzalishajiController::class, 'destroy'])->whereNumber('id');
        Route::post('/{id}/complete',  [UzalishajiController::class, 'complete'])->whereNumber('id');
        Route::post('/{id}/duplicate', [UzalishajiController::class, 'duplicate'])->whereNumber('id');
    });

    // ── Stock taking ────────────────────────────────────────
    Route::prefix('stocktake')->group(function () {
        Route::get('/',              [StockTakeController::class, 'index']);
        Route::post('/',             [StockTakeController::class, 'start']);
        Route::get('/{id}',          [StockTakeController::class, 'show'])->whereNumber('id');
        Route::get('/{id}/items',    [StockTakeController::class, 'items'])->whereNumber('id');
        Route::get('/{id}/counts',   [StockTakeController::class, 'counts'])->whereNumber('id');
        Route::post('/{id}/items/{itemId}/count', [StockTakeController::class, 'count'])->whereNumber('id')->whereNumber('itemId');
        Route::post('/{id}/sync',    [StockTakeController::class, 'sync'])->whereNumber('id');
        Route::post('/{id}/unmatched', [StockTakeController::class, 'storeUnmatched'])->whereNumber('id');
        Route::delete('/{id}/unmatched/{rowId}', [StockTakeController::class, 'destroyUnmatched'])->whereNumber('id')->whereNumber('rowId');
        Route::get('/{id}/report',   [StockTakeController::class, 'report'])->whereNumber('id');
        Route::post('/{id}/resolve', [StockTakeController::class, 'resolve'])->whereNumber('id');
        Route::post('/{id}/close',   [StockTakeController::class, 'close'])->whereNumber('id');
        Route::post('/{id}/apply-stock', [StockTakeController::class, 'applyStock'])->whereNumber('id');
        Route::post('/{id}/cancel',  [StockTakeController::class, 'cancel'])->whereNumber('id');
    });

    // ── Debts (madeni) ──────────────────────────────────────
    Route::prefix('madeni')->group(function () {
        Route::get('/',               [DebtsApiController::class, 'index']);
        Route::get('/repayments',     [DebtsApiController::class, 'repayments']);
        Route::get('/borrowers/{name}/debts', [DebtsApiController::class, 'borrowerDebts']);
        Route::get('/{id}',           [DebtsApiController::class, 'show'])->whereNumber('id');
        Route::post('/{id}/repay',    [DebtsApiController::class, 'repay'])->whereNumber('id');
    });
});