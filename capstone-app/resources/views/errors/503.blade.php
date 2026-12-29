{{-- 503 — sama dengan halaman bawaan Laravel, tetapi menampilkan alasan dari abort(503, '…') (mis. file Google Drive
     tidak dapat diambil) agar pengguna tahu apa yang terjadi. Pesan hanya berasal dari kode aplikasi, bukan detail error. --}}
@extends('errors::minimal')

@section('title', 'Layanan tidak tersedia')
@section('code', '503')
@section('message')
    @php $reason = isset($exception) ? $exception->getMessage() : ''; @endphp
    {{ filled($reason) && $reason !== 'Service Unavailable' ? $reason : 'Layanan sedang tidak tersedia. Coba lagi nanti.' }}
@endsection
