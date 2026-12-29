<?php

use App\Services\DeadlineNotifier;
use App\Services\LocalDocumentPruner;
use App\Services\MasterData\MasterDataLogger;
use App\Services\Reminders\ReminderSender;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
| F48 — notifikasi deadline yang mendekat bagi mahasiswa (dalam aplikasi).
| Pengingat dosen: REMINDER_SENDER=app → capstone:send-reminders (WhatsApp Fonnte & email); n8n → workflow n8n.
| Jalankan scheduler di server: * * * * * php artisan schedule:run
*/
Artisan::command('capstone:notify-deadlines {--hours=48}', function (DeadlineNotifier $notifier) {
    $this->info($notifier->send((int) $this->option('hours')).' notifikasi deadline dikirim.');
})->purpose('Kirim notifikasi deadline milestone yang mendekat ke mahasiswa');

Schedule::command('capstone:notify-deadlines')->hourly()->withoutOverlapping();

// F50–F55 — antrekan pengingat dosen yang mencapai ambang waktu lalu kirim (WhatsApp lewat Fonnte, email lewat SMTP).
Artisan::command('capstone:send-reminders {--limit=50}', function (ReminderSender $sender) {
    if (! $sender->enabled()) {
        $this->warn('REMINDER_SENDER bukan "app"; pengingat dikirim oleh workflow n8n.');

        return;
    }
    $result = $sender->sendQueued((int) $this->option('limit'));
    $this->info("{$result['sent']} pengingat terkirim, {$result['failed']} gagal.");
})->purpose('Kirim pengingat dosen (WhatsApp Fonnte & email) yang sudah waktunya');

Schedule::command('capstone:send-reminders')->everyFiveMinutes()->withoutOverlapping()
    ->when(fn () => config('capstone.automation.sender') === 'app');

// Antrean (sinkronisasi Google Drive) di hosting tanpa worker permanen: diproses tiap menit oleh cron schedule:run.
// Berjalan di latar belakang agar jadwal lain tidak menunggu; satu worker sekaligus (kunci kedaluwarsa 15 menit).
Schedule::command('queue:work --stop-when-empty --max-time=50 --sleep=1')
    ->everyMinute()->runInBackground()->withoutOverlapping(15)
    ->when(fn () => config('capstone.queue_via_scheduler'));

// Master Data: catat data lama yang belum punya log (aman diulang; migration sudah menjalankannya sekali).
Artisan::command('capstone:backfill-master-data', function (MasterDataLogger $logger) {
    $this->info('Log ditambahkan: '.$logger->backfill());
})->purpose('Isi Master Data dengan data yang sudah ada di database');

// Google Drive: bersihkan salinan lokal dokumen yang sudah tersinkron. --dry-run = hanya hitung.
Artisan::command('capstone:prune-local-documents {--dry-run}', function (LocalDocumentPruner $pruner) {
    $dryRun = (bool) $this->option('dry-run');
    $result = $pruner->prune($dryRun);
    $this->info(($dryRun ? 'Akan dihapus: ' : 'Dihapus: ')."{$result['files']} file (".round($result['bytes'] / 1048576, 2).' MB).');
})->purpose('Hapus salinan lokal dokumen yang sudah tersinkron ke Google Drive');
