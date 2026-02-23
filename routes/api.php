<?php

use App\Http\Controllers\AddressController;
use App\Http\Controllers\WithdrawalController;
use Illuminate\Support\Facades\Route;

Route::post('/addresses', [AddressController::class, 'store']);
Route::post('/withdrawals', [WithdrawalController::class, 'store']);
