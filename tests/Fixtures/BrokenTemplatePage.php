<?php

namespace Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures;

use RuntimeException;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\TestOnly;

/**
 * A page whose template calls a method that throws, half-way through rendering.
 */
class BrokenTemplatePage extends SiteTree implements TestOnly
{
    private static string $table_name = 'RenderedContentExtractor_BrokenTemplatePage';

    public function Explode(): string
    {
        throw new RuntimeException('Broken template');
    }
}
