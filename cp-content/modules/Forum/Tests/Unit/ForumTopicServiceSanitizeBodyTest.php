<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Unit;

use App\Core\Content\RichTextSanitizer;
use Modules\Forum\Service\ForumCensorService;
use Modules\Forum\Service\ForumTopicService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * sanitizeBody() used to run nl2br() on every submission, including the composer's
 * real HTML, which added a stray <br> after each block tag and broke <pre>/<code>
 * line breaks. It must now only apply nl2br to a plain-text (no-HTML-tag) fallback
 * submission.
 */
#[CoversClass(ForumTopicService::class)]
final class ForumTopicServiceSanitizeBodyTest extends TestCase
{
    private function sanitize(string $body): string
    {
        $config = (new HtmlSanitizerConfig())->allowSafeElements()->allowStaticElements();
        $sanitizer = new RichTextSanitizer(new HtmlSanitizer($config));

        $censorService = (new \ReflectionClass(ForumCensorService::class))->newInstanceWithoutConstructor();
        $settingsRegistry = $this->createMock(\App\Core\Settings\SettingsRegistry::class);
        $settingsRegistry->method('get')->willReturn(false);
        (new \ReflectionProperty(ForumCensorService::class, 'settingsRegistry'))->setValue($censorService, $settingsRegistry);

        $service = (new \ReflectionClass(ForumTopicService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ForumTopicService::class, 'richTextSanitizer'))->setValue($service, $sanitizer);
        (new \ReflectionProperty(ForumTopicService::class, 'censorService'))->setValue($service, $censorService);

        return (new \ReflectionMethod(ForumTopicService::class, 'sanitizeBody'))->invoke($service, $body);
    }

    public function testPlainTextFallbackStillGetsLineBreaks(): void
    {
        self::assertSame("Merhaba<br />\ndunya", $this->sanitize("Merhaba\r\ndunya"));
    }

    public function testComposerHtmlIsNotMangledWithStrayBreaks(): void
    {
        $html = "<h2>Baslik Iki</h2>\n<p>Metin.</p>\n<h3>Baslik Uc</h3>\n<p>Devam.</p>";

        self::assertSame($html, $this->sanitize($html));
        self::assertStringNotContainsString('<br', $this->sanitize($html));
    }

    public function testCodeBlockLineBreaksAreNotCorrupted(): void
    {
        $html = "<pre><code>line1\nline2</code></pre>";

        self::assertSame($html, $this->sanitize($html));
    }
}
