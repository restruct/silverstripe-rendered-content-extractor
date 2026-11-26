<?php

namespace Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * A page type with its own content container: RenderTestPage reads its <header> first, every other page (and no
 * page) keeps the configured selectors.
 */
class ContentSelectorsTestExtension extends Extension implements TestOnly
{
    /**
     * The page each call was made for (null when narrow() had none), in order.
     *
     * @var array<int, SiteTree|null>
     */
    public static array $pages = [];

    /**
     * The selectors each call received, before this extension changed them.
     *
     * @var array<int, string[]>
     */
    public static array $seen = [];

    protected function updateContentSelectors(array &$selectors, ?SiteTree $page): void
    {
        static::$pages[] = $page;
        static::$seen[] = $selectors;
        if ($page instanceof RenderTestPage) {
            array_unshift($selectors, 'header');
        }
    }
}
