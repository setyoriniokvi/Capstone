<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\Team;
use Illuminate\Http\RedirectResponse;

/**
 * Ubah / hapus tim & kirim ulang tautan dilakukan dari Detail tim di beberapa halaman (Registrasi Tim, Monitoring
 * progres, menu Log). Setelah aksi, kembali ke halaman asal itu dan buka lagi detail timnya (?tim=); selain itu ke
 * Registrasi Tim.
 */
trait RedirectsToTeamDetail
{
    protected function returnToTeam(?Team $team): RedirectResponse
    {
        $previous = url()->previous();
        $from = collect([route('admin.monitoring.progress'), route('admin.logs.index')])
            ->first(fn ($url) => str_starts_with($previous, $url));
        if (! $from) {
            return redirect()->route('admin.teams.index', $team ? ['tim' => $team->id] : []);
        }
        parse_str((string) parse_url($previous, PHP_URL_QUERY), $query);
        unset($query['tim']);
        if ($team) {
            $query['tim'] = $team->id;
        }

        return redirect()->to($from.($query ? '?'.http_build_query($query) : ''));
    }
}
