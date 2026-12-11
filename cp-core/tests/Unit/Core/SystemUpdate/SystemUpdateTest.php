<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\SystemUpdate;

use App\Core\SystemUpdate\ChangelogReader;
use App\Core\SystemUpdate\DependencyInspector;
use App\Core\SystemUpdate\ReleaseTree;
use App\Core\SystemUpdate\UpdateGate;
use App\Core\SystemUpdate\UpdateStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(UpdateGate::class)]
#[CoversClass(UpdateStore::class)]
#[CoversClass(ReleaseTree::class)]
#[CoversClass(DependencyInspector::class)]
#[CoversClass(ChangelogReader::class)]
final class SystemUpdateTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/cp-sysupdate-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/cp-core/var', 0755, true);
    }

    protected function tearDown(): void
    {
        (new UpdateStore($this->dir))->removeTree($this->dir);
    }

    public function testNoFlagMeansTheSiteIsOpen(): void
    {
        self::assertSame(UpdateGate::PASS, UpdateGate::decide(new UpdateStore($this->dir), '/'));
    }

    public function testALiveUpdateBlocksVisitorsButAnswersStatusWithoutTheFramework(): void
    {
        $store = new UpdateStore($this->dir);
        $store->reset('2.0.0');
        $store->maintenanceOn();
        self::assertTrue($store->acquireLock());

        $other = new UpdateStore($this->dir);
        self::assertSame(UpdateGate::BLOCK, UpdateGate::decide($other, '/blog'));
        self::assertSame(UpdateGate::BLOCK, UpdateGate::decide($other, '/aacp/updates'));
        self::assertSame(UpdateGate::STATUS_ONLY, UpdateGate::decide($other, '/aacp/system-update/status'));

        $store->releaseLock();
    }

    public function testAProcessThatDiedBeforeTouchingFilesReopensTheSite(): void
    {
        $store = new UpdateStore($this->dir);
        $store->reset('2.0.0');
        $store->setState(['phase' => 'download']);
        $store->maintenanceOn();

        self::assertSame(UpdateGate::PASS, UpdateGate::decide($store, '/'));
        self::assertFalse($store->maintenanceActive());
        self::assertSame(UpdateStore::STATUS_FAILED, $store->state()['status']);
        self::assertSame('failed', $store->history()[0]['status']);
    }

    public function testAProcessThatDiedWhileWritingParksTheUpdateAndKeepsTheAdminDoorOpen(): void
    {
        $store = new UpdateStore($this->dir);
        $store->reset('2.0.0');
        $store->setState(['phase' => 'apply', 'files_applied' => true]);
        $store->maintenanceOn();

        self::assertSame(UpdateGate::BLOCK_PARKED, UpdateGate::decide($store, '/blog'));
        self::assertSame(UpdateStore::STATUS_INTERRUPTED, $store->state()['status']);
        self::assertTrue($store->maintenanceActive(), 'the site stays closed: the tree is a mix of two versions');
        self::assertSame(UpdateGate::PASS, UpdateGate::decide($store, '/aacp/system-update'));
        self::assertSame(UpdateGate::PASS, UpdateGate::decide($store, '/cron/execute'));
    }

    public function testAStaleFlagNobodyOwnsIsCleared(): void
    {
        $store = new UpdateStore($this->dir);
        $store->maintenanceOn();

        self::assertSame(UpdateGate::PASS, UpdateGate::decide($store, '/'));
        self::assertFalse($store->maintenanceActive());
    }

    public function testTheLockDiesWithItsHolder(): void
    {
        $a = new UpdateStore($this->dir);
        $b = new UpdateStore($this->dir);

        self::assertTrue($a->acquireLock());
        self::assertTrue($b->isRunning());
        self::assertFalse($b->acquireLock());
        $a->releaseLock();
        self::assertFalse($b->isRunning());
    }

    public function testHistoryIsNewestFirstAndBounded(): void
    {
        $store = new UpdateStore($this->dir);
        for ($i = 1; $i <= 55; ++$i) {
            $store->addHistory('1.0.'.($i - 1), '1.0.'.$i, 'success', 'ok');
        }

        $history = $store->history();
        self::assertCount(50, $history);
        self::assertSame('1.0.55', $history[0]['to']);
    }

    public function testTreeFindsChangedCreatedAndObsoleteFiles(): void
    {
        $live = $this->dir;
        $stage = $this->dir.'/stage';
        mkdir($live.'/cp-core/src', 0755, true);
        mkdir($stage.'/cp-core/src', 0755, true);
        mkdir($stage.'/public/uploads', 0755, true);
        file_put_contents($live.'/cp-core/src/same.php', '<?php // same');
        file_put_contents($stage.'/cp-core/src/same.php', '<?php // same');
        file_put_contents($live.'/cp-core/src/changed.php', '<?php // old');
        file_put_contents($stage.'/cp-core/src/changed.php', '<?php // new');
        file_put_contents($stage.'/cp-core/src/new.php', '<?php // new file');
        file_put_contents($stage.'/public/uploads/evil.php', '<?php // protected path must never be written');
        file_put_contents($stage.'/.env', 'SECRET=1');
        file_put_contents($live.'/cp-core/src/dropped.php', '<?php // dropped upstream');

        $tree = new ReleaseTree($live);
        $all = $tree->hash($stage);

        self::assertArrayHasKey('cp-core/src/same.php', $all);
        self::assertArrayNotHasKey('public/uploads/evil.php', $all);
        self::assertArrayNotHasKey('.env', $all);

        [$changed, $created] = $tree->diff($stage, $all);
        self::assertEqualsCanonicalizing(['cp-core/src/changed.php', 'cp-core/src/new.php'], $changed);
        self::assertSame(['cp-core/src/new.php'], $created);

        $obsolete = $tree->obsolete($all, [
            'cp-core/src/dropped.php' => 'x',
            'cp-core/src/same.php' => 'x',
            'public/uploads/user-file.jpg' => 'x',
            '../outside.php' => 'x',
        ]);
        self::assertSame(['cp-core/src/dropped.php'], $obsolete);
    }

    public function testTreeRefusesAPhpFileThatDoesNotParse(): void
    {
        $stage = $this->dir.'/stage';
        mkdir($stage, 0755, true);
        file_put_contents($stage.'/broken.php', '<?php function (');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('syntax error');
        (new ReleaseTree($this->dir))->lint($stage, ['broken.php']);
    }

    public function testTreeRefusesAZipSlipArchive(): void
    {
        $zipPath = $this->dir.'/evil.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('../escaped.php', '<?php');
        $zip->close();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unsafe path');
        (new ReleaseTree($this->dir))->extract($zipPath, $this->dir.'/out');
    }

    public function testTreeUnwrapsASingleFolderArchive(): void
    {
        $zipPath = $this->dir.'/wrapped.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('CPalius-Core-2.7.0/composer.json', '{}');
        $zip->close();
        mkdir($this->dir.'/out', 0755, true);

        self::assertSame($this->dir.'/out/CPalius-Core-2.7.0', (new ReleaseTree($this->dir))->extract($zipPath, $this->dir.'/out'));
    }

    public function testLockDiffListsAddedBumpedAndRemovedLibraries(): void
    {
        $old = $this->dir.'/old.lock';
        $new = $this->dir.'/new.lock';
        file_put_contents($old, json_encode(['packages' => [['name' => 'a/a', 'version' => '1.0'], ['name' => 'b/b', 'version' => '1.0'], ['name' => 'gone/gone', 'version' => '3.0']]]));
        file_put_contents($new, json_encode(['packages' => [['name' => 'a/a', 'version' => '1.0'], ['name' => 'b/b', 'version' => '1.1'], ['name' => 'c/c', 'version' => '2.0']]]));

        self::assertSame([
            ['name' => 'b/b', 'from' => '1.0', 'to' => '1.1'],
            ['name' => 'c/c', 'from' => '', 'to' => '2.0'],
            ['name' => 'gone/gone', 'from' => '3.0', 'to' => ''],
        ], DependencyInspector::changes($old, $new));
    }

    public function testChangelogIsParsedNewestFirst(): void
    {
        $entries = ChangelogReader::parse("# Changelog\n\nintro\n\n## 2.6.9 - 2026-12-08\n\nNine.\n\n## 2.6.10 - 2026-12-11\n\nTen.\n\nMore ten.\n\n## 2.6.8 - 2026-12-08\n\nEight.\n");

        self::assertSame(['2.6.10', '2.6.9', '2.6.8'], array_keys($entries));
        self::assertSame('2026-12-11', $entries['2.6.10']['date']);
        self::assertSame("Ten.\n\nMore ten.", $entries['2.6.10']['text']);
        self::assertSame('Eight.', $entries['2.6.8']['text']);
    }
}
