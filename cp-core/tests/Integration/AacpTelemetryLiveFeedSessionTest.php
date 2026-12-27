<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Admin\AACPTelemetryController;
use App\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Request;

/**
 * Same fix, same reason as AacpPlatformPulseTest's systemMetrics regression: this poll fires
 * every few seconds from every open dashboard tab. The native file session handler holds an
 * exclusive lock on the session file for the whole request whenever a session is touched —
 * unless the request releases it itself, every other request on the same session (another poll,
 * or the administrator simply navigating to another AACP page) queues up behind whichever poll
 * happens to be in flight.
 */
#[CoversClass(AACPTelemetryController::class)]
final class AacpTelemetryLiveFeedSessionTest extends IntegrationTestCase
{
    public function testLiveFeedReleasesTheSessionLockInsteadOfHoldingItForTheWholePoll(): void
    {
        /** @var Request $request */
        $request = $this->pushRequest();
        $this->authenticateAs('admin');
        $request->getSession()->start(); // what reading the security token from a real session does

        self::assertTrue($request->getSession()->isStarted(), 'Precondition: the session must actually be open to prove it gets closed.');

        /** @var AACPTelemetryController $controller */
        $controller = $this->container()->get(AACPTelemetryController::class);
        $controller->liveFeed($request);

        self::assertFalse(
            $request->getSession()->isStarted(),
            'liveFeed() must release the session (Session::save()) instead of holding its lock '
            .'for the rest of the request — every other poll and every navigation on the same '
            .'session queues up behind it otherwise.',
        );
    }
}
