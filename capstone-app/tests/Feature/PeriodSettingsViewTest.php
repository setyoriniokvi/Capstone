<?php

namespace Tests\Feature;

use App\Models\IntegrationSetting;
use App\Models\Period;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kelola Periode: Konfigurasi (WhatsApp / Email / Google Drive) satu untuk semua periode, hanya admin fakultas; pengaturan
 * periode dibuka dalam mode lihat (baca saja) lalu diubah lewat tombol "Ubah pengaturan periode" + konfirmasi.
 */
class PeriodSettingsViewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Period $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seed(DemoSeeder::class);
        $this->withoutVite();
        $this->admin = User::query()->where('role', 'admin')->first();
        $this->period = Period::active();
    }

    public function test_period_list_has_configuration_button_and_view_settings_link(): void
    {
        $this->actingAs($this->admin)->get(route('admin.periods.index'))->assertOk()
            ->assertSeeInOrder(['Konfigurasi', 'Periode baru'])
            ->assertSee(route('admin.config.index'), false)
            ->assertSee('Lihat Pengaturan Periode')->assertDontSee('Ubah Pengaturan Periode')
            ->assertSee(route('admin.periods.show', $this->period), false);

        // Konfigurasi dibuka tanpa periode terbuka, dengan tombol kembali ke Kelola Periode
        $this->actingAs($this->admin)->get(route('admin.config.index'))->assertOk()
            ->assertSee('berlaku untuk semua periode')->assertSee(route('admin.periods.index'), false);
    }

    public function test_configuration_is_no_longer_in_the_period_sidebar(): void
    {
        $this->actingAs($this->admin)->withSession([Period::WORKSPACE_KEY => $this->period->id])
            ->get(route('admin.dashboard'))->assertOk()->assertDontSee(route('admin.config.index'), false);
    }

    public function test_view_settings_is_read_only_with_confirmed_edit_button(): void
    {
        $page = $this->actingAs($this->admin)->get(route('admin.periods.show', $this->period))->assertOk()
            ->assertSee('Mode lihat saja')
            ->assertSee('Ubah pengaturan periode')
            ->assertSee('data-confirm="Anda ingin mengubah pengaturan periode ini?"', false)
            ->assertSee('action="'.route('admin.periods.edit', $this->period).'"', false)
            ->assertSee('<fieldset class="min-w-0 space-y-6" disabled', false)
            ->assertSee('value="'.$this->period->name.'"', false)
            ->assertDontSee('Simpan Periode');
        // Tombol Kembali (ke Kelola Periode) sebelum tombol Ubah pengaturan periode
        $page->assertSeeInOrder([route('admin.periods.index'), 'Ubah pengaturan periode'], false);

        // Mode ubah: isian aktif, tombol simpan tampil, Kembali ke mode lihat
        $this->actingAs($this->admin)->get(route('admin.periods.edit', $this->period))->assertOk()
            ->assertDontSee('Mode lihat saja')->assertDontSee(' disabled>', false)
            ->assertSee('Simpan Periode')->assertSee('href="'.route('admin.periods.show', $this->period).'"', false);
    }

    public function test_saving_settings_returns_to_view_mode(): void
    {
        $p = $this->period;
        $this->actingAs($this->admin)->put(route('admin.periods.update', $p), [
            'name' => $p->name, 'academic_year' => $p->academic_year, 'semester' => $p->semester, 'prodi_name' => $p->prodi_name,
            'starts_on' => $p->starts_on->toDateString(), 'ends_on' => $p->ends_on->toDateString(), 'min_approved_logbooks' => 3,
            'rule' => ['min_sks' => 100, 'min_members' => 2, 'max_members' => 4],
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.periods.show', $p));
        $this->assertSame(3, $p->fresh()->min_approved_logbooks);
    }

    public function test_prodi_admin_cannot_open_configuration(): void
    {
        $prodi = User::query()->where('email', 'adminprodi@gmail.com')->firstOrFail();
        $this->actingAs($prodi)->get(route('admin.config.index'))->assertForbidden();
        $this->actingAs($prodi)->put(route('admin.config.whatsapp'), ['fonnte_token' => 'x'])->assertForbidden();
        $this->actingAs($prodi)->put(route('admin.drive.credentials'), ['drive_auth' => 'oauth'])->assertForbidden();
        $this->actingAs($prodi)->get(route('admin.periods.show', $this->period))->assertForbidden();
        $this->assertNull(IntegrationSetting::current());

        // Peringatan token Fonnte di Reminder Otomatis tidak menautkan menu yang tidak dapat dibuka
        config(['capstone.automation.sender' => 'app']);
        $this->actingAs($prodi)->get(route('admin.reminders.index'))->assertOk()
            ->assertSee('Minta admin fakultas mengisi token Fonnte')->assertDontSee(route('admin.config.index'), false);
    }
}
