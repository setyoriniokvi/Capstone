<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Period;
use App\Models\PeriodIntegration;
use App\Services\DocumentService;
use App\Services\Drive\DriveOAuth;
use App\Services\PeriodSetup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Menu Konfigurasi (admin prodi & admin fakultas di Dashboard Periode) — per periode:
 *  - WhatsApp (Fonnte): token + nomor WhatsApp pengirim. Token terenkripsi, ditampilkan tersamar; kosong = tanpa nilai.
 *  - Koneksi Google Drive: mode & kredensial (disimpan lewat DriveConnectionController).
 *  - Folder Google Drive Database: data yang sama dengan Pengaturan Periode (milestones.drive_folder_id).
 * Tombol uji WhatsApp tetap di Reminder Otomatis.
 */
class ConfigurationController extends Controller
{
    public function index(DocumentService $documents, DriveOAuth $oauth): View
    {
        $period = Period::workspace();
        abort_unless($period, 404);

        return view('admin.configuration', [
            'period' => $period->load('milestones'),
            'config' => PeriodIntegration::query()->where('period_id', $period->id)->first(),
            'driveEnabled' => $documents->driveEnabled(),
            'driveAuth' => PeriodIntegration::driveAuth(),
            'oauth' => $oauth,
        ]);
    }

    public function whatsapp(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'fonnte_token' => ['nullable', 'string', 'max:255'],
            'wa_sender' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 \-]{8,20}$/'],
        ], ['wa_sender.regex' => 'Nomor WhatsApp hanya boleh berisi angka (boleh diawali +), 8–20 digit.']);

        $values = ['wa_sender' => filled($data['wa_sender'] ?? null) ? preg_replace('/[^0-9+]/', '', $data['wa_sender']) : null];
        // Field berisi token saat ini (disensor); dikosongkan = periode tanpa token
        $values['fonnte_token'] = filled($data['fonnte_token'] ?? null) ? trim($data['fonnte_token']) : null;
        $this->save($request, $values, 'config_whatsapp');

        return redirect()->route('admin.config.index')->with('status', 'Konfigurasi WhatsApp disimpan.');
    }

    /** Folder Google Drive Database: sama dengan kartu di Pengaturan Periode (ubah di satu tempat, yang lain ikut). */
    public function folders(Request $request, PeriodSetup $setup): RedirectResponse
    {
        $period = Period::workspace();
        abort_unless($period, 404);
        DB::transaction(fn () => $setup->syncDriveFolders($period, (array) $request->input('drive_folders', [])));
        ActivityLog::record('config_drive_folders', $period);

        return redirect()->route('admin.config.index')->with('status', 'Folder Google Drive Database disimpan.');
    }

    private function save(Request $request, array $values, string $action): void
    {
        $period = Period::workspace();
        abort_unless($period, 404);
        PeriodIntegration::store($period->id, $values, $request->user()->id);
        // Nilai rahasia tidak ikut dicatat
        ActivityLog::record($action, $period);
    }
}
