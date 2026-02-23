<?php

use App\Enums\WithdrawalStatus;
use App\Models\Withdrawal;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('withdrawals:sync-status')->everyMinute();
Schedule::command('blockchain:index --base_gate=eth_sepolia')->everyMinute();

// FIX-14: Cleanup stale CREATED withdrawals (abandoned during processing)
Schedule::call(function () {
    Withdrawal::where('status', WithdrawalStatus::CREATED)
        ->where('created_at', '<', now()->subMinutes(10))
        ->update([
            'status' => WithdrawalStatus::FAILED,
            'error_message' => 'Stale: abandoned during processing',
        ]);
})->everyFiveMinutes()->name('cleanup-stale-withdrawals');
