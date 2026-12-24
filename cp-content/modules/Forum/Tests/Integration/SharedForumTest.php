<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration;

use App\Core\Localization\ContentScope;
use App\Entity\Locale;
use App\Entity\Setting;
use App\Tests\Support\IntegrationTestCase;
use Modules\Forum\Entity\ForumSection;
use Modules\Forum\ForumSectionType;
use PHPUnit\Framework\Attributes\CoversNothing;

/** Shared forum: a reader in a second language sees the same boards, under their own address. */
#[CoversNothing]
final class SharedForumTest extends IntegrationTestCase
{
    public function testSecondLanguageShowsTheSameBoards(): void
    {
        $browser = $this->browser();
        $em = $this->em();

        foreach (['en' => true, 'tr' => false] as $code => $isDefault) {
            $locale = new Locale($code, strtoupper($code), strtoupper($code));
            $locale->setIsDefault($isDefault);
            $em->persist($locale);
        }
        $setting = new Setting(ContentScope::SETTING);
        $setting->setSettingValue(ContentScope::SHARED);
        $em->persist($setting);

        $category = new ForumSection('general', 'general', 'en', 'General talk');
        $category->setSectionType(ForumSectionType::Division);
        $board = new ForumSection('help', 'help', 'en', 'Help desk');
        $board->setSectionType(ForumSectionType::Category);
        $board->setParent($category);
        $em->persist($category);
        $em->persist($board);
        $topic = new \Modules\Forum\Entity\ForumTopic($board, 'Reset my password', 'alice');
        $topic->setSlug('reset-my-password');
        $em->persist($topic);
        $post = new \App\Entity\Node('Release day', 'release-day', 'post', 'en');
        $post->setStatus(\App\Entity\Node::STATUS_PUBLISHED);
        $em->persist($post);
        $em->persist(new \App\Core\Taxonomy\Entity\Vocabulary('blog_tag', 'Tags'));
        $em->persist(new \App\Core\Taxonomy\Entity\Vocabulary('blog_category', 'Categories'));
        $em->flush();
        $this->container()->get(\App\Core\Settings\SettingsRegistry::class)->clearCache(ContentScope::SETTING);
        $this->container()->get(\App\Core\Localization\LocaleProvider::class)->invalidate();

        foreach (['/en/forums' => 'Help desk', '/tr/forums' => 'Help desk', '/tr/forums/forum/help' => 'Reset my password', '/tr/forums/thread/'.$topic->getId().'-reset-my-password' => 'Reset my password', '/tr/blog' => 'Release day', '/tr/blog/release-day' => 'Release day'] as $url => $expected) {
            $browser->request('GET', $url);
            $response = $browser->getResponse();
            self::assertSame(200, $response->getStatusCode(), $url);
            self::assertStringContainsString($expected, (string) $response->getContent(), $url);
        }
    }
}
