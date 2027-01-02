<?php

namespace Z77\Core\Libraries\Seo;

use Z77\Core\DI;
use Z77\Shared\Entities\Navigation;

/**
 * Which picture a shared link to a page shows (`og:image`, `twitter:image`) — the ONE place that knows the
 * order (META-PREVIEW-IMAGE-001, owner 2027-01-02). The first that has one wins:
 *
 *   1. the page: `'previewImage' => ['url' => …, 'width' => …, 'height' => …, 'alt' => …]` in the context a
 *      controller gives to `html()` (`url` site-relative or absolute, the rest optional) — for a detail page,
 *      which has no metadata of its own;
 *   2. the page's metadata entry: of the request language, else of the default language;
 *   3. the start page's metadata entry, likewise ({@see \Z77\Core\Services\NavigationService::findStartPage()});
 *   4. the module config `site.image` ({@see SiteIdentity}).
 *
 * 2 and 3 need a store ({@see PreviewImages}). An id whose picture the store does not hand out is passed
 * over. A PICTURE may come from the default language's record, its alt text never does.
 *
 * Built by `AbstractBaseController::html()` and handed to the templates as `$pagePreview`; resolved on the
 * first read, so a page whose layout prints no link preview never asks the store.
 */
final class PagePreview
{
    private ?PreviewImage $image = null;
    private bool $resolved = false;

    /**
     * @param mixed           $own          the context's `previewImage`; no array or no `url` = the page has none
     * @param Navigation|null $page         the current navigation entry; null = a page without one
     * @param string          $language     request language
     * @param string          $layoutModule the module whose layout, and so whose start page and `site`, applies
     */
    public function __construct(
        private mixed $own,
        private ?Navigation $page,
        private string $language,
        private string $layoutModule,
        private SiteIdentity $site,
    ) {
    }

    /** The picture, or null: the page has none and its tags stay out. */
    public function image(): ?PreviewImage
    {
        if (!$this->resolved) {
            $this->image    = $this->ofPage() ?? $this->ofMetaData() ?? $this->ofSite();
            $this->resolved = true;
        }

        return $this->image;
    }

    /**
     * The store a module declares (`seoPreviewImages`), or null. At most one: which of two would answer is
     * visible nowhere.
     */
    public static function store(): ?PreviewImages
    {
        $store   = null;
        $modules = DI::getModuleManager();
        foreach ($modules->getModuleKeys() as $moduleKey) {
            $class = $modules->getModuleConfig($moduleKey)?->get('seoPreviewImages');
            if (!is_string($class) || $class === '') {
                continue;
            }
            if ($store !== null) {
                throw new \LogicException("seoPreviewImages: declared twice (module '{$moduleKey}') — one store answers for the preview pictures.");
            }
            $store = new $class();
            if (!$store instanceof PreviewImages) {
                throw new \LogicException("seoPreviewImages: {$class} (module '{$moduleKey}') does not implement PreviewImages.");
            }
        }

        return $store;
    }

    private function ofPage(): ?PreviewImage
    {
        $own = is_array($this->own) ? $this->own : [];
        $url = is_string($own['url'] ?? null) ? trim($own['url']) : '';

        return $url === '' ? null : new PreviewImage(
            self::absolute($url),
            (int) ($own['width'] ?? 0),
            (int) ($own['height'] ?? 0),
            is_string($own['alt'] ?? null) ? trim($own['alt']) : '',
        );
    }

    /**
     * Steps 2 and 3, cached until the next write: every entity the answer hangs on (metadata, navigation,
     * documents, folders) clears the cache. «None» is stored too.
     */
    private function ofMetaData(): ?PreviewImage
    {
        $cache = DI::getCacheManager()->data();
        $key   = [(int) $this->page?->getId(), $this->language, $this->layoutModule];
        $found = $cache->get(self::class, $key);
        if ($found === null) {
            $found = $this->lookUp() ?? [];
            $cache->set(self::class, $key, $found, cachePersist: true);
        }

        return $found === [] ? null : new PreviewImage(self::absolute($found['url']), $found['width'], $found['height'], $found['alt']);
    }

    /** @return array{url: string, width: int, height: int, alt: string}|null */
    private function lookUp(): ?array
    {
        $store = self::store();
        if ($store === null) {
            return null;
        }
        $start = DI::getInstance()->get('NavigationService')->findStartPage($this->layoutModule);
        foreach (array_unique(array_filter([$this->page?->getId(), $start?->getId()])) as $navigationId) {
            if (($found = $this->ofEntry($store, $navigationId)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @return array{url: string, width: int, height: int, alt: string}|null */
    private function ofEntry(PreviewImages $store, int $navigationId): ?array
    {
        $navigation = DI::getInstance()->get('NavigationService');
        foreach (array_unique([$this->language, DI::getI18n()->getDefaultLanguage()]) as $language) {
            $record = $navigation->findMetaData($navigationId, $language);
            $id     = $record?->getImageId();
            $found  = $id !== null ? $store->image($id, $this->language) : null;
            if ($found !== null) {
                $alt = $language === $this->language ? $record->getImageAlt() : '';

                return ($alt !== '' ? ['alt' => $alt] : []) + $found;
            }
        }

        return null;
    }

    private function ofSite(): ?PreviewImage
    {
        return $this->site->imageUrl === '' ? null
            : new PreviewImage($this->site->imageUrl, $this->site->imageWidth, $this->site->imageHeight, $this->site->imageAlt);
    }

    /** A site-relative address behind the configured origin, never the Host header (SEC-005). */
    private static function absolute(string $url): string
    {
        return str_starts_with($url, '/') && !str_starts_with($url, '//') ? DI::getRequest()->getBaseUrl() . $url : $url;
    }
}
