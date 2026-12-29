{{-- Aturan semua tabel: bungkus dengan komponen ini. Bila tabel lebih lebar dari layar (sampai mobile), muncul scrollbar
     horizontal di bawah tabel dan tombol bulat < (kiri) / > (kanan) di tengah tinggi tabel yang menggeser sekitar satu
     layar (Alpine "scrollPager"). Tiap tombol hilang bila sisi itu sudah mentok. Beri tabel lebar minimum (min-w-*)
     agar isinya tidak terhimpit di layar sempit.
     Bekukan kolom (semua tabel, layar ≥ sm): kotak centang "Bekukan kolom" di atas tabel hanya tampil bila tabel bisa
     digeser ke samping. Mencentangnya membuka popup pilihan kolom (tombol Bekukan di bawahnya); menghapus centang
     melepas kolom beku; "Ubah kolom" mengganti pilihan. Pilihan diingat per tabel di browser.
     freeze="N" : pilihan awal = N kolom pertama (kolom identitas, mis. No + Topik, NIM + Nama) dan langsung dibekukan.
     Tanpa freeze: tidak ada kolom beku sampai pengguna memilihnya. --}}
@props(['freeze' => 0])
@php
    $btn = 'absolute top-1/2 z-10 grid h-11 w-11 -translate-y-1/2 place-items-center rounded-full border border-rule bg-surface text-ink shadow-panel hover:bg-sunken focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand';
    $titleId = 'bekukan-'.\Illuminate\Support\Str::random(8);
@endphp
<div x-data="scrollPager" data-scroll-pager data-freeze="{{ (int) $freeze }}" {{ $attributes->merge(['class' => 'relative']) }}>
    <div x-show="showFreezeBar" x-cloak class="flex flex-wrap items-center justify-end gap-x-4 gap-y-1 border-b border-rule px-4 py-2 text-sm sm:px-6">
        <span x-show="frozenOn" x-text="frozenSummary" class="text-muted"></span>
        <button type="button" x-show="frozenOn" class="link min-h-[32px] text-sm" @click="openFreeze">Ubah kolom</button>
        <label class="flex cursor-pointer items-center gap-2 text-ink">
            <input type="checkbox" class="checkbox" :checked="frozenOn" @click.prevent="toggleFreeze">
            Bekukan kolom
        </label>
    </div>

    {{-- Popup pilih kolom: dipindah ke <body> (tabel bisa berada di dalam modal lain / formulir) --}}
    <template x-teleport="body">
        <div x-cloak x-show="freezeOpen" class="dialog-scrim" @click.self="closeFreeze" @keydown.escape.window="closeFreeze"
             x-transition:enter="motion-fade" x-transition:enter-start="opacity-0" x-transition:leave="motion-fade" x-transition:leave-end="opacity-0">
            <div class="dialog-sheet motion-rise flex max-h-[92vh] flex-col sm:max-w-md" role="dialog" aria-modal="true" aria-labelledby="{{ $titleId }}">
                <div class="flex shrink-0 items-center justify-between gap-3 border-b border-rule px-5 py-4 sm:px-6">
                    <h2 id="{{ $titleId }}" class="min-w-0 text-lg font-semibold text-ink">Bekukan kolom</h2>
                    <button type="button" class="-mr-2 grid h-10 w-10 shrink-0 place-items-center rounded-full text-muted hover:bg-sunken hover:text-ink" @click="closeFreeze" aria-label="Tutup">
                        <x-heroicon-o-x-mark class="h-5 w-5" />
                    </button>
                </div>
                <div class="min-h-0 overflow-y-auto overscroll-contain px-5 py-4 sm:px-6">
                    <p class="text-sm text-muted">Pilih kolom yang tetap terlihat saat tabel digeser ke samping.</p>
                    <ul class="mt-3 divide-y divide-rule rounded-lg border border-rule">
                        <template x-for="column in freezeColumns" :key="column.index">
                            <li>
                                <label class="flex min-h-[44px] cursor-pointer items-center gap-3 px-3 text-sm text-ink hover:bg-sunken">
                                    <input type="checkbox" class="checkbox" :value="column.index" :checked="column.checked" @change="pickColumn">
                                    <span x-text="column.label"></span>
                                </label>
                            </li>
                        </template>
                    </ul>
                </div>
                <div class="flex shrink-0 justify-end gap-3 border-t border-rule px-5 py-4 sm:px-6">
                    <button type="button" class="btn btn-ghost" @click="closeFreeze">Batal</button>
                    <button type="button" class="btn btn-primary disabled:cursor-not-allowed disabled:opacity-50" :disabled="noneChosen" @click="applyChoice">Bekukan</button>
                </div>
            </div>
        </div>
    </template>

    <button type="button" x-show="canLeft" x-cloak x-transition.opacity @click="left" aria-label="Geser tabel ke kiri" class="{{ $btn }} left-3">
        <x-heroicon-o-chevron-left class="h-5 w-5" />
    </button>
    <button type="button" x-show="canRight" x-cloak x-transition.opacity @click="right" aria-label="Geser tabel ke kanan" class="{{ $btn }} right-3">
        <x-heroicon-o-chevron-right class="h-5 w-5" />
    </button>
    <div x-ref="scroller" @scroll.passive="update" class="scroll-x-visible">
        {{ $slot }}
    </div>
</div>
