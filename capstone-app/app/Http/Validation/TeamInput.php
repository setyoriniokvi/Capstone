<?php

namespace App\Http\Validation;

use App\Models\Period;
use App\Models\Team;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Isian tim oleh admin (Registrasi Tim dan Master Data → Tim): nama + mahasiswa (indeks 0 = ketua). Pilihan yang
 * dikosongkan diabaikan; mahasiswa harus termasuk $selectable (aktif dan belum bertim di periode ini, ditambah anggota
 * tim yang sedang diubah).
 */
final class TeamInput
{
    /**
     * @param  list<int>  $selectable  id mahasiswa yang boleh dipilih
     * @return array{name: string, members: list<int>}
     *
     * @throws ValidationException
     */
    public static function validate(Request $request, Period $period, array $selectable, ?Team $team = null): array
    {
        ['min' => $min, 'max' => $max] = config('capstone.team_size');
        $request->merge(['members' => collect($request->input('members', []))->filter(fn ($id) => filled($id))->values()->all()]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'members' => ['required', 'array', "min:{$min}", "max:{$max}"],
            'members.*' => ['required', 'integer', 'distinct', Rule::in($selectable)],
        ], [
            'members.required' => "Tim terdiri dari minimal {$min} mahasiswa (termasuk ketua).",
            'members.min' => "Tim terdiri dari minimal {$min} mahasiswa (termasuk ketua).",
            'members.*.distinct' => 'Mahasiswa yang sama dipilih lebih dari sekali.',
            'members.*.in' => 'Mahasiswa sudah tergabung di tim lain pada periode ini atau tidak aktif.',
        ]);

        $nameTaken = Team::query()->where('period_id', $period->id)->where('name', $data['name'])->where('status', '!=', 'ditolak')
            ->when($team, fn ($q) => $q->whereKeyNot($team->id))->exists();
        if ($nameTaken) {
            throw ValidationException::withMessages(['name' => 'Nama tim sudah dipakai pada periode ini.']);
        }

        return ['name' => $data['name'], 'members' => array_map('intval', $data['members'])];
    }
}
