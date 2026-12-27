<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Web\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Web\Admin\TableSessionInvoiceController;
use App\Http\Controllers\Web\Admin\TablePrintController;
use App\Http\Controllers\Web\ConsultationController;
use App\Http\Controllers\Web\CustomerController;
use App\Http\Controllers\Web\StaffController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function (\Illuminate\Http\Request $request) {
    $detectedCountry = $request->header('CF-IPCountry')
        ?? $request->header('X-Country-Code')
        ?? $request->server('HTTP_CF_IPCOUNTRY')
        ?? $request->server('GEOIP_COUNTRY_CODE')
        ?? null;

    if ($detectedCountry && in_array(strtoupper($detectedCountry), ['XX', 'T1', 'UNKNOWN', ''])) {
        $detectedCountry = null;
    }

    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'detectedCountry' => $detectedCountry ? strtoupper(trim($detectedCountry)) : null,
    ]);
})->name('welcome');

// Pre-sale Consultation & Strategic Assessment (استمارة ما قبل البيع وتقييم متطلبات المطعم)
Route::get('/consultation', [ConsultationController::class, 'index'])->name('consultation.index');
Route::post('/consultation', [ConsultationController::class, 'store'])->middleware('throttle:5,5')->name('consultation.store');
Route::redirect('/assessment', '/consultation');

// 60-Second Interactive Live Sandbox Demo (المطعم التجريبي التفاعلي الحي في 60 ثانية)
Route::get('/demo', [\App\Http\Controllers\Web\DemoController::class, 'index'])->name('demo.sandbox');
Route::redirect('/sandbox', '/demo');

Route::get('/t/{token}', [CustomerController::class, 'table'])->name('customer.menu');
Route::get('/t/{token}/cart', [CustomerController::class, 'cart'])->name('customer.cart');
Route::get('/t/{token}/orders/{orderNumber}', [CustomerController::class, 'order'])->name('customer.order');
Route::get('/m/{slug}', [CustomerController::class, 'restaurantMenu'])
    ->where('slug', '[A-Za-z0-9\-_]+')
    ->name('customer.restaurant_menu');
Route::get('/r/{slug}', [CustomerController::class, 'restaurantMenu'])
    ->where('slug', '[A-Za-z0-9\-_]+')
    ->name('customer.restaurant_menu_alias');

// Public VIP Table Booking Engine (حجز طاولات VIP المسبق والمرئي)
Route::get('/r/{slug}/vip-booking', [\App\Http\Controllers\Web\Public\TableBookingController::class, 'show'])->name('public.booking.show');
Route::get('/r/{slug}/booking/{uuid}', [\App\Http\Controllers\Web\Public\TableBookingController::class, 'showTicket'])->name('public.booking.ticket');
Route::get('/book/{slug}', fn(string $slug) => redirect()->route('public.booking.show', ['slug' => $slug]));

// Smart Digital Waitlist Live Tracker (طابور الانتظار الذكي المباشر)
Route::get('/w/{uuid}', [\App\Http\Controllers\Web\Public\WaitlistController::class, 'show'])->name('waitlist.show');
Route::get('/r/{slug}/waitlist', [\App\Http\Controllers\Web\Public\WaitlistController::class, 'joinPage'])->name('waitlist.join');

// Lucky Wheel routes (Marketing Gamification)
Route::get('/wheel-demo', fn(\Illuminate\Http\Request $request) => redirect()->route('wheel.show', array_merge(['token' => 'demo'], $request->query())))->name('wheel.demo');
Route::get('/wheel/{token}', [\App\Http\Controllers\Web\WheelController::class, 'show'])->name('wheel.show');
Route::post('/wheel/{token}/spin', [\App\Http\Controllers\Web\WheelController::class, 'spin'])->name('wheel.spin')->middleware('throttle:10,1');
Route::post('/wheel/{token}/claim-whatsapp', [\App\Http\Controllers\Web\WheelController::class, 'claimWhatsapp'])->name('wheel.claim_whatsapp')->middleware('throttle:15,1');
Route::post('/wheel/{token}/reset', [\App\Http\Controllers\Web\WheelController::class, 'reset'])->name('wheel.reset')->middleware(['auth', 'verified']);

Route::middleware(['auth', 'verified', 'permission:manage_orders'])->group(function () {
    Route::get('/staff/orders', [StaffController::class, 'orders'])->name('staff.orders');
});

Route::middleware(['auth', 'verified', 'permission:manage_orders'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/orders', [AdminDashboardController::class, 'orders'])->name('orders');
    Route::get('/orders/shift-report', \App\Http\Controllers\Web\Admin\ShiftReportController::class)->name('orders.shift-report');
    Route::get('/orders/{order}/print', \App\Http\Controllers\Web\Admin\OrderPrintController::class)->name('orders.print');
    Route::get('/table-sessions/{session}/print', TableSessionInvoiceController::class)->name('table_sessions.print');
});

Route::middleware(['auth', 'verified', 'role:admin,supervisor'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');
    Route::get('/reports', function () {
        return Inertia::render('Admin/Reports');
    })->name('reports');
    Route::get('/offers', function () {
        return Inertia::render('Admin/Offers');
    })->name('offers');
});

Route::middleware(['auth', 'verified', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/settings', [AdminDashboardController::class, 'settings'])->name('settings');
    Route::get('/users', [AdminDashboardController::class, 'users'])->name('users');
    Route::get('/analytics', function () {
        return Inertia::render('Admin/Analytics');
    })->name('analytics');
    Route::get('/customers', function () {
        return Inertia::render('Admin/Customers');
    })->name('customers');
});

Route::middleware(['auth', 'verified', 'permission:manage_tables'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/tables', [AdminDashboardController::class, 'tables'])->name('tables');
    Route::get('/floor-plan', [AdminDashboardController::class, 'floorPlan'])->name('floor_plan');
    Route::get('/tables/print', TablePrintController::class)->name('tables.print');
});

Route::middleware(['auth', 'verified', 'permission:manage_menu'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/menu/categories', [AdminDashboardController::class, 'menuCategories'])->name('menu.categories');
    Route::get('/menu/items', [AdminDashboardController::class, 'menuItems'])->name('menu.items');
});

Route::middleware(['auth', 'verified', 'role:super_admin'])->prefix('super-admin')->name('super_admin.')->group(function () {
    Route::get('/dashboard', [\App\Http\Controllers\Web\SuperAdminController::class, 'index'])->name('dashboard');
    Route::get('/restaurants/create', [\App\Http\Controllers\Web\SuperAdminController::class, 'createRestaurant'])->name('restaurants.create');
    Route::get('/users', [\App\Http\Controllers\Web\SuperAdminController::class, 'users'])->name('users');
    Route::get('/leads', [\App\Http\Controllers\Web\SuperAdminController::class, 'leads'])->name('leads');
    Route::get('/backups/download/{filename}', [\App\Http\Controllers\Api\SuperAdmin\BackupController::class, 'download'])->name('backups.download');
});

Route::get('/dashboard', function () {
    $user = auth()->user();

    if ($user?->isSuperAdmin()) {
        return redirect()->route('super_admin.dashboard');
    }

    if ($user?->isAdmin()) {
        return redirect()->route('admin.dashboard');
    }

    if ($user?->isCashier()) {
        return redirect()->route('admin.orders');
    }

    if ($user?->isSupervisor()) {
        return redirect()->route('admin.dashboard');
    }

    if ($user?->isChef() || $user?->isWaiter() || $user?->isStaff()) {
        return redirect()->route('staff.orders');
    }

    return redirect()->route('staff.orders');
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

// مسار أمان لتوليد وعرض رمز QR تلقائياً عند غياب الملف المادي من التخزين
Route::get('/storage/qr/{restaurantId}/{filename}', function ($restaurantId, $filename) {
    $token = pathinfo($filename, PATHINFO_FILENAME);
    $table = \App\Models\RestaurantTable::withoutGlobalScopes()
        ->where('restaurant_id', $restaurantId)
        ->where('public_token', $token)
        ->firstOrFail();

    $content = app(\App\Services\QrCodeService::class)->getPngContents($table);

    return response($content, 200, [
        'Content-Type' => 'image/png',
        'Cache-Control' => 'public, max-age=86400',
    ]);
})->where('filename', '[A-Za-z0-9_-]+\.png');

// العرض التقديمي التنفيذي الشامل لمنظومة تدلل
Route::get('/presentation', function () {
    return response()->file(public_path('presentation.html'));
})->name('presentation');

// Background Web Push Notifications APIs
Route::middleware(['auth'])->prefix('api/push')->group(function () {
    Route::post('/subscribe', [\App\Http\Controllers\Api\PushSubscriptionController::class, 'subscribe'])->name('push.subscribe');
    Route::post('/unsubscribe', [\App\Http\Controllers\Api\PushSubscriptionController::class, 'unsubscribe'])->name('push.unsubscribe');
    Route::post('/test', [\App\Http\Controllers\Api\PushSubscriptionController::class, 'test'])->name('push.test');
});
Route::get('/api/push/public-key', [\App\Http\Controllers\Api\PushSubscriptionController::class, 'publicKey'])->name('push.key');

// استعراض صفحات الأخطاء الفاخرة المعتمدة
Route::get('/errors/403', function () {
    if (request()->header('X-Inertia')) {
        return \Inertia\Inertia::render('Errors/403', [
            'message' => 'هذه الصفحة مخصصة لمدير النظام أو مدير المطعم فقط.',
        ]);
    }
    return response()->view('errors.403', [
        'message' => 'هذه الصفحة مخصصة لمدير النظام أو مدير المطعم فقط.',
    ], 403);
})->name('errors.403');

Route::get('/errors/404', function () {
    if (request()->header('X-Inertia')) {
        return \Inertia\Inertia::render('Errors/404');
    }
    return response()->view('errors.404', [], 404);
})->name('errors.404');

require __DIR__.'/auth.php';

