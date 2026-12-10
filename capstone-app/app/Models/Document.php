<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Document extends Model
{
    /** Status tinjauan dosen atas dokumen yang dikumpulkan. */
    public const REVIEW_STATUSES = ['dikumpulkan' => 'Dikumpulkan', 'ditinjau' => 'Ditinjau', 'revisi' => 'Revisi', 'disetujui' => 'Disetujui'];

    protected $fillable = [
        'team_id', 'milestone_id', 'owner_id', 'owner_email', 'document_type', 'current_revision', 'current_version_id',
        'drive_file_id', 'drive_folder_id', 'review_status', 'feedback', 'feedback_by', 'feedback_at', 'state',
    ];

    protected function casts(): array
    {
        return [
            'feedback_at' => 'datetime',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function milestone(): BelongsTo
    {
        return $this->belongsTo(Milestone::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function feedbackBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'feedback_by');
    }

    /** Tautan file di Google Drive, bila sudah tersinkron. */
    public function driveUrl(): ?string
    {
        return $this->drive_file_id ? "https://drive.google.com/file/d/{$this->drive_file_id}/view" : null;
    }

    public function versions(): HasMany
    {
        return $this->hasMany(DocumentVersion::class)->orderByDesc('revision_no');
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class, 'current_version_id');
    }

    public function latestVersion(): ?DocumentVersion
    {
        return $this->versions()->first();
    }

    public function typeLabel(): string
    {
        return config("capstone.document_types.{$this->document_type}", $this->document_type);
    }

    /** Nama dokumen untuk pesan & konfirmasi, mis. "Proposal Tim Arunika". */
    public function displayName(): string
    {
        return ($this->milestone?->name ?? $this->typeLabel()).' '.$this->team?->name;
    }

    /**
     * F36 — hak unduh dokumen: admin fakultas semua, admin prodi periode miliknya, mahasiswa hanya dokumen timnya
     * sendiri, dosen hanya tim yang ditanganinya.
     */
    public function isAccessibleBy(User $user): bool
    {
        return match ($user->role) {
            'admin' => true,
            'admin_prodi' => $user->canOpenPeriod($this->team->period_id),
            'mahasiswa' => $this->team->hasMember($user),
            'dosen' => $this->team->lecturers()->where('lecturer_id', $user->id)->exists(),
            default => false,
        };
    }
}
