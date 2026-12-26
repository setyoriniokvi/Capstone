<?php

namespace App\Support;

final class PhoneNumber
{
    /** Nomor dalam format internasional tanpa tanda "+" (0812… / 812… → 62812…), kosong bila tidak ada angka. */
    public static function international(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return match (true) {
            $digits === '' => '',
            str_starts_with($digits, '0') => '62'.substr($digits, 1),
            str_starts_with($digits, '8') => '62'.$digits,
            default => $digits,
        };
    }
}
