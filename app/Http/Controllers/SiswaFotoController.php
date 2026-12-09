<?php

namespace App\Http\Controllers;

use App\Models\Kelas;
use App\Models\Kelassiswa;
use App\Models\PenugasanMengajar;
use App\Models\Siswa;
use App\Models\User;
use App\Models\Walimurid;
use App\Services\FotoSiswaService;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Menyajikan foto profil siswa dari storage privat.
 *
 * Akses: pemilik, siswa satu kelas, guru yang mengampu/wali kelas siswa,
 * wali murid dengan relasi verified-aktif, serta admin/superadmin.
 */
class SiswaFotoController extends Controller
{
    public function show(FotoSiswaService $foto, int $id): BinaryFileResponse
    {
        $user = Auth::user();
        abort_unless($user, 401);

        $siswa = Siswa::query()->find($id);
        abort_unless($siswa, 404);

        $this->pastikanBolehLihat($user, $siswa);

        $path = $foto->absolutePath($siswa->foto);
        abort_unless($path !== null, 404);

        $mime = $foto->mimeType($path);
        abort_unless($mime !== null, 404);

        $ext = match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };

        return response()->file($path, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="foto-siswa-'.$siswa->idsiswa.'.'.$ext.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Pragma' => 'no-cache',
        ])->setPrivate()->setCache([
            'private' => true,
            'no_store' => true,
            'max_age' => 0,
        ]);
    }

    private function pastikanBolehLihat(User $user, Siswa $siswa): void
    {
        if (in_array($user->level, ['superadmin', 'admin'], true)) {
            return;
        }

        if ($user->level === 'wali') {
            $boleh = Walimurid::query()
                ->where('user_iduser', $user->id)
                ->where('siswa_idsiswa', $siswa->idsiswa)
                ->where('status_hubungan', 'verified')
                ->whereNull('tanggal_berhenti')
                ->exists();

            abort_unless($boleh, 403);

            return;
        }

        if ($user->level === 'siswa') {
            $pemilik = $user->siswa()->first();
            abort_unless($pemilik, 403);

            if ((int) $pemilik->idsiswa === (int) $siswa->idsiswa) {
                return;
            }

            $kelasSendiri = Kelassiswa::query()
                ->where('siswa_idsiswa', $pemilik->idsiswa)
                ->where('status', 'aktif')
                ->pluck('kelas_idkelas');

            $kelasTarget = Kelassiswa::query()
                ->where('siswa_idsiswa', $siswa->idsiswa)
                ->where('status', 'aktif')
                ->pluck('kelas_idkelas');

            abort_unless($kelasSendiri->intersect($kelasTarget)->isNotEmpty(), 403);

            return;
        }

        if ($user->level === 'guru') {
            $guru = $user->guru()->first();
            abort_unless($guru, 403);

            $kelasIds = Kelassiswa::query()
                ->where('siswa_idsiswa', $siswa->idsiswa)
                ->where('status', 'aktif')
                ->pluck('kelas_idkelas');

            abort_if($kelasIds->isEmpty(), 403);

            $waliKelas = Kelas::query()
                ->where('guru_idguru', $guru->idguru)
                ->whereIn('idkelas', $kelasIds)
                ->exists();

            $mengajar = PenugasanMengajar::query()
                ->where('guru_idguru', $guru->idguru)
                ->whereIn('kelas_idkelas', $kelasIds)
                ->exists();

            abort_unless($waliKelas || $mengajar, 403);

            return;
        }

        abort(403);
    }
}
