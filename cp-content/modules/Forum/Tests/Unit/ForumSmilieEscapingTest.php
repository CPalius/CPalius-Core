<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Unit;

use Modules\Forum\Service\ForumSmilieCatalog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * replace() is fed a DOM text node, so its input is decoded plain text and its
 * output is parsed as HTML again. Everything that is not a smilie has to be escaped.
 */
#[CoversClass(ForumSmilieCatalog::class)]
final class ForumSmilieEscapingTest extends TestCase
{
    public function testTextAroundASmilieCannotBecomeMarkup(): void
    {
        $out = (new ForumSmilieCatalog())->replace('<img src=x onerror=alert(1)> :) <script>x</script> & "q"');

        self::assertNotNull($out);
        self::assertStringNotContainsString('<img src=x', $out);
        self::assertStringNotContainsString('<script', $out);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $out);
        self::assertStringContainsString('&amp;', $out);
        self::assertStringContainsString('forum-smilie', $out);
    }

    public function testCodesContainingAngleBracketsStillMatch(): void
    {
        $out = (new ForumSmilieCatalog())->replace('i <3 this');

        self::assertNotNull($out);
        self::assertStringContainsString('forum-smilie', $out);
    }

    public function testCodesAndPickedCharactersBothBecomeTwemoji(): void
    {
        $urls = $this->createStub(\Symfony\Component\Routing\Generator\UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $name, array $p): string => '/forums/emoji/'.$p['code']);
        $out = (new ForumSmilieCatalog(urlGenerator: $urls))->replace(":) \u{1F60A} \u{2764} \u{2764}\u{FE0F}");

        self::assertNotNull($out);
        self::assertSame(2, substr_count($out, 'src="/forums/emoji/1f60a"'));
        self::assertSame(2, substr_count($out, 'src="/forums/emoji/2764"'));
    }

    public function testEveryDefaultEmojiHasABundledGraphic(): void
    {
        $map = (new \ReflectionClassConstant(ForumSmilieCatalog::class, 'TWEMOJI'))->getValue();

        foreach ((new ForumSmilieCatalog())->all() as $entry) {
            self::assertArrayHasKey($entry['emoji'], $map);
            self::assertFileExists(__DIR__.'/../../Resources/emoji/'.$map[$entry['emoji']].'.svg');
        }
    }

    public function testThePresenterPassKeepsEscapedTextAsText(): void
    {
        $class = \Modules\Forum\Service\ForumBodyPresenter::class;
        $presenter = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($class, 'smilies'))->setValue($presenter, new ForumSmilieCatalog());

        $dom = new \DOMDocument();
        $dom->loadHTML('<div id="r"><p>&lt;img src=x onerror=alert(1)&gt; :)</p><pre>:)</pre></div>', \LIBXML_HTML_NODEFDTD | \LIBXML_NOERROR);
        $root = $dom->getElementById('r');
        self::assertNotNull($root);
        (new \ReflectionMethod($class, 'replaceSmilies'))->invoke($presenter, $dom, $root);

        self::assertSame(0, $dom->getElementsByTagName('img')->length);
        self::assertStringContainsString('&lt;img src=x', (string) $dom->saveHTML($root));
        self::assertStringContainsString('<pre>:)</pre>', (string) $dom->saveHTML($root));
    }
}
