<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'payment::admin.index')->middleware('can:payment.transactions.view')->name('index');
