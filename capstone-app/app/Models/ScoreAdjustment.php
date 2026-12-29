<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Penyesuaian Nilai (dosen pembimbing): nilai akhir spesifik untuk satu mahasiswa, menggantikan nilai akhir sistem
 * (mis. anggota yang jarang hadir). Berlaku pada nilai akhir & indeks di Rekap Penilaian; pada ekspor iGadis seluruh
 * kolom diskalakan proporsional (× nilai disesuaikan ÷ nilai sistem). Tidak terlihat mahasiswa.
 */
class ScoreAdjustment extends Model
{
    protected $fillable = ['team_id', 'student_id', 'lecturer_id', 'score', 'reason'];

    /** Nilai hasil akhir yang dapat dipilih dosen: angka tetap kelipatan 5 dari 0 sampai 95 (bukan ketik bebas). */
    public const CHOICES = [0, 5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55, 60, 65, 70, 75, 80, 85, 90, 95];

    protected function casts(): array
    {
        return ['score' => 'float'];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function lecturer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lecturer_id');
    }
}
