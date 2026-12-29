<?php

namespace App\Models;

use App\Models\Concerns\BelongsToPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * F28 — satu aspek rubrik peer review: nama, definisi, dan deskripsi 5 level (diatur admin di Rubrik Peer Review).
 * Level 1–5 bernilai 0 / 50 / 65 / 75 / 90 (POINTS); nilai inilah yang disimpan di peer_reviews.score.
 * Dimuat ke config('capstone.peer_aspects') & config('peer_rubric') oleh App\Support\ScoringConfig, sehingga formulir peer
 * review mahasiswa, rekap dosen, dan perhitungan nilai memakai rubrik yang sama.
 */
class PeerAspect extends Model
{
    use BelongsToPeriod;

    public const LEVELS = [1, 2, 3, 4, 5];

    /** Nilai tiap level (level => nilai). Skor peer review disimpan dalam nilai ini; dihitung (rata-rata ÷ 100) × bobot. */
    public const POINTS = [1 => 0, 2 => 50, 3 => 65, 4 => 75, 5 => 90];

    protected $fillable = ['key', 'name', 'definition', 'level_1', 'level_2', 'level_3', 'level_4', 'level_5', 'sort_order'];

    /** @return array<int, ?string> deskripsi rubrik tiap level (level => deskripsi) */
    public function levelDescriptions(): array
    {
        return collect(self::LEVELS)->mapWithKeys(fn (int $level) => [$level => $this->{"level_{$level}"}])->all();
    }

    /** Kunci unik dari nama aspek (mis. "Kemampuan presentasi" → "kemampuan_presentasi"), maks. 30 karakter. */
    public static function uniqueKey(string $name): string
    {
        $base = Str::limit(Str::slug($name, '_'), 24, '') ?: 'aspek';
        $key = $base;
        for ($i = 2; static::query()->where('key', $key)->exists(); $i++) {
            $key = "{$base}_{$i}";
        }

        return $key;
    }
}
