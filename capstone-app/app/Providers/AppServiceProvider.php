<?php

namespace App\Providers;

use App\Events\PeriodContextChanged;
use App\Models\Period;
use App\Observers\PeriodObserver;
use App\Services\Drive\DriveGateway;
use App\Services\Drive\DriveOAuth;
use App\Services\Drive\GoogleDriveClient;
use App\Services\MasterData\MasterDataLogger;
use App\Support\PeriodContext;
use App\Support\ScoringConfig;
use Carbon\Carbon;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Mode OAuth / service account dipilih di menu Konfigurasi (IntegrationSetting::driveAuth), dibaca saat klien dipakai.
        $this->app->bind(DriveGateway::class, fn ($app) => new GoogleDriveClient($app->make(DriveOAuth::class)));
    }

    public function boot(): void
    {
        Carbon::setLocale('id');
        Paginator::defaultView('components.pagination');

        // Efek samping model didaftarkan di sini agar model tidak bergantung pada service.
        Period::observe(PeriodObserver::class);
        MasterDataLogger::register();

        // Bentuk penilaian & rubrik peer review di config mengikuti periode konteks: dimuat saat boot (periode aktif),
        // lalu setiap kali konteks berganti (awal request lewat SyncPeriodContext, periode dibuka, PeriodContext::using).
        Event::listen(PeriodContextChanged::class, fn () => ScoringConfig::load());
        PeriodContext::announce();
    }
}
