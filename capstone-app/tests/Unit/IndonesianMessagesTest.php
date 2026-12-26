<?php

namespace Tests\Unit;

use App\Models\Team;
use Illuminate\Support\Arr;
use Tests\TestCase;

/** Setiap pesan bawaan Laravel punya terjemahan, sehingga pengguna tidak pernah melihat kunci mentah seperti "validation.required". */
class IndonesianMessagesTest extends TestCase
{
    public function test_every_framework_message_is_translated(): void
    {
        foreach (['validation', 'auth', 'passwords', 'pagination'] as $file) {
            $english = require base_path("vendor/laravel/framework/src/Illuminate/Translation/lang/en/{$file}.php");
            $indonesian = require lang_path("id/{$file}.php");
            $keys = fn (array $lines) => array_keys(Arr::dot(Arr::except($lines, ['custom', 'attributes'])));
            $this->assertSame([], array_values(array_diff($keys($english), $keys($indonesian))), "Terjemahan {$file} belum lengkap.");
        }
    }

    public function test_messages_name_the_field_in_indonesian(): void
    {
        $errors = validator(['email' => 'salah', 'phone' => ''], ['email' => 'email', 'phone' => 'required', 'nim' => 'required'])->errors();
        $this->assertSame('Email harus berupa alamat email yang valid.', $errors->first('email'));
        $this->assertSame('Nomor WhatsApp wajib diisi.', $errors->first('phone'));
        $this->assertSame('NIM wajib diisi.', $errors->first('nim'));

        // Isian bertingkat (ketua, anggota, baris tabel) memakai nama yang sama
        $errors = validator(['members' => [['nim' => '']], 'rows' => [7 => ['code' => '']]],
            ['leader.nim' => 'required', 'members.0.nim' => 'required', 'rows.*.code' => 'required'])->errors();
        $this->assertSame(['NIM wajib diisi.', 'NIM wajib diisi.', 'Kode wajib diisi.'], $errors->all());
    }

    public function test_team_name_is_not_prefixed_twice(): void
    {
        $this->assertSame('Tim Bahari', Team::withPrefix('Tim Bahari'));
        $this->assertSame('Tim Bahari', Team::withPrefix('Bahari'));
        $this->assertSame('Tim Timur', Team::withPrefix('Timur'));
    }
}
