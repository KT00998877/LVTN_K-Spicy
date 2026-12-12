<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\OnlineOrderService;

Schedule::command('vnpay:reconcile')->everyMinute()->withoutOverlapping();
Schedule::command('chatbot:expire-pending')->everyMinute()->withoutOverlapping();
Schedule::command('marketing:send-campaigns')->everyMinute()->withoutOverlapping();
Schedule::command('flash-sale:notify')->everyMinute()->withoutOverlapping();
Schedule::command('reservations:remind')->everyMinute()->withoutOverlapping();
Schedule::command('reservations:expire-holds')->everyMinute()->withoutOverlapping();
Schedule::command('orders:complete-expired-receipts')->everyMinute()->withoutOverlapping();

Artisan::command('orders:complete-expired-receipts', function (OnlineOrderService $orders) {
    $orders->completeExpiredReceipts();
})->purpose('Complete delivered orders whose customer confirmation window has expired');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
