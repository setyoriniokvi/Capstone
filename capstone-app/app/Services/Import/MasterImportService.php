<?php

namespace App\Services\Import;

use App\Models\Clo;
use App\Models\DocumentRubric;
use App\Models\Indicator;
use App\Models\Period;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Impor data master penilaian periode yang sedang dibuka dari Excel / CSV: CLO, Indikator, Rubrik Dokumen.
 * Alur sama dengan impor dosen (template → unggah → pratinjau per baris → simpan baris valid). Kode yang sudah ada
 * diperbarui, kode baru ditambah, data yang tidak ada di file tidak dihapus. Kolom mengikuti kolom tabel di halamannya;
 * kolom bobot dibuat per bentuk penilaian periode (bobot_{kunci bentuk penilaian}).
 */
class MasterImportService
{
    public const TYPES = ['clo', 'indikator', 'rubrik'];

    public const LABELS = ['clo' => 'CLO', 'indikator' => 'Indikator', 'rubrik' => 'Rubrik Dokumen'];

    /** Kolom template (header file). */
    public function columns(string $type): array
    {
        $weights = collect(array_keys(config('capstone.components')))->map(fn ($k) => 'bobot_'.$k)->all();
        $levels = collect(array_keys(config('capstone.score_levels')))->map(fn ($l) => 'level_'.$l)->all();

        return match ($type) {
            'clo' => ['kode_clo', 'kode_clo_igadis', 'komponen_penilaian', 'skema_penilaian', ...$weights],
            'indikator' => ['kode_clo', 'kode_indikator', 'indikator', 'bukti', 'jenis_dokumen', 'skema', ...$weights],
            'rubrik' => ['kode_indikator', 'poin_penilaian', ...$levels],
        };
    }

    /** Kolom yang wajib ada di header file. */
    public function headerColumns(string $type): array
    {
        return match ($type) {
            'clo' => ['kode_clo', 'komponen_penilaian'],
            'indikator' => ['kode_clo', 'kode_indikator', 'indikator', 'skema'],
            'rubrik' => ['kode_indikator'],
        };
    }

    /** Keterangan singkat di modal impor. */
    public function hint(string $type): string
    {
        $components = collect(config('capstone.components'))->map(fn ($c, $k) => "bobot_{$k} = {$c['label']}")->implode('; ');

        return match ($type) {
            'clo' => "Kolom bobot berisi bobot CLO pada tiap bentuk penilaian (kosong = 0): {$components}. Template berisi data CLO saat ini.",
            'indikator' => 'Kolom skema: '.collect(config('capstone.schemes'))->map(fn ($s) => $s['label'])->implode(' / ')
                .". kode_clo harus sudah ada di Resume CLO. jenis_dokumen dipisah titik koma (mis. Proposal;Laporan Akhir), sesuai milestone dokumen periode ini. Kolom bobot (kosong = 0): {$components}. Template berisi data indikator saat ini.",
            'rubrik' => 'kode_indikator harus sudah ada di Indikator. Teks level 5 sampai 0 wajib diisi. Template berisi data rubrik saat ini.',
        };
    }

    /**
     * Isi template: data periode ini (agar mudah diubah lalu diimpor kembali), atau satu baris contoh bila masih kosong.
     *
     * @return list<list<string>>
     */
    public function templateRows(string $type): array
    {
        $components = array_keys(config('capstone.components'));
        $weight = fn ($model) => collect($components)->map(fn ($k) => self::number($model->componentWeights->firstWhere('component', $k)?->weight))->all();
        $schemes = config('capstone.schemes');

        $rows = match ($type) {
            'clo' => Clo::query()->with('componentWeights')->get()->sortBy('code', SORT_NATURAL)
                ->map(fn ($c) => [$c->code, (string) $c->igadis_code, $c->description, (string) $c->assessment_scheme, ...$weight($c)]),
            'indikator' => Indicator::query()->with(['clo', 'componentWeights'])->get()->sortBy('code', SORT_NATURAL)
                ->map(fn ($i) => [(string) $i->clo?->code, $i->code, $i->name, (string) $i->evidence,
                    collect($i->document_types ?? [])->map(fn ($t) => config("capstone.document_types.{$t}", $t))->implode(';'),
                    $schemes[$i->scheme]['label'] ?? $i->scheme, ...$weight($i)]),
            'rubrik' => Indicator::query()->with('rubric')->get()->sortBy('code', SORT_NATURAL)
                ->map(fn ($i) => [$i->code, (string) $i->rubric?->assessment_points,
                    ...collect(array_keys(config('capstone.score_levels')))->map(fn ($l) => (string) $i->rubric?->{"level_{$l}"})->all()]),
        };
        if ($rows->isNotEmpty()) {
            return $rows->values()->all();
        }

        return [match ($type) {
            'clo' => ['CLO1', 'PLO02-CLO01', 'Mampu merancang solusi …', 'Dokumen + Lisan', ...array_fill(0, count($components), '')],
            'indikator' => ['CLO1', 'IND1', 'Nama indikator …', 'Bukti / dokumen', 'Proposal', 'Dokumen', ...array_fill(0, count($components), '')],
            'rubrik' => ['IND1', 'Poin penilaian …', 'Sangat baik …', 'Baik …', 'Cukup …', 'Kurang …', 'Sangat kurang …', 'Tidak mengumpulkan'],
        }];
    }

    /**
     * @param  list<array{line: int, data: array}>  $rows
     * @return list<array{line: int, data: array, errors: list<string>, action: string}>
     */
    public function preview(string $type, array $rows): array
    {
        $seen = [];
        $clos = Clo::query()->pluck('id', 'code')->mapWithKeys(fn ($id, $code) => [Str::upper($code) => $id]);
        $indicators = Indicator::query()->with('rubric')->get()->keyBy(fn ($i) => Str::upper($i->code));

        return array_map(function (array $row) use ($type, &$seen, $clos, $indicators) {
            $d = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $row['data']);
            $errors = [];
            $action = 'baru';
            $key = Str::upper((string) ($d[$type === 'clo' ? 'kode_clo' : 'kode_indikator'] ?? ''));

            if ($key === '') {
                $errors[] = 'Kolom '.($type === 'clo' ? 'kode_clo' : 'kode_indikator').' wajib diisi.';
            } elseif (isset($seen[$key])) {
                $errors[] = "Kode {$key} muncul lebih dari sekali di file (baris {$seen[$key]}).";
            } else {
                $seen[$key] = $row['line'];
            }

            match ($type) {
                'clo' => $this->checkClo($d, $key, $clos, $errors, $action),
                'indikator' => $this->checkIndicator($d, $key, $clos, $indicators, $errors, $action),
                'rubrik' => $this->checkRubric($d, $key, $indicators, $errors, $action),
            };

            return ['line' => $row['line'], 'data' => $d, 'errors' => $errors, 'action' => $action];
        }, $rows);
    }

    /** Simpan baris valid; mengembalikan jumlah baris tersimpan. */
    public function commit(string $type, array $rows): int
    {
        $valid = array_values(array_filter($rows, fn ($r) => $r['errors'] === []));

        DB::transaction(function () use ($type, $valid) {
            foreach ($valid as $row) {
                match ($type) {
                    'clo' => $this->saveClo($row['data']),
                    'indikator' => $this->saveIndicator($row['data']),
                    'rubrik' => $this->saveRubric($row['data']),
                };
            }
        });

        return count($valid);
    }

    /* ---------------------------------------------------------------- CLO */

    private function checkClo(array $d, string $code, $clos, array &$errors, string &$action): void
    {
        if ($code !== '' && mb_strlen($code) > 10) {
            $errors[] = 'kode_clo maksimal 10 karakter.';
        }
        if (($d['komponen_penilaian'] ?? '') === '') {
            $errors[] = 'Kolom komponen_penilaian wajib diisi.';
        }
        if (($d['kode_clo_igadis'] ?? '') !== '' && ! preg_match('/^[A-Za-z0-9.\-\s]{1,30}$/', $d['kode_clo_igadis'])) {
            $errors[] = 'kode_clo_igadis hanya boleh huruf, angka, titik, dan tanda hubung (maks. 30).';
        }
        $this->checkWeights($d, $errors);
        $action = $clos->has($code) ? 'perbarui' : 'baru';
    }

    private function saveClo(array $d): void
    {
        $clo = Clo::query()->where('code', Str::upper($d['kode_clo']))->first() ?? new Clo;
        $weights = $this->weights($d);
        $clo->fill([
            'code' => Str::upper($d['kode_clo']),
            'igadis_code' => filled($d['kode_clo_igadis'] ?? null) ? Str::upper(preg_replace('/\s+/', '', $d['kode_clo_igadis'])) : null,
            'description' => $d['komponen_penilaian'],
            'assessment_scheme' => filled($d['skema_penilaian'] ?? null) ? $d['skema_penilaian'] : null,
            'weight' => $weights->sum(),
        ])->save();
        $clo->componentWeights()->delete();
        foreach ($weights as $component => $weight) {
            $clo->componentWeights()->create(compact('component', 'weight'));
        }
    }

    /* ---------------------------------------------------------------- Indikator */

    private function checkIndicator(array $d, string $code, $clos, $indicators, array &$errors, string &$action): void
    {
        if ($code !== '' && mb_strlen($code) > 20) {
            $errors[] = 'kode_indikator maksimal 20 karakter.';
        }
        $clo = Str::upper((string) ($d['kode_clo'] ?? ''));
        if ($clo === '') {
            $errors[] = 'Kolom kode_clo wajib diisi.';
        } elseif (! $clos->has($clo)) {
            $errors[] = "CLO {$clo} belum ada di Resume CLO.";
        }
        if (($d['indikator'] ?? '') === '') {
            $errors[] = 'Kolom indikator wajib diisi.';
        }
        if (self::schemeKey($d['skema'] ?? '') === null) {
            $errors[] = 'Skema tidak dikenali. Pilih: '.collect(config('capstone.schemes'))->map(fn ($s) => $s['label'])->implode(', ').'.';
        }
        $allowed = array_values(array_unique([...array_keys(Period::workspace()?->assessedDocumentTypes() ?? []), ...($indicators->get($code)?->document_types ?? [])]));
        foreach ($this->documentTypes((string) ($d['jenis_dokumen'] ?? '')) as $type) {
            if ($type === null || ! in_array($type, $allowed, true)) {
                $errors[] = 'jenis_dokumen tidak dikenali / bukan milestone dokumen periode ini.';
                break;
            }
        }
        $this->checkWeights($d, $errors);
        $action = $indicators->has($code) ? 'perbarui' : 'baru';
    }

    private function saveIndicator(array $d): void
    {
        $indicator = Indicator::query()->where('code', Str::upper($d['kode_indikator']))->first() ?? new Indicator;
        $weights = $this->weights($d);
        $fields = [
            'clo_id' => Clo::query()->where('code', Str::upper($d['kode_clo']))->value('id'),
            'code' => Str::upper($d['kode_indikator']),
            'name' => $d['indikator'],
            'evidence' => filled($d['bukti'] ?? null) ? $d['bukti'] : null,
            'scheme' => self::schemeKey($d['skema']),
            'weight' => $weights->sum(),
        ];
        // Kolom jenis_dokumen ada di file → dipakai (kosong = tanpa dokumen terkait); tidak ada di file → tidak diubah
        if (array_key_exists('jenis_dokumen', $d)) {
            $types = array_values(array_unique(array_filter($this->documentTypes((string) $d['jenis_dokumen']))));
            $fields['document_types'] = (array_values(array_intersect(array_keys(config('capstone.document_types')), $types)) ?: $types) ?: null;
        }
        $indicator->fill($fields)->save();
        $indicator->componentWeights()->delete();
        foreach ($weights as $component => $weight) {
            $indicator->componentWeights()->create(compact('component', 'weight'));
        }
    }

    /* ---------------------------------------------------------------- Rubrik */

    private function checkRubric(array $d, string $code, $indicators, array &$errors, string &$action): void
    {
        $indicator = $code !== '' ? $indicators->get($code) : null;
        if ($code !== '' && ! $indicator) {
            $errors[] = "Indikator {$code} belum ada di menu Indikator.";
        }
        foreach (array_keys(config('capstone.score_levels')) as $level) {
            if (($d["level_{$level}"] ?? '') === '') {
                $errors[] = "Kolom level_{$level} wajib diisi.";
            }
        }
        if (mb_strlen((string) ($d['poin_penilaian'] ?? '')) > 3000) {
            $errors[] = 'poin_penilaian maksimal 3000 karakter.';
        }
        $action = $indicator?->rubric ? 'perbarui' : 'baru';
    }

    private function saveRubric(array $d): void
    {
        $indicator = Indicator::query()->where('code', Str::upper($d['kode_indikator']))->firstOrFail();
        $values = ['assessment_points' => filled($d['poin_penilaian'] ?? null) ? $d['poin_penilaian'] : null];
        foreach (array_keys(config('capstone.score_levels')) as $level) {
            $values["level_{$level}"] = $d["level_{$level}"];
        }
        DocumentRubric::query()->updateOrCreate(['indicator_id' => $indicator->id], $values);
    }

    /* ---------------------------------------------------------------- Bantuan */

    /** Jenis dokumen dipisah ; atau , — boleh label (Laporan Akhir) atau kunci (laporan_akhir); null = tidak dikenali. */
    private function documentTypes(string $value): array
    {
        $labels = collect(config('capstone.document_types'))->mapWithKeys(fn ($label, $key) => [Str::lower($label) => $key, Str::lower($key) => $key]);

        return collect(preg_split('/[;,]/', $value))->map(fn ($t) => trim($t))->filter()
            ->map(fn ($t) => $labels->get(Str::lower($t)))->values()->all();
    }

    private function checkWeights(array $d, array &$errors): void
    {
        foreach (array_keys(config('capstone.components')) as $key) {
            $value = str_replace(',', '.', (string) ($d["bobot_{$key}"] ?? ''));
            if ($value !== '' && (! is_numeric($value) || (float) $value < 0 || (float) $value > 100)) {
                $errors[] = "bobot_{$key} harus angka 0–100.";
            }
        }
    }

    private function weights(array $d)
    {
        return collect(array_keys(config('capstone.components')))
            ->mapWithKeys(fn ($k) => [$k => (float) str_replace(',', '.', (string) ($d["bobot_{$k}"] ?? ''))])
            ->filter(fn ($v) => $v > 0);
    }

    /** Skema boleh kunci (dokumen_lisan) atau label (Dokumen + Lisan). */
    public static function schemeKey(string $value): ?string
    {
        $value = Str::lower(trim($value));
        foreach (config('capstone.schemes') as $key => $scheme) {
            if ($value === $key || $value === Str::lower($scheme['label'])) {
                return $key;
            }
        }

        return null;
    }

    private static function number($value): string
    {
        return $value === null ? '' : rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }
}
