<?php

namespace Restruct\Silverstripe\PageRender\Tests\Fixtures;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\TestOnly;

/**
 * A page whose controller throws during init, as a broken page or module would.
 */
class ThrowingTestPage extends SiteTree implements TestOnly
{
    private static string $table_name = 'PageRender_ThrowingTestPage';
}
