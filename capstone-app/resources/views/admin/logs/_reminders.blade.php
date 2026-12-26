{{-- Log Reminder (dulu kartu "Riwayat pengiriman" di Reminder Otomatis): pengiriman reminder ke dosen periode ini —
 otomatis (aturan Reminder Otomatis) maupun manual (Report & Reminder / Kirim Manual). Cari (Enter) · Sort · Status ·
 Kanal; Kirim ulang untuk yang gagal / dibatalkan (admin.reminders.retry). Butuh $dispatches. --}}
<section class="panel">
    <div class="panel-head">
        <h2 class="panel-title">Riwayat pengiriman reminder</h2>
        {{-- Cari (Enter) · Sort · Status · Kanal sebaris --}}
        <x-filter-bar :action="route('admin.logs.index')">
            <input type="hidden" name="tab" value="reminder">
            <div class="min-w-[12rem] flex-1"><label class="sr-only" for="cari-pengiriman">Cari</label>
                <input id="cari-pengiriman" type="search" name="q" value="{{ request('q') }}" class="input" placeholder="Nama dosen, penerima, pekerjaan"></div>
            <x-sort-by mode="server" id="urut-pengiriman" default="waktu" dir="desc" :options="['waktu' => 'Waktu', 'nama' => 'Dosen', 'kategori' => 'Kategori (Status)']" />
            <div><label class="sr-only" for="status">Status</label>
                <select id="status" name="status" class="input"><option value="">Semua status</option>@foreach (['antre', 'diproses', 'terkirim', 'gagal', 'dibatalkan'] as $s)<option value="{{ $s }}" @selected(request('status') === $s)>{{ ucfirst($s) }}</option>@endforeach</select></div>
            <div><label class="sr-only" for="kanal">Kanal</label>
                <select id="kanal" name="kanal" class="input"><option value="">Semua kanal</option><option value="email" @selected(request('kanal') === 'email')>Email</option><option value="whatsapp" @selected(request('kanal') === 'whatsapp')>WhatsApp</option></select></div>
        </x-filter-bar>
    </div>
    @if ($dispatches->isEmpty())
        <x-empty :title="request()->filled('q') || request()->filled('status') || request()->filled('kanal') ? 'Tidak ada pengiriman yang cocok' : 'Belum ada pengiriman reminder'" icon="paper-airplane" />
    @else
        <x-scroll-pager>
            <table class="data-table">
                <thead><tr><th>Waktu</th><th>Dosen</th><th>Pekerjaan</th><th>Kanal</th><th>Pemicu</th><th>Status</th><th>Percobaan</th><th></th></tr></thead>
                <tbody>
                    @foreach ($dispatches as $d)
                        <tr>
                            <td class="whitespace-nowrap text-sm">{{ $d->created_at->translatedFormat('j M H:i') }}@if ($d->sent_at)<p class="text-caption text-muted">terkirim {{ $d->sent_at->translatedFormat('j M H:i') }}</p>@endif</td>
                            <td><p class="font-medium">{{ $d->lecturer?->name }}</p><p class="code text-muted">{{ $d->recipient ?: '—' }}</p></td>
                            <td class="max-w-[16rem] text-sm">{{ $d->payload['job_title'] ?? config('capstone.reminder_job_types.'.$d->job_type) }}<p class="text-caption text-muted">{{ implode(', ', array_slice($d->payload['items'] ?? [], 0, 3)) }}</p></td>
                            <td>{{ $d->channel === 'email' ? 'Email' : 'WhatsApp' }}</td>
                            <td class="capitalize">{{ $d->trigger }}</td>
                            <td><x-badge :status="$d->status" />@if ($d->last_error)<p class="mt-1 max-w-[14rem] text-caption text-muted">{{ $d->last_error }}</p>@endif</td>
                            <td class="tabular">{{ $d->attempts }}</td>
                            <td>@if (in_array($d->status, ['gagal', 'dibatalkan']) && $d->recipient)<form method="POST" action="{{ route('admin.reminders.retry', $d) }}">@csrf<button class="btn btn-ghost btn-sm">Kirim ulang</button></form>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-scroll-pager>
        {{ $dispatches->links() }}
    @endif
</section>
