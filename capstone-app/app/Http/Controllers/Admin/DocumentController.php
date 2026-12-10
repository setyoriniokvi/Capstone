<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Services\DocumentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Aksi pada tabel Sinkronisasi Google Drive (menu Log, tab Log Sinkronisasi Drive): coba ulang sinkron & hapus permanen dokumen. */
class DocumentController extends Controller
{
    public function retry(DocumentVersion $version, DocumentService $documents): RedirectResponse
    {
        $documents->retry($version);

        return back()->with('status', 'Sinkronisasi dijadwalkan ulang.');
    }

    /** F38 — penghapusan permanen hanya oleh admin. */
    public function destroy(Request $request, Document $document, DocumentService $documents): RedirectResponse
    {
        $documents->delete($document, $request->user(), permanent: true);

        return back()->with('status', 'Dokumen dihapus permanen dari aplikasi dan Google Drive.');
    }
}
