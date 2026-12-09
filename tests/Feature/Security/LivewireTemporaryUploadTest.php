<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Regression H1: temporary upload Livewire tidak boleh berada di storage publik.
 * Tidak menyentuh database maupun menulis file.
 */
class LivewireTemporaryUploadTest extends TestCase
{
    public function test_temporary_upload_livewire_memakai_disk_privat(): void
    {
        $diskName = config('livewire.temporary_file_upload.disk');

        $this->assertSame('private', $diskName);
        $this->assertSame('private', config("filesystems.disks.{$diskName}.visibility"));

        $privateRoot = realpath(Storage::disk($diskName)->path(''));
        $publicRoot = realpath(Storage::disk('public')->path(''));

        $this->assertNotFalse($privateRoot);
        $this->assertNotFalse($publicRoot);
        $this->assertSame(realpath(storage_path('app/private')), $privateRoot);
        $this->assertNotSame($publicRoot, $privateRoot);
    }

    public function test_direktori_temporary_upload_tidak_berada_di_public_storage(): void
    {
        $disk = Storage::disk(config('livewire.temporary_file_upload.disk'));
        $tmpPath = $disk->path('livewire-tmp');
        $publicPath = Storage::disk('public')->path('');

        $this->assertStringStartsWith(storage_path('app/private'), $tmpPath);
        $this->assertStringStartsNotWith($publicPath, $tmpPath);
    }
}
