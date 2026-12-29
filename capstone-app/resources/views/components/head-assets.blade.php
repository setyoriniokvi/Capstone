{{-- Aset <head> bersama: ikon browser, CSS & JS (font Inter ikut di app.css, disajikan sendiri). Dipakai layout aplikasi dan halaman login.
     Ikon browser tetap di public/icons karena diminta browser lewat URL tetap; gambar aplikasi lain ada di resources/images. --}}
<link rel="icon" type="image/png" href="{{ asset('icons/favicon.png') }}">
<link rel="apple-touch-icon" href="{{ asset('icons/apple-touch-icon.png') }}">
@vite(['resources/css/app.css', 'resources/js/app.js'])
