<?php

namespace Tests\Feature\Docs;

use App\Livewire\DocsComponent;
use App\Livewire\DocsCreateComponent;
use App\Livewire\DocsEditComponent;
use App\Models\Docs;
use App\Services\Docs\DocsFileService;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

class DocsCrudTest extends DocsTestCase
{
    public function test_admin_dan_superadmin_dapat_mengunggah_pdf(): void
    {
        foreach (['admin', 'superadmin'] as $level) {
            $user = $this->buatUser($level);
            $judul = 'Unggah '.$level.' '.uniqid();

            Livewire::actingAs($user)
                ->test(DocsCreateComponent::class)
                ->set('title', $judul)
                ->set('docscat_iddocscat', $this->kategori->iddocscat)
                ->set('urut', $this->urut++)
                ->set('content', UploadedFile::fake()->create('dokumen.pdf', 64, 'application/pdf'))
                ->call('storeDocs')
                ->assertHasNoErrors();

            $docs = Docs::query()->where('title', $judul)->first();
            $this->assertNotNull($docs, 'Record dokumentasi harus tersimpan.');
            Storage::disk(DocsFileService::DISK)
                ->assertExists(DocsFileService::DIRECTORY.'/'.$docs->content);
        }
    }

    public function test_update_tanpa_file_baru_mempertahankan_file_lama(): void
    {
        $user = $this->buatUser('admin');
        $namaLama = $this->namaFileUnik();
        $docs = $this->buatDocs($namaLama, true);

        Livewire::actingAs($user)
            ->test(DocsEditComponent::class, ['id' => $docs->iddocs])
            ->set('title', 'Judul Diperbarui')
            ->call('updateDocs')
            ->assertHasNoErrors();

        $docs->refresh();
        $this->assertSame($namaLama, $docs->content);
        $this->assertSame('Judul Diperbarui', $docs->title);
        Storage::disk(DocsFileService::DISK)
            ->assertExists(DocsFileService::DIRECTORY.'/'.$namaLama);
    }

    public function test_update_dengan_file_baru_mengganti_file_lama(): void
    {
        $user = $this->buatUser('admin');
        $namaLama = $this->namaFileUnik();
        $docs = $this->buatDocs($namaLama, true);

        Livewire::actingAs($user)
            ->test(DocsEditComponent::class, ['id' => $docs->iddocs])
            ->set('content', UploadedFile::fake()->create('baru.pdf', 64, 'application/pdf'))
            ->call('updateDocs')
            ->assertHasNoErrors();

        $docs->refresh();
        $this->assertNotSame($namaLama, $docs->content);

        $disk = Storage::disk(DocsFileService::DISK);
        $disk->assertExists(DocsFileService::DIRECTORY.'/'.$docs->content);
        $disk->assertMissing(DocsFileService::DIRECTORY.'/'.$namaLama);
    }

    public function test_kegagalan_transaksi_tidak_menghilangkan_file_lama(): void
    {
        $user = $this->buatUser('admin');
        $namaLama = $this->namaFileUnik();
        $docs = $this->buatDocs($namaLama, true);

        $dispatcher = Docs::getEventDispatcher();
        $gagal = false;

        try {
            Docs::setEventDispatcher(new Dispatcher);
            Docs::saving(function (): void {
                throw new \RuntimeException('uji-transaksi-gagal');
            });

            Livewire::actingAs($user)
                ->test(DocsEditComponent::class, ['id' => $docs->iddocs])
                ->set('content', UploadedFile::fake()->create('baru.pdf', 64, 'application/pdf'))
                ->call('updateDocs');

            $this->fail('Exception transaksi seharusnya dilempar.');
        } catch (\RuntimeException $e) {
            $gagal = true;
            $this->assertSame('uji-transaksi-gagal', $e->getMessage());
        } finally {
            Docs::setEventDispatcher($dispatcher);
        }

        $this->assertTrue($gagal);

        $docs->refresh();
        $this->assertSame($namaLama, $docs->content);

        $disk = Storage::disk(DocsFileService::DISK);
        $disk->assertExists(DocsFileService::DIRECTORY.'/'.$namaLama);
        $this->assertSame(
            [DocsFileService::DIRECTORY.'/'.$namaLama],
            $disk->files(DocsFileService::DIRECTORY),
            'File baru yang gagal tidak boleh tertinggal.',
        );
    }

    public function test_upload_gagal_membersihkan_file_parsial(): void
    {
        $nama = $this->namaFileUnik('gagal');
        $fake = UploadedFile::fake()->create('dokumen.pdf', 64, 'application/pdf');

        $file = new class($fake->getPathname(), 'dokumen.pdf', 'application/pdf', UPLOAD_ERR_OK, true) extends UploadedFile
        {
            public function storeAs($path, $name = null, $options = [])
            {
                Storage::disk(DocsFileService::DISK)->put($path.'/'.$name, 'PARSIAL');

                throw new \RuntimeException('uji-gagal-upload');
            }
        };

        try {
            app(DocsFileService::class)->store($file, $nama);
            $this->fail('Exception upload seharusnya dilempar.');
        } catch (\RuntimeException $e) {
            $this->assertSame('uji-gagal-upload', $e->getMessage());
        }

        Storage::disk(DocsFileService::DISK)
            ->assertMissing(DocsFileService::DIRECTORY.'/'.$nama);
    }

    public function test_file_tujuan_yang_sudah_ada_tidak_dihapus_saat_upload_gagal(): void
    {
        $nama = $this->namaFileUnik('lama');
        $relative = DocsFileService::DIRECTORY.'/'.$nama;
        Storage::disk(DocsFileService::DISK)->put($relative, 'LAMA');

        try {
            app(DocsFileService::class)->store(
                UploadedFile::fake()->create('dokumen.pdf', 64, 'application/pdf'),
                $nama,
            );
            $this->fail('Upload ke nama yang sudah ada seharusnya ditolak.');
        } catch (\RuntimeException) {
            // diharapkan
        }

        Storage::disk(DocsFileService::DISK)->assertExists($relative);
        $this->assertSame('LAMA', Storage::disk(DocsFileService::DISK)->get($relative));
    }

    public function test_delete_menghapus_record_dan_file(): void
    {
        $user = $this->buatUser('admin');
        $nama = $this->namaFileUnik();
        $docs = $this->buatDocs($nama, true);

        Livewire::actingAs($user)
            ->test(DocsComponent::class)
            ->call('deleteConfirmationDocs', $docs->iddocs)
            ->call('deleteDocs');

        $this->assertDatabaseMissing('docs', ['iddocs' => $docs->iddocs]);
        Storage::disk(DocsFileService::DISK)
            ->assertMissing(DocsFileService::DIRECTORY.'/'.$nama);
    }
}
