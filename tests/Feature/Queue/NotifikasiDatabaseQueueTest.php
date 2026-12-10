<?php

namespace Tests\Feature\Queue;

use App\Jobs\SendFcmNotificationJob;
use App\Models\Notifikasi;
use App\Models\NotifikasiPenerima;
use App\Models\User;
use App\Services\NotifikasiService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\UsesIsolatedTestDatabase;
use Tests\TestCase;

/**
 * Memastikan dispatch FCM ke database queue hanya terjadi setelah commit
 * dan tidak tersisa setelah rollback. Tidak memakai database aplikasi.
 */
class NotifikasiDatabaseQueueTest extends TestCase
{
    use UsesIsolatedTestDatabase;

    /** @var array<int, int> */
    private array $userIds = [];

    /** @var array<int, int> */
    private array $notifIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->gunakanDatabaseUjiTerisolasi();
        config(['queue.default' => 'database']);
        DB::table('failed_jobs')->delete();
        DB::table('jobs')->delete();
    }

    protected function tearDown(): void
    {
        DB::table('jobs')->delete();
        DB::table('failed_jobs')->delete();

        if ($this->notifIds !== []) {
            NotifikasiPenerima::query()->whereIn('notifikasi_idnotifikasi', $this->notifIds)->delete();
            Notifikasi::query()->whereIn('idnotifikasi', $this->notifIds)->delete();
        }

        if ($this->userIds !== []) {
            User::query()->whereIn('id', $this->userIds)->delete();
        }

        parent::tearDown();
    }

    public function test_job_tersedia_setelah_transaksi_commit(): void
    {
        $pembuat = $this->user('superadmin');
        $penerima = $this->user('siswa');

        DB::transaction(function () use ($pembuat, $penerima) {
            $notifikasi = NotifikasiService::buat([$penerima->id], [
                'judul' => 'Uji Queue Commit',
                'isi' => 'Isi uji',
                'jenis' => Notifikasi::JENIS_UMUM,
            ], $pembuat);

            $this->assertNotNull($notifikasi);
            $this->notifIds[] = $notifikasi->idnotifikasi;

            // Belum boleh tersedia sebelum commit.
            $this->assertSame(0, DB::table('jobs')->count());
        });

        $this->assertSame(1, DB::table('jobs')->count());

        $job = DB::table('jobs')->first();
        $this->assertSame('fcm_push', $job->queue);

        $payload = json_decode($job->payload, true);
        $this->assertSame(SendFcmNotificationJob::class, $payload['displayName']);
    }

    public function test_rollback_tidak_meninggalkan_job(): void
    {
        $pembuat = $this->user('superadmin');
        $penerima = $this->user('siswa');

        DB::beginTransaction();

        try {
            NotifikasiService::buat([$penerima->id], [
                'judul' => 'Uji Queue Rollback',
                'isi' => 'Isi uji',
                'jenis' => Notifikasi::JENIS_UMUM,
            ], $pembuat);

            $this->assertSame(0, DB::table('jobs')->count());
        } finally {
            DB::rollBack();
        }

        $this->assertSame(0, DB::table('jobs')->count());
    }

    private function user(string $level): User
    {
        $suffix = Str::random(10);

        $user = User::create([
            'name' => 'Uji '.$level.' '.$suffix,
            'username' => 'uji_'.$level.'_'.$suffix,
            'email' => 'uji_'.$level.'_'.$suffix.'@example.test',
            'password' => bcrypt('password123'),
            'level' => $level,
            'status_akun' => 'aktif',
            'wajib_ganti_password' => false,
        ]);

        $this->userIds[] = $user->id;

        return $user;
    }
}
