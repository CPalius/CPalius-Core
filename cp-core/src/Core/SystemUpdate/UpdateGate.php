<?php

declare(strict_types=1);

namespace App\Core\SystemUpdate;

/**
 * Front-controller guard, run from public/index.php before any framework code loads.
 *
 * While an update owns the tree the site answers 503 with a self-refreshing page; only the screens an
 * administrator needs to watch or finish the update stay open. It also notices an update whose process died.
 * There is no backup to restore from (the release lives on GitHub), so recovery rolls FORWARD:
 *
 *   died before any live file was written  -> nothing to undo; the run is closed as failed, site reopens
 *   died while writing or finishing        -> status "interrupted"; the staging tree is still on disk, the
 *                                             administrator presses "Continue" and the same steps run again
 *                                             (every step is idempotent), visitors keep seeing the 503
 */
final class UpdateGate
{
    /** What an administrator may open while the update is parked and waiting for them. */
    private const ADMIN_PREFIXES = ['/aacp', '/hesap/giris', '/login', '/logout', '/assets/', '/build/', '/themes/', '/uploads/', '/cron/execute'];

    public const PASS = 'pass';
    public const BLOCK = 'block';
    public const BLOCK_PARKED = 'block_parked';
    public const STATUS_ONLY = 'status_only';

    public static function handle(string $projectDir, ?string $requestPath = null): void
    {
        $store = new UpdateStore($projectDir);
        $path = $requestPath ?? (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), \PHP_URL_PATH);
        $decision = self::decide($store, $path);

        if ($decision === self::PASS) {
            return;
        }

        if ($decision === self::STATUS_ONLY) {
            // Answered here, without booting the framework: the tree may be half written, and a request that
            // loaded classes from it would be the one thing that could make the update fail. No log, no error
            // text; the full status needs a signed-in administrator and is served once the update has parked.
            $state = $store->state();
            if (!headers_sent()) {
                header('Content-Type: application/json');
                header('Cache-Control: no-store');
            }
            echo json_encode([
                'ok' => true,
                'status' => $state['status'],
                'phase' => $state['phase'],
                'progress' => $state['progress'],
                'message' => $state['message'],
            ]);

            exit;
        }

        $parked = $decision === self::BLOCK_PARKED;

        if (!headers_sent()) {
            http_response_code(503);
            header('Retry-After: 60');
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
        }

        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex">'
            .($parked ? '' : '<meta http-equiv="refresh" content="10">')
            .'<meta name="viewport" content="width=device-width,initial-scale=1"><title>Updating</title></head>'
            .'<body style="font-family:system-ui,Segoe UI,sans-serif;max-width:560px;margin:80px auto;padding:0 16px;color:#1e293b">'
            .($parked
                ? '<h1 style="font-size:22px">Under maintenance</h1><p>An update is being completed. The site will be back shortly.</p>'
                : '<h1 style="font-size:22px">Updating</h1><p>The site will be available again in a moment. This page refreshes by itself.</p>')
            .'</body></html>';

        exit;
    }

    /**
     * What to do with a request. Also repairs the record of an update whose process died.
     */
    public static function decide(UpdateStore $store, string $path): string
    {
        if (!$store->maintenanceActive()) {
            return self::PASS;
        }

        $state = $store->state();
        $status = (string) $state['status'];
        $alive = $store->isRunning();

        if (!$alive && $status === UpdateStore::STATUS_RUNNING) {
            // The worker is gone but the record still says "running".
            if (\in_array((string) $state['phase'], UpdateStore::SAFE_PHASES, true) && empty($state['files_applied'])) {
                $store->log('The update process ended before it changed any file; closing the run.');
                $store->setState(['status' => UpdateStore::STATUS_FAILED, 'message' => 'The update was interrupted before any file was changed.']);
                $store->addHistory((string) $state['from'], (string) $state['to'], 'failed', 'Interrupted before any file was changed.');
                $store->maintenanceOff();
                $store->clearWork();

                return self::PASS;
            }

            $store->log('The update process ended while changing files; it can be continued from the update screen.');
            $store->setState(['status' => UpdateStore::STATUS_INTERRUPTED]);
            $status = UpdateStore::STATUS_INTERRUPTED;
        }

        if (!$alive && !\in_array($status, [UpdateStore::STATUS_RUNNING, UpdateStore::STATUS_AWAITING_FINISH, UpdateStore::STATUS_INTERRUPTED], true)) {
            // A stale flag nobody owns: open the site again rather than lock everyone out.
            $store->maintenanceOff();

            return self::PASS;
        }

        if ($status === UpdateStore::STATUS_RUNNING) {
            return str_ends_with($path, '/aacp/system-update/status') ? self::STATUS_ONLY : self::BLOCK;
        }

        foreach (self::ADMIN_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return self::PASS;
            }
        }

        return self::BLOCK_PARKED;
    }
}
