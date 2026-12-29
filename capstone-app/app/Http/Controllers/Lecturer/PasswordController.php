<?php

namespace App\Http\Controllers\Lecturer;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Dosen dan admin fakultas mengganti password sendiri (menu profil → Ganti Password). Akun dosen hasil impor memakai
 * password default (config capstone.lecturer_default_password) sampai diganti di sini.
 * Rute: dosen.password.* dan admin.password.* (hanya role admin).
 */
class PasswordController extends Controller
{
    public function edit(Request $request): View
    {
        return view('dosen.password', [
            'usesDefault' => $request->user()->usesDefaultPasswordCached(),
            'area' => self::area($request),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', 'min:8', 'max:100', 'confirmed', 'different:current_password'],
        ], [
            'current_password.required' => 'Isi password saat ini.',
            'current_password.current_password' => 'Password saat ini salah.',
            'password.required' => 'Isi password baru.',
            'password.min' => 'Password baru minimal 8 karakter.',
            'password.confirmed' => 'Konfirmasi password baru tidak sama.',
            'password.different' => 'Password baru harus berbeda dari password saat ini.',
        ]);
        if ($data['password'] === config('capstone.lecturer_default_password')) {
            return back()->withErrors(['password' => 'Jangan memakai password default. Pilih password lain.']);
        }

        // Perangkat lain (sesi & "ingat saya") dikeluarkan oleh User::revokeOtherSessions(); perangkat ini tetap masuk.
        $user->forceFill(['password' => $data['password']])->save();
        $request->session()->forget(User::defaultPasswordSessionKey($user->id));
        if ($request->cookies->has(Auth::guard()->getRecallerName())) {
            Auth::login($user, remember: true); // terbitkan ulang cookie "ingat saya" perangkat ini dengan token baru
        }
        ActivityLog::record('change_password');

        return redirect()->route(self::area($request).'.password.edit')->with('status', 'Password berhasil diganti.');
    }

    /** Awalan nama rute sesuai peran: "admin" untuk admin fakultas, selain itu "dosen". */
    private static function area(Request $request): string
    {
        return $request->user()->isFacultyAdmin() ? 'admin' : 'dosen';
    }
}
