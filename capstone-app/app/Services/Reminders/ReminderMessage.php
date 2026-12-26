<?php

namespace App\Services\Reminders;

use Carbon\CarbonInterface;

/** F52 — isi pesan pengingat dosen (subjek, pesan, dan data untuk workflow n8n). */
final class ReminderMessage
{
    /**
     * $template = pesan yang ditulis admin pada aturan reminder otomatis; variabelnya
     * (ReminderRule::PLACEHOLDERS) diganti data dosen & pekerjaan. Tanpa template (reminder manual) dipakai pesan bawaan.
     */
    public static function compose(array $job, ?string $template = null): array
    {
        $deadline = $job['deadline'];
        $remaining = $deadline ? self::remaining($deadline) : null;
        $lines = collect($job['items'])->map(fn ($i) => "• {$i}")->implode("\n");
        $deadlineText = $deadline ? $deadline->timezone(config('app.timezone'))->translatedFormat('l, j F Y H:i').' WIB' : null;

        return [
            'lecturer_name' => $job['lecturer']->name,
            'job_type' => $job['type'],
            'job_title' => $job['title'],
            'items' => $job['items'],
            'deadline' => $deadline?->toIso8601String(),
            'deadline_text' => $deadlineText,
            'remaining_text' => $remaining,
            'url' => $job['url'],
            'subject' => "[Capstone] {$job['title']}".($remaining ? " - sisa {$remaining}" : ''),
            'message' => self::text($job, $template, $lines, $deadlineText, $remaining),
        ];
    }

    private static function text(array $job, ?string $template, string $lines, ?string $deadlineText, ?string $remaining): string
    {
        return filled($template)
            ? strtr($template, [
                '{nama_dosen}' => $job['lecturer']->name,
                '{daftar_tim}' => $lines,
                '{deadline}' => $deadlineText ?? '-',
                '{sisa_waktu}' => $remaining ?? '-',
                '{tautan}' => $job['url'],
            ])
            : "Yth. {$job['lecturer']->name},\n\n"
                ."Pengingat Capstone: {$job['title']} belum diselesaikan untuk:\n{$lines}\n\n"
                .($deadlineText ? "Batas waktu: {$deadlineText}\nSisa waktu: {$remaining}\n\n" : '')
                ."Buka halaman pekerjaan: {$job['url']}\n\n"
                .'Pesan otomatis dari Capstone FRI Telkom University.';
    }

    private static function remaining(CarbonInterface $deadline): string
    {
        $minutes = max(0, (int) now()->diffInMinutes($deadline, false));
        $days = intdiv($minutes, 1440);
        $hours = intdiv($minutes % 1440, 60);

        return match (true) {
            $minutes === 0 => 'deadline sudah lewat',
            $days > 0 => "{$days} hari {$hours} jam",
            $hours > 0 => "{$hours} jam",
            default => "{$minutes} menit",
        };
    }
}
