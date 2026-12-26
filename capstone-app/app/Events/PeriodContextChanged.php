<?php

namespace App\Events;

/**
 * Periode konteks berganti atau datanya berubah (lihat App\Support\PeriodContext). Pendengarnya didaftarkan di
 * AppServiceProvider, sehingga PeriodContext tidak perlu mengenal siapa saja yang bergantung padanya.
 */
class PeriodContextChanged {}
