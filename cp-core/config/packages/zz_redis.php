<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/*
 * Redis and Memcached are opt-in. cache.yaml and framework.yaml keep cache and
 * sessions in files; this file (loaded last, hence its name) switches them only
 * when the site turned the backend on under AACP -> Performance.
 */
return static function (ContainerConfigurator $container): void {
    if ($container->env() !== 'prod') {
        return;
    }

    $read = static fn (string $key): string => (string) ($_SERVER[$key] ?? $_ENV[$key] ?? getenv($key) ?: '');

    $redis = $read('CPALIUS_REDIS') === '1' && class_exists(\Redis::class);
    $memcached = $read('CPALIUS_MEMCACHED') === '1' && class_exists(\Memcached::class);

    if (!$redis && !$memcached) {
        return;
    }

    $cache = [];
    $epoch = $read('CPALIUS_CACHE_EPOCH');
    if (ctype_digit($epoch)) {
        $cache['prefix_seed'] = '%env(APP_SECRET)%.'.$epoch;
    }

    if ($redis) {
        $cache['app'] = 'cache.adapter.redis';
        $cache['pools']['doctrine.result_cache_pool'] = ['adapter' => 'cache.adapter.redis'];
        $cache['pools']['doctrine.system_cache_pool'] = ['adapter' => 'cache.adapter.redis'];
        $container->extension('framework', ['session' => ['handler_id' => 'session.handler.redis']]);
    }

    if ($memcached) {
        $cache['pools']['cache.fragments'] = ['adapter' => 'cache.adapter.memcached', 'provider' => '%env(MEMCACHED_DSN)%'];
    }

    $container->extension('framework', ['cache' => $cache]);
};
