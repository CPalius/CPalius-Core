<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core;

use App\Controller\Admin\AACPController;
use App\Core\Version\UpdateNotifier;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class HealthAndUpdateNoticeTest extends TestCase
{
    public function testCronIsStaleUntilAJobRanWithinADay(): void
    {
        $now = new \DateTimeImmutable('2026-12-28 12:00:00');

        self::assertTrue(AACPController::isCronStale([], $now));
        self::assertTrue(AACPController::isCronStale(['a' => ['at' => $now->modify('-2 days')]], $now));
        self::assertFalse(AACPController::isCronStale(['a' => ['at' => $now->modify('-2 days')], 'b' => ['at' => $now->modify('-1 hour')]], $now));
    }

    public function testNoticeIsDroppedOnceItsVersionIsInstalled(): void
    {
        $installed = ['core' => '2.8.3', 'modules:Forum' => '1.5.2'];

        self::assertTrue(UpdateNotifier::isInstalled('update:core:2.8.2', $installed));
        self::assertTrue(UpdateNotifier::isInstalled('update:modules:Forum:1.5.2', $installed));
        self::assertFalse(UpdateNotifier::isInstalled('update:core:2.9.0', $installed));
        self::assertFalse(UpdateNotifier::isInstalled('update:modules:Seo:1.4.4', $installed));
    }
}
