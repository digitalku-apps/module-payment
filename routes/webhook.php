<?php

use Digitalku\Modules\Payment\Http\Controllers\NotificationController;
use Illuminate\Support\Facades\Route;

// No session, no CSRF, no auth: Midtrans calls this. Name: dk.payment.midtrans.notification
Route::post('payment/midtrans/notification', NotificationController::class)->name('midtrans.notification');
