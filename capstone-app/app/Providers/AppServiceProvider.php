<?php

namespace App\Providers;

use App\Models\Period;
use App\Observers\PeriodObserver;
use App\Services\Drive\DriveGateway;
use App\Services\Drive\DriveOAuth;
use App\Services\Drive\GoogleDriveClient;
use App\Services\MasterData\MasterDataLogger;
use App\Support\PeriodContext;
use Carbon\Carbon;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Mode OAuth / service account dipilih per periode (PeriodIntegration::driveAuth), dibaca saat klien dipakai.
        $this->app->bind(DriveGateway::class, fn ($app) => new GoogleDriveClient($app->make(DriveOAuth::class)));
    }

    public function boot(): void
    {
        Carbon::setLocale('id');
        Paginator::defaultView('components.pagination');

        // Efek samping model didaftarkan di sini agar model tidak bergantung pada service.
        Period::observe(PeriodObserver::class);
        MasterDataLogger::register();

        // Config bentuk penilaian & rubrik peer review untuk periode aktif; disesuaikan lagi per request (SyncPeriodContext).
        PeriodContext::syncConfig();
    }
}
