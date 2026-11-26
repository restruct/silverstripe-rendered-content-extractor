<?php

namespace Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Leaves out pages titled 'Hidden' for every context, and lets RedirectorPages back in for the 'seo' context.
 */
class EligibilityTestExtension extends Extension implements TestOnly
{
    /**
     * The contexts the hook was called with, in order.
     */
    public static array $contexts = [];

    protected function updateIsEligible(bool &$eligible, SiteTree $page, string $context): void
    {
        static::$contexts[] = $context;
        if ($page->Title === 'Hidden') {
            $eligible = false;
        }
        if ($context === 'seo' && $page instanceof \SilverStripe\CMS\Model\RedirectorPage) {
            $eligible = true;
        }
    }
}
