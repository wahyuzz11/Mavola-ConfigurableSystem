<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ConfigurationController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DebtHistoryController;
use App\Http\Controllers\JournalEntryController;
use App\Http\Controllers\ProductBatchController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\UserController;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
| Structure:
|   1. Guest routes (login)
|   2. Everything else requires login ("auth")
|   3. Inside auth, each module is protected by an ability ("can:...")
|      defined in AuthServiceProvider from config/permission.php.
|      The owner role passes every ability (Gate::before).
|
| ORDER MATTERS: custom routes such as /sales/customers must stay ABOVE the
| matching Route::resource, otherwise "sales/{sale}" would swallow them.
*/

// ─────────────────────────── 1. Guests ───────────────────────────

Route::redirect('/', '/home')->name('home');

Route::middleware('guest')->group(function () {
    Route::view('/login', 'auth.login')->name('login');
    Route::post('/login', [UserController::class, 'login']);
});

// ───────────────────── 2. Logged-in users (any role) ─────────────────────

Route::middleware('auth')->group(function () {

    Route::post('/logout', [UserController::class, 'logout'])->name('logout');

    Route::get('/configuration/check-batch-status', [ConfigurationController::class, 'checkBatchStatus'])
        ->name('configuration.checkBatchStatus');

    // Dashboard (visible to every role).
    // TODO: move this closure into HomeController. Closures block `php artisan route:cache`.
    // TODO: consider hiding revenue / COGS / profit for roles that should not see them.
    Route::get('/home', function (Request $request) {
        // Hitung total penjualan
        $totalSales = DB::table('sale_details')->whereNull('deleted_at')->sum('subtotal');
        // Hitung total pembelian
        $totalPurchases = DB::table('purchase_details')->whereNull('deleted_at')->sum('subtotal');
        // Jumlah transaksi
        $totalSalesTransactions = DB::table('sales')->whereNull('deleted_at')->count();
        $totalPurchaseTransactions = DB::table('purchases')->whereNull('deleted_at')->count();
        // Ambil setting inventory


        $expirySettings = ConfigurationController::getOneConfigMethod('expired_date_settings');
        $expiringSoonBatch = DB::table('product_batchs')
            ->join('products', 'products.id', '=', 'product_batchs.products_id')
            ->select(
                'product_batchs.*',
                'products.product_name as product_name'
            )
            ->where('product_batchs.empty_status', 0)
            ->whereNull('product_batchs.deleted_at')
            ->whereDate('product_batchs.expired_date', '>=', now()->toDateString())
            ->whereDate('product_batchs.expired_date', '<=', now()->addDays(7)->toDateString())
            ->orderBy('product_batchs.expired_date', 'asc')
            ->get();

        $expiringBatchCount = $expiringSoonBatch->count();

        // ================= FILTER PERIODE (untuk perhitungan dari jurnal) =================
        $period = $request->input('period', 'month'); // today | week | month | custom
        $startDateInput = $request->input('start_date');
        $endDateInput = $request->input('end_date');

        switch ($period) {
            case 'today':
                $start = Carbon::today();
                $end   = Carbon::today()->endOfDay();
                break;

            case 'week':
                $start = Carbon::now()->startOfWeek(Carbon::SUNDAY);
                $end   = Carbon::now()->endOfWeek(Carbon::SATURDAY)->endOfDay();
                break;

            case 'custom':
                $start = Carbon::parse($startDateInput)->startOfDay();
                $end   = Carbon::parse($endDateInput)->endOfDay();
                break;

            case 'month':
            default:
                $start = Carbon::now()->startOfMonth();
                $end   = Carbon::now()->endOfMonth()->endOfDay();
                break;
        }

        $profit = null;
        $revenue = 0;
        $cogs = 0;
        $grossProfit = 0;

        // ===== METODE BARU: dari Jurnal (Revenue, HPP, Laba Kotor saja) =====
        $accountBalances = DB::table('journal_entries_details as jed')
            ->join('journal_entries as je', 'je.id', '=', 'jed.journal_entries_id')
            ->join('accounts as a', 'a.id', '=', 'jed.accounts_id')
            ->whereNull('jed.deleted_at')
            ->whereNull('je.deleted_at')
            ->whereBetween('je.created_at', [$start, $end])
            ->whereIn('a.code', ['4101', '5101']) // Penjualan, HPP
            ->select(
                'a.code',
                DB::raw('SUM(jed.debit) as total_debit'),
                DB::raw('SUM(jed.credit) as total_credit')
            )
            ->groupBy('a.code')
            ->get()
            ->keyBy('code');

        // Penjualan (4101) - saldo normal KREDIT
        $revenue = isset($accountBalances['4101'])
            ? $accountBalances['4101']->total_credit - $accountBalances['4101']->total_debit
            : 0;

        // HPP (5101) - saldo normal DEBIT
        $cogs = isset($accountBalances['5101'])
            ? $accountBalances['5101']->total_debit - $accountBalances['5101']->total_credit
            : 0;

        $grossProfit = $revenue - $cogs;
        $profit = $grossProfit;


        // Kirim semua data ke blade
        return view('home.index', [
            'user' => Auth::user(),
            'employee' => Auth::user()->employee,
            'totalSales' => $totalSales,
            'totalPurchases' => $totalPurchases,
            'totalSalesTransactions' => $totalSalesTransactions,
            'totalPurchaseTransactions' => $totalPurchaseTransactions,
            'expiringSoonBatch' => $expiringSoonBatch,
            'expiringBatchCount' => $expiringBatchCount,
            'profit' => $profit,
            'revenue' => $revenue,
            'expirySettings' => $expirySettings,
            'cogs' => $cogs,
            'grossProfit' => $grossProfit,
            'period' => $period,
            'start' => $start,
            'end' => $end,
        ]);
    })->name('home.index');

    // ─────────────── Sales + customers  (manage-sales) ───────────────
    Route::middleware('can:manage-sales')->group(function () {
        Route::get('/sales/customers/query', [CustomerController::class, 'findCustomer'])->name('findCustomer');
        Route::get('/sales/customers', [CustomerController::class, 'index'])->name('sales.customers');
        Route::post('/sales/customers/store', [CustomerController::class, 'store'])->name('customers.store');
        Route::get('/sales/query', [SaleController::class, 'query'])->name('sales.query');
        Route::post('/sales/store-ajax', [SaleController::class, 'storeAjax'])->name('sales.storeAjax');

        Route::resource('sales', SaleController::class)->only(['index', 'create', 'show']);
    });

    // ──────── Purchases + suppliers + debts  (manage-purchases) ────────
    Route::middleware('can:manage-purchases')->group(function () {
        Route::get('/purchases/query', [PurchaseController::class, 'productQuery'])->name('purchases.query');
        Route::get('/purchases/suppliers', [SupplierController::class, 'index'])->name('purchases.suppliers');
        Route::post('/purchases/suppliers/store', [SupplierController::class, 'store'])->name('suppliers.store');
        Route::post('/purchases/store-ajax', [PurchaseController::class, 'storeAjax'])->name('purchases.storeAjax');
        Route::post('/purchases/{purchase}/receive', [PurchaseController::class, 'confirmReceipt'])->name('purchases.receive');
        Route::get('/api/suppliers', [SupplierController::class, 'findSupplier'])->name('findSupplier');

        Route::resource('purchases', PurchaseController::class)->only(['index', 'create', 'show']);

        // Debts. The old POST /purchase/{debt}/debtDetail route was removed: it shared the
        // name "debts.show" with the resource route below, and the views link to the GET page.
        Route::get('/debts/check-pending', [DebtHistoryController::class, 'checkPendingDebts'])->name('debts.check-pending');
        Route::post('/debts/{debt}/mark-paid', [DebtHistoryController::class, 'markAsPaid'])->name('debts.mark-paid');
        Route::resource('debts', DebtHistoryController::class)->only(['index', 'show']);
    });

    // ───────── Products, categories, batches  (manage-products) ─────────
    Route::middleware('can:manage-products')->group(function () {
        Route::get('/products/category', [CategoryController::class, 'index'])->name('products.category');
        Route::post('/products/category/store', [CategoryController::class, 'store'])->name('category.store');

        Route::patch('/product-batches/{productBatch}/expired-date', [ProductBatchController::class, 'updateExpiredDate'])
            ->name('productBatches.updateExpiredDate');

        // The views use products.store / update / destroy, so these must stay registered
        // (edit is left out: ProductController::edit() is an empty stub).
        Route::resource('products', ProductController::class)
            ->only(['index', 'create', 'store', 'show', 'update', 'destroy']);

        // Only batches.show is used (products/index.blade.php).
        Route::resource('batches', ProductBatchController::class)->only(['show']);
    });

    // ─────────────── Accounting  (manage-accounting) ───────────────
    Route::middleware('can:manage-accounting')->group(function () {
        Route::get('/accounting/query', [JournalEntryController::class, 'queryAccounts'])->name('accounting.query');
        Route::get('/accounting/accounts', [AccountController::class, 'index'])->name('accounts.index');
        Route::get('/accounting/{journal}/journalDetail', [JournalEntryController::class, 'detail'])->name('accounting.detail');

        // accounting.show is not registered: accounting/show.blade.php does not exist.
        Route::resource('accounting', JournalEntryController::class)->only(['index', 'create', 'store']);
    });

    // ───────────────── Settings  (manage-settings: owner) ─────────────────
    Route::middleware('can:manage-settings')->group(function () {
        Route::get('/settings/inventory', [ConfigurationController::class, 'getInventoryConfiguration'])->name('settings.inventory');
        Route::post('/updateInventoryConfig', [ConfigurationController::class, 'updateInventoryConfiguration'])->name('configuration.updateInventory');
        Route::get('/settings/purchase', [ConfigurationController::class, 'getPurchaseConfiguration'])->name('settings.purchase');
        Route::post('/updatePurchaseConfig', [ConfigurationController::class, 'updatePurchaseConfiguration'])->name('configuration.updatePurchase');
        Route::get('/settings/sale', [ConfigurationController::class, 'getSaleConfiguration'])->name('settings.sale');
        Route::post('/updateSaleConfig', [ConfigurationController::class, 'updateSaleConfiguration'])->name('configuration.updateSale');
    });
});