<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Period;
use App\Services\DocumentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Aksi pada tabel Sinkronisasi Google Drive (menu Log, tab Log Sinkronisasi Drive): unggah ulang dokumen terpilih & hapus permanen dokumen. */
class DocumentController extends Controller
{
    /** Unggah ulang dokumen terpilih: hanya milik periode yang dibuka & berstatus gagal / menunggu; sisanya diabaikan. */
    public function retryMany(Request $request, DocumentService $documents): RedirectResponse
    {
        $data = $request->validate(['version_ids' => ['required', 'array'], 'version_ids.*' => ['integer']], ['version_ids.required' => 'Pilih dokumen terlebih dahulu.']);
        $versions = DocumentVersion::query()->whereKey($data['version_ids'])
            ->whereHas('document.team', fn ($t) => $t->where('period_id', Period::workspace()?->id))
            ->orderBy('id')->get()->filter->canRetrySync();
        if ($versions->isEmpty()) {
            return back()->withErrors(['sync' => 'Tidak ada dokumen berstatus Gagal atau Menunggu yang dipilih.']);
        }
        $versions->each(fn (DocumentVersion $version) => $documents->retry($version));

        return back()->with('status', $versions->count().' dokumen dijadwalkan untuk diunggah ulang.');
    }

    /** F38 — penghapusan permanen hanya oleh admin. */
    public function destroy(Request $request, Document $document, DocumentService $documents): RedirectResponse
    {
        $documents->delete($document, $request->user(), permanent: true);

        return back()->with('status', 'Dokumen dihapus permanen dari aplikasi dan Google Drive.');
    }
}
