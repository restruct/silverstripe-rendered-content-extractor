<?php

namespace Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\TestOnly;

/**
 * A page type of its own, so the tests do not depend on the host project's Page class or theme. Elemental is
 * added by the test that needs it (required_extensions).
 */
class RenderTestPage extends SiteTree implements TestOnly
{
    private static string $table_name = 'RenderedContentExtractor_RenderTestPage';
}
