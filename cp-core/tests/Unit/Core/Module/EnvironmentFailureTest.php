<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Module;

use App\Core\Module\CompileFailureAttributor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;

/** A missing environment variable is the server's fault: no module may be switched off for it. */
final class EnvironmentFailureTest extends TestCase
{
    public function testAMissingEnvironmentVariableBlamesNoModule(): void
    {
        $error = new \RuntimeException('Build failed', 0, new EnvNotFoundException('Environment variable not found: "DATABASE_URL".'));

        self::assertTrue(CompileFailureAttributor::isEnvironmentFailure($error));
        self::assertFalse(CompileFailureAttributor::isEnvironmentFailure(new \RuntimeException('Cannot autowire Modules\Blog\Service\X')));
    }
}
