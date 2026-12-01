<?php

use Illuminate\Support\Facades\Schedule;

// Penjadwal SEWAKA Core. Jalankan `php artisan schedule:work` (atau cron schedule:run tiap menit).
Schedule::command('sewaka:access:expire')->everyMinute()->withoutOverlapping();
Schedule::command('sewaka:approval:expire')->everyMinute()->withoutOverlapping();
