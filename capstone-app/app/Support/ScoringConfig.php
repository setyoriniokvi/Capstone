<?php

namespace App\Support;

use App\Models\AssessmentComponent;
use App\Models\PeerAspect;
use App\Models\ScoreRule;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Mencerminkan data master penilaian periode konteks ke config, agar seluruh kode membaca satu sumber:
 *   - bentuk penilaian  → config('capstone.components')
 *   - rubrik peer review → config('capstone.peer_aspects') & config('peer_rubric')
 * Dimuat saat aplikasi boot dan setiap kali periode konteks berganti (event PeriodContextChanged). Bila tabel belum
 * tersedia atau masih kosong, dipakai isi bawaan file config.
 */
final class ScoringConfig
{
    /** Rubrik peer review bawaan file config, disimpan sebelum pertama kali ditimpa. */
    private static ?array $defaultPeerRubric = null;

    public static function load(): void
    {
        self::loadComponents();
        self::loadPeerRubric();
        ScoreRule::flush();
    }

    /** Muat ulang bentuk penilaian (juga dipanggil setelah admin mengubahnya). */
    public static function loadComponents(): void
    {
        $components = self::rows(AssessmentComponent::class)
            ->mapWithKeys(fn (AssessmentComponent $component) => [$component->key => [
                'label' => $component->label,
                'role' => $component->roles[0] ?? null,
                'roles' => $component->roles,
                'document_types' => $component->document_types ?? [],
                'formula' => AssessmentComponent::normalizeFormula($component->formula),
            ]])->all();

        config(['capstone.components' => $components ?: self::defaultComponents()]);
    }

    /** Muat ulang rubrik peer review. */
    public static function loadPeerRubric(): void
    {
        self::$defaultPeerRubric ??= [
            'capstone.peer_aspects' => config('capstone.peer_aspects'),
            'peer_rubric' => config('peer_rubric'),
        ];
        $aspects = self::rows(PeerAspect::class);

        config($aspects->isEmpty() ? self::$defaultPeerRubric : [
            'capstone.peer_aspects' => $aspects->mapWithKeys(fn (PeerAspect $aspect) => [$aspect->key => $aspect->name])->all(),
            'peer_rubric' => $aspects->mapWithKeys(fn (PeerAspect $aspect) => [$aspect->key => [
                'definition' => $aspect->definition,
                'levels' => $aspect->levelDescriptions(),
            ]])->all(),
        ]);
    }

    /** @param  class-string<AssessmentComponent|PeerAspect>  $model */
    private static function rows(string $model): Collection
    {
        try {
            return $model::query()->orderBy('sort_order')->orderBy('id')->get();
        } catch (Throwable) {
            return collect(); // tabel belum dimigrasikan (aplikasi boot sebelum migrasi)
        }
    }

    private static function defaultComponents(): array
    {
        return collect(config('capstone.default_components'))->map(fn (array $c) => $c + ['roles' => [$c['role']]])->all();
    }
}
