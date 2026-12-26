<?php

namespace Tests\Feature;

use App\Models\Period;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Tests\DemoTestCase;

/** Impor mahasiswa & dosen. */
class ImportTest extends DemoTestCase
{
    public function test_student_import_with_nim_and_specialization_only_updates_existing_student(): void
    {
        $admin = User::query()->where('role', 'admin')->first();
        $student = $this->user('mahasiswa@gmail.com');
        $student->forceFill(['specialization' => null])->save();
        [$name, $email, $phone] = [$student->name, $student->email, $student->phone];
        $before = User::query()->count();

        // NIM terdaftar: cukup nim + peminatan; NIM baru tetap wajib nama & email
        $csv = 'nim,nama,email,no_wa,sks_lulus,mk_lulus,daerah_asal,peminatan
'
            ."{$student->nim},,,,,,,Enterprise Data Management
"
            .'9999999999,,,,,,,Enterprise Data Management
';
        $this->actingAs($admin)->post(route('admin.imports.preview', 'mahasiswa'), ['file' => UploadedFile::fake()->createWithContent('mhs.csv', $csv)]);
        $this->actingAs($admin)->get(route('admin.imports.show', 'mahasiswa'))->assertOk()
            ->assertSee('Kolom nama wajib diisi.')->assertSee('Kolom email wajib diisi.');

        $token = Cache::get("import:{$admin->id}:mahasiswa")['token'];
        $this->actingAs($admin)->post(route('admin.imports.commit', 'mahasiswa'), ['token' => $token])->assertSessionHasNoErrors();

        // Hanya peminatan yang berubah; tidak ada akun baru
        $student->refresh();
        $this->assertSame('Enterprise Data Management', $student->specialization);
        $this->assertSame([$name, $email, $phone], [$student->name, $student->email, $student->phone]);
        $this->assertSame($before, User::query()->count());
    }

    public function test_import_preview_flags_bad_rows(): void
    {
        $admin = User::query()->where('role', 'admin')->first();
        $csv = "nip,nama,kode_dosen,email,no_wa,peminatan\n"
            ."1,Dosen Baru,DBR,baru@capstone.test,0811,Data\n"
            ."2,Duplikat,RWL,lain@capstone.test,0812,Data\n"
            ."3,Email Salah,XYZ,bukan-email,0813,Data\n";
        $file = UploadedFile::fake()->createWithContent('dosen.csv', $csv);

        $this->actingAs($admin)->post(route('admin.imports.preview', 'dosen'), ['file' => $file])->assertRedirect(route('admin.imports.show', 'dosen'));
        $page = $this->actingAs($admin)->get(route('admin.imports.show', 'dosen'))->assertOk();
        $page->assertSee('Kode dosen sudah dipakai dosen lain.')->assertSee('Format email tidak valid.');

        $token = Cache::get("import:{$admin->id}:dosen")['token'];
        $this->actingAs($admin)->post(route('admin.imports.commit', 'dosen'), ['token' => $token])->assertSessionHasNoErrors();
        $new = User::query()->where('email', 'baru@capstone.test')->first();
        $this->assertSame('DBR', $new->lecturerProfile->lecturer_code);
        $this->assertNull(User::query()->where('name', 'Email Salah')->first());

        // Dosen hasil impor hanya berhak akses "Dosen"
        $this->assertSame(['Dosen'], $new->lecturerProfile->accessLabels());

        // Diplot sebagai penguji (tanpa dicentang lebih dulu) → hak akses Penguji tercentang otomatis
        $team = Team::query()->where('name', 'Tim Lintang')->first();
        $this->actingAs($admin)->withSession([Period::WORKSPACE_KEY => $team->period_id])
            ->post(route('admin.plotting.team', $team), ['role' => 'penguji', 'lecturer_id' => $new->id])->assertSessionHasNoErrors();
        $this->assertSame(['Dosen', 'Penguji'], $new->lecturerProfile()->first()->accessLabels());

        // Admin tetap dapat mengubah hak akses lewat centang
        $profile = $new->lecturerProfile()->first();
        $this->actingAs($admin)->put(route('admin.lecturers.update', $new), [
            'name' => $new->name, 'email' => $new->email, 'phone' => '08110000000', 'lecturer_code' => $profile->lecturer_code,
            'nip' => '1', 'specialization' => 'Data', 'can_supervise' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['Dosen', 'Pembimbing'], $new->lecturerProfile()->first()->accessLabels());
    }
}
