<?php

use App\Jobs\FetchWhatsAppCosts;
use App\Jobs\GenerateDueInvoices;
use App\Jobs\SendSubscriptionNotices;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Bill every landlord's due leases each morning (Nairobi time): one queued billing run per account.
// `php artisan billing:run` does the same by hand.
Schedule::job(new GenerateDueInvoices)->dailyAt('06:00')->timezone('Africa/Nairobi');

// Email landlords whose Rentflow subscription is ending or has ended.
Schedule::job(new SendSubscriptionNotices)->dailyAt('08:00')->timezone('Africa/Nairobi');

// Ask Meta what each landlord's WhatsApp cost. By hand for a past month: `php artisan whatsapp:costs 2026-11`.
Schedule::job(new FetchWhatsAppCosts)->dailyAt('05:00')->timezone('Africa/Nairobi');
Artisan::command('whatsapp:costs {month? : YYYY-MM}', function (?string $month = null) {
    if ($month !== null && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
        $this->error('Use YYYY-MM, e.g. 2026-11.');

        return 1;
    }

    FetchWhatsAppCosts::dispatch($month);
    $this->info('Fetching in the background.');
})->purpose("Fetch landlords' WhatsApp costs from Meta");
