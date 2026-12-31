<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Logging;

use App\Core\Logging\Task\TrimLogFilesTask;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TrimLogFilesTask::class)]
final class TrimLogFilesTaskTest extends TestCase
{
    public function testAgeSizeAndStaleFiles(): void
    {
        $dir = sys_get_temp_dir().'/cp-trim-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $old = date('Y-m-d H:i:s', time() - 40 * 86400);
        $now = date('Y-m-d H:i:s');

        file_put_contents("$dir/aged.log", "[$old] old\ntrace of old\n[$now] new\ntrace of new\n");
        file_put_contents("$dir/json.log", '{"message":"old","datetime":"'.str_replace(' ', 'T', $old)."+03:00\"}\n".'{"message":"new","datetime":"'.str_replace(' ', 'T', $now)."+03:00\"}\n");
        file_put_contents("$dir/big.log", str_repeat("[$now] filler filler\n", 200)."[$now] newest\n");
        file_put_contents("$dir/stale.log", "no date\n");
        touch("$dir/stale.log", time() - 40 * 86400);

        (new TrimLogFilesTask($dir, 1000))->execute();
        clearstatcache();

        self::assertSame("[$now] new\ntrace of new\n", file_get_contents("$dir/aged.log"));
        self::assertStringNotContainsString('"old"', (string) file_get_contents("$dir/json.log"));
        self::assertStringContainsString('"new"', (string) file_get_contents("$dir/json.log"));
        self::assertLessThanOrEqual(1000, filesize("$dir/big.log"));
        self::assertStringStartsWith("[$now]", (string) file_get_contents("$dir/big.log"));
        self::assertStringEndsWith("newest\n", (string) file_get_contents("$dir/big.log"));
        self::assertFileDoesNotExist("$dir/stale.log");

        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
    }
}
