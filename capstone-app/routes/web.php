<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordSetupController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\DocumentFileController;
use App\Http\Controllers\Lecturer;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PeriodSwitchController;
use App\Http\Controllers\QrResolveController;
use App\Http\Controllers\Student;
use App\Http\Controllers\SupportFileController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => auth()->check() ? redirect()->route(auth()->user()->homeRoute()) : redirect()->route('login'));

// F1 — login email + password
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:10,1')->name('login.attempt');
    // Verifikasi dua langkah dosen & mahasiswa: kode OTP dari email
    Route::get('/login/verifikasi', [LoginController::class, 'showOtp'])->name('login.otp');
    Route::post('/login/verifikasi', [LoginController::class, 'verifyOtp'])->middleware('throttle:10,1,login-otp')->name('login.otp.verify');
    Route::post('/login/verifikasi/kirim-ulang', [LoginController::class, 'resendOtp'])->middleware('throttle:5,1,login-otp-resend')->name('login.otp.resend');

    // F21 — registrasi akun ketua + tim; anggota mengatur password (Signed URL dari email) setelah tim diterima admin
    Route::get('/registrasi', [RegisterController::class, 'show'])->name('register');
    Route::post('/registrasi', [RegisterController::class, 'store'])->middleware('throttle:5,1')->name('register.store');
    Route::get('/registrasi/berhasil', [RegisterController::class, 'success'])->name('register.success');
});

// F21 — atur password anggota dari tautan email. Tidak memakai "guest": tautan bisa dibuka di browser yang sedang
// masuk dengan akun lain (Signed URL sudah membuktikan pemilik tautan); sesi lain dikeluarkan saat password disimpan.
Route::get('/atur-password/{user}', [PasswordSetupController::class, 'show'])->middleware('signed')->name('password.setup');
Route::post('/atur-password/{user}', [PasswordSetupController::class, 'store'])->middleware(['signed', 'throttle:10,1'])->name('password.setup.store');

Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

    // Dosen / mahasiswa di beberapa periode aktif: ganti periode kerja (per sesi / perangkat)
    Route::post('/periode-saya/{period}', PeriodSwitchController::class)->name('period.switch');

    // F48
    Route::get('/notifikasi/{id}', [NotificationController::class, 'open'])->name('notifications.open');
    Route::post('/notifikasi/baca-semua', [NotificationController::class, 'readAll'])->name('notifications.read-all');

    // F20 / F45 — file pendukung (semua peran)
    Route::get('/file-pendukung', [SupportFileController::class, 'index'])->name('files.index');
    Route::get('/file-pendukung/{file}/lihat', [SupportFileController::class, 'show'])->name('files.show');
    Route::get('/file-pendukung/{file}/unduh', [SupportFileController::class, 'download'])->name('files.download');

    // F36 — unduh dokumen dengan validasi hak akses di backend
    Route::get('/dokumen/versi/{version}/unduh', [DocumentFileController::class, 'download'])->name('documents.download');
    Route::get('/tim/{team}/lampiran/{member}/{kind}', [DocumentFileController::class, 'attachment'])
        ->whereIn('kind', ['khs', 'domisili'])->name('attachments.download');

    // F31 / F32 / F58 / F59 — QR penilaian
    Route::get('/q/{token}', QrResolveController::class)->name('qr.resolve');
});

/* ------------------------------------------------------------------ Admin */
// Admin fakultas (role admin): CRUD periode + Dashboard Periode mana pun. Admin prodi (role admin_prodi): hanya
// Dashboard Periode miliknya (periods.admin_user_id), langsung terbuka saat masuk.
Route::middleware(['auth', 'role:admin,admin_prodi', 'admin.period'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [Admin\DashboardController::class, 'index'])->name('dashboard');

    // Ganti periode (admin prodi: hanya periode miliknya — divalidasi di controller)
    Route::post('periode/{period}/masuk', [Admin\PeriodController::class, 'enter'])->name('workspace.enter');

    // Dashboard awal admin fakultas (Kelola Periode) ⇄ Dashboard Periode, dan pengaturan periode
    Route::middleware('role:admin')->group(function () {
        Route::post('periode-keluar', [Admin\PeriodController::class, 'leave'])->name('workspace.leave');

        // Ganti password sendiri (menu profil), sama seperti dosen
        Route::get('ganti-password', [Lecturer\PasswordController::class, 'edit'])->name('password.edit');
        Route::put('ganti-password', [Lecturer\PasswordController::class, 'update'])->middleware('throttle:10,1')->name('password.update');

        // F2 — "Lihat pengaturan periode" (show, hanya dibaca) → "Ubah pengaturan periode" (edit, setelah konfirmasi)
        Route::resource('periode', Admin\PeriodController::class)->parameters(['periode' => 'period'])->names('periods');
        Route::post('periode/{period}/aktifkan', [Admin\PeriodController::class, 'activate'])->name('periods.activate');
        Route::post('periode/{period}/nonaktifkan', [Admin\PeriodController::class, 'deactivate'])->name('periods.deactivate');
        Route::post('periode/{period}/milestone', [Admin\MilestoneController::class, 'store'])->name('milestones.store');
        Route::post('periode/{period}/bentuk-penilaian', [Admin\AssessmentComponentController::class, 'store'])->name('periods.components.store');
        Route::put('periode/{period}/bentuk-penilaian/{component}', [Admin\AssessmentComponentController::class, 'update'])->name('periods.components.update');
        Route::delete('periode/{period}/bentuk-penilaian/{component}', [Admin\AssessmentComponentController::class, 'destroy'])->name('periods.components.destroy');
        Route::put('milestone/{milestone}', [Admin\MilestoneController::class, 'update'])->name('milestones.update');
        Route::delete('milestone/{milestone}', [Admin\MilestoneController::class, 'destroy'])->name('milestones.destroy');

        // Konfigurasi layanan luar untuk seluruh periode (tombol di samping "Periode baru"): WhatsApp (Fonnte),
        // Email (SMTP), Koneksi Google Drive
        Route::get('konfigurasi', [Admin\ConfigurationController::class, 'index'])->name('config.index');
        Route::put('konfigurasi/whatsapp', [Admin\ConfigurationController::class, 'whatsapp'])->name('config.whatsapp');
        Route::put('konfigurasi/email', [Admin\ConfigurationController::class, 'mail'])->name('config.mail');
        // F33 / F40 — Koneksi Google Drive (kartu di menu Konfigurasi)
        Route::put('google-drive/kredensial', [Admin\DriveConnectionController::class, 'credentials'])->name('drive.credentials');
        Route::get('google-drive/hubungkan', [Admin\DriveConnectionController::class, 'connect'])->name('drive.connect');
        Route::get('google-drive/callback', [Admin\DriveConnectionController::class, 'callback'])->name('drive.callback');
        Route::delete('google-drive', [Admin\DriveConnectionController::class, 'destroy'])->name('drive.disconnect');
    });

    // F3 / F4 + impor
    Route::resource('dosen', Admin\LecturerController::class)->parameters(['dosen' => 'lecturer'])->names('lecturers')->only('index', 'store', 'update');
    Route::post('dosen/{lecturer}/status', [Admin\LecturerController::class, 'toggle'])->name('lecturers.toggle');
    // Log (dulu "Master Data", hanya dilihat) dan Master Data (CRUD penuh data periode; hapus = ketik "Hapus <nama>")
    Route::get('log', [Admin\LogController::class, 'index'])->name('logs.index');
    Route::get('master-data', [Admin\MasterDataController::class, 'index'])->name('master-data.index');
    Route::prefix('master-data')->name('master-data.')->controller(Admin\MasterDataController::class)->group(function () {
        Route::delete('mahasiswa/{student}', 'destroyStudent')->name('students.destroy');
        Route::delete('dosen/{lecturer}', 'destroyLecturer')->name('lecturers.destroy');
        Route::post('tim', 'saveTeam')->name('teams.store');
        Route::put('tim/{team}', 'saveTeam')->name('teams.update');
        Route::delete('tim/{team}', 'destroyTeam')->name('teams.destroy');
        Route::post('topik-mandiri', 'storeIndependentTopic')->name('topics.store');
        Route::put('topik-mandiri/{topic}', 'updateIndependentTopic')->name('topics.update');
        Route::delete('topik/{topic}', 'destroyTopic')->name('topics.destroy');
        Route::post('bimbingan', 'storeLogbook')->name('logbooks.store');
        Route::put('bimbingan/{logbook}', 'updateLogbook')->name('logbooks.update');
        Route::delete('bimbingan/{logbook}', 'destroyLogbook')->name('logbooks.destroy');
        Route::post('dokumen', 'storeDocument')->name('documents.store');
        Route::put('dokumen/{document}', 'updateDocument')->name('documents.update');
        Route::delete('dokumen/{document}', 'destroyDocument')->name('documents.destroy');
    });
    Route::get('mahasiswa', [Admin\StudentController::class, 'index'])->name('students.index');
    Route::post('mahasiswa', [Admin\StudentController::class, 'store'])->name('students.store');
    Route::put('mahasiswa/{student}', [Admin\StudentController::class, 'update'])->name('students.update');
    Route::post('mahasiswa/{student}/status', [Admin\StudentController::class, 'toggle'])->name('students.toggle');
    Route::put('mahasiswa/{student}/peminatan', [Admin\StudentController::class, 'specialization'])->name('students.specialization');
    Route::get('impor/{type}/template', [Admin\ImportController::class, 'template'])->whereIn('type', ['dosen', 'mahasiswa', 'tim', 'clo', 'indikator', 'rubrik', 'lisan', 'peer'])->name('imports.template');
    Route::post('impor/{type}', [Admin\ImportController::class, 'preview'])->whereIn('type', ['dosen', 'mahasiswa', 'tim', 'clo', 'indikator', 'rubrik', 'lisan', 'peer'])->name('imports.preview');
    Route::get('impor/{type}/pratinjau', [Admin\ImportController::class, 'show'])->whereIn('type', ['dosen', 'mahasiswa', 'tim', 'clo', 'indikator', 'rubrik', 'lisan', 'peer'])->name('imports.show');
    Route::post('impor/{type}/simpan', [Admin\ImportController::class, 'commit'])->whereIn('type', ['dosen', 'mahasiswa', 'tim', 'clo', 'indikator', 'rubrik', 'lisan', 'peer'])->name('imports.commit');

    // F4 / F6 — tim & approval registrasi
    Route::get('tim', [Admin\TeamController::class, 'index'])->name('teams.index');
    Route::post('tim', [Admin\TeamController::class, 'store'])->name('teams.store');
    Route::put('tim/{team}', [Admin\TeamController::class, 'update'])->name('teams.update');
    Route::delete('tim/{team}', [Admin\TeamController::class, 'destroy'])->name('teams.destroy');
    Route::get('tim/{team}', [Admin\TeamController::class, 'show'])->name('teams.show');
    Route::post('tim/terima-pilihan', [Admin\TeamController::class, 'approveMany'])->name('teams.approve-many');
    Route::post('tim/tolak-pilihan', [Admin\TeamController::class, 'rejectMany'])->name('teams.reject-many');
    Route::post('tim/{team}/keputusan', [Admin\TeamController::class, 'decide'])->name('teams.decide');
    Route::post('tim/{team}/aktivasi', [Admin\TeamController::class, 'resendActivation'])->name('teams.activation');

    // F7 / F8
    Route::get('topik', [Admin\TopicController::class, 'index'])->name('topics.index');
    Route::post('topik/setujui-pilihan', [Admin\TopicController::class, 'approveMany'])->name('topics.approve-many');
    Route::post('topik/tolak-pilihan', [Admin\TopicController::class, 'rejectMany'])->name('topics.reject-many');
    Route::post('topik/tolak-flag', [Admin\TopicController::class, 'rejectFlagged'])->name('topics.reject-flagged');
    Route::post('topik/{topic}/keputusan', [Admin\TopicController::class, 'decide'])->name('topics.decide');
    Route::get('topik-dosen', [Admin\TopicController::class, 'bank'])->name('lecturer-topics.index');
    Route::post('topik-dosen', [Admin\TopicController::class, 'storeLecturerTopic'])->name('lecturer-topics.store');
    Route::put('topik-dosen/{topic}', [Admin\TopicController::class, 'updateLecturerTopic'])->name('lecturer-topics.update');
    Route::delete('topik-dosen/{topic}', [Admin\TopicController::class, 'destroyLecturerTopic'])->name('lecturer-topics.destroy');
    Route::put('instruksi-topik/{source}', [Admin\TopicController::class, 'updateInstruction'])->whereIn('source', ['mandiri', 'dosen'])->name('topic-instructions.update');
    Route::delete('instruksi-topik/{source}', [Admin\TopicController::class, 'destroyInstruction'])->whereIn('source', ['mandiri', 'dosen'])->name('topic-instructions.destroy');
    Route::post('kata-kunci', [Admin\TopicController::class, 'storeKeyword'])->name('keywords.store');
    Route::delete('kata-kunci/{keyword}', [Admin\TopicController::class, 'destroyKeyword'])->name('keywords.destroy');

    // F9 / F10
    Route::get('kuota-dosen', [Admin\QuotaController::class, 'index'])->name('quotas.index');
    Route::post('kuota-dosen', [Admin\QuotaController::class, 'store'])->name('quotas.store');
    Route::put('kuota-dosen/{quota}', [Admin\QuotaController::class, 'update'])->name('quotas.update');
    Route::post('kuota-dosen/reset/{lecturer}', [Admin\QuotaController::class, 'reset'])->name('quotas.reset');
    Route::delete('kuota-dosen/{quota}', [Admin\QuotaController::class, 'destroy'])->name('quotas.destroy');
    Route::get('plotting', [Admin\PlottingController::class, 'index'])->name('plotting.index');
    Route::post('plotting/tim/{team}', [Admin\PlottingController::class, 'storeTeam'])->name('plotting.team');
    Route::delete('plotting/{assignment}', [Admin\PlottingController::class, 'destroy'])->name('plotting.destroy');

    // F11 / F12
    Route::get('monitoring/progres', [Admin\MonitoringController::class, 'progress'])->name('monitoring.progress');
    Route::get('monitoring/progres/{team}/penilaian/{component}', [Admin\MonitoringController::class, 'assessment'])->name('monitoring.assessment');
    Route::get('monitoring/penilaian', [Admin\MonitoringController::class, 'assessments'])->name('monitoring.assessments');
    Route::post('monitoring/penilaian/reminder', [Admin\MonitoringController::class, 'remind'])->name('monitoring.remind');

    // F13–F16 master penilaian
    Route::get('master/clo', [Admin\CloController::class, 'index'])->name('clos.index');
    Route::post('master/clo', [Admin\CloController::class, 'store'])->name('clos.store');
    Route::put('master/clo', [Admin\CloController::class, 'updateMany'])->name('clos.update-many');
    Route::delete('master/clo', [Admin\CloController::class, 'destroyMany'])->name('clos.destroy-many');
    Route::get('master/indikator', [Admin\IndicatorController::class, 'index'])->name('indicators.index');
    Route::post('master/indikator', [Admin\IndicatorController::class, 'store'])->name('indicators.store');
    Route::put('master/indikator', [Admin\IndicatorController::class, 'updateMany'])->name('indicators.update-many');
    Route::put('master/indikator/rumus', [Admin\IndicatorController::class, 'formulas'])->name('indicators.formulas');
    Route::put('master/indikator/tampilan-form', [Admin\IndicatorController::class, 'formMode'])->name('indicators.form-mode');
    Route::delete('master/indikator', [Admin\IndicatorController::class, 'destroyMany'])->name('indicators.destroy-many');
    Route::get('master/rubrik-dokumen', [Admin\RubricController::class, 'index'])->name('rubrics.index');
    Route::post('master/rubrik-dokumen', [Admin\RubricController::class, 'store'])->name('rubrics.store');
    Route::put('master/rubrik-dokumen', [Admin\RubricController::class, 'updateMany'])->name('rubrics.update-many');
    Route::delete('master/rubrik-dokumen', [Admin\RubricController::class, 'destroyMany'])->name('rubrics.destroy-many');
    Route::get('master/rubrik-lisan', [Admin\OralRubricController::class, 'index'])->name('oral.index');
    Route::post('master/rubrik-lisan', [Admin\OralRubricController::class, 'store'])->name('oral.store');
    Route::put('master/rubrik-lisan', [Admin\OralRubricController::class, 'updateMany'])->name('oral.update-many');
    Route::delete('master/rubrik-lisan', [Admin\OralRubricController::class, 'destroyMany'])->name('oral.destroy-many');
    Route::get('master/rubrik-peer-review', [Admin\PeerRubricController::class, 'index'])->name('peer-rubric.index');
    Route::post('master/rubrik-peer-review', [Admin\PeerRubricController::class, 'store'])->name('peer-rubric.store');
    Route::put('master/rubrik-peer-review', [Admin\PeerRubricController::class, 'updateMany'])->name('peer-rubric.update-many');
    Route::delete('master/rubrik-peer-review', [Admin\PeerRubricController::class, 'destroyMany'])->name('peer-rubric.destroy-many');

    // F17
    Route::get('file-pendukung', [Admin\SupportFileController::class, 'index'])->name('files.index');
    Route::post('file-pendukung', [Admin\SupportFileController::class, 'store'])->name('files.store');
    Route::put('file-pendukung/{file}', [Admin\SupportFileController::class, 'update'])->name('files.update');
    Route::delete('file-pendukung/{file}', [Admin\SupportFileController::class, 'destroy'])->name('files.destroy');

    // F18
    Route::get('rekap-nilai', [Admin\RecapController::class, 'index'])->name('recap.index');
    Route::get('rekap-nilai/ekspor', [Admin\RecapController::class, 'export'])->name('recap.export');
    Route::get('raw-data-penilaian', [Admin\RawScoreController::class, 'index'])->name('raw-scores.index');

    // F49–F56
    Route::get('reminder', [Admin\ReminderController::class, 'index'])->name('reminders.index');
    Route::post('reminder/aturan', [Admin\ReminderController::class, 'store'])->name('reminders.store');
    Route::put('reminder/aturan/{rule}', [Admin\ReminderController::class, 'update'])->name('reminders.update');
    Route::delete('reminder/aturan/{rule}', [Admin\ReminderController::class, 'destroy'])->name('reminders.destroy');
    Route::post('reminder/log/{dispatch}/ulang', [Admin\ReminderController::class, 'retry'])->name('reminders.retry');
    Route::patch('reminder/aturan/{rule}/status', [Admin\ReminderController::class, 'toggle'])->name('reminders.toggle');
    Route::post('reminder/kirim-manual', [Admin\ReminderController::class, 'sendManual'])->middleware('throttle:5,1')->name('reminders.manual');
    Route::post('reminder/uji', [Admin\ReminderController::class, 'test'])->middleware('throttle:10,1')->name('reminders.test');

    // F40 — sinkronisasi dokumen ke Google Drive (status di menu Log)
    Route::post('dokumen/unggah-ulang', [Admin\DocumentController::class, 'retryMany'])->name('documents.retry-many');
    Route::delete('dokumen/{document}', [Admin\DocumentController::class, 'destroy'])->name('documents.destroy');
});

/* -------------------------------------------------------------- Mahasiswa */
Route::middleware(['auth', 'role:mahasiswa'])->prefix('mahasiswa')->name('mahasiswa.')->group(function () {
    Route::get('/', [Student\DashboardController::class, 'index'])->name('dashboard');

    // F21 / F24 — Tim Saya + registrasi tim bagi yang belum bertim (perubahan tim yang sudah terdaftar oleh admin)
    Route::get('tim', [Student\TeamController::class, 'show'])->name('team.show');
    Route::post('tim', [Student\TeamController::class, 'store'])->name('team.store');

    // F23 / F25 / F22
    Route::get('topik', [Student\TopicController::class, 'index'])->name('topic.index');
    Route::post('topik', [Student\TopicController::class, 'store'])->name('topic.store');
    Route::get('bank-topik', [Student\TopicBankController::class, 'index'])->name('bank.index');
    Route::post('bank-topik/{topic}/lamar', [Student\TopicBankController::class, 'apply'])->name('bank.apply');
    Route::delete('lamaran/{application}', [Student\TopicBankController::class, 'withdraw'])->name('bank.withdraw');

    // F26 / F33–F41
    Route::get('dokumen', [Student\DocumentController::class, 'index'])->name('documents.index');
    Route::post('dokumen/{milestone}', [Student\DocumentController::class, 'store'])->name('documents.store');

    // F27
    Route::get('bimbingan', [Student\LogbookController::class, 'index'])->name('logbooks.index');
    Route::post('bimbingan', [Student\LogbookController::class, 'store'])->name('logbooks.store');
    Route::put('bimbingan/{logbook}', [Student\LogbookController::class, 'update'])->name('logbooks.update');
    Route::delete('bimbingan/{logbook}', [Student\LogbookController::class, 'destroy'])->name('logbooks.destroy');

    // F29 — nilai akhir per tahapan Capstone dari dosen
    Route::get('penilaian', [Student\AssessmentController::class, 'index'])->name('assessments.index');

    // F28 / F29 / F30
    Route::get('peer-review', [Student\PeerReviewController::class, 'index'])->name('peer.index');
    Route::post('peer-review', [Student\PeerReviewController::class, 'store'])->name('peer.store');
    Route::get('qr', [Student\QrController::class, 'show'])->name('qr.show');
    Route::post('qr/baru', [Student\QrController::class, 'regenerate'])->middleware('throttle:5,1')->name('qr.regenerate');
    Route::get('qr.png', [Student\QrController::class, 'download'])->name('qr.download');
});

/* ------------------------------------------------------------------ Dosen */
Route::middleware(['auth', 'role:dosen'])->prefix('dosen')->name('dosen.')->group(function () {
    Route::get('/', [Lecturer\DashboardController::class, 'index'])->name('dashboard');

    // Ganti password sendiri (akun hasil impor memakai password default)
    Route::get('ganti-password', [Lecturer\PasswordController::class, 'edit'])->name('password.edit');
    Route::put('ganti-password', [Lecturer\PasswordController::class, 'update'])->middleware('throttle:10,1')->name('password.update');

    // F42 / F43
    Route::resource('topik', Lecturer\TopicController::class)->parameters(['topik' => 'topic'])->names('topics')->except('show');
    Route::get('pelamar', [Lecturer\ApplicationController::class, 'index'])->name('applications.index');
    Route::get('pelamar/topik/{topic}', [Lecturer\ApplicationController::class, 'show'])->name('applications.show');
    Route::post('pelamar/{application}', [Lecturer\ApplicationController::class, 'decide'])->name('applications.decide');

    // F44
    Route::get('tim', [Lecturer\TeamController::class, 'index'])->name('teams.index');
    Route::get('tim-bimbingan', [Lecturer\TeamController::class, 'byRole'])->defaults('role', 'pembimbing')->name('teams.supervised');
    Route::get('tim-uji', [Lecturer\TeamController::class, 'byRole'])->defaults('role', 'penguji')->name('teams.examined');
    // Report: tim bimbingan & uji yang belum / sudah mengumpulkan dokumen
    Route::get('report', [Lecturer\TeamController::class, 'report'])->name('report');

    // F46
    Route::get('bimbingan', [Lecturer\LogbookController::class, 'index'])->name('logbooks.index');
    Route::post('bimbingan/setujui-terpilih', [Lecturer\LogbookController::class, 'approveMany'])->name('logbooks.approve-many');
    Route::post('bimbingan/{logbook}', [Lecturer\LogbookController::class, 'review'])->name('logbooks.review');

    // F47 / F60
    Route::get('penilaian', [Lecturer\AssessmentController::class, 'index'])->name('assessments.index');
    // Penyesuaian Nilai (pembimbing): nilai akhir spesifik per mahasiswa bimbingan
    Route::get('penilaian-penyesuaian', [Lecturer\ScoreAdjustmentController::class, 'index'])->name('adjustments.index');
    Route::put('penilaian-penyesuaian/{team}/{student}', [Lecturer\ScoreAdjustmentController::class, 'update'])->name('adjustments.update');
    Route::get('penilaian/{team}/{component}', [Lecturer\AssessmentController::class, 'edit'])->name('assessments.edit');
    Route::put('penilaian/{team}/{component}', [Lecturer\AssessmentController::class, 'update'])->name('assessments.update');
    Route::put('penilaian/{team}/{component}/skor', [Lecturer\AssessmentController::class, 'scores'])->name('assessments.scores');
    Route::delete('penilaian/{team}/{component}/skor', [Lecturer\AssessmentController::class, 'destroyScores'])->name('assessments.scores.destroy');

    // F18 — Ekspor iGadis per kelas (semua dosen; tombol di halaman Penilaian): seluruh mahasiswa kelas terpilih
    Route::get('rekap-nilai/ekspor', [Lecturer\RecapController::class, 'export'])->name('recap.export');
});
