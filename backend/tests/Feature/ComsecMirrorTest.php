<?php

namespace Tests\Feature;

use App\Companies\CompanyRecords;
use App\Companies\PersonalListingImporter;
use App\Comsec\ComsecExporter;
use App\Comsec\ComsecMirror;
use App\Jobs\ImportListingsFromDatabase;
use App\Jobs\RefreshComsecMirror;
use App\Models\Activity;
use App\Models\WorkerJob;
use App\Reminders\ListingImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/** The copy of ComSec's database (D-032). Tables and values invented. */
class ComsecMirrorTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/comsec-'.uniqid());
        config(['comsec.mirror_dir' => $this->dir, 'comsec.db.server' => '192.0.2.1\SPC', 'comsec.db.username' => 'reader', 'comsec.db.password' => 'x']);
    }

    protected function tearDown(): void
    {
        DB::purge(ComsecMirror::CONNECTION);
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** An exporter that writes what comsec-export.ps1 would, or fails. */
    private function exporter(?string $fail = null): ComsecExporter
    {
        return new class($fail) extends ComsecExporter
        {
            public function __construct(private ?string $fail) {}

            public function configured(): bool
            {
                return true;
            }

            public function export(string $dir): void
            {
                if ($this->fail) {
                    throw new RuntimeException($this->fail);
                }
                File::ensureDirectoryExists($dir);
                $tables = [
                    ['schema' => 'dbo', 'table' => 'Company', 'columns' => ['CompId', 'Name', 'ReferenceNo', 'DateIncorporate', 'IsNonActive', 'AuthoriseCapitalOrdinary'],
                        'types' => ['int', 'varchar', 'varchar', 'datetime', 'bit', 'decimal'], 'keys' => ['CompId'],
                        'rows' => [[1, 'CONTOH TEST SDN. BHD.', 'A001', '2020-01-02 00:00:00', false, '100000.00'], [2, 'ALI TEST SDN. BHD.', 'K-002', null, true, '0']]],
                    ['schema' => 'dbo', 'table' => 'MemberActivity', 'columns' => ['CompId', 'MemberId', 'MemberName', 'UnitShareCash', 'UnitShareOtherwise'],
                        'types' => ['int', 'int', 'varchar', 'decimal', 'decimal'], 'keys' => [], 'rows' => [[1, 7, 'ALI BIN TEST', '60000', '40000']]],
                    ['schema' => 'audit', 'table' => 'Log', 'columns' => ['Id'], 'types' => ['int'], 'keys' => ['Id'], 'rows' => []],
                ];
                $manifest = ['server' => '192.0.2.1\SPC', 'database' => 'Secretary', 'finished' => '2026-10-20 10:00:00', 'tables' => []];
                foreach ($tables as $t) {
                    $file = "{$t['schema']}.{$t['table']}.json";
                    file_put_contents($dir.DIRECTORY_SEPARATOR.$file, json_encode($t));
                    $manifest['tables'][] = ['schema' => $t['schema'], 'table' => $t['table'], 'file' => $file, 'rows' => count($t['rows'])];
                }
                file_put_contents($dir.DIRECTORY_SEPARATOR.'manifest.json', json_encode($manifest));
            }
        };
    }

    public function test_the_copy_has_every_table_as_comsec_has_it(): void
    {
        $mirror = new ComsecMirror($this->exporter());
        $done = $mirror->refresh('test');

        $this->assertSame(['tables' => 3, 'rows' => 3], ['tables' => $done['tables'], 'rows' => $done['rows']]);
        $db = ComsecMirror::db();
        $this->assertSame('CONTOH TEST SDN. BHD.', $db->table('Company')->where('CompId', 1)->value('Name'));
        $this->assertSame(1, (int) $db->table('Company')->where('ReferenceNo', 'K-002')->value('IsNonActive'));
        $this->assertNull($db->table('Company')->where('CompId', 2)->value('DateIncorporate'));
        $this->assertEquals(60000, $db->table('MemberActivity')->value('UnitShareCash'));
        $this->assertSame(0, $db->table('audit_Log')->count());
        $this->assertSame('Secretary', $db->table('_mirror')->where('key', 'database')->value('value'));

        // The export folder (client data) is gone; the status and activity log say what was copied.
        $this->assertSame([], File::glob(storage_path('framework/cache/comsec-export-*')));
        $this->assertSame(3, ComsecMirror::status()['tables']);
        $this->assertStringContainsString('ComSec database copied (test): 3 tables, 3 rows', Activity::latest('id')->value('summary'));
    }

    public function test_a_failed_copy_keeps_the_last_one(): void
    {
        (new ComsecMirror($this->exporter()))->refresh('first');
        $first = ComsecMirror::db()->getDatabaseName();

        try {
            (new ComsecMirror($this->exporter('the ComSec database server could not be reached')))->refresh('second');
            $this->fail('The failure was not reported.');
        } catch (RuntimeException) {
        }
        $this->assertSame($first, ComsecMirror::db()->getDatabaseName());
        $this->assertSame('the ComSec database server could not be reached', ComsecMirror::status()['error']);
        $this->assertSame(2, ComsecMirror::db()->table('Company')->count());
    }

    public function test_older_copies_are_tidied_away(): void
    {
        $mirror = new ComsecMirror($this->exporter());
        foreach (range(1, 4) as $i) {
            $mirror->refresh("run {$i}");
            DB::purge(ComsecMirror::CONNECTION);
        }
        // The current copy plus two older ones.
        $this->assertCount(3, File::glob($this->dir.DIRECTORY_SEPARATOR.'comsec-*.sqlite'));
    }

    public function test_the_profile_has_codes_and_counts_but_no_names(): void
    {
        (new ComsecMirror($this->exporter()))->refresh('test');
        $out = $this->dir.DIRECTORY_SEPARATOR.'profile.txt';
        $this->artisan('comsec:profile', ['--out' => $out])->assertSuccessful();
        $text = (string) file_get_contents($out);
        $this->assertStringContainsString('IsNonActive → 0: 1, 1: 1', $text);
        $this->assertStringContainsString('cash / otherwise units used → 1 / 1: 1', $text);
        $this->assertStringContainsString('## Race: not in the copy', $text);
        $this->assertStringNotContainsString('CONTOH', $text);
        $this->assertStringNotContainsString('ALI BIN TEST', $text);
    }

    public function test_a_failed_copy_is_tried_again_and_the_offline_worker_is_not_asked(): void
    {
        Queue::fake();
        $down = new ComsecMirror($this->exporter('A transport-level error has occurred (semaphore timeout)'));
        $run = fn (int $attempt) => (new ImportListingsFromDatabase('test', 0, $attempt))
            ->handle($down, app(ListingImporter::class), app(PersonalListingImporter::class));

        // First and second tries: again in 10 minutes.
        $run(1);
        Queue::assertPushed(ImportListingsFromDatabase::class, fn ($job) => $job->attempt === 2 && $job->delay !== null);
        // Last try, no worker running: no screen reads queued, the next scan tries again.
        $run(3);
        Queue::assertPushed(ImportListingsFromDatabase::class, 1);
        $this->assertSame(0, WorkerJob::count());
        $this->assertStringContainsString('The next scan tries again', Activity::latest('id')->first()->summary);
    }

    public function test_a_scan_builds_the_listings_from_the_database_without_the_worker(): void
    {
        Queue::fake();
        $this->app->instance(ComsecExporter::class, $this->exporter());
        CompanyRecords::scan('test');
        Queue::assertPushed(ImportListingsFromDatabase::class, fn ($job) => $job->queue === 'forms');
        $this->assertSame(0, WorkerJob::count());
        // A second scan while it waits stacks nothing.
        CompanyRecords::scan('test');
        Queue::assertPushed(ImportListingsFromDatabase::class, 1);

        (new ComsecMirror($this->exporter()))->refresh('test');
        $this->get('/dashboard')->assertOk()->assertSee('Database copy')->assertSee('3 tables, 3 rows')->assertSee('without opening ComSec');
        $this->post('/dashboard/comsec/copy')->assertRedirect();
        Queue::assertPushed(RefreshComsecMirror::class, 1);
    }
}
