<?php

namespace App\Services\Reminders;

use App\Models\Period;
use App\Models\ReminderDispatch;
use App\Models\ReminderRule;
use App\Models\User;
use App\Support\PeriodContext;
use App\Support\PhoneNumber;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * F50–F57 — antrean pengingat dosen (tabel reminder_dispatches): dibuat otomatis saat ambang waktu tercapai atau manual
 * oleh admin, diambil pengirim (workflow n8n atau ReminderSender), lalu dicatat hasilnya.
 */
class ReminderQueue
{
    public function __construct(private readonly PendingWork $work) {}

    /**
     * F50 / F54 — antrekan pengingat yang sudah mencapai ambang waktu, tanpa duplikat. Beberapa periode boleh aktif
     * bersamaan: setiap periode aktif memakai aturan reminder & pekerjaannya sendiri.
     */
    public function queueDue(?CarbonInterface $now = null): int
    {
        $now ??= now();

        return Period::query()->where('is_active', true)->get()
            ->sum(fn (Period $period) => PeriodContext::using($period, fn () => $this->queueDueFor($period, $now)));
    }

    private function queueDueFor(Period $period, CarbonInterface $now): int
    {
        $created = 0;
        $rules = ReminderRule::query()->where('is_active', true)->get();
        if ($rules->isEmpty()) {
            return 0;
        }

        $jobs = $this->work->lecturerJobs($period);

        foreach ($rules as $rule) {
            // Aturan penilaian berlaku untuk satu bentuk penilaian (component); jenis lain untuk semua pekerjaannya.
            $matching = $jobs->where('type', $rule->job_type)
                ->when($rule->component, fn ($c) => $c->where('component', $rule->component));
            foreach ($matching as $job) {
                $deadline = $job['deadline'];
                if (! $deadline || $now->greaterThanOrEqualTo($deadline) || $now->lessThan($deadline->copy()->subHours($rule->hours_before))) {
                    continue;
                }

                foreach ($rule->channels as $channel) {
                    $dispatch = ReminderDispatch::query()->firstOrCreate(
                        ['dedupe_key' => "{$job['ref']}|rule:{$rule->id}|{$channel}"],
                        $this->dispatchAttributes($job, $channel, 'otomatis', $rule->id, null, $rule->message)
                    );
                    $created += (int) $dispatch->wasRecentlyCreated;
                }
            }
        }

        return $created;
    }

    /**
     * F12 — reminder manual penilaian ke dosen terpilih, di periode yang sedang dibuka admin.
     *
     * @return int jumlah pengingat yang masuk antrean
     */
    public function queueManual(Collection $lecturers, array $channels, User $admin): int
    {
        $period = PeriodContext::period() ?? Period::active();
        $count = 0;

        foreach ($lecturers as $lecturer) {
            foreach ($this->manualJobs($period, $lecturer) as $job) {
                foreach ($channels as $channel) {
                    ReminderDispatch::create(
                        ['dedupe_key' => "manual|{$job['ref']}|{$channel}|".now()->format('YmdHis').'|'.$lecturer->id]
                        + $this->dispatchAttributes($job, $channel, 'manual', null, $admin)
                    );
                    $count++;
                }
            }
        }

        if (config('capstone.automation.sender') === 'n8n') {
            $this->pingWorkflow();
        }

        return $count;
    }

    /** Penilaian yang punya jadwal pengisian; bila tidak ada, ringkasan semua penilaian yang belum diisi. */
    private function manualJobs(Period $period, User $lecturer): Collection
    {
        $scheduled = $this->work->lecturerJobs($period, $lecturer->id)->where('type', 'penilaian');

        return $scheduled->isNotEmpty() ? $scheduled : collect([$this->work->manualAssessmentJob($period, $lecturer)])->filter();
    }

    /**
     * F53 / F57 — ambil antrean untuk dikirim (n8n atau ReminderSender). Pekerjaan diperiksa ulang sebelum dikirim;
     * bila sudah selesai, pengingat dibatalkan.
     */
    public function claim(int $limit = 50): Collection
    {
        $this->queueDue();
        $this->releaseStaleClaims();
        $candidates = $this->candidates($limit);
        // Pesan reminder otomatis = pesan yang ditulis admin pada aturannya
        $messages = ReminderRule::query()->withoutGlobalScope('period')->whereIn('id', $candidates->pluck('reminder_rule_id')->filter())->pluck('message', 'id');

        $jobsByLecturer = [];
        $claimed = collect();
        foreach ($candidates as $dispatch) {
            $job = $this->currentJob($dispatch, $jobsByLecturer);
            if (! $job || $job['items'] === []) {
                $dispatch->update(['status' => 'dibatalkan', 'last_error' => 'Pekerjaan sudah diselesaikan sebelum pengingat dikirim.']);

                continue;
            }
            if (! $this->markClaimed($dispatch)) {
                continue;
            }

            $payload = ReminderMessage::compose($job, $messages[$dispatch->reminder_rule_id] ?? null);
            $dispatch->update(['payload' => $payload]);
            $claimed->push(['id' => $dispatch->id, 'channel' => $dispatch->channel, 'recipient' => $dispatch->recipient] + $payload);
        }

        return $claimed;
    }

    /** Pengingat yang diambil tetapi tidak dilaporkan hasilnya dalam 30 menit dikembalikan ke antrean. */
    private function releaseStaleClaims(): void
    {
        ReminderDispatch::query()->where('status', 'diproses')
            ->where('claimed_at', '<', now()->subMinutes(30))
            ->update(['status' => 'antre']);
    }

    /** Pengingat yang siap dikirim: masih antre, atau gagal dan belum mencapai batas percobaan. */
    private function candidates(int $limit): Collection
    {
        $max = (int) config('capstone.automation.max_attempts', 3);

        return ReminderDispatch::query()
            ->where('recipient', '!=', '')
            ->where(fn ($q) => $q->where('status', 'antre')
                ->orWhere(fn ($q) => $q->where('status', 'gagal')->where('attempts', '<', $max)))
            ->with('lecturer')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Pekerjaan sebuah pengingat menurut data terbaru di periode antrean tersebut (null = sudah selesai).
     *
     * @param  array<string, Collection>  $jobsByLecturer  pekerjaan yang sudah dihitung, agar tidak dihitung ulang per pengingat
     */
    private function currentJob(ReminderDispatch $dispatch, array &$jobsByLecturer): ?array
    {
        return PeriodContext::using($dispatch->period_id, function () use ($dispatch, &$jobsByLecturer) {
            $period = $dispatch->period_id ? Period::query()->find($dispatch->period_id) : null;
            if ($dispatch->trigger === 'manual' && str_starts_with($dispatch->job_ref, 'manual:')) {
                return $period ? $this->work->manualAssessmentJob($period, $dispatch->lecturer) : null;
            }
            $jobs = $jobsByLecturer["{$dispatch->period_id}:{$dispatch->lecturer_id}"] ??= $this->work->lecturerJobs($period, $dispatch->lecturer_id);

            return $jobs->firstWhere('ref', $dispatch->job_ref);
        });
    }

    /** Tandai sedang diproses; false bila sudah diambil proses lain. */
    private function markClaimed(ReminderDispatch $dispatch): bool
    {
        return DB::table('reminder_dispatches')->where('id', $dispatch->id)
            ->whereIn('status', ['antre', 'gagal'])
            ->update(['status' => 'diproses', 'claimed_at' => now(), 'attempts' => $dispatch->attempts + 1, 'updated_at' => now()]) > 0;
    }

    /** F55 — hasil pengiriman dari n8n. */
    public function report(ReminderDispatch $dispatch, bool $success, ?string $error = null): void
    {
        $dispatch->update($success
            ? ['status' => 'terkirim', 'sent_at' => now(), 'last_error' => null]
            : ['status' => 'gagal', 'last_error' => mb_substr((string) $error, 0, 1000)]);
    }

    /** Kirim ulang dari awal, ke kontak dosen yang terbaru (nomor / email bisa sudah dibetulkan sejak gagal). */
    public function requeue(ReminderDispatch $dispatch): void
    {
        $dispatch->update([
            'status' => 'antre', 'attempts' => 0, 'last_error' => null,
            'recipient' => $this->recipient($dispatch->lecturer, $dispatch->channel) ?: $dispatch->recipient,
        ]);
    }

    private function recipient(User $lecturer, string $channel): string
    {
        return $channel === 'email' ? (string) $lecturer->email : (string) PhoneNumber::international($lecturer->waNumber());
    }

    private function dispatchAttributes(array $job, string $channel, string $trigger, ?int $ruleId, ?User $admin = null, ?string $template = null): array
    {
        $recipient = $this->recipient($job['lecturer'], $channel);

        return [
            'period_id' => PeriodContext::id(),
            'job_type' => $job['type'],
            'job_ref' => $job['ref'],
            'lecturer_id' => $job['lecturer']->id,
            'reminder_rule_id' => $ruleId,
            'trigger' => $trigger,
            'channel' => $channel,
            'recipient' => $recipient,
            'payload' => ReminderMessage::compose($job, $template),
            'deadline_at' => $job['deadline'],
            'status' => $recipient === '' ? 'gagal' : 'antre',
            'last_error' => $recipient === '' ? ($channel === 'email' ? 'Email dosen kosong.' : 'Nomor WhatsApp dosen kosong.') : null,
            'created_by' => $admin?->id,
        ];
    }

    /** Memicu workflow n8n segera (opsional). Gagal memicu tidak membatalkan antrean. */
    private function pingWorkflow(): void
    {
        $url = config('capstone.automation.webhook_url');
        if (! $url) {
            return;
        }

        try {
            Http::timeout(5)->withHeaders(['X-Automation-Token' => (string) config('capstone.automation.token')])->post($url, ['source' => 'manual']);
        } catch (Throwable) {
            // Antrean tetap diambil pada jadwal pemeriksaan berikutnya.
        }
    }
}
