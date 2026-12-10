<?php

namespace Tests\Feature\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\UsesIsolatedTestDatabase;
use Tests\TestCase;

/**
 * Integrasi queue database pada MySQL test terisolasi.
 * Tidak memakai database aplikasi dan membersihkan tabel queue di tearDown.
 */
class DatabaseQueueTest extends TestCase
{
    use UsesIsolatedTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gunakanDatabaseUjiTerisolasi();
        config(['queue.default' => 'database']);

        $this->bersihkanQueue();
        RecordQueueEffectJob::$processed = [];
        RetryOnceJob::$effects = [];
    }

    protected function tearDown(): void
    {
        $this->bersihkanQueue();

        parent::tearDown();
    }

    public function test_job_di_dispatch_ke_database_queue(): void
    {
        RecordQueueEffectJob::dispatch('a')->onQueue('fcm_push');

        $this->assertSame(1, DB::table('jobs')->where('queue', 'fcm_push')->count());
    }

    public function test_job_berhasil_diproses_worker(): void
    {
        RecordQueueEffectJob::dispatch('b')->onQueue('fcm_push');

        $this->jalankanWorker(['--queue' => 'fcm_push,default'])->assertExitCode(0);

        $this->assertSame(['b'], RecordQueueEffectJob::$processed);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_job_gagal_masuk_failed_jobs(): void
    {
        FailingQueueJob::dispatch();

        $this->jalankanWorker()->assertExitCode(0);

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_retry_tidak_menduplikasi_efek_bisnis(): void
    {
        RetryOnceJob::dispatch('retry-1');

        $this->jalankanWorker(['--tries' => 2])->assertExitCode(0);
        $this->assertSame(['retry-1' => 1], RetryOnceJob::$effects);
        $this->assertSame(1, DB::table('jobs')->count());

        $this->jalankanWorker(['--tries' => 2])->assertExitCode(0);
        $this->assertSame(['retry-1' => 1], RetryOnceJob::$effects);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_proses_sinkron_tetap_sinkron(): void
    {
        config(['queue.default' => 'sync']);

        RecordQueueEffectJob::dispatch('sync-1');

        $this->assertSame(['sync-1'], RecordQueueEffectJob::$processed);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    private function jalankanWorker(array $options = [])
    {
        return $this->artisan('queue:work', array_merge([
            'connection' => 'database',
            '--once' => true,
            '--sleep' => 0,
        ], $options));
    }

    private function bersihkanQueue(): void
    {
        DB::table('failed_jobs')->delete();
        DB::table('job_batches')->delete();
        DB::table('jobs')->delete();
    }
}

class RecordQueueEffectJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @var array<int, string> */
    public static array $processed = [];

    public function __construct(public string $id) {}

    public function handle(): void
    {
        self::$processed[] = $this->id;
    }
}

class FailingQueueJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function handle(): void
    {
        throw new \RuntimeException('uji job gagal');
    }
}

class RetryOnceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @var array<string, int> */
    public static array $effects = [];

    public int $tries = 2;

    public int $backoff = 0;

    public function __construct(public string $id) {}

    public function handle(): void
    {
        if (isset(self::$effects[$this->id])) {
            return;
        }

        self::$effects[$this->id] = 1;

        throw new \RuntimeException('uji retry sekali');
    }
}
