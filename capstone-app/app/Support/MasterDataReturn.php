<?php

namespace App\Support;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Formulir yang dipakai ulang di menu Master Data (tambah / ubah mahasiswa, dosen, tim, topik dosen) mengirim
 * _return=master-data: setelah tersimpan kembali ke halaman Master Data asal (tab & pencarian tetap), bukan ke menu biasa.
 */
final class MasterDataReturn
{
    public static function wanted(Request $request): bool
    {
        return $request->input('_return') === 'master-data';
    }

    public static function or(Request $request, RedirectResponse $default): RedirectResponse
    {
        if (! self::wanted($request)) {
            return $default;
        }
        $previous = url()->previous();

        return str_starts_with($previous, route('admin.master-data.index'))
            ? redirect()->to($previous)
            : redirect()->route('admin.master-data.index');
    }
}
