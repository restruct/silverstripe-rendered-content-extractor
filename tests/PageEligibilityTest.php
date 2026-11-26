<?php

namespace Restruct\Silverstripe\RenderedContentExtractor\Tests;

use Restruct\Silverstripe\RenderedContentExtractor\PageEligibility;
use Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures\EligibilityTestExtension;
use Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures\RenderTestPage;
use SilverStripe\CMS\Model\RedirectorPage;
use SilverStripe\CMS\Model\VirtualPage;
use SilverStripe\Dev\SapphireTest;

/**
 * Which pages are worth rendering for content: excluded_classes, then the updateIsEligible hook.
 */
class PageEligibilityTest extends SapphireTest
{
    protected $usesDatabase = false;

    protected static $extra_dataobjects = [RenderTestPage::class];

    public function testExcludedClassesByDefault(): void
    {
        $eligibility = PageEligibility::singleton();

        $this->assertTrue($eligibility->isEligible(RenderTestPage::create()));
        $this->assertFalse($eligibility->isEligible(RedirectorPage::create()), 'redirects elsewhere, no content');
        $this->assertFalse($eligibility->isEligible(VirtualPage::create()), "another page's content");
        if (class_exists('SilverStripe\\ErrorPage\\ErrorPage')) {
            $this->assertFalse($eligibility->isEligible(\SilverStripe\ErrorPage\ErrorPage::create()));
        }
    }

    public function testConfigAppendsAndSubclassesFollow(): void
    {
        PageEligibility::config()->merge('excluded_classes', [RenderTestPage::class, 'No\\Such\\ClassName']);

        $this->assertFalse(PageEligibility::singleton()->isEligible(RenderTestPage::create()));
        $this->assertContains(RenderTestPage::class, PageEligibility::singleton()->getExcludedClasses());
        $this->assertNotContains('No\\Such\\ClassName', PageEligibility::singleton()->getExcludedClasses(), 'a class that does not exist is ignored');
    }

    public function testTheHookNarrowsOrWidensPerContext(): void
    {
        PageEligibility::add_extension(EligibilityTestExtension::class);
        EligibilityTestExtension::$contexts = [];
        try {
            $eligibility = PageEligibility::singleton();

            $this->assertFalse($eligibility->isEligible(RenderTestPage::create(['Title' => 'Hidden'])));
            $this->assertTrue($eligibility->isEligible(RenderTestPage::create(['Title' => 'Shown']), 'markdown'));
            $this->assertFalse($eligibility->isEligible(RedirectorPage::create(), 'markdown'));
            $this->assertTrue($eligibility->isEligible(RedirectorPage::create(), 'seo'), 'an extension can let an excluded class back in');
            $this->assertSame(['', 'markdown', 'markdown', 'seo'], EligibilityTestExtension::$contexts);
        } finally {
            PageEligibility::remove_extension(EligibilityTestExtension::class);
        }
    }
}
