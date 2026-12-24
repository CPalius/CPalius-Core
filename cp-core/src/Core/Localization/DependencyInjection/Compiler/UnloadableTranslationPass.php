<?php

declare(strict_types=1);

namespace App\Core\Localization\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Drops translation files whose format has no loader. A module may add its own format; with that
 * module switched off its files stay on disk, and Symfony would throw on every translated page.
 *
 * Must run after Symfony's TranslatorPass has collected the loaders.
 */
final class UnloadableTranslationPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('translator.default')) {
            return;
        }

        $translator = $container->getDefinition('translator.default');
        $loaders = $translator->getArgument(3);
        $options = $translator->getArgument(4);
        $formats = array_merge([], ...array_values($loaders));
        $kept = [];

        foreach ($options['resource_files'] ?? [] as $locale => $files) {
            $files = array_values(array_filter(
                $files,
                static fn (string $file): bool => \in_array(pathinfo($file, \PATHINFO_EXTENSION), $formats, true),
            ));

            if ($files !== []) {
                $kept[$locale] = $files;
            }
        }

        $options['resource_files'] = $kept;
        $translator->replaceArgument(4, $options);
    }
}
