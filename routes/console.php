<?php

use App\Services\PlaylistScheduler;
use App\Services\Plex;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('playlists:scheduled', function (PlaylistScheduler $scheduler, Plex $plex) {
    $scheduler->run($plex);
})->purpose('Generate a scheduled automatic playlist when due');

Schedule::command('playlists:scheduled')->everyMinute();
