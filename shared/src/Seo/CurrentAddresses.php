<?php

namespace Z77\Shared\Seo;

use Z77\Core\Bootstrap;
use Z77\Core\DI;
use Z77\Core\Services\I18n;
use Z77\Core\Services\ModuleManager;
use Z77\Core\Services\NavigationUrlResolver;
use Z77\Shared\Entities\Navigation;
use Z77\Shared\Entities\NavigationAlias;

/**
 * The current set (SEO-AREA-001 rules B1 and B8): every address this release's code knows now,
 * computed from the navigation and the registered sources, never crawled and never asked from the
 * router. Listed = relevant = in the sitemap:
 *
 *   - a page of the navigation that is switched on, stands in a public view area, is open to a guest
 *     and carries no `#[NoIndex]`, in every language that area offers, under the address the page prints
 *     as its canonical;
 *   - an entry of a {@see SitemapSource}.
 *
 * What answers but is not relevant is known as `unlisted`. Another address of the same page (`/` of the
 * start page, a second alias, `/de/…` of the default language) is known as its `spelling`: it is the
 * same page, so nobody has to decide about it. An entry whose controller or action the
 * code no longer has is not known at all: its address is gone. Nor is the address of an action that
 * answers only with a slug ({@see \Z77\Shared\Attributes\SlugRequired}): it is a 404.
 *
 * **Limit:** an action that answers 404 in one language only (a content document that exists in
 * German alone) cannot be seen from here; its module registers a source with `languages`.
 */
final class CurrentAddresses
{
    /** Source label of the navigation's pages. */
    public const NAVIGATION = 'Navigation';

    public function __construct(
        private PublicPages $pages,
        private SitemapSources $sources,
        private NavigationUrlResolver $urls,
        private ModuleManager $modules,
        private I18n $i18n,
        /** @var list<NavigationAlias> */
        private array $aliases,
        /** What the bare `/` shows; null when it has no navigation entry. */
        private ?Navigation $startPage,
    ) {
    }

    /** @throws \RuntimeException when a registered source is malformed */
    public static function fromInstallation(): self
    {
        $modules = DI::getModuleManager();

        return new self(
            new PublicPages(DI::getUnifiedEntityManager()->getRepository(Navigation::class), $modules),
            SitemapSources::fromModules($modules),
            DI::getInstance()->get('NavigationUrlResolver'),
            $modules,
            DI::getI18n(),
            DI::getUnifiedEntityManager()->getRepository(NavigationAlias::class)->findAll(),
            DI::getInstance()->get('NavigationService')->findStartPage($modules->getDefaultModuleKey()),
        );
    }

    /** @throws SitemapSourceException when a source throws */
    public function compute(): AddressSet
    {
        Bootstrap::loadTemplateHelpers(); // localizedUrl(); asked for a redirect after the routing failed, before they were loaded
        $listed = $unlisted = $invalid = $spellings = [];
        $add    = function (string $path, array $languages, string $label, ?\DateTimeImmutable $changed, bool $relevant, array $others = []) use (&$listed, &$unlisted, &$invalid, &$spellings): void {
            $alternates = $this->localised($path, $languages);
            if ($alternates === null) {
                $invalid[$label] = ($invalid[$label] ?? 0) + 1;
                return;
            }
            foreach ($alternates as $language => $address) {
                if ($relevant) {
                    $listed[$address] ??= new ListedAddress($address, $language, $label, $changed, $alternates);
                } else {
                    $unlisted[$address] = true;
                }
            }
            foreach ([$path, ...$others] as $other) {
                $spellings += $this->spellings($other, $alternates);
            }
        };

        $public = $this->modules->getPublicViewAreaKeys();
        foreach ($this->pages->all() as $page) {
            if (!$this->pages->exists($page) || $this->pages->isSlugRequired($page)) {
                continue;
            }
            $area = $this->pages->areaOf($page);
            $add(
                $this->withoutQuery($this->urls->urlFor($page)),
                $this->languagesOf($area),
                self::NAVIGATION,
                null,
                in_array($area, $public, true) && $page->isActive() && !$this->pages->isKeptOut($page),
                $this->otherPathsOf($page)
            );
        }
        if ($this->startPage === null) {
            $unlisted['/'] = true; // it answers, and no entry says what it is
        }

        foreach ($this->sources->all() as ['source' => $source, 'area' => $area]) {
            try {
                foreach ($source->entries() as $entry) {
                    $languages = $this->languagesOf($area);
                    $add(
                        $entry->path,
                        $entry->languages === null ? $languages : array_values(array_intersect($languages, $entry->languages)),
                        $source->label(),
                        $entry->lastModified,
                        $entry->listed
                    );
                }
            } catch (\Throwable $e) {
                throw new SitemapSourceException($source->label(), $e);
            }
        }

        ksort($listed, SORT_STRING);

        return new AddressSet($listed, array_diff_key($unlisted, $listed), $invalid, $spellings);
    }

    /**
     * The page's address per language, or null when the path is no address of this site.
     *
     * @param list<string> $languages
     * @return array<string, string>|null
     */
    private function localised(string $path, array $languages): ?array
    {
        // Judged as given: localizedUrl() would pass a URL with a host through and drop nothing.
        if (AddressPath::normalize($path) === null) {
            return null;
        }
        $addresses = [];
        foreach ($languages as $language) {
            // Cut again: inside a content preview localizedUrl() carries `?preview=`.
            $address = AddressPath::normalize($this->withoutQuery(localizedUrl($path, $language)));
            if ($address === null) {
                return null;
            }
            $addresses[$language] = $address;
        }

        return $addresses;
    }

    /** @return list<string> every other path, in the default language, under which the router finds this page */
    private function otherPathsOf(Navigation $page): array
    {
        $paths = [$page->getUrl()];
        foreach ($this->aliases as $alias) {
            if ($alias->getNavigationId() === $page->getId() && $alias->isActive()) {
                $paths[] = $alias->getPath();
            }
        }
        if ($page->getId() === $this->startPage?->getId()) {
            $paths[] = '/';
        }

        return $paths;
    }

    /**
     * How `$path` is reached in each language: as it is in the default one, with the prefix in every
     * one (`/de/kontakt`, `/fr/kontakt`), and with the localised words.
     *
     * @param array<string, string> $alternates language => the page's address
     * @return array<string, string> spelling => the page's address
     */
    private function spellings(string $path, array $alternates): array
    {
        $default = $this->i18n->getDefaultLanguage();
        $out     = [];
        foreach ($alternates as $language => $address) {
            $asked = ['/' . $language . $path, $this->withoutQuery(localizedUrl($path, $language))];
            if ($language === $default) {
                $asked[] = $path;
            }
            foreach ($asked as $spelling) {
                $spelling = AddressPath::normalize($spelling);
                if ($spelling !== null && $spelling !== $address) {
                    $out[$spelling] ??= $address;
                }
            }
        }

        return $out;
    }

    /** @return list<string> the languages a view area offers; one that declares none has the default language */
    private function languagesOf(string $area): array
    {
        $offered = in_array($area, $this->modules->getModuleKeys(), true)
            ? array_values(array_filter($this->modules->getModuleLanguages($area), $this->i18n->isValidLanguage(...)))
            : [];

        return $offered === [] ? [$this->i18n->getDefaultLanguage()] : $offered;
    }

    private function withoutQuery(string $url): string
    {
        return substr($url, 0, strcspn($url, '?#'));
    }
}
