<?php

namespace App\Services\Import;

/**
 * Daftar jenis impor dan kolom templatenya: data pengguna & tim (ImportService) serta data master penilaian
 * (CLO, indikator, rubrik dokumen — MasterImportService, kolom bobot mengikuti bentuk penilaian periode).
 */
final class ImportTemplates
{
    /** Jenis impor data master penilaian (diproses MasterImportService). */
    public static function isMaster(string $type): bool
    {
        return in_array($type, MasterImportService::TYPES, true);
    }

    /** @return list<string> kolom template / pratinjau jenis impor */
    public static function columns(string $type): array
    {
        return self::isMaster($type) ? app(MasterImportService::class)->columns($type) : ImportService::TEMPLATES[$type];
    }
}
