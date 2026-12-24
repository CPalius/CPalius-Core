<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Core\Localization\ContentScope;
use App\Entity\Setting;
use App\Core\Settings\SettingsRegistry;
use App\Entity\Node;
use App\Repository\NodeRepository;
use App\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Uid\Uuid;

/** One site, many languages: in shared mode another language never hides content, it only prefers its translation. */
#[CoversClass(ContentScope::class)]
final class SharedContentTest extends IntegrationTestCase
{
    public function testSharedModeListsOriginalsAndPrefersTranslations(): void
    {
        $em = $this->em();
        $default = $this->container()->get(\App\Core\Localization\LocaleProvider::class)->getDefaultCode();
        $other = $default === 'tr' ? 'en' : 'tr';
        $group = Uuid::v7();

        foreach ([['only-default', $default, null], ['pair-default', $default, $group], ['pair-other', $other, $group], ['only-other', $other, null]] as [$slug, $locale, $groupId]) {
            $node = new Node($slug, $slug, 'post', $locale, $groupId);
            $node->setStatus(Node::STATUS_PUBLISHED);
            $em->persist($node);
        }
        $em->flush();

        /** @var NodeRepository $nodes */
        $nodes = $this->container()->get(NodeRepository::class);
        $slugs = static function (string $locale) use ($nodes): array {
            $found = array_map(static fn (Node $n): string => $n->getSlug(), $nodes->createPublishedByTypeAndLocaleQueryBuilder('post', $locale)->getQuery()->getResult());
            sort($found);

            return $found;
        };

        self::assertSame(['only-default', 'pair-default'], $slugs($default), 'separate is the behaviour of an existing site');

        $setting = new Setting(ContentScope::SETTING);
        $setting->setSettingValue(ContentScope::SHARED);
        $em->persist($setting);
        $em->flush();
        $this->container()->get(SettingsRegistry::class)->clearCache(ContentScope::SETTING);

        self::assertSame(['only-default', 'only-other', 'pair-default'], $slugs($default));
        self::assertSame(['only-default', 'only-other', 'pair-other'], $slugs($other));
    }
}
