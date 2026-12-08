<?php

namespace App\Livewire;

use App\Models\Docs;
use App\Services\Docs\DocsFileService;
use Jantinnerezo\LivewireAlert\LivewireAlert;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Edit dokumen — khusus superadmin & admin (2B.15, keputusan resmi).
 */
class DocsEditComponent extends Component
{
    use LivewireAlert;
    use WithFileUploads;
    use WithPagination;

    public $id;

    public $title;

    public $content;

    public $iddocs;

    public $docscat_iddocscat;

    public $urut;

    private function pastikanBolehKelola(): void
    {
        abort_unless(in_array(auth()->user()?->level, ['superadmin', 'admin'], true), 403);
    }

    public function mount($id): void
    {
        $this->pastikanBolehKelola();

        $docs = Docs::query()->findOrFail((int) $id);
        $this->id = (int) $id;
        $this->iddocs = $docs->iddocs;
        $this->title = $docs->title;
        $this->content = $docs->content;
        $this->docscat_iddocscat = $docs->docscat_iddocscat;
        $this->urut = $docs->urut;
    }

    public function updateDocs()
    {
        $this->pastikanBolehKelola();

        $this->validate([
            'title' => 'required|string|max:255',
            'docscat_iddocscat' => 'required|integer|exists:docscat,iddocscat',
            'urut' => [
                'required',
                'integer',
                'min:1',
                \Illuminate\Validation\Rule::unique('docs', 'urut')
                    ->where(fn ($query) => $query->where('docscat_iddocscat', $this->docscat_iddocscat))
                    ->ignore($this->iddocs, 'iddocs'),
            ],
        ]);

        if ($this->content instanceof \Illuminate\Http\UploadedFile) {
            $this->validate(['content' => 'file|mimes:pdf|max:10000']);
        }

        $docs = Docs::query()->findOrFail($this->iddocs);

        $baru = [
            'title' => $this->title,
            'docscat_iddocscat' => (int) $this->docscat_iddocscat,
            'urut' => (int) $this->urut,
        ];

        $namaLama = $docs->content;
        $namaBaru = null;
        $files = app(DocsFileService::class);
        $fileBaruTersimpan = false;

        if ($this->content instanceof \Illuminate\Http\UploadedFile) {
            $namaBaru = 'docs_'.now()->format('YmdHis').'_'.uniqid('', true).'.'.$this->content->extension();
            $baru['content'] = $namaBaru;

            // Simpan file baru lebih dulu; file lama tetap utuh sampai commit.
            $files->store($this->content, $namaBaru);
            $fileBaruTersimpan = true;
        }

        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($docs, $baru) {
                $docs->fill($baru)->save();
            });
        } catch (\Throwable $e) {
            if ($fileBaruTersimpan) {
                $files->delete($namaBaru, 'docs-edit');
            }

            throw $e;
        }

        // Hapus file lama hanya setelah transaksi database berhasil.
        if ($fileBaruTersimpan && $namaLama) {
            $files->delete($namaLama, 'docs-edit');
        }

        $this->alert('success', 'Dokumentasi Berhasil di Ubah');

        return redirect('/docs');
    }

    public function render()
    {
        $this->pastikanBolehKelola();

        $getdocs = Docs::query()->findOrFail($this->id);
        $kategori = \App\Models\Docscat::query()->orderBy('urut')->orderBy('docscat')->get();

        return view('livewire.docs-edit-component', [
            'getdocs' => $getdocs,
            'kategori' => $kategori,
        ])->layout('layout.docslayout');
    }
}
