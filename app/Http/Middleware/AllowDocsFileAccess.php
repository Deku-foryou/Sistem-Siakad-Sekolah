<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pembatasan role untuk pembacaan file PDF dokumentasi.
 * Berbeda dari `check.level` (yang mengembalikan 404), role yang tidak
 * diizinkan mendapat 403 sesuai kebutuhan akses file.
 */
class AllowDocsFileAccess
{
    public const ALLOWED_LEVELS = ['superadmin', 'admin', 'guru', 'siswa', 'wali'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user, 401);
        abort_unless(in_array($user->level, self::ALLOWED_LEVELS, true), 403);

        return $next($request);
    }
}
