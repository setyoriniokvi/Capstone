{{-- Isian milestone. Jenis milestone: Dokumen (jenis dokumen + ukuran maksimal file + tipe file; masuk pengumpulan mahasiswa) atau
     Lainnya (tahapan seperti registrasi tim; hanya tampil di dashboard & timeline). Alpine "milestoneCategory".
     $draft (periode baru, belum tersimpan): form tidak dikirim ke server — isiannya disimpan ke draf periode
     (Alpine "periodDraft" saveMilestone) dan ikut terkirim bersama tombol "Buat Periode". --}}
@php
    $draft ??= false;
    $uid = $draft ? 'draft' : ($m->id ?? 'new');
    $category = $draft ? 'dokumen' : old('category', $m->exists ? $m->category() : 'dokumen');
@endphp
<form @if ($draft) data-draft-milestone @submit.prevent="saveMilestone" @else method="POST" action="{{ $action }}" @endif x-data="milestoneCategory" data-category="{{ $category }}" class="grid gap-3 sm:grid-cols-6">
    @unless ($draft)
        @csrf
        @if ($method === 'PUT') @method('PUT') @endif
    @endunless
    <div class="sm:col-span-3">
        <label class="field-label" for="m-name-{{ $uid }}">Nama milestone<span class="text-bad-ink" aria-hidden="true"> *</span></label>
        <input id="m-name-{{ $uid }}" name="name" class="input" value="{{ $m->name }}" required placeholder="Pengumpulan Proposal">
    </div>
    <div class="sm:col-span-3">
        <label class="field-label" for="m-cat-{{ $uid }}">Jenis milestone<span class="text-bad-ink" aria-hidden="true"> *</span></label>
        <select id="m-cat-{{ $uid }}" name="category" class="input" @change="change">
            @foreach (config('capstone.milestone_categories') as $k => $l)
                <option value="{{ $k }}" @selected($category === $k)>{{ $l }}</option>
            @endforeach
        </select>
    </div>

    {{-- Dokumen: jenis dokumen + ukuran maksimal file + tipe file --}}
    <div class="sm:col-span-3" x-show="isDocument">
        <label class="field-label" for="m-doc-{{ $uid }}">Jenis dokumen<span class="text-bad-ink" aria-hidden="true"> *</span></label>
        <select id="m-doc-{{ $uid }}" name="document_type" class="input" :disabled="isOther">
            @foreach (config('capstone.document_types') as $k => $l)
                <option value="{{ $k }}" @selected($m->document_type === $k)>{{ $l }}</option>
            @endforeach
        </select>
    </div>
    <div class="sm:col-span-3" x-show="isDocument">
        <label class="field-label" for="m-size-{{ $uid }}">Ukuran maksimal file<span class="text-bad-ink" aria-hidden="true"> *</span></label>
        <select id="m-size-{{ $uid }}" name="max_size_mb" class="input" :disabled="isOther">
            @foreach (\App\Models\Milestone::SIZE_CHOICES as $mb)
                <option value="{{ $mb }}" @selected($m->maxSizeMb() === $mb)>{{ $mb }} MB</option>
            @endforeach
        </select>
    </div>
    <fieldset class="sm:col-span-6" x-show="isDocument">
        <legend class="field-label">Tipe file yang diizinkan<span class="text-bad-ink" aria-hidden="true"> *</span></legend>
        <div class="flex flex-wrap gap-x-5 gap-y-1">
            @foreach (config('capstone.document_file_types') as $ext => $typeLabel)
                <label class="flex min-h-[40px] items-center gap-2 text-sm">
                    <input type="checkbox" class="checkbox" name="allowed_types[]" value="{{ $ext }}" @checked(in_array($ext, $m->fileTypes(), true)) :disabled="isOther">{{ $typeLabel }}
                </label>
            @endforeach
        </div>
    </fieldset>

    {{-- Lainnya: tahapan (menentukan fitur yang dibuka, mis. registrasi tim) --}}
    <div class="sm:col-span-6" x-show="isOther" x-cloak>
        <label class="field-label" for="m-kind-{{ $uid }}">Tahapan<span class="text-bad-ink" aria-hidden="true"> *</span></label>
        <select id="m-kind-{{ $uid }}" name="kind" class="input sm:max-w-sm" :disabled="isDocument">
            {{-- Bimbingan, Sidang Capstone & Pameran tidak ditawarkan lagi; milestone lama yang sudah memakainya tetap menampilkan pilihannya --}}
            @foreach (collect(config('capstone.milestone_kinds'))->except(['dokumen', ...array_diff(['bimbingan', 'sidang', 'pameran'], [$m->kind])]) as $k => $l)
                <option value="{{ $k }}" @selected($m->kind === $k)>{{ $l }}</option>
            @endforeach
        </select>
        <p class="field-hint">Hanya tampil di dashboard &amp; timeline, sekaligus membuka tahap tersebut (mis. registrasi tim) sesuai tanggalnya.</p>
    </div>

    <div class="sm:col-span-3">
        <label class="field-label" for="m-start-{{ $uid }}">Dibuka<span class="text-bad-ink" aria-hidden="true"> *</span></label>
        <input id="m-start-{{ $uid }}" type="datetime-local" name="starts_at" class="input" value="{{ $m->starts_at?->format('Y-m-d\TH:i') }}" required>
    </div>
    <div class="sm:col-span-3">
        <label class="field-label" for="m-due-{{ $uid }}">Deadline<span class="text-bad-ink" aria-hidden="true"> *</span></label>
        <input id="m-due-{{ $uid }}" type="datetime-local" name="due_at" class="input" value="{{ $m->due_at?->format('Y-m-d\TH:i') }}" required aria-describedby="m-due-hint-{{ $uid }}">
        <p id="m-due-hint-{{ $uid }}" class="field-hint">Minggu milestone dihitung otomatis dari tanggal deadline.</p>
    </div>
    <div class="sm:col-span-5">
        <label class="field-label" for="m-desc-{{ $uid }}">Keterangan <span class="font-normal text-muted">(opsional)</span></label>
        <input id="m-desc-{{ $uid }}" name="description" class="input" value="{{ $m->description }}">
    </div>
    <div class="flex items-end sm:col-span-1">
        <button class="btn btn-primary w-full">{{ $submit }}</button>
    </div>
</form>
