<?php

use Digitalku\Modules\Payment\Http\Controllers\PaymentController;
use Illuminate\Support\Facades\Route;

// Names: dk.payment.start, dk.payment.return (the provider registers the notification webhook separately).
Route::prefix('payment')->group(function () {
    Route::post('start', [PaymentController::class, 'start'])->middleware('throttle:20,1')->name('start');
    Route::get('return', [PaymentController::class, 'return'])->middleware('throttle:30,1')->name('return');
});
