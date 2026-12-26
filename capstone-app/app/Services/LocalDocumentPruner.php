<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentVersion;
use Illuminate\Support\Facades\Storage;

/**
 * Server hanya tempat transit dokumen: hapus salinan lokal yang sudah tersinkron ke Google Drive (revisi yang sudah ada
 * di Drive & revisi sebelumnya). Untuk file lama; unggahan baru dibersihkan otomatis setelah sinkron berhasil.
 */
class LocalDocumentPruner
{
    /** @return array{files: int, bytes: int} file yang dihapus (atau akan dihapus bila $dryRun) */
    public function prune(bool $dryRun): array
    {
        $disk = Storage::disk(DocumentVersion::DISK);
        $total = ['files' => 0, 'bytes' => 0];

        Document::query()->whereNotNull('drive_file_id')->whereNotNull('current_version_id')->with('currentVersion')
            ->each(function (Document $document) use ($disk, $dryRun, &$total) {
                $current = $document->currentVersion;
                if (! $current || $current->sync_status !== 'berhasil') {
                    return;
                }
                foreach ($document->versions()->where('revision_no', '<=', $current->revision_no)->get() as $version) {
                    if (! $version->local_path || ! $disk->exists($version->local_path)) {
                        continue;
                    }
                    $total['files']++;
                    $total['bytes'] += $disk->size($version->local_path);
                    if (! $dryRun) {
                        $disk->deleteDirectory(dirname($version->local_path));
                    }
                }
            });

        return $total;
    }
}
