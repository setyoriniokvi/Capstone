<?php

namespace App\Observers;

use App\Models\Period;
use App\Services\PeriodMasterData;
use App\Support\PeriodContext;

/**
 * Efek samping siklus hidup periode. Dipisah dari model agar model tidak bergantung pada service:
 *   - periode baru menyalin data master bawaan (Period::$masterSource = null; id periode hanya untuk penyalinan internal);
 *   - periode aktif berubah → konteks periode dosen & mahasiswa dihitung ulang.
 */
class PeriodObserver
{
    public function __construct(private readonly PeriodMasterData $masterData) {}

    public function created(Period $period): void
    {
        if ($period->masterSource !== false) {
            $this->masterData->copy($period->masterSource ?: null, $period->id);
        }
    }

    public function saved(Period $period): void
    {
        app()->forgetInstance('period.row'); // memo PeriodContext::remembered() tidak boleh memegang data lama
        if ($period->wasChanged('is_active') || $period->wasRecentlyCreated) {
            PeriodContext::refresh(periodsChanged: true);
        }
    }

    public function deleted(Period $period): void
    {
        app()->forgetInstance('period.row');
    }
}
