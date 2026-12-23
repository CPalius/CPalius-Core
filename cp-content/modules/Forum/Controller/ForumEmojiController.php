<?php

declare(strict_types=1);

namespace Modules\Forum\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves the bundled Twemoji graphics. A route rather than a public asset so a
 * module update is enough to deliver them, and no visitor is sent to a CDN.
 * No extension in the URL: web servers commonly refuse to hand *.svg to PHP.
 */
final class ForumEmojiController
{
    private const DIRECTORY = __DIR__.'/../Resources/emoji/';

    #[Route('/forums/emoji/{code}', name: 'forum_emoji', methods: ['GET'], requirements: ['code' => '[0-9a-f]{4,5}'])]
    public function __invoke(string $code): Response
    {
        $file = self::DIRECTORY.$code.'.svg';
        $svg = preg_match('/^[0-9a-f]{4,5}$/', $code) === 1 && is_file($file) ? file_get_contents($file) : false;

        if ($svg === false) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        return new Response($svg, Response::HTTP_OK, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
