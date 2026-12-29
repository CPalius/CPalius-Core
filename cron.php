<?php

declare(strict_types=1);

/**
 * The one file to hand to a hosting panel's cron, every five minutes: runs every due task
 * (core and modules), same as `cp-core/bin/console cp:cron:run`. Command line only:
 * a web request gets a 404 and runs nothing.
 */
if (!\in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
    http_response_code(404);
    exit;
}

// The console gets this command whatever the panel appended to the line.
$_SERVER['argv'] = [__FILE__, 'cp:cron:run'];
$_SERVER['argc'] = 2;

require_once __DIR__.'/cp-includes/vendor/autoload_runtime.php';

return static function (array $context) {
    return new Symfony\Bundle\FrameworkBundle\Console\Application(new App\Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']));
};
