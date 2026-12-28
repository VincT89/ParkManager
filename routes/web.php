<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\PlatformController;
use App\Http\Controllers\AvailabilityBlockController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\WhatsAppReviewController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('dashboard');
});

Route::middleware(['booking.context', 'throttle:120,1'])->group(function () {
// Public Booking Form (Laravel)
Route::get('/booking', [\App\Http\Controllers\PublicBookingController::class, 'showForm'])->name('public.booking.form');
Route::post('/booking/check-availability', [\App\Http\Controllers\PublicBookingController::class, 'checkAvailability'])->name('public.booking.check');
Route::post('/booking/store', [\App\Http\Controllers\PublicBookingController::class, 'store'])->name('public.booking.store');
Route::get('/booking/success/{uuid}', [\App\Http\Controllers\PublicBookingController::class, 'success'])->name('public.booking.success');

Route::get('/booking/{externalId}/payment', [\App\Http\Controllers\PublicPaymentController::class, 'show'])->name('public.booking.payment');
Route::post('/booking/{externalId}/stripe/checkout', [\App\Http\Controllers\StripePaymentController::class, 'checkout'])->name('public.booking.stripe.checkout');
Route::get('/booking/{externalId}/stripe/return', [\App\Http\Controllers\StripePaymentController::class, 'returned'])->name('public.booking.stripe.return');
Route::get('/booking/{externalId}/stripe/status', [\App\Http\Controllers\StripePaymentController::class, 'status'])->name('public.booking.stripe.status');
Route::post('/booking/{externalId}/paypal/order', [\App\Http\Controllers\PayPalPaymentController::class, 'createOrder'])->name('public.booking.paypal.order');
Route::post('/booking/{externalId}/paypal/capture', [\App\Http\Controllers\PayPalPaymentController::class, 'capture'])->name('public.booking.paypal.capture');
Route::post('/booking/{externalId}/onsite/confirm', [\App\Http\Controllers\PublicPaymentController::class, 'confirmOnsite'])->name('public.booking.onsite.confirm');
});

Route::post('/webhooks/{managementKey}/stripe', [\App\Http\Controllers\StripeWebhookController::class, 'handle'])->name('management.webhooks.stripe');
Route::post('/webhooks/{managementKey}/paypal', [\App\Http\Controllers\PayPalWebhookController::class, 'handle'])->name('management.webhooks.paypal');
Route::post('/webhooks/stripe', [\App\Http\Controllers\StripeWebhookController::class, 'handle'])->name('webhooks.stripe');
Route::post('/webhooks/paypal', [\App\Http\Controllers\PayPalWebhookController::class, 'handle'])->name('webhooks.paypal');

Route::post('/parking/switch', \App\Http\Controllers\ParkingSwitchController::class)
    ->middleware('auth')->name('parking.switch');

Route::middleware(['auth', 'verified', 'parking.context'])->group(function () {

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->name('dashboard');

    // Admin Account
    Route::get('/admin/account', [\App\Http\Controllers\AdminAccountController::class, 'edit'])
        ->name('admin.account.edit');
    Route::put('/admin/account/email', [\App\Http\Controllers\AdminAccountController::class, 'updateEmail'])
        ->name('admin.account.email.update');
    Route::put('/admin/account/password', [\App\Http\Controllers\AdminAccountController::class, 'updatePassword'])
        ->name('admin.account.password.update');

    // Report
    Route::get('/analytics', [AnalyticsController::class, 'index'])
        ->middleware('can:view-analytics')
        ->name('analytics');

    // Analytics 
    Route::get('/alerts', [AlertController::class, 'index'])->name('alerts');
    Route::post('/alerts/{id}/dismiss', [AlertController::class, 'dismiss'])->name('alerts.dismiss');

    // Esportazione prenotazioni
    Route::get('/reservations/export', [ReservationController::class, 'export'])
    ->name('reservations.export');  

    // Prenotazioni
    Route::post('/reservations/{reservation}/toggle-movement', [ReservationController::class, 'toggleMovement'])->name('reservations.toggle-movement');
    Route::put('/reservations/{reservation}/whatsapp-review-consent', [WhatsAppReviewController::class, 'updateConsent'])->name('reservations.whatsapp-review-consent');
    Route::post('/reservations/{reservation}/mark-paid', [ReservationController::class, 'markPaid'])->name('reservations.mark-paid');
    Route::post('/reservations/{reservation}/extension-quote', [ReservationController::class, 'extensionQuote'])->name('reservations.extension-quote');
    Route::put('/reservations/{reservation}/restore-portal-stay', [ReservationController::class, 'restorePortalStay'])->name('reservations.restore-portal-stay');
    Route::resource('reservations', ReservationController::class);

    // Blocchi disponibilità
    Route::resource('availability-blocks', AvailabilityBlockController::class)
        ->only(['index', 'create', 'store', 'destroy']);

    // Piattaforme — solo admin
    Route::middleware('can:manage-platforms')->group(function () {
        Route::resource('platforms', PlatformController::class)
            ->except(['show']);
        Route::post('platforms/{platform}/attach', [PlatformController::class, 'attachToParking'])
            ->name('platforms.attach');

        Route::post('/platforms/sync', \App\Http\Controllers\ManualPlatformSyncController::class)
            ->name('platforms.sync');
            
        Route::post('/platforms/historical-sync', \App\Http\Controllers\HistoricalPlatformSyncController::class)
        ->name('platforms.historical-sync');

    Route::post('/platforms/future-sync', \App\Http\Controllers\FuturePlatformSyncController::class)
        ->name('platforms.future-sync');
        
        Route::put('platforms/{platform}/connection', [\App\Http\Controllers\PlatformConnectionController::class, 'update'])->name('platforms.connection');
        Route::put('platforms/{platform}/listings/{listing}', [\App\Http\Controllers\PlatformConnectionController::class, 'updateListing'])->name('platforms.listing.update');

        Route::post('platforms/{platform}/mappings', [PlatformController::class, 'storeMapping'])
            ->name('platforms.mappings.store');
        Route::delete('platforms/mappings/{mapping}', [PlatformController::class, 'destroyMapping'])
            ->name('platforms.mappings.destroy');

        Route::get('/sync-logs', [\App\Http\Controllers\SyncLogController::class, 'index'])->name('sync-logs.index');
    });

    // Parcheggio & Inventario — solo admin
    Route::middleware('can:manage-parkings')->group(function () {
        Route::get('/management/payments', [\App\Http\Controllers\PaymentSettingsController::class, 'edit'])->name('management.payments.edit');
        Route::put('/management/payments', [\App\Http\Controllers\PaymentSettingsController::class, 'update'])->name('management.payments.update');
        Route::get('/management/users', [\App\Http\Controllers\ManagementUserController::class, 'index'])->name('management.users.index');
        Route::post('/management/users', [\App\Http\Controllers\ManagementUserController::class, 'store'])->name('management.users.store');
        Route::put('/management/users/{userId}', [\App\Http\Controllers\ManagementUserController::class, 'update'])->name('management.users.update');
        Route::delete('/management/users/{userId}', [\App\Http\Controllers\ManagementUserController::class, 'destroy'])->name('management.users.destroy');
        Route::get('/management/activity', [\App\Http\Controllers\ActivityLogController::class, 'index'])->name('management.activity');
        Route::get('/admin/parkings/{parking}/whatsapp-reviews', [WhatsAppReviewController::class, 'edit'])->name('parkings.whatsapp-reviews.edit');
        Route::put('/admin/parkings/{parking}/whatsapp-reviews', [WhatsAppReviewController::class, 'update'])->name('parkings.whatsapp-reviews.update');
        Route::resource('admin/parkings', \App\Http\Controllers\ParkingController::class)
            ->except(['show'])
            ->names([
                'index'   => 'parkings.index',
                'create'  => 'parkings.create',
                'store'   => 'parkings.store',
                'edit'    => 'parkings.edit',
                'update'  => 'parkings.update',
                'destroy' => 'parkings.destroy',
            ]);
            
        Route::put('admin/parkings/{parking}/products', [\App\Http\Controllers\ParkingProductController::class, 'upsertForParking'])
            ->name('parkings.products.upsert');

        Route::resource('admin/parkings.allocations', \App\Http\Controllers\ParkingCapacityAllocationController::class)
            ->except(['index', 'show', 'edit']);
    });

    // Calendario
    Route::get('/calendar', [\App\Http\Controllers\CalendarController::class, 'index'])->name('calendar');
    Route::get('/calendar/data', [\App\Http\Controllers\CalendarController::class, 'data'])->name('calendar.data');
    Route::get('/calendar/day', [\App\Http\Controllers\CalendarController::class, 'day'])->name('calendar.day');
    Route::get('/calendar/day/export', [\App\Http\Controllers\CalendarController::class, 'exportDay'])->name('calendar.day.export');
});

require __DIR__ . '/auth.php';
