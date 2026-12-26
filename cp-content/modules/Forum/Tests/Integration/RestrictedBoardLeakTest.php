<?php

declare(strict_types=1);

namespace Modules\Forum\Tests\Integration;

use App\Tests\Support\IntegrationTestCase;
use Modules\Forum\Entity\ForumNodePermission;
use Modules\Forum\Entity\ForumPost;
use Modules\Forum\Entity\ForumSection;
use Modules\Forum\Entity\ForumTopic;
use Modules\Forum\ForumAclEffect;
use Modules\Forum\ForumSectionType;
use PHPUnit\Framework\Attributes\CoversNothing;

/** A signed-out visitor must not read titles or post text of view-denied or password-protected boards. */
#[CoversNothing]
final class RestrictedBoardLeakTest extends IntegrationTestCase
{
    public function testRestrictedBoardsStayOutOfSearchActivityAndPreview(): void
    {
        $browser = $this->browser();
        $em = $this->em();
        $locale = new \App\Entity\Locale('en', 'EN', 'EN');
        $locale->setIsDefault(true);
        $em->persist($locale);

        $category = new ForumSection('general', 'general', 'en', 'General');
        $category->setSectionType(ForumSectionType::Division);
        $em->persist($category);

        $topics = [];
        foreach (['open', 'staff', 'vault'] as $code) {
            $board = new ForumSection($code, $code, 'en', ucfirst($code));
            $board->setSectionType(ForumSectionType::Category);
            $board->setParent($category);
            if ($code === 'vault') {
                $board->setAccessSecretHash(password_hash('secret', \PASSWORD_DEFAULT));
            }
            $em->persist($board);
            $topic = new ForumTopic($board, 'Title'.$code.' canary', 'alice');
            $topic->setSlug($code);
            $em->persist($topic);
            $em->persist(new ForumPost($topic, $board, 'alice', 'Body'.$code.' canary <div class="forum-spoiler"><p>SPOILERSECRET</p></div>'));
            $topics[$code] = [$board, $topic];
        }
        $em->flush();
        foreach ([ForumNodePermission::ROLE_GUEST, ForumNodePermission::ROLE_MEMBER] as $role) {
            $em->persist(new ForumNodePermission($topics['staff'][0], $role, 'view', ForumAclEffect::Deny));
        }
        $em->flush();
        $this->container()->get(\App\Core\Localization\LocaleProvider::class)->invalidate();

        $urls = [
            '/en/ara/canli?q=canary',
            '/en/forums/ara?q=canary',
            '/en/forums/activity?partial=1&tab=latest_topics',
        ];
        foreach ($urls as $url) {
            $browser->request('GET', $url);
            $body = (string) $browser->getResponse()->getContent();
            self::assertSame(200, $browser->getResponse()->getStatusCode(), $url);
            self::assertStringContainsString('open', $body, $url);
            self::assertStringNotContainsStringIgnoringCase('Titlestaff', $body, $url);
            self::assertStringNotContainsStringIgnoringCase('Bodystaff', $body, $url);
            self::assertStringNotContainsStringIgnoringCase('Titlevault', $body, $url);
            self::assertStringNotContainsStringIgnoringCase('Bodyvault', $body, $url);
        }

        $browser->request('GET', '/en/forums/ara?q=canary&scope=posts');
        self::assertStringNotContainsString('SPOILERSECRET', (string) $browser->getResponse()->getContent());

        // The preview endpoint is for signed-in members.
        $this->authenticateAs('member');
        // Watching, voting and drafts share this one rule.
        $visibility = $this->container()->get(\Modules\Forum\Service\ForumVisibility::class);
        foreach (['open' => true, 'staff' => false, 'vault' => false] as $code => $readable) {
            self::assertSame($readable, $visibility->canReadTopic($topics[$code][1]), $code);
        }
        $controller = $this->container()->get(\Modules\Forum\Controller\ForumMentionController::class);
        foreach (['open' => 200, 'staff' => 404, 'vault' => 404] as $code => $status) {
            self::assertSame($status, $controller->postPreview((int) $topics[$code][1]->getId(), 1)->getStatusCode(), $code);
        }
    }
}
