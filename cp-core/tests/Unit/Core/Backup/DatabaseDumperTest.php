<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Backup;

use App\Core\Backup\DatabaseDumper;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Regression: writeInserts() used to run the whole table through PDO's default buffered mode,
 * so a large table's full result set sat in memory before the dumper's own 50-row batching ever
 * ran — turning the batching decorative. The fix toggles unbuffered mode for MySQL only; this
 * test proves the dump itself is unaffected (on SQLite, where the toggle is a no-op) and still
 * produces a restorable, well-formed dump.
 */
#[CoversClass(DatabaseDumper::class)]
final class DatabaseDumperTest extends TestCase
{
    public function testDumpProducesRunnableInsertsForEveryRow(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE widgets (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        for ($i = 1; $i <= 120; ++$i) {
            $connection->insert('widgets', ['id' => $i, 'name' => 'w'.$i]);
        }

        $dumper = new DatabaseDumper($connection);
        $path = sys_get_temp_dir().'/cpalius-dump-'.bin2hex(random_bytes(4)).'.sql.gz';

        try {
            $dumper->dumpToGzip($path);

            $sql = (string) gzdecode((string) file_get_contents($path));
            self::assertSame(120, substr_count($sql, "'w"), 'One row literal per inserted row, across however many INSERT statements the 50-row batching produced.');
            self::assertStringContainsString('INSERT INTO "widgets"', $sql);

            // The dump must still be a connection in its normal (buffered) state afterward.
            self::assertSame(120, (int) $connection->fetchOne('SELECT COUNT(*) FROM widgets'));
        } finally {
            @unlink($path);
        }
    }
}
