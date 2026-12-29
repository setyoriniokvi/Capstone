<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Period;
use App\Services\Import\ImportService;
use App\Services\Import\ImportTemplates;
use App\Services\Import\MasterImportService;
use App\Services\Import\SpreadsheetReader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * F3 / F4 — impor Excel/CSV dengan pratinjau validasi per baris: dosen, mahasiswa, tim, serta data master penilaian
 * (CLO, indikator, rubrik dokumen / lisan / peer review — App\Services\Import\MasterImportService).
 */
class ImportController extends Controller
{
    private const LABELS = ['dosen' => 'Dosen', 'mahasiswa' => 'Mahasiswa', 'tim' => 'Tim'] + MasterImportService::LABELS;

    /** Halaman tujuan setelah impor disimpan. */
    private const ROUTES = [
        'dosen' => 'admin.lecturers.index', 'mahasiswa' => 'admin.students.index', 'tim' => 'admin.teams.index',
        'clo' => 'admin.clos.index', 'indikator' => 'admin.indicators.index', 'rubrik' => 'admin.rubrics.index',
        'lisan' => 'admin.oral.index', 'peer' => 'admin.peer-rubric.index',
    ];

    public function template(string $type): StreamedResponse
    {
        $columns = ImportTemplates::columns($type);
        if (ImportTemplates::isMaster($type)) {
            $rows = app(MasterImportService::class)->templateRows($type);

            return response()->streamDownload(function () use ($columns, $rows) {
                $out = fopen('php://output', 'w');
                fputcsv($out, $columns);
                foreach ($rows as $row) {
                    fputcsv($out, $row);
                }
                fclose($out);
            }, "template-impor-{$type}.csv", ['Content-Type' => 'text/csv']);
        }
        $examples = [
            'dosen' => ['198001012010011001', 'Nama Dosen', 'ABC', 'dosen@gmail.com', '081234567890', 'Enterprise Intelligence System Development', 'dosen_kelas'],
            'mahasiswa' => ['1020223000xx', 'Nama Mahasiswa', 'mahasiswa@gmail.com', '081234567890', '120', 'MK001;MK002', 'Jawa Barat', 'Enterprise Intelligence System Development'],
            'tim' => ['Nama Tim', '1020223000xx', '1020223000yy', ''],
        ][$type];

        return response()->streamDownload(function () use ($columns, $examples) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $columns);
            fputcsv($out, $examples);
            fclose($out);
        }, "template-impor-{$type}.csv", ['Content-Type' => 'text/csv']);
    }

    public function preview(Request $request, string $type, SpreadsheetReader $reader, ImportService $importer): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:5120']], ['file.mimes' => 'Gunakan file .csv atau .xlsx.']);
        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension()) === 'xlsx' ? 'xlsx' : 'csv';

        try {
            $rows = $reader->read($file->getRealPath(), $extension);
        } catch (\Throwable) {
            return back()->withErrors(['file' => 'File tidak dapat dibaca. Pastikan memakai template yang disediakan.']);
        }

        if ($rows === []) {
            return back()->withErrors(['file' => 'File tidak berisi data.']);
        }
        $required = ImportTemplates::isMaster($type) ? app(MasterImportService::class)->headerColumns($type) : ImportService::headerColumns($type);
        if ($missing = $reader->missingColumns($rows, $required)) {
            return back()->withErrors(['file' => 'Kolom wajib tidak ditemukan: '.implode(', ', $missing).'. Unduh template untuk format yang benar.']);
        }

        $token = Str::random(32);
        $preview = ImportTemplates::isMaster($type) ? app(MasterImportService::class)->preview($type, $rows) : $importer->preview($type, $rows, Period::workspace());
        Cache::put("import:{$request->user()->id}:{$type}", ['token' => $token, 'rows' => $preview, 'file' => $file->getClientOriginalName()], now()->addMinutes(30));

        return redirect()->route('admin.imports.show', $type);
    }

    public function show(Request $request, string $type): View|RedirectResponse
    {
        $data = Cache::get("import:{$request->user()->id}:{$type}");
        if (! $data) {
            return redirect()->back()->withErrors(['file' => 'Pratinjau impor kedaluwarsa. Unggah ulang file.']);
        }

        return view('admin.import-preview', ['type' => $type, 'label' => self::LABELS[$type], 'data' => $data, 'columns' => ImportTemplates::columns($type)]);
    }

    public function commit(Request $request, string $type, ImportService $importer): RedirectResponse
    {
        $key = "import:{$request->user()->id}:{$type}";
        $data = Cache::get($key);
        if (! $data || ! hash_equals($data['token'], (string) $request->input('token'))) {
            return redirect()->back()->withErrors(['file' => 'Pratinjau impor kedaluwarsa. Unggah ulang file.']);
        }

        // Validasi ulang saat commit agar data yang berubah sejak pratinjau tidak lolos.
        $raw = array_map(fn ($r) => ['line' => $r['line'], 'data' => $r['data']], $data['rows']);
        if (ImportTemplates::isMaster($type)) {
            $master = app(MasterImportService::class);
            $fresh = $master->preview($type, $raw);
            $saved = $master->commit($type, $fresh);
        } else {
            $fresh = $importer->preview($type, $raw, Period::workspace());
            $saved = $importer->commit($type, $fresh, Period::workspace());
        }
        Cache::forget($key);
        ActivityLog::record("import_{$type}", null, ['saved' => $saved, 'file' => $data['file']]);

        $skipped = count($fresh) - $saved;

        return redirect()->route(self::ROUTES[$type])->with('status', "{$saved} baris berhasil diimpor".($skipped ? ", {$skipped} baris dilewati karena bermasalah." : '.'));
    }
}
