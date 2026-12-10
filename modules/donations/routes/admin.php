<?php

use Illuminate\Support\Facades\Route;
use KaevCMS\Modules\Donations\Http\Controllers\AdminAntilopayController;
use KaevCMS\Modules\Donations\Http\Controllers\AdminBetaTransferController;
use KaevCMS\Modules\Donations\Http\Controllers\AdminDonationBonusController;
use KaevCMS\Modules\Donations\Http\Controllers\AdminDonationController;
use KaevCMS\Modules\Donations\Http\Controllers\AdminDonationGameExchangeController;
use KaevCMS\Modules\Donations\Http\Controllers\AdminDonationProviderController;
use KaevCMS\Modules\Donations\Http\Controllers\AdminEnotTestController;
use KaevCMS\Modules\Donations\Http\Controllers\AdminLavaController;
use KaevCMS\Modules\Donations\Http\Controllers\AdminPayPalController;
use KaevCMS\Modules\Donations\Http\Controllers\AdminPrimePaymentsController;
use KaevCMS\Modules\Donations\Http\Controllers\AdminPallyController;

Route::get('/', [AdminDonationController::class, 'index'])->name('index');
Route::get('/bonuses', [AdminDonationBonusController::class, 'index'])->name('bonuses.index');
Route::put('/bonuses', [AdminDonationBonusController::class, 'save'])->name('bonuses.save');
Route::get('/exchange', [AdminDonationGameExchangeController::class, 'index'])->name('exchange.index');
Route::put('/exchange', [AdminDonationGameExchangeController::class, 'save'])->name('exchange.save');
Route::get('/exchange/{serverId}/items/{itemId}', [AdminDonationGameExchangeController::class, 'itemPreview'])
    ->whereNumber('serverId')->where('itemId', '[0-9]{1,10}')->middleware('throttle:120,1,donations-item-preview')->name('exchange.items.preview');
Route::put('/exchange/{serverId}', [AdminDonationGameExchangeController::class, 'update'])->whereNumber('serverId')->name('exchange.update');
Route::put('/workspace', [AdminDonationController::class, 'saveWorkspace'])->name('workspace.update');
Route::put('/settings', [AdminDonationController::class, 'update'])->name('settings.update');
Route::put('/limits', [AdminDonationController::class, 'limits'])->name('limits.update');
Route::post('/rates', [AdminDonationController::class, 'rate'])->name('rates.store');
Route::get('/orders', [AdminDonationController::class, 'orders'])->name('orders.index');
Route::post('/orders/{orderUuid}/betatransfer-review', [AdminDonationController::class, 'noteBetaTransferReview'])
    ->whereUuid('orderUuid')->middleware('throttle:10,1,donations-betatransfer-review')->name('orders.betatransfer.review');
Route::post('/orders/{orderUuid}/betatransfer-recovery', [AdminDonationController::class, 'recoverBetaTransfer'])
    ->whereUuid('orderUuid')->middleware('throttle:5,1,donations-betatransfer-recovery')->name('orders.betatransfer.recovery');
Route::post('/orders/{orderUuid}/antilopay-recovery', [AdminDonationController::class, 'recoverAntilopay'])
    ->whereUuid('orderUuid')->middleware('throttle:5,1,donations-antilopay-recovery')->name('orders.antilopay.recovery');
Route::post('/orders/{orderUuid}/pally-recovery', [AdminDonationController::class, 'recoverPally'])
    ->whereUuid('orderUuid')->middleware('throttle:5,1,donations-pally-recovery')->name('orders.pally.recovery');
Route::post('/orders/{orderUuid}/primepayments-recovery', [AdminDonationController::class, 'recoverPrimePayments'])
    ->whereUuid('orderUuid')->middleware('throttle:5,1,donations-primepayments-recovery')->name('orders.primepayments.recovery');
Route::post('/orders/{orderUuid}/lava-recovery', [AdminDonationController::class, 'recoverLava'])
    ->whereUuid('orderUuid')->middleware('throttle:5,1,donations-lava-recovery')->name('orders.lava.recovery');
Route::post('/orders/{orderUuid}/enot-recovery', [AdminDonationController::class, 'recoverEnot'])
    ->whereUuid('orderUuid')->middleware('throttle:5,1,donations-enot-recovery')->name('orders.enot.recovery');
Route::post('/orders/{orderUuid}/freekassa-recovery', [AdminDonationController::class, 'recoverFreeKassa'])
    ->whereUuid('orderUuid')->middleware('throttle:5,1,donations-freekassa-recovery')->name('orders.freekassa.recovery');
Route::post('/orders/{orderUuid}/paypal-recovery/{attemptId}', [AdminDonationController::class, 'recoverPayPal'])
    ->whereUuid('orderUuid')->whereNumber('attemptId')->middleware('throttle:5,1,donations-paypal-recovery')->name('orders.paypal.recovery');
Route::post('/orders/{orderUuid}/reviews', [AdminDonationController::class, 'reportReview'])->whereUuid('orderUuid')->name('orders.reviews.store');
Route::get('/orders/{orderUuid}', [AdminDonationController::class, 'showOrder'])->whereUuid('orderUuid')->name('orders.show');
Route::get('/providers', [AdminDonationProviderController::class, 'index'])->name('providers.index');

// PayPal has dedicated Sandbox/Live settings and an independently verified player checkout.
Route::get('/providers/paypal', [AdminPayPalController::class, 'show'])->name('providers.paypal.show');
Route::put('/providers/paypal', [AdminPayPalController::class, 'save'])->name('providers.paypal.save');
Route::post('/providers/paypal/check', [AdminPayPalController::class, 'check'])->middleware('throttle:5,1,paypal-check')->name('providers.paypal.check');
Route::post('/providers/paypal/test-purchase', [AdminPayPalController::class, 'start'])->middleware('throttle:5,1,paypal-sandbox')->name('providers.paypal.test.start');
Route::get('/providers/paypal/test/{attemptId}/return', [AdminPayPalController::class, 'returned'])->whereNumber('attemptId')->name('providers.paypal.test.return');
Route::get('/providers/paypal/test/{attemptId}/cancel', [AdminPayPalController::class, 'cancelled'])->whereNumber('attemptId')->name('providers.paypal.test.cancel');
Route::post('/providers/paypal/test/{attemptId}/capture', [AdminPayPalController::class, 'capture'])->whereNumber('attemptId')->middleware('throttle:5,1,paypal-capture')->name('providers.paypal.test.capture');

Route::post('/providers/yoomoney/notification-test', [AdminDonationProviderController::class, 'startNotificationTest'])
    ->middleware('throttle:10,1,donations-notification-test')->name('providers.notification-test.start');
Route::get('/providers/yoomoney/notification-test/{token}', [AdminDonationProviderController::class, 'notificationTestStatus'])
    ->where('token', '[A-Za-z0-9]{40}')->name('providers.notification-test.status');
Route::delete('/providers/freekassa/test-history', [AdminDonationProviderController::class, 'clearFreeKassaTests'])->name('providers.freekassa.tests.clear');
Route::post('/providers/freekassa/test-purchase', [AdminDonationProviderController::class, 'startFreeKassaTestPurchase'])
    ->middleware('throttle:5,1,donations-freekassa-test')->name('providers.freekassa.test-purchase');
Route::post('/providers/enot/check', [AdminEnotTestController::class, 'check'])
    ->middleware('throttle:5,1,donations-enot-check')->name('providers.enot.check');
Route::post('/providers/enot/test', [AdminEnotTestController::class, 'start'])
    ->middleware('throttle:5,1,donations-enot-test')->name('providers.enot.test.start');
Route::post('/providers/enot/test/{reference}/refresh', [AdminEnotTestController::class, 'refresh'])
    ->where('reference', 'enot-test-[0-9a-f-]{36}')->middleware('throttle:10,1,donations-enot-refresh')->name('providers.enot.test.refresh');
Route::post('/providers/lava/check', [AdminLavaController::class, 'check'])
    ->middleware('throttle:5,1,donations-lava-check')->name('providers.lava.check');
Route::post('/providers/lava/test', [AdminLavaController::class, 'start'])
    ->middleware('throttle:5,1,donations-lava-test')->name('providers.lava.test.start');
Route::post('/providers/lava/test/{reference}/refresh', [AdminLavaController::class, 'refresh'])
    ->where('reference', 'lava-test-[0-9a-f-]{36}')->middleware('throttle:10,1,donations-lava-refresh')->name('providers.lava.test.refresh');
Route::post('/providers/primepayments/check', [AdminPrimePaymentsController::class, 'check'])
    ->middleware('throttle:5,1,donations-primepayments-check')->name('providers.primepayments.check');
Route::post('/providers/betatransfer/check', [AdminBetaTransferController::class, 'check'])
    ->middleware('throttle:5,1,donations-betatransfer-check')->name('providers.betatransfer.check');
Route::post('/providers/betatransfer/test', [AdminBetaTransferController::class, 'start'])
    ->middleware('throttle:5,1,donations-betatransfer-test')->name('providers.betatransfer.test.start');
Route::post('/providers/betatransfer/test/{reference}/refresh', [AdminBetaTransferController::class, 'refresh'])
    ->where('reference', 'bttest[0-9a-f]{32}')->middleware('throttle:10,1,donations-betatransfer-refresh')->name('providers.betatransfer.test.refresh');
Route::post('/providers/antilopay/check', [AdminAntilopayController::class, 'check'])
    ->middleware('throttle:5,1,donations-antilopay-check')->name('providers.antilopay.check');
Route::post('/providers/antilopay/test', [AdminAntilopayController::class, 'start'])
    ->middleware('throttle:5,1,donations-antilopay-test')->name('providers.antilopay.test.start');
Route::post('/providers/antilopay/test/{reference}/refresh', [AdminAntilopayController::class, 'refresh'])
    ->where('reference', 'antilopay-test-[0-9a-f-]{36}')->middleware('throttle:10,1,donations-antilopay-refresh')->name('providers.antilopay.test.refresh');
Route::post('/providers/pally/check', [AdminPallyController::class, 'check'])
    ->middleware('throttle:5,1,donations-pally-check')->name('providers.pally.check');
Route::post('/providers/pally/test', [AdminPallyController::class, 'start'])
    ->middleware('throttle:5,1,donations-pally-test')->name('providers.pally.test.start');
Route::post('/providers/pally/test/{reference}/refresh', [AdminPallyController::class, 'refresh'])
    ->where('reference', 'pally-test-[0-9a-f-]{36}')->middleware('throttle:10,1,donations-pally-refresh')->name('providers.pally.test.refresh');
Route::post('/providers/primepayments/test', [AdminPrimePaymentsController::class, 'start'])
    ->middleware('throttle:5,1,donations-primepayments-test')->name('providers.primepayments.test.start');
Route::post('/providers/primepayments/test/{reference}/refresh', [AdminPrimePaymentsController::class, 'refresh'])
    ->where('reference', 'primepayments-test-[0-9a-f-]{36}')->middleware('throttle:10,1,donations-primepayments-refresh')->name('providers.primepayments.test.refresh');
Route::get('/providers/{providerCode}', [AdminDonationProviderController::class, 'show'])->where('providerCode', '[a-z][a-z0-9_-]{1,39}')->name('providers.show');
Route::put('/providers/activation', [AdminDonationProviderController::class, 'updateActivation'])->name('providers.activation.update');
Route::put('/providers/{providerCode}', [AdminDonationProviderController::class, 'update'])->where('providerCode', '[a-z][a-z0-9_-]{1,39}')->name('providers.update');
