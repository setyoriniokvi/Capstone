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
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Menu Konfigurasi (admin prodi & admin fakultas di Dashboard Periode) — per periode:
 *  - WhatsApp (Fonnte): token + nomor WhatsApp pengirim. Token terenkripsi, ditampilkan tersamar; kosong = tanpa nilai.
 *  - Koneksi Google Drive: mode & kredensial (disimpan lewat DriveConnectionController).
 *  - Folder Google Drive Database: data yang sama dengan Pengaturan Periode (milestones.drive_folder_id).
 *  - Email (SMTP, mis. Brevo): host, port, enkripsi, username, password (terenkripsi), alamat & nama pengirim.
 *    Host kosong = memakai MAIL_* dari .env. Dipakai untuk kode OTP, aktivasi akun, keputusan registrasi, reminder.
 * Tombol uji WhatsApp & email tetap di Reminder Otomatis.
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

    public function mail(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'mail_host' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'mail_port' => ['nullable', 'required_with:mail_host', 'integer', 'between:1,65535'],
            'mail_scheme' => ['nullable', Rule::in(array_keys(PeriodIntegration::MAIL_SCHEMES))],
            'mail_username' => ['nullable', 'string', 'max:255'],
            'mail_password' => ['nullable', 'string', 'max:255'],
            'mail_from_address' => ['nullable', 'required_with:mail_host', 'email', 'max:255'],
            'mail_from_name' => ['nullable', 'string', 'max:100'],
        ], [
            'mail_host.regex' => 'Host SMTP hanya berisi huruf, angka, titik, dan tanda minus, mis. smtp-relay.brevo.com.',
            'mail_port.required_with' => 'Isi port SMTP (Brevo: 587).',
            'mail_from_address.required_with' => 'Isi alamat email pengirim yang sudah diverifikasi di layanan SMTP.',
        ]);

        $host = filled($data['mail_host'] ?? null) ? trim($data['mail_host']) : null;
        // Host dikosongkan = periode kembali memakai pengaturan email dari .env
        $values = $host === null
            ? array_fill_keys(['mail_host', 'mail_port', 'mail_scheme', 'mail_username', 'mail_password', 'mail_from_address', 'mail_from_name'], null)
            : [
                'mail_host' => $host,
                'mail_port' => (int) $data['mail_port'],
                'mail_scheme' => filled($data['mail_scheme'] ?? null) ? $data['mail_scheme'] : null,
                'mail_username' => filled($data['mail_username'] ?? null) ? trim($data['mail_username']) : null,
                // Field berisi password saat ini (disensor); dikosongkan = tanpa password
                'mail_password' => filled($data['mail_password'] ?? null) ? $data['mail_password'] : null,
                'mail_from_address' => trim($data['mail_from_address']),
                'mail_from_name' => filled($data['mail_from_name'] ?? null) ? trim($data['mail_from_name']) : null,
            ];
        $this->save($request, $values, 'config_mail');

        return redirect()->route('admin.config.index')->with('status', $host === null
            ? 'Konfigurasi email dikosongkan; periode ini memakai pengaturan email server (.env).'
            : 'Konfigurasi email disimpan. Uji kirim email di menu Reminder Otomatis.');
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
