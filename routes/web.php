<?php

use App\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\MtejaController;
use App\Http\Controllers\MatumiziController;
use App\Http\Controllers\WafanyakaziController;
use App\Http\Controllers\MauzoController;
use App\Http\Controllers\MasaplayaController;
use App\Http\Controllers\BidhaaController;
use App\Http\Controllers\ManunuziController;
use App\Http\Controllers\MadeniController;
use App\Http\Controllers\UchambuziController;
use App\Http\Controllers\ShiftSessionController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\ReportController as MainReportController;
use App\Http\Controllers\UserReportController;
use App\Http\Controllers\AdminCompanyActivityController;
use App\Http\Controllers\Admin\CompanyActivityController;
use App\Http\Controllers\Admin\CompanyStatisticsController;
use App\Http\Controllers\UserDailyReportController;
use App\Http\Controllers\OrderController;
use App\Models\Bidhaa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\MengineyoController;
use Illuminate\Support\Facades\Mail;
use App\Http\Controllers\PublicShowcaseController;
use App\Http\Controllers\UzalishajiController;
use App\Http\Middleware\RegistrationSecurity;
   use App\Http\Controllers\StockTakeController;
   use App\Http\Controllers\ProductCleanupController;
   use App\Http\Middleware\BossOnly;

// =========================
// Public routes
// =========================
Route::get('/', [LandingController::class, 'index'])->name('landing');
Route::get('/download/mauzosheet-arm64.apk', [LandingController::class, 'downloadArm64Apk'])
    ->name('landing.download-arm64');

Route::get('/download/mauzosheet-arm32.apk', [LandingController::class, 'downloadArm32Apk'])
    ->name('landing.download-arm32');

Route::middleware([RegistrationSecurity::class])->group(function () {
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'registerPost'])->name('register.post');
});


Route::get('/login', [AuthController::class, 'showLogin'])->name('login')->middleware('guest');
Route::post('/login', [AuthController::class, 'loginPost'])->name('login.post');

Route::get('/verify-email/{token}', [AuthController::class, 'verifyEmail'])->name('verify.email');

// Forgot password – email input
Route::get('/forgot-password', [AuthController::class, 'showEmailForm'])
    ->middleware('guest')
    ->name('password.request');

// Send reset link to email
Route::post('/forgot-password', [AuthController::class, 'sendResetLink'])
    ->middleware('guest')
    ->name('password.email');

// Show reset password form (from email link)
Route::get('/reset-password/{token}', [AuthController::class, 'showResetForm'])
    ->middleware('guest')
    ->name('password.reset');

// Update password
Route::post('/reset-password', [AuthController::class, 'resetPassword'])
    ->middleware('guest')
    ->name('password.update');

// =========================
// Routes accessible by both guards (boss and employee)
// =========================
Route::middleware(['auth.any', 'branch.resolve'])->group(function () {
    
    // Auth & Profile routes
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/password/change', [PasswordController::class, 'showChangeForm'])->name('password.change');
    Route::post('/password/update', [PasswordController::class, 'update'])->name('password.update.auth');
    Route::get('/company/info', [ProfileController::class, 'companyInfo'])->name('company.info');
    Route::put('/company/update', [CompanyController::class, 'update'])->name('company.update');
    Route::get('/company/check-email', [CompanyController::class, 'checkEmail'])->name('company.check.email');
    // Delete logo route - Add this inside the auth.any middleware group
  // Session routes
    Route::get('/check-session', [AuthController::class, 'checkSession'])->name('check.session');
    Route::post('/cleanup-session', [AuthController::class, 'cleanupSession'])->name('cleanup.session');
    
    // =========================
    // API Routes (accessible by both guards)
    // =========================
    
    // Low Stock API Route
    Route::get('/api/low-stock-products', function(Request $request) {
        try {
            // Get user from either guard
            $user = null;
            if (Auth::check()) {
                $user = Auth::user();
            } elseif (Auth::guard('mfanyakazi')->check()) {
                $user = Auth::guard('mfanyakazi')->user();
            }
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized',
                    'count' => 0,
                    'products' => []
                ], 401);
            }
            
            // Get company ID from user
            $companyId = $user->company_id;
            
            // If no company ID, return empty response
            if (!$companyId) {
                return response()->json([
                    'success' => true,
                    'count' => 0,
                    'products' => []
                ]);
            }
            
            // Fetch low stock products (idadi <= 9)
            $products = Bidhaa::where('company_id', $companyId)
                ->where('idadi', '<=', 9)
                ->where('idadi', '>', 0) // Exclude zero stock
                ->orderBy('idadi', 'asc') // Lowest stock first
                ->get(['id', 'jina', 'aina', 'kipimo', 'idadi', 'bei_kuuza', 'barcode']);
            
            return response()->json([
                'success' => true,
                'count' => $products->count(),
                'products' => $products
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error fetching low stock products',
                'count' => 0,
                'products' => []
            ], 500);
        }
    })->name('api.low-stock-products');
    
    // Package info API route
    Route::get('/api/package-info', function() {
        $user = null;
        if (Auth::check()) {
            $user = Auth::user();
        } elseif (Auth::guard('mfanyakazi')->check()) {
            $user = Auth::guard('mfanyakazi')->user();
        }
        
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        
        $company = $user->company;
        
        $daysLeft = 0;
        $packageName = 'Free Trial';
        $endDate = 'N/A';
        
        if ($company) {
            $packageName = $company->package ?? 'Free Trial';
            
            if ($company->package_end) {
                $endDate = \Carbon\Carbon::parse($company->package_end)->format('d/m/Y');
                $daysLeft = now()->diffInDays(\Carbon\Carbon::parse($company->package_end), false);
                $daysLeft = max(0, ceil($daysLeft));
            }
        }
        
        return response()->json([
            'success' => true,
            'days_left' => $daysLeft,
            'package_name' => $packageName,
            'end_date' => $endDate
        ]);
    })->name('api.package.info');
    
    // Send package email notification API
    Route::post('/api/send-package-email', function(Request $request) {
        $user = null;
        if (Auth::check()) {
            $user = Auth::user();
        } elseif (Auth::guard('mfanyakazi')->check()) {
            $user = Auth::guard('mfanyakazi')->user();
        }
        
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        
        $company = $user->company;
        
        if (!$company) {
            return response()->json(['success' => false, 'message' => 'Company not found'], 404);
        }
        
        if (!$company->email) {
            return response()->json(['success' => false, 'message' => 'No email address found'], 400);
        }
        
        $daysLeft = $request->days_left;
        $packageName = $request->package_name;
        
        try {
            Mail::to($company->email)->send(
                new \App\Mail\PackageExpiryNotification($company, $daysLeft, $packageName)
            );
            
            // Update last notification time
            $company->last_package_notification_sent = now();
            $company->save();
            
            return response()->json([
                'success' => true,
                'message' => 'Email notification sent successfully'
            ]);
            
        } catch (\Exception $e) {
            Log::error('Failed to send package email: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to send email: ' . $e->getMessage()
            ], 500);
        }
    })->name('api.send.package.email');
    
// Wateja Routes (accessible by both)
// ================================
Route::get('/wateja', [MtejaController::class, 'index'])->name('wateja.index');
Route::post('/wateja', [MtejaController::class, 'store'])->name('wateja.store');
Route::put('/wateja/{mteja}', [MtejaController::class, 'update'])->name('wateja.update');
Route::delete('/wateja/{mteja}', [MtejaController::class, 'destroy'])->name('wateja.destroy');
Route::get('/wateja/ripoti', [MtejaController::class, 'ripoti'])->name('wateja.ripoti');
// Make sure this route is defined
Route::post('/wateja/generate-missing-codes', [MtejaController::class, 'generateMissingCodes'])->name('wateja.generate-missing-codes');
// SMS Routes - Make sure these are inside the auth.any group
Route::post('/send-sms', [MtejaController::class, 'sendSms'])->name('sms.send');
Route::get('/sms-logs', [MtejaController::class, 'getSmsLogs'])->name('sms.logs');
Route::get('/sms-stats', [MtejaController::class, 'getSmsStats'])->name('sms.stats');
Route::get('/sms-test', [MtejaController::class, 'testSmsConnection'])->name('sms.test');
    // ================================
    // Matumizi Routes (accessible by both)
    // ================================
    Route::resource('matumizi', MatumiziController::class)->except(['show']);
    Route::post('/matumizi/sajili-aina', [MatumiziController::class, 'sajiliAina'])->name('matumizi.sajili-aina');
    Route::delete('/matumizi/aina/{id}', [MatumiziController::class, 'destroyAina'])->name('matumizi.destroy-aina');
    Route::get('/matumizi/export-pdf', [MatumiziController::class, 'exportPDF'])->name('matumizi.export.pdf');
    Route::get('/matumizi/export-report-pdf', [MatumiziController::class, 'exportReportPDF'])->name('matumizi.export.report.pdf');
    Route::get('/matumizi/report-data', [MatumiziController::class, 'getReportData'])->name('matumizi.report-data');
// ================================
// Mauzo Routes (accessible by both)
// ================================
Route::get('/mauzo', [MauzoController::class, 'index'])->name('mauzo.index');
Route::post('/mauzo', [MauzoController::class, 'store'])->name('mauzo.store');
Route::delete('/mauzo/{id}', [MauzoController::class, 'destroy'])->name('mauzo.destroy');
Route::post('/mauzo/barcode', [MauzoController::class, 'storeBarcode'])->name('mauzo.store.barcode');
Route::post('/mauzo/kikapu', [MauzoController::class, 'storeKikapu'])->name('mauzo.store.kikapu');
Route::post('/mauzo/kikapu/loan', [MauzoController::class, 'storeKikapuLoan'])->name('mauzo.store.kikapu.loan');
Route::post('/mauzo/kopesha', [MauzoController::class, 'storeKikapuLoan'])->name('mauzo.store.kopesha');
Route::post('/mauzo/kopesha/barcode', [MauzoController::class, 'storeKikapuLoan'])->name('mauzo.store.kopesha.barcode');
Route::get('/mauzo/check-double-sale/{bidhaaId}', [MauzoController::class, 'checkDoubleSale'])->name('mauzo.check.double.sale');
Route::get('/mauzo/receipt-data/{receiptNo}', [MauzoController::class, 'getReceiptData'])->name('mauzo.receipt.data');
Route::post('/mauzo/filtered-sales', [MauzoController::class, 'getFilteredSales'])->name('mauzo.filtered');
Route::get('/mauzo/search-receipts', [MauzoController::class, 'searchReceipts'])->name('mauzo.search.receipts');
Route::get('/mauzo/receipt-print/{receiptNo}', [MauzoController::class, 'getReceiptForPrint'])->name('mauzo.receipt.print');
Route::get('/mauzo/thermal-receipt/{receiptNo}', [MauzoController::class, 'printThermalReceipt'])->name('mauzo.thermal.receipt');
Route::get('/mauzo/financial-data', [MauzoController::class, 'getFinancialData'])->name('mauzo.financial.data');
Route::get('/mauzo/product-by-barcode/{barcode}', [MauzoController::class, 'getProductByBarcode'])->name('mauzo.product.by.barcode');
Route::get('/mauzo/bidhaa-search', [MauzoController::class, 'searchBidhaa'])->name('mauzo.bidhaa.search');
Route::get('/mauzo/customers-search', [MauzoController::class, 'searchCustomers'])->name('mauzo.customers.search');
Route::post('/mauzo/update-stock', [MauzoController::class, 'updateStock'])->name('mauzo.update.stock');
Route::post('/send-receipt-sms-simple', [MauzoController::class, 'sendReceiptSmsSimple'])->name('send.receipt.sms.simple');
// ADD THIS ROUTE - Send receipt via SMS
Route::post('/send-receipt-sms', [MauzoController::class, 'sendReceiptSms'])->name('send.receipt.sms');
    
// Route for printing order thermal receipt
Route::get('/orders/{id}/print-thermal', function($id) {
    try {
        $order = \App\Models\Order::findOrFail($id);
        $company = \App\Models\Company::first(); // Adjust based on your company model
        
        return view('orders.thermal-receipt', compact('order', 'company'));
    } catch (\Exception $e) {
        abort(404, 'Order not found');
    }
})->name('orders.print-thermal');

// Add these inside the auth.any middleware group
Route::prefix('orders')->group(function () {
    Route::get('/', [OrderController::class, 'index'])->name('orders.index');
    Route::post('/', [OrderController::class, 'store'])->name('orders.store');
    Route::get('/placed', [OrderController::class, 'getPlacedOrders'])->name('orders.placed');
    Route::get('/stats', [OrderController::class, 'getStats'])->name('orders.stats');
    Route::get('/product/barcode/{barcode}', [OrderController::class, 'getProductByBarcode'])->name('orders.product.barcode');
    Route::get('/customers', [OrderController::class, 'searchCustomers'])->name('orders.customers');
    Route::get('/{id}', [OrderController::class, 'show'])->name('orders.show');
    Route::get('/{id}/invoice', [OrderController::class, 'generateInvoice'])->name('orders.invoice');
    Route::get('/{id}/share-whatsapp', [OrderController::class, 'shareWhatsApp'])->name('orders.share-whatsapp');
    Route::post('/{id}/status', [OrderController::class, 'updateStatus'])->name('orders.status');
    Route::delete('/{id}', [OrderController::class, 'destroy'])->name('orders.destroy');
});

// ================================
// Bidhaa Quick Update Routes
// ================================
Route::prefix('bidhaa')->group(function () {
    Route::get('/quick-update', [BidhaaController::class, 'quickUpdate'])
        ->name('bidhaa.quick-update');
    Route::get('/quick-update/search', [BidhaaController::class, 'searchQuickUpdate'])
        ->name('bidhaa.quick-update.search');
    Route::put('/quick-update/{id}', [BidhaaController::class, 'quickUpdateProduct'])
        ->name('bidhaa.quick-update.update');
    Route::get('/quick-update/recent', [BidhaaController::class, 'getRecentlyUpdated'])
        ->name('bidhaa.quick-update.recent');
});
// ================================
    // Bidhaa Routes (accessible by both)
    // ================================
    Route::get('/bidhaa', [BidhaaController::class, 'index'])->name('bidhaa.index');
    Route::post('/bidhaa', [BidhaaController::class, 'store'])->name('bidhaa.store');
    Route::put('/bidhaa/{id}', [BidhaaController::class, 'update'])->name('bidhaa.update');
    Route::delete('/bidhaa/{id}', [BidhaaController::class, 'destroy'])->name('bidhaa.destroy');
    Route::post('/bidhaa/{id}/archive', [BidhaaController::class, 'archive'])->name('bidhaa.archive');
    Route::get('/bidhaa/search', [BidhaaController::class, 'searchAll'])->name('bidhaa.search');
    Route::get('/bidhaa/{id}/edit-product', [BidhaaController::class, 'editProduct'])->name('bidhaa.edit-product');
    Route::post('/bidhaa/upload-excel', [BidhaaController::class, 'uploadExcel'])->name('bidhaa.uploadExcel');
    Route::get('/bidhaa/download-sample', [BidhaaController::class, 'downloadSample'])->name('bidhaa.downloadSample');
    Route::post('/bidhaa/barcode', [BidhaaController::class, 'storeBarcode'])->name('bidhaa.store.barcode');
    Route::get('/bidhaa/tafuta-barcode/{barcode}', [BidhaaController::class, 'tafutaBarcode'])->name('bidhaa.tafuta.barcode');
    Route::get('/bidhaa/taarifa', [BidhaaController::class, 'taarifa'])->name('bidhaa.taarifa');
    Route::get('/bidhaa/export-details/{id}', [BidhaaController::class, 'exportProductDetails'])->name('bidhaa.export-details');
    Route::get('/bidhaa/search-products', [BidhaaController::class, 'searchProducts'])->name('bidhaa.search-products');
    Route::delete('/bidhaa/{id}/delete-image', [BidhaaController::class, 'deleteImage'])->name('bidhaa.deleteImage');
    Route::get('/bidhaa/{id}/sales-summary', [BidhaaController::class, 'salesSummary'])->name('bidhaa.sales-summary');
    // Add this route with your other bidhaa routes

    // ================================
    // Madeni Routes (accessible by both)
    // ⚠️ FIX: previously these were accidentally nested inside a
    // `Route::prefix('bidhaa')` wrapper, which broke route('madeni.index').
    // Now they are top-level inside the auth.any group.
    // ================================
    Route::prefix('madeni')->group(function () {
        Route::get('/', [MadeniController::class, 'index'])->name('madeni.index');
        Route::post('/', [MadeniController::class, 'store'])->name('madeni.store');
        Route::get('/search', [MadeniController::class, 'search'])->name('madeni.search');
        Route::get('/borrower-debts', [MadeniController::class, 'borrowerDebts'])->name('madeni.borrower.debts');
        Route::post('/{madeni}/rejesha', [MadeniController::class, 'rejesha'])->name('madeni.rejesha');
        Route::put('/{madeni}', [MadeniController::class, 'update'])->name('madeni.update');
        Route::delete('/{madeni}', [MadeniController::class, 'destroy'])->name('madeni.destroy');
        Route::get('/export', [MadeniController::class, 'export'])->name('madeni.export');
        Route::get('/report/pdf', [MadeniController::class, 'reportPdf'])->name('madeni.report.pdf');
        Route::get('/report/excel', [MadeniController::class, 'reportExcel'])->name('madeni.report.excel');
    });
});


// =========================
// Boss only routes - Changed to auth.any to allow mkubwa employees
// =========================
Route::middleware(['auth.any', 'branch.resolve'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // ================================
    // Multi-branch management (matawi)
    // ================================
    Route::get('/matawi-yote', [BranchController::class, 'consolidated'])->name('matawi-yote');
    Route::get('/branches', [BranchController::class, 'index'])->name('branches.index');
    Route::post('/branches', [BranchController::class, 'store'])->name('branches.store');
    Route::post('/branches/switch', [BranchController::class, 'switchBranch'])->name('branches.switch');
    Route::post('/branches/{branch}/switch', [BranchController::class, 'switchBranch'])->name('branches.switch.id');
    Route::put('/branches/{branch}', [BranchController::class, 'update'])->name('branches.update');
    Route::patch('/branches/{branch}', [BranchController::class, 'update']);
    Route::post('/branches/{branch}/restore', [BranchController::class, 'restore'])->name('branches.restore');
    Route::post('/branches/{branch}/activate', [BranchController::class, 'activate'])->name('branches.activate');
    Route::post('/branches/{branch}/deactivate', [BranchController::class, 'deactivate'])->name('branches.deactivate');
    Route::delete('/branches/{branch}', [BranchController::class, 'destroy'])->name('branches.destroy');

    // Unganisha Biashara Zilizopo (web actions; approval also via email link)
    Route::post('/branches/merge-requests', [BranchController::class, 'storeMergeRequest'])->name('branches.merge.store');
    Route::post('/branches/merge-requests/{id}/cancel', [BranchController::class, 'cancelMergeRequest'])->name('branches.merge.cancel')->whereNumber('id');
    Route::post('/branches/merge-requests/{id}/confirm', [BranchController::class, 'confirmMergeRequest'])->name('branches.merge.confirm')->whereNumber('id');
    Route::post('/branches/merge-requests/{id}/approve', [BranchController::class, 'approveMergeRequest'])->name('branches.merge.approve')->whereNumber('id');
    Route::post('/branches/merge-requests/{id}/reject', [BranchController::class, 'rejectMergeRequest'])->name('branches.merge.reject')->whereNumber('id');

    // Habari / Matangazo posted by admin (profile dropdown link)
    Route::get('/habari', [\App\Http\Controllers\AdvertisementController::class, 'index'])->name('advertisements.index');
    Route::post('/habari/{id}/seen', [\App\Http\Controllers\AdvertisementController::class, 'seen'])->name('advertisements.seen')->whereNumber('id');
    Route::get('/uchambuzi', [UchambuziController::class, 'index'])->name('uchambuzi.index');
    Route::get('/uchambuzi/mwenendo', [UchambuziController::class, 'mwenendoRange'])->name('uchambuzi.mwenendo.range');
    Route::get('/uchambuzi/all-activities', [App\Http\Controllers\UchambuziController::class, 'getAllActivities'])->name('uchambuzi.all-activities');

    // ================================
    // Shift sessions (start / close / reports)
    // ================================
    Route::prefix('shift')->name('shift.')->group(function () {
        Route::get('/current', [ShiftSessionController::class, 'current'])->name('current');
        Route::post('/start', [ShiftSessionController::class, 'start'])->name('start');
        Route::post('/close', [ShiftSessionController::class, 'close'])->name('close');
        Route::get('/sessions', [ShiftSessionController::class, 'index'])->name('sessions');
        Route::get('/yangu', [ShiftSessionController::class, 'mine'])->name('mine');
        Route::get('/{shiftSession}/report', [ShiftSessionController::class, 'report'])->name('report');
        Route::post('/{shiftSession}/send-report', [ShiftSessionController::class, 'sendReport'])->name('send.report');
    });
    // ================================
Route::get('/manunuzi/drafts', [ManunuziController::class, 'listDrafts'])->name('manunuzi.draft.list');
Route::delete('/manunuzi/draft/bulk-delete', [ManunuziController::class, 'bulkDeleteDrafts'])->name('manunuzi.draft.bulkDelete');
Route::post('/manunuzi/draft/save', [ManunuziController::class, 'saveDraft'])->name('manunuzi.draft.save');
Route::put('/manunuzi/draft/{draftToken}/update', [ManunuziController::class, 'updateDraft'])->name('manunuzi.draft.update');
Route::get('/manunuzi/draft/{draftToken}/load', [ManunuziController::class, 'loadDraft'])->name('manunuzi.draft.load');
Route::delete('/manunuzi/draft/{draftToken}/delete', [ManunuziController::class, 'deleteDraft'])->name('manunuzi.draft.delete');
Route::post('/manunuzi/draft/{draftToken}/finalize', [ManunuziController::class, 'finalizeDraft'])->name('manunuzi.draft.finalize');

    // Manunuzi routes
    Route::get('/manunuzi', [ManunuziController::class, 'index'])->name('manunuzi.index');
    Route::post('/manunuzi', [ManunuziController::class, 'store'])->name('manunuzi.store');
    Route::put('/manunuzi/{manunuzi}', [ManunuziController::class, 'update'])->name('manunuzi.update');
    Route::delete('/manunuzi/bulk-delete', [ManunuziController::class, 'bulkDestroy'])->name('manunuzi.bulkDelete');
    Route::delete('/manunuzi/{manunuzi}', [ManunuziController::class, 'destroy'])->name('manunuzi.destroy');

    // ================================
    // RISITI ROUTES (new)
    // ⚠️ FIX: replaced the duplicate Route::resource('manunuzi') block
    // at the bottom of the file that conflicted with the routes above.
    // ================================
    Route::get('/manunuzi/{manunuzi}/risiti', [ManunuziController::class, 'showRisiti'])
        ->name('manunuzi.risiti');
    Route::get('/manunuzi/{manunuzi}/risiti/pdf', [ManunuziController::class, 'printRisiti'])
        ->name('manunuzi.risiti.pdf');
    Route::post('/manunuzi/{manunuzi}/payment', [ManunuziController::class, 'recordPayment'])
        ->name('manunuzi.payment');
    // ⚠️ FIX: renamed from /madeni to /manunuzi-madeni to avoid URL clash with MadeniController@index
    Route::get('/manunuzi-madeni', [ManunuziController::class, 'madeni'])
        ->name('manunuzi.madeni');
        // Add this inside the auth.any group, near your other manunuzi routes:
    Route::get('/manunuzi-risiti-register', [ManunuziController::class, 'risitiRegister'])->name('manunuzi.risiti.register');
    // Wafanyakazi routes
  // In your routes/web.php, inside the auth.any group, replace the salary routes with:

// Wafanyakazi routes - FIXED with proper prefixes
Route::get('/wafanyakazi', [WafanyakaziController::class, 'index'])->name('wafanyakazi.index');
Route::post('/wafanyakazi', [WafanyakaziController::class, 'store'])->name('wafanyakazi.store');
Route::get('/wafanyakazi/{id}/edit', [WafanyakaziController::class, 'edit'])->name('wafanyakazi.edit');
Route::put('/wafanyakazi/{id}', [WafanyakaziController::class, 'update'])->name('wafanyakazi.update');
Route::delete('/wafanyakazi/{id}', [WafanyakaziController::class, 'destroy'])->name('wafanyakazi.destroy');
Route::get('/wafanyakazi/export-pdf', [WafanyakaziController::class, 'exportPdf'])->name('wafanyakazi.export.pdf');

// Salary Management Routes - FIXED with /wafanyakazi prefix
Route::get('/wafanyakazi/{id}/salary-details', [WafanyakaziController::class, 'getSalaryDetails'])->name('wafanyakazi.salary.details');
Route::post('/wafanyakazi/{id}/update-salary', [WafanyakaziController::class, 'updateSalary'])->name('wafanyakazi.salary.update');
Route::post('/wafanyakazi/{id}/add-deduction', [WafanyakaziController::class, 'addDeduction'])->name('wafanyakazi.deduction.add');
Route::post('/wafanyakazi/deduction/{id}/approve', [WafanyakaziController::class, 'approveDeduction'])->name('wafanyakazi.deduction.approve');
Route::post('/wafanyakazi/deduction/{id}/reject', [WafanyakaziController::class, 'rejectDeduction'])->name('wafanyakazi.deduction.reject');
Route::post('/wafanyakazi/{id}/toggle-counter', [WafanyakaziController::class, 'toggleCounterAccess'])->name('wafanyakazi.toggle.counter');
Route::get('/wafanyakazi/{id}/performance', [WafanyakaziController::class, 'getPerformanceSummary'])->name('wafanyakazi.performance');

// Wafanyakazi routes
Route::get('/wafanyakazi/{id}/order-summary', [WafanyakaziController::class, 'getEmployeeOrderSummary'])->name('wafanyakazi.order.summary');
Route::post('/wafanyakazi/deduction-from-order', [WafanyakaziController::class, 'addDeductionFromOrder'])->name('wafanyakazi.deduction.from.order');
    // Masaplaya routes
    Route::get('/masaplaya', [MasaplayaController::class, 'index'])->name('masaplaya.index');
    Route::post('/masaplaya', [MasaplayaController::class, 'store'])->name('masaplaya.store');
    Route::put('/masaplaya/{masaplaya}', [MasaplayaController::class, 'update'])->name('masaplaya.update');
    Route::delete('/masaplaya/{masaplaya}', [MasaplayaController::class, 'destroy'])->name('masaplaya.destroy');
    
    // Reports routes
    Route::prefix('reports')->group(function () {
        Route::get('/select', [UserReportController::class, 'select'])->name('user.reports.select');
        Route::post('/generate', [UserReportController::class, 'generate'])->name('user.reports.generate');
        Route::post('/download', [UserReportController::class, 'download'])->name('user.reports.download');
    });
          // Daily Reports Routes
    Route::get('/daily-reports', [UserDailyReportController::class, 'index'])->name('daily_reports.index');
    Route::post('/daily-reports/generate', [UserDailyReportController::class, 'generate'])->name('daily_reports.generate');
    Route::post('/daily-reports/download', [UserDailyReportController::class, 'download'])->name('daily_reports.download');
     // Add this inside the auth.any middleware group
Route::post('/uchambuzi/user-report', [UchambuziController::class, 'getUserReport'])->name('uchambuzi.user.report');

// ================================
// Stock Taking (Boss + "mkubwa" employees)
// ================================
Route::prefix('stock-take')->name('stocktake.')->group(function () {
    Route::get('/', [StockTakeController::class, 'index'])->name('index');
    Route::post('/start', [StockTakeController::class, 'start'])->name('start');

    Route::get('/{id}', [StockTakeController::class, 'show'])->whereNumber('id')->name('show');
    Route::get('/{id}/items', [StockTakeController::class, 'items'])->whereNumber('id')->name('items');
    Route::get('/{id}/counts', [StockTakeController::class, 'counts'])->whereNumber('id')->name('counts');
    Route::post('/{id}/items/{itemId}/count', [StockTakeController::class, 'count'])->whereNumber(['id', 'itemId'])->name('count');
    Route::post('/{id}/sync', [StockTakeController::class, 'sync'])->whereNumber('id')->name('sync');

    Route::post('/{id}/unmatched', [StockTakeController::class, 'storeUnmatched'])->whereNumber('id')->name('unmatched.store');
    Route::delete('/{id}/unmatched/{rowId}', [StockTakeController::class, 'destroyUnmatched'])->whereNumber(['id', 'rowId'])->name('unmatched.destroy');

    Route::get('/{id}/report', [StockTakeController::class, 'report'])->whereNumber('id')->name('report');
    Route::post('/{id}/resolve', [StockTakeController::class, 'resolve'])->whereNumber('id')->name('resolve');
    Route::post('/{id}/close', [StockTakeController::class, 'close'])->whereNumber('id')->name('close');
    Route::post('/{id}/apply-stock', [StockTakeController::class, 'applyStock'])->whereNumber('id')->name('apply-stock');
    Route::post('/{id}/cancel', [StockTakeController::class, 'cancel'])->whereNumber('id')->name('cancel');

    Route::get('/{id}/compare/{with?}', [StockTakeController::class, 'compare'])->whereNumber(['id', 'with'])->name('compare');
});

// ================================
// Product Cleanup (BOSS ONLY - web guard + server-side password)
// ================================
Route::prefix('product-cleanup')->name('cleanup.')->middleware([BossOnly::class])->group(function () {
    Route::get('/', [ProductCleanupController::class, 'index'])->name('index');
    Route::post('/unlock', [ProductCleanupController::class, 'unlock'])->middleware('throttle:10,1')->name('unlock');
    Route::post('/lock', [ProductCleanupController::class, 'lock'])->name('lock');
    Route::get('/data', [ProductCleanupController::class, 'data'])->name('data');
    Route::post('/preview', [ProductCleanupController::class, 'preview'])->name('preview');
    Route::post('/execute', [ProductCleanupController::class, 'execute'])->middleware('throttle:10,1')->name('execute');
    Route::post('/restore', [ProductCleanupController::class, 'restore'])->name('restore');
    Route::get('/log', [ProductCleanupController::class, 'log'])->name('log');
});
});
// =========================
// Admin routes
// =========================
Route::middleware(['auth', 'role:admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {

        Route::get('/dashboard', [AdminController::class, 'dashboard'])->name('dashboard');

        // Companies
        Route::get('/makampuni', [AdminController::class, 'makampuni'])->name('makampuni');

        // Company Statistics
        Route::get('/company-statistics', [App\Http\Controllers\Admin\CompanyStatisticsController::class, 'index'])
            ->name('company-statistics');

        // Unganisha Biashara Zilizopo — admin approval of merge requests
        Route::get('/merge-requests', [\App\Http\Controllers\Admin\MergeRequestController::class, 'index'])->name('merge-requests.index');
        Route::post('/merge-requests/{id}/approve', [\App\Http\Controllers\Admin\MergeRequestController::class, 'approve'])->name('merge-requests.approve')->whereNumber('id');
        Route::post('/merge-requests/{id}/reject', [\App\Http\Controllers\Admin\MergeRequestController::class, 'reject'])->name('merge-requests.reject')->whereNumber('id');
        Route::post('/merge-requests/{id}/confirm', [\App\Http\Controllers\Admin\MergeRequestController::class, 'confirm'])->name('merge-requests.confirm')->whereNumber('id');
        Route::post('/merge-requests/{id}/cancel', [\App\Http\Controllers\Admin\MergeRequestController::class, 'cancel'])->name('merge-requests.cancel')->whereNumber('id');

        // Matangazo / Habari (advertisements posted by admin)
        Route::resource('advertisements', \App\Http\Controllers\Admin\AdvertisementController::class)
            ->only(['index', 'create', 'store', 'edit', 'update', 'destroy']);

        // ADD THIS API ROUTE HERE - After company-statistics, before reports group
        Route::get('/api/companies-data', function() {
            $companies = App\Models\Company::orderBy('created_at', 'desc')
                ->get(['id', 'company_name', 'owner_name', 'phone', 'email', 'business_type', 'hear_about_us', 'created_at', 'is_verified']);
            
            return response()->json(['companies' => $companies]);
        })->name('api.companies-data');

        // Reports - ALL in ONE group
        Route::prefix('reports')->group(function () {
            // Existing report routes
            Route::get('/', [MainReportController::class, 'index'])->name('reports');
            Route::get('/generate', [MainReportController::class, 'generate'])->name('reports.generate');
            Route::get('/export', [MainReportController::class, 'export'])->name('reports.export');
            Route::get('/download/{format}', [MainReportController::class, 'downloadCompaniesReport'])
                ->name('reports.download');
            Route::get('/download-companies', [MainReportController::class, 'downloadCompaniesReport'])
                ->name('reports.download-companies');

            Route::get('/company-activity', [\App\Http\Controllers\Admin\CompanyActivityController::class, 'index'])
                ->name('reports.company-activity');
            
            Route::get('/company-activity/{id}/details', [\App\Http\Controllers\Admin\CompanyActivityController::class, 'getCompanyDetails'])
                ->name('reports.company-activity.details');
                Route::post('/company/{id}/comment', [AdminController::class, 'addComment'])
    ->name('addComment');

Route::delete('/comment/{id}', [AdminController::class, 'deleteComment'])
    ->name('deleteComment');
        });
        // Change Password
        Route::get('/change-password', [AdminController::class, 'showChangePassword'])->name('password.show');
        Route::post('/change-password', [AdminController::class, 'updatePassword'])
            ->name('admin.password.update');
        
        // User & Company actions
        Route::post('/approve-user/{id}', [AdminController::class, 'approveUser'])->name('approveUser');
        Route::post('/company/{id}/verify', [AdminController::class, 'verifyCompany'])->name('verifyCompany');
        Route::delete('/company/{id}', [AdminController::class, 'destroyCompany'])->name('destroyCompany');
        Route::post('/companies/{id}/set-package', [AdminController::class, 'setPackageTime'])->name('setPackageTime');
        
        // Admin Payment Routes
        Route::resource('payments', App\Http\Controllers\Admin\PaymentController::class)
            ->only(['index', 'show']);
        Route::get('/company/{id}', [CompanyController::class, 'show'])->name('company.show');
        Route::post('/payments/{id}/verify', [App\Http\Controllers\Admin\PaymentController::class, 'verifyPayment'])
            ->name('payments.verify');
        Route::get('/payments/export', [App\Http\Controllers\Admin\PaymentController::class, 'export'])
            ->name('payments.export');

                    Route::prefix('sms')->name('sms.')->group(function () {
            Route::get('/', [App\Http\Controllers\Admin\AdminSmsController::class, 'index'])->name('dashboard');
            Route::get('/logs', [App\Http\Controllers\Admin\AdminSmsController::class, 'allLogs'])->name('logs');
            Route::get('/stats', [App\Http\Controllers\Admin\AdminSmsController::class, 'stats'])->name('stats');
            
            // Send to specific company
            Route::get('/company/{company}/send', [App\Http\Controllers\Admin\AdminSmsController::class, 'sendToCompanyForm'])->name('send-to-company');
            Route::post('/company/{company}/send', [App\Http\Controllers\Admin\AdminSmsController::class, 'sendToCompany'])->name('send-to-company.post');
            
            // Company SMS report
            Route::get('/company/{company}/report', [App\Http\Controllers\Admin\AdminSmsController::class, 'companyReport'])->name('company-report');
            Route::get('/company/{company}/export', [App\Http\Controllers\Admin\AdminSmsController::class, 'exportCompanyReport'])->name('company-report.export');
            
            // Bulk SMS
            Route::get('/bulk', [App\Http\Controllers\Admin\AdminSmsController::class, 'sendBulkForm'])->name('bulk');
            Route::post('/bulk', [App\Http\Controllers\Admin\AdminSmsController::class, 'sendBulk'])->name('bulk.post');
        });

    });

// =========================
// API route for admin notifications
// =========================
Route::middleware(['auth', 'role:admin'])->group(function () {
    // API for new companies notification
    Route::get('/api/admin/new-companies', function() {
        // Get companies registered in the last 7 days
        $newCompanies = \App\Models\Company::with('user')
            ->where('created_at', '>=', now()->subDays(7))
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get([
                'id', 
                'company_name', 
                'owner_name', 
                'phone', 
                'email', 
                'is_verified',
                'is_user_approved',
                'package',
                'package_start',
                'package_end',
                'created_at'
            ]);
        
        return response()->json([
            'success' => true,
            'count' => $newCompanies->count(),
            'companies' => $newCompanies
        ]);
    })->name('api.admin.new-companies');
});

// Payment routes (protected by auth) - Allow access even if package not expired
Route::middleware(['auth'])->group(function () {
    // Package selection - Always accessible for renewal
    Route::get('/package-selection', [App\Http\Controllers\PaymentController::class, 'showPackageSelection'])
        ->name('payment.package.selection');
    
    Route::match(['get', 'post'], '/payment/form', [App\Http\Controllers\PaymentController::class, 'showPaymentForm'])
        ->name('payment.form');
    
    Route::post('/payment/process', [App\Http\Controllers\PaymentController::class, 'processPayment'])
        ->name('payment.process');
    
    Route::get('/payment/success/{reference}', [App\Http\Controllers\PaymentController::class, 'paymentSuccess'])
        ->name('payment.success');
    
    Route::get('/payment/failed', [App\Http\Controllers\PaymentController::class, 'paymentFailed'])
        ->name('payment.failed');
    
    Route::get('/payment/status/{reference}', [App\Http\Controllers\PaymentController::class, 'paymentStatus'])
        ->name('payment.status');
    
    Route::get('/payment/retry/{id}', [App\Http\Controllers\PaymentController::class, 'retryPayment'])
        ->name('payment.retry');
});

Route::get('/madeni/{id}/repayments', function($id) {
    $debt = App\Models\Madeni::with('marejeshos')->findOrFail($id);
    return response()->json([
        'success' => true,
        'repayments' => $debt->marejeshos,
        'bidhaa' => $debt->bidhaa->jina ?? 'Bidhaa',
        'total' => number_format($debt->jumla, 2) . ' Tsh'
    ]);
})->name('madeni.repayments');
// =========================
// Debug route
// =========================
Route::get('/debug-payment-flow', function() {
    $user = Auth::user();
    if (!$user) {
        return redirect()->route('login');
    }
    
    // Log the referer
    Log::info('Debug payment flow accessed', [
        'url' => url()->previous(),
        'referer' => request()->headers->get('referer'),
        'user_id' => $user->id,
        'company_id' => $user->company_id
    ]);
    
    return response()->json([
        'message' => 'Debug endpoint',
        'previous_url' => url()->previous(),
        'referer' => request()->headers->get('referer'),
        'user' => $user->only(['id', 'name', 'email', 'role']),
        'company' => $user->company ? $user->company->only(['id', 'company_name', 'package_end']) : null,
        'session' => session()->all()
    ]);
})->name('debug.payment.flow');


// =========================
// Unganisha Biashara — email approval link (public landing, auth to respond)
// =========================
Route::get('/merge/{token}', [BranchController::class, 'mergeLanding'])->name('merge.landing');
Route::post('/merge/{token}/approve', [BranchController::class, 'mergeApproveByToken'])->middleware('auth')->name('merge.approve.token');
Route::post('/merge/{token}/reject', [BranchController::class, 'mergeRejectByToken'])->middleware('auth')->name('merge.reject.token');

// =========================
// PesaPal callbacks (public - no auth)
// =========================
Route::get('/pesapal/callback', [App\Http\Controllers\PaymentController::class, 'callback'])
    ->name('pesapal.callback');

Route::post('/pesapal/ipn', [App\Http\Controllers\PaymentController::class, 'ipn'])
    ->name('pesapal.ipn');

Route::get('/pesapal/ipn', [App\Http\Controllers\PaymentController::class, 'ipn']);


// Mengineyo Routes (Single Controller)
Route::prefix('mengineyo')->name('mengineyo.')->middleware(['auth.any', 'branch.resolve'])->group(function () {
    Route::get('/', [MengineyoController::class, 'index'])->name('index');
    
    // Mengineyo (Other Income) Routes
    Route::post('/store', [MengineyoController::class, 'storeMengineyo'])->name('store.mapato');
    Route::put('/update/{id}', [MengineyoController::class, 'updateMengineyo'])->name('update.mapato');
    Route::delete('/delete/{id}', [MengineyoController::class, 'destroyMengineyo'])->name('delete.mapato');
    Route::get('/export-pdf', [MengineyoController::class, 'exportMengineyoPDF'])->name('export.mapato.pdf');
    
    // Banking Routes
    Route::post('/banking/store', [MengineyoController::class, 'storeBanking'])->name('store.banking');
    Route::put('/banking/update/{id}', [MengineyoController::class, 'updateBanking'])->name('update.banking');
    Route::delete('/banking/delete/{id}', [MengineyoController::class, 'destroyBanking'])->name('delete.banking');
    Route::get('/banking/export-pdf', [MengineyoController::class, 'exportBankingPDF'])->name('export.banking.pdf');
});


// Public showcase routes - single template for all companies
Route::prefix('shop')->group(function () {
    // ===== CUSTOMER AUTH ROUTES =====
    
    // Customer code validation
    Route::get('/customer/validate/{companyId}', [PublicShowcaseController::class, 'validateCustomer'])
        ->name('customer.validate');
    
    // Customer logout
    Route::post('/customer/logout/{companyId}', [PublicShowcaseController::class, 'logoutCustomer'])
        ->name('customer.logout');
    
    // ===== SHOWCASE ROUTES =====
    
    // Main showcase page - accessible via /shop/{companyId} or /shop/{companyName}
    Route::get('/{identifier}', [PublicShowcaseController::class, 'show'])
        ->name('public.showcase');
    
    // Customer orders page (view) - MUST BE AFTER main showcase route
    Route::get('/{identifier}/orders', [PublicShowcaseController::class, 'customerOrders'])
        ->name('customer.orders');
    
    // Get customer orders via AJAX (for live updates) - FIXED URL
    Route::get('/{companyId}/orders-json', [PublicShowcaseController::class, 'getCustomerOrdersJson'])
        ->name('customer.orders.json');
    
    // Search products via AJAX
    Route::get('/{companyId}/search', [PublicShowcaseController::class, 'searchProducts'])
        ->name('public.search');
    
    // Place order
    Route::post('/{companyId}/order', [PublicShowcaseController::class, 'placeOrder'])
        ->name('public.order.place');
    
    // Check order status
    Route::get('/{companyId}/order-status', [PublicShowcaseController::class, 'getOrderStatus'])
        ->name('public.order.status');
    
    // Generate QR code for company
    Route::get('/{companyId}/qr', [PublicShowcaseController::class, 'generateQR'])
        ->name('public.qr');
});

// Customer code lookup by phone
Route::get('/shop/customer/find-code/{companyId}', [PublicShowcaseController::class, 'findCustomerByPhone'])
    ->name('customer.find.code');

Route::delete('/company/logo', [CompanyController::class, 'deleteLogo'])->name('company.logo.delete');


Route::middleware(['auth'])->group(function () {
    Route::prefix('uzalishaji')->name('uzalishaji.')->group(function () {
        Route::get('/', [UzalishajiController::class, 'index'])->name('index');
        Route::post('/', [UzalishajiController::class, 'store'])->name('store');
        Route::put('/{id}', [UzalishajiController::class, 'update'])->name('update');
        Route::delete('/{id}', [UzalishajiController::class, 'destroy'])->name('destroy');
        Route::post('/{id}/complete', [UzalishajiController::class, 'complete'])->name('complete');
        Route::post('/{id}/duplicate', [UzalishajiController::class, 'duplicate'])->name('duplicate');
        Route::get('/{id}/summary', [UzalishajiController::class, 'getSummary'])->name('summary');
        Route::get('/reports', [UzalishajiController::class, 'reports'])->name('reports');
    });
});