<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Admin\AACPController;
use App\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** The quarantine page lists the log and empties it only with a valid token. */
#[CoversNothing]
final class QuarantineClearTest extends IntegrationTestCase
{
    public function testClear(): void
    {
        $locale = new \App\Entity\Locale('en', 'EN', 'EN');
        $locale->setIsDefault(true);
        $this->em()->persist($locale);
        $this->em()->flush();
        $this->pushRequest();
        $this->authenticateAs('admin', 'admin@example.test');
        $log = \dirname(__DIR__, 2).'/var/log/module_quarantine.log';
        @mkdir(\dirname($log), 0775, true);
        file_put_contents($log, "[2026-01-01 00:00:00] broken\n");

        $controller = $this->container()->get(AACPController::class);
        $html = (string) $controller->quarantine()->getContent();
        self::assertStringContainsString('/aacp/quarantine/clear', $html);

        $request = $this->container()->get('request_stack')->getCurrentRequest();
        try {
            $controller->clearQuarantineLog($request);
            self::fail('a request without a token must be refused');
        } catch (BadRequestHttpException) {
            self::assertNotSame('', file_get_contents($log));
        }

        preg_match('/quarantine\/clear".*?name="_token" value="([^"]+)"/s', $html, $token);
        $request->request->set('_token', html_entity_decode($token[1] ?? ''));
        $controller->clearQuarantineLog($request);
        self::assertSame('', file_get_contents($log));
    }
}
