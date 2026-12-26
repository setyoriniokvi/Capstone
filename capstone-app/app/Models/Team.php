<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

class Team extends Model
{
    protected $fillable = [
        'period_id', 'name', 'leader_id', 'status', 'screening', 'screening_score',
        'archived_members', 'review_notes', 'reviewed_by', 'reviewed_at', 'submitted_at', 'final_topic_id',
    ];

    protected function casts(): array
    {
        return [
            'screening' => 'array',
            'archived_members' => 'array',
            'reviewed_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(Period::class);
    }

    /**
     * Tim yang dibimbing/diuji dosen pada periode, beserta jumlah log disetujui, diurutkan dari aktivitas terbaru
     * (perubahan tim, log bimbingan, atau dokumen). Peran dosen ada di relasi "lecturers" yang sudah difilter.
     *
     * @return Collection<int, Team>
     */
    public static function handledBy(User $lecturer, Period $period): Collection
    {
        return static::query()->where('period_id', $period->id)
            ->whereHas('lecturers', fn ($q) => $q->where('lecturer_id', $lecturer->id))
            ->with(['finalTopic', 'lecturers' => fn ($q) => $q->where('lecturer_id', $lecturer->id)])
            ->withCount(['logbooks as logbook_approved' => fn ($q) => $q->where('status', 'disetujui')])
            ->withMax('logbooks', 'updated_at')
            ->withMax('documents', 'updated_at')
            ->get()
            ->sortByDesc(fn (Team $t) => max((string) $t->updated_at, (string) $t->logbooks_max_updated_at, (string) $t->documents_max_updated_at))
            ->values();
    }

    /** Tim yang registrasinya diterima pada periode tersebut. */
    public function scopeAcceptedIn(Builder $q, Period $period): Builder
    {
        return $q->where('period_id', $period->id)->where('status', 'diterima');
    }

    /** Nama berawalan "Tim" untuk kalimat, tanpa mengulangnya bila nama tim memang diawali "Tim". */
    public static function withPrefix(string $name): string
    {
        return preg_match('/^tim\b/i', $name) ? $name : "Tim {$name}";
    }

    public function leader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'leader_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function members(): HasMany
    {
        return $this->hasMany(TeamMember::class)->orderByDesc('is_leader')->orderBy('id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'team_members')->withPivot(['is_leader', 'invite_status']);
    }

    /** Anggota yang sudah menerima undangan. */
    public function activeUsers(): BelongsToMany
    {
        return $this->users()->wherePivot('invite_status', 'diterima');
    }

    public function topics(): HasMany
    {
        return $this->hasMany(Topic::class);
    }

    public function independentTopic(): HasOne
    {
        return $this->hasOne(Topic::class)->where('source', 'mandiri')->latestOfMany();
    }

    public function finalTopic(): BelongsTo
    {
        return $this->belongsTo(Topic::class, 'final_topic_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(TopicApplication::class);
    }

    public function lecturers(): HasMany
    {
        return $this->hasMany(TeamLecturer::class);
    }

    public function supervisor(): HasOne
    {
        return $this->hasOne(TeamLecturer::class)->where('role', 'pembimbing');
    }

    public function examiner(): HasOne
    {
        return $this->hasOne(TeamLecturer::class)->where('role', 'penguji');
    }

    public function logbooks(): HasMany
    {
        return $this->hasMany(Logbook::class)->orderBy('session_no');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(Assessment::class);
    }

    /** Penyesuaian Nilai dosen pembimbing per anggota (nilai akhir spesifik). */
    public function scoreAdjustments(): HasMany
    {
        return $this->hasMany(ScoreAdjustment::class);
    }

    public function peerReviews(): HasMany
    {
        return $this->hasMany(PeerReview::class);
    }

    public function qrTokens(): HasMany
    {
        return $this->hasMany(TeamQrToken::class);
    }

    public function activeQrToken(): ?TeamQrToken
    {
        return $this->qrTokens()->whereNull('revoked_at')->latest('id')->first();
    }

    public function hasMember(User $user): bool
    {
        return $this->members()->where('user_id', $user->id)->where('invite_status', 'diterima')->exists();
    }

    /**
     * Peminatan anggota yang sudah bergabung, tanpa duplikat (dasar plotting dosen sesuai peminatan).
     *
     * @return list<string>
     */
    public function memberSpecializations(): array
    {
        return $this->members->where('invite_status', 'diterima')->pluck('user.specialization')->filter()->unique()->values()->all();
    }

    public function lecturerRole(User $user): ?string
    {
        return $this->lecturers()->where('lecturer_id', $user->id)->value('role');
    }

    public function approvedLogbookCount(): int
    {
        return $this->logbooks()->where('status', 'disetujui')->count();
    }

    /** Alasan unggah dokumen milestone belum dibuka, atau null bila sudah boleh (F33). */
    public function documentUploadBlocker(): ?string
    {
        return match (true) {
            $this->status !== 'diterima' => 'Registrasi tim belum diterima admin.',
            ! $this->final_topic_id => 'Unggah dokumen dibuka setelah topik tim disetujui.',
            default => null,
        };
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'draft' => 'Draft',
            'menunggu' => 'Menunggu',
            'diterima' => 'Diterima',
            'ditolak' => 'Ditolak',
            default => $this->status,
        };
    }
}
