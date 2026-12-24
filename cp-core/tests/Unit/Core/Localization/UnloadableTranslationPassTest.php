<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Localization;

use App\Core\Localization\DependencyInjection\Compiler\UnloadableTranslationPass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

#[CoversClass(UnloadableTranslationPass::class)]
final class UnloadableTranslationPassTest extends TestCase
{
    public function testAFileWhoseLoaderIsGoneIsNotRegistered(): void
    {
        $container = new ContainerBuilder();
        $translator = new Definition(\stdClass::class, [null, null, 'en', [
            'translation.loader.yml' => ['yaml', 'yml'],
        ], ['resource_files' => [
            'en' => ['/t/messages.en.yaml', '/t/theme.en.whmcs'],
            'tr' => ['/t/theme.tr.whmcs'],
        ]]]);
        $container->setDefinition('translator.default', $translator);

        (new UnloadableTranslationPass())->process($container);

        self::assertSame(['en' => ['/t/messages.en.yaml']], $translator->getArgument(4)['resource_files']);
    }
}
