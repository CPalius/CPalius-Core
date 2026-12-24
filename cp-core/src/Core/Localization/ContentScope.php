<?php

declare(strict_types=1);

namespace App\Core\Localization;

use App\Core\Settings\SettingsRegistry;
use Doctrine\ORM\QueryBuilder;

/**
 * Whether the site has one body of content read in every language ("shared") or a separate
 * edition per content language ("separate"). Sites installed before the setting existed have
 * no value and stay separate; the installer writes "shared" for new ones.
 */
final class ContentScope
{
    public const SETTING = 'core.content_language_mode';
    public const SHARED = 'shared';
    public const SEPARATE = 'separate';

    public function __construct(
        private readonly SettingsRegistry $settings,
        private readonly LocaleProvider $locales,
    ) {
    }

    public function isShared(): bool
    {
        return $this->settings->get(self::SETTING, self::SEPARATE) === self::SHARED;
    }

    /** The language the structure (boards, category tree) is taken from. */
    public function structureLocale(string $requestLocale): string
    {
        return $this->isShared() ? $this->locales->getDefaultCode() : $requestLocale;
    }

    /** The language to filter a list by; null means every language. */
    public function filterLocale(string $requestLocale): ?string
    {
        return $this->isShared() ? null : $requestLocale;
    }

    /**
     * Limits a list of translatable rows to what a reader of $locale should see. Separate mode: that
     * language only. Shared mode: its version of each text, else the default language one, else the only one.
     *
     * @param class-string $entity
     * @param string       $visible DQL making a sibling count as published, with {s} for its alias
     */
    public function restrict(QueryBuilder $qb, string $alias, string $entity, string $locale, string $visible): QueryBuilder
    {
        $qb->setParameter('locale', $locale);

        if (!$this->isShared()) {
            return $qb->andWhere($alias.'.locale = :locale');
        }

        $sibling = static fn (string $s, string $parameter): string => \sprintf(
            'SELECT 1 FROM %s %s WHERE %2$s.translationGroupId = %s.translationGroupId AND %2$s.locale = :%s AND %s',
            $entity,
            $s,
            $alias,
            $parameter,
            str_replace('{s}', $s, $visible),
        );

        return $qb
            ->andWhere(\sprintf('%1$s.locale = :locale OR (NOT EXISTS(%2$s) AND (%1$s.locale = :fallbackLocale OR NOT EXISTS(%3$s)))', $alias, $sibling('mine', 'locale'), $sibling('fallback', 'fallbackLocale')))
            ->setParameter('fallbackLocale', $this->locales->getDefaultCode());
    }
}
