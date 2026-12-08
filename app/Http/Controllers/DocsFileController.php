<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AllowDocsFileAccess;
use App\Models\Docs;
use App\Services\Docs\DocsFileService;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Menyajikan PDF dokumentasi dari storage privat.
 *
 * Akses role dibatasi oleh middleware `docs.file.access`; controller ini
 * memvalidasi dokumen, nama file, dan keberadaan file sebelum streaming.
 * Path filesystem tidak pernah diungkapkan ke klien.
 */
class DocsFileController extends Controller
{
    public function show(DocsFileService $files, int $id): BinaryFileResponse
    {
        $user = Auth::user();
        abort_unless($user, 401);
        abort_unless(in_array($user->level, AllowDocsFileAccess::ALLOWED_LEVELS, true), 403);

        $docs = Docs::query()->find($id);
        abort_unless($docs, 404);

        $nama = (string) $docs->content;
        abort_unless($files->namaValid($nama), 404);

        $path = $files->absolutePath($nama);
        abort_unless($path !== null, 404);

        // Tolak file yang bukan PDF berdasarkan isinya, bukan hanya ekstensi.
        abort_unless($this->mimeType($path) === 'application/pdf', 404);

        return response()->file($path, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$nama.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Pragma' => 'no-cache',
        ])->setPrivate()->setCache([
            'private' => true,
            'no_store' => true,
            'max_age' => 0,
        ]);
    }

    private function mimeType(string $path): ?string
    {
        try {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);

            return is_string($mime) ? $mime : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
