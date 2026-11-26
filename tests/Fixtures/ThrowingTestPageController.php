<?php

namespace Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures;

use RuntimeException;
use SilverStripe\CMS\Controllers\ContentController;
use SilverStripe\Dev\TestOnly;
use SilverStripe\View\Requirements;

class ThrowingTestPageController extends ContentController implements TestOnly
{
    protected function init()
    {
        parent::init();
        # Global state touched before the failure must still be put back
        Requirements::css('broken-page.css');
        throw new RuntimeException('Broken page');
    }
}
