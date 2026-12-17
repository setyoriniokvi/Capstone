<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use Database\Seeders\DemoFinalSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Data demo final: dummy lama dibersihkan, akun asli & akun demo login dipertahankan, dapat dijalankan ulang. */
class DemoFinalSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_cleans_dummies_keeps_real_accounts_and_is_rerunnable(): void
    {
        Storage::fake('local');
        $this->seed();
        $this->seed(DemoSeeder::class);
        $this->withoutVite();
        $real = User::create(['name' => 'Akun Asli', 'email' => 'asli@example.com', 'role' => 'mahasiswa', 'password' => 'rahasia123', 'nim' => '1999']);

        $this->seed(DemoFinalSeeder::class);
        $this->seed(DemoFinalSeeder::class); // dijalankan ulang tanpa galat / duplikat

        $this->assertTrue($real->fresh() !== null);
        // Setelah dijalankan ulang, semua file yang dirujuk database tetap ada
        $paths = \Illuminate\Support\Facades\DB::table('support_files')->pluck('path')
            ->merge(\Illuminate\Support\Facades\DB::table('document_versions')->pluck('local_path'))->filter();
        foreach ($paths as $path) {
            Storage::disk('local')->assertExists($path);
        }
        $this->assertFalse(User::query()->where('email', 'like', 'mahasiswa%@gmail.com')->where('email', '!=', 'mahasiswa@gmail.com')->exists());
        $this->assertFalse(User::query()->where('email', 'not like', '%@gmail.com')->where('email', '!=', 'asli@example.com')->exists());
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('password', User::query()->where('email', 'sari@gmail.com')->value('password')));
        $this->assertSame(1, Team::query()->where('name', 'Tim Nusantara')->count());
        $this->assertGreaterThanOrEqual(10, User::query()->whereNotNull('last_login_at')->count());
        foreach (['admin@gmail.com', 'adminprodi@gmail.com', 'dosen@gmail.com', 'mahasiswa@gmail.com'] as $email) {
            $this->assertNotNull(User::query()->where('email', $email)->first()?->last_login_at, $email);
        }

        $prodi = User::query()->where('email', 'adminprodi@gmail.com')->firstOrFail();
        foreach (['admin.dashboard', 'admin.teams.index', 'admin.topics.index', 'admin.plotting.index', 'admin.recap.index', 'admin.logs.index'] as $route) {
            $this->actingAs($prodi)->get(route($route))->assertOk();
        }
        $this->actingAs($prodi)->get(route('admin.teams.index'))->assertSee('Tim Bahari');
        $dosen = User::query()->where('email', 'dosen@gmail.com')->firstOrFail();
        $this->actingAs($dosen)->get(route('dosen.assessments.index'))->assertOk()->assertSee('Tim Nusantara')->assertSee('Tim Harmoni');
        $this->actingAs($dosen)->get(route('dosen.applications.index'))->assertOk()->assertSee('Tim Samudera');
        $student = User::query()->where('email', 'mahasiswa@gmail.com')->firstOrFail();
        $this->actingAs($student)->get(route('mahasiswa.dashboard'))->assertOk()->assertSee('Tim Nusantara');
    }
}
