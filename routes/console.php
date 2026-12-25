<?php

use App\Console\Commands\GenerateDailyAgentReports;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled work — §11.1
|--------------------------------------------------------------------------
|
| The scheduler held nothing but the framework's own example, so none of
| the scheduled work §11.1 lists was happening.
*/

// §10 and §17: the agents' daily report, each evening at 18h00 Niger time.
// The application runs in UTC, so the hour is stated in Niger's own zone
// rather than converted by hand — the conversion would be wrong the moment
// anybody changed config('app.timezone').
Schedule::command(GenerateDailyAgentReports::class)
    ->dailyAt('18:00')
    ->timezone('Africa/Niamey')
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Rapport quotidien des agents (§10)');

// §11.1: expired activation codes are cleared out. A code is single-use and
// valid for 7 days (§17); one left lying about after that is only a risk.
Schedule::call(function () {
    DB::table('activation_codes')
        ->whereNull('utilise_at')
        ->where('expire_at', '<', now())
        ->delete();
})
    ->dailyAt('02:00')
    ->timezone('Africa/Niamey')
    ->name('purge-codes-expires')
    ->withoutOverlapping()
    ->onOneServer();
