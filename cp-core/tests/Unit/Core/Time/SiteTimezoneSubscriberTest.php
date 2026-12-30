<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Time;

use App\Core\Time\SiteTimezoneSubscriber;
use PHPUnit\Framework\TestCase;

final class SiteTimezoneSubscriberTest extends TestCase
{
    public function testAppliesAValidZoneAndIgnoresGarbage(): void
    {
        $previous = date_default_timezone_get();

        try {
            SiteTimezoneSubscriber::use('Europe/Istanbul');
            self::assertSame('Europe/Istanbul', date_default_timezone_get());

            SiteTimezoneSubscriber::use('Mars/Olympus');
            self::assertSame('Europe/Istanbul', date_default_timezone_get());
        } finally {
            date_default_timezone_set($previous);
        }
    }
}
