<?php

namespace Restruct\Silverstripe\RenderedContentExtractor;

use SilverStripe\CMS\Model\RedirectorPage;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\CMS\Model\VirtualPage;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;

/**
 * Whether a page has content of its own worth rendering and analysing (SEO checks, a Markdown version).
 *
 * Only page TYPES are decided here. Who may see the page (canView, the stage) is up to the caller and to the
 * page's own controller, and consumer-specific rules (the Markdown output also skips pages with "Show in search"
 * off) stay with the consumer, which passes its $context so a project's extension can tell them apart.
 *
 * Extension hook: updateIsEligible(bool &$eligible, SiteTree $page, string $context), after the class check; it
 * may narrow or widen.
 */
class PageEligibility
{
    use Injectable;
    use Configurable;
    use Extensible;

    /**
     * Page classes that are never eligible, subclasses included. Lists append, so a project adds its own; to let a
     * default back in for one consumer, use the hook. Classes that do not exist (an uninstalled module) are ignored.
     * - RedirectorPage: sends the visitor elsewhere, has no content;
     * - VirtualPage: shows another page's content, which is analysed on that page;
     * - ErrorPage: not a content page (silverstripe/errorpage, optional).
     *
     * @config
     */
    private static array $excluded_classes = [
        RedirectorPage::class,
        VirtualPage::class,
        'SilverStripe\\ErrorPage\\ErrorPage',
    ];

    /**
     * @param string $context Who is asking ('seo', 'markdown', ...), passed to the hook; '' for no particular one
     */
    public function isEligible(SiteTree $page, string $context = ''): bool
    {
        $eligible = true;
        foreach ($this->getExcludedClasses() as $class) {
            if ($page instanceof $class) {
                $eligible = false;
                break;
            }
        }
        $this->extend('updateIsEligible', $eligible, $page, $context);
        return (bool) $eligible;
    }

    /**
     * The configured excluded classes that exist.
     *
     * @return list<class-string>
     */
    public function getExcludedClasses(): array
    {
        $classes = array_filter(
            array_map('strval', (array) static::config()->get('excluded_classes')),
            fn (string $class) => class_exists($class)
        );
        return array_values(array_unique($classes));
    }
}
