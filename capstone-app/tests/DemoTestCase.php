<?php

namespace Tests;

use App\Models\IntegrationSetting;
use App\Models\Period;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

/** Dasar test alur: master data + DemoSeeder, admin sudah membuka Dashboard Periode demo. */
abstract class DemoTestCase extends TestCase
{
    use RefreshDatabase;

    /** Kredensial layanan luar (menu Konfigurasi / Koneksi Google Drive), berlaku untuk semua periode. */
    protected function integrations(array $values): void
    {
        IntegrationSetting::store($values, User::query()->where('role', 'admin')->value('id'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seed(DemoSeeder::class);
        // Admin bekerja di dalam Dashboard Periode (periode aktif demo)
        $this->withSession([Period::WORKSPACE_KEY => Period::active()->id]);
        $this->withoutVite();
        Storage::fake('local');
    }

    protected function user(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }
}
