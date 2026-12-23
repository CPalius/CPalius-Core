<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Unit;

use Modules\Forum\Service\ForumBodyPresenter;
use Modules\Forum\Service\ForumSpoilerMarkup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Both DOM passes turn non-ASCII into numeric entities before libxml sees it.
 * A wrong convmap mask drops the high bits, so every emoji (above U+FFFF)
 * came out as an invisible private-use character.
 */
#[CoversClass(ForumBodyPresenter::class)]
#[CoversClass(ForumSpoilerMarkup::class)]
final class ForumAstralCharacterTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function converters(): iterable
    {
        yield 'body presenter' => [ForumBodyPresenter::class];
        yield 'spoiler markup' => [ForumSpoilerMarkup::class];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('converters')]
    public function testEntityRoundTripKeepsEveryPlane(string $class): void
    {
        $text = "ş € \u{2764} \u{1F60A} \u{2070E} \u{10FFFD}";
        $converter = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $encoded = (new \ReflectionMethod($class, 'toHtmlEntities'))->invoke($converter, $text);

        self::assertSame($text, html_entity_decode($encoded, \ENT_HTML5, 'UTF-8'));
    }

    public function testEmojiSurvivesASpoilerRewrite(): void
    {
        $out = (new ForumSpoilerMarkup())->rewrite(
            "<p>hi \u{1F60A}</p><div class=\"forum-spoiler\"><p>x</p></div>",
            true,
            'Spoiler',
            '',
        );

        self::assertStringContainsString("\u{1F60A}", html_entity_decode($out, \ENT_HTML5, 'UTF-8'));
    }
}
