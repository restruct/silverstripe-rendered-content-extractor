<?php

namespace Restruct\Silverstripe\RenderedContentExtractor\Tests;

use Restruct\Silverstripe\RenderedContentExtractor\ContentNarrower;
use Restruct\Silverstripe\RenderedContentExtractor\HtmlHead;
use SilverStripe\Dev\SapphireTest;

/**
 * Reading the head of a full rendered document: what the SEO checks look at.
 */
class HtmlHeadTest extends SapphireTest
{
    protected $usesDatabase = false;

    private const DOC = '<!DOCTYPE html><html lang="nl-NL"><head>'
        . '<meta charset="utf-8">'
        . '<title>  Page title | Site  </title>'
        . '<meta name="description" content="A description with ë">'
        . '<meta name="robots" content="noindex, follow">'
        . '<meta name="Generator" content="Silverstripe CMS">'
        . '<meta property="og:title" content="OG title">'
        . '<meta property="og:image" content="https://example.com/a.jpg">'
        . '<meta property="og:image" content="https://example.com/b.jpg">'
        . '<meta name="x-page-id" content="12">'
        . '<meta name="x-cms-edit-link" content="/admin/pages/edit/show/12">'
        . '<link rel="canonical" href="https://example.com/page/">'
        . '<link rel="alternate" hreflang="en" href="https://example.com/en/page/">'
        . '<link rel="alternate" hreflang="nl" href="https://example.com/page/">'
        . '<link rel="stylesheet preload" href="/a.css">'
        . '<script type="application/ld+json">{"@context":"https://schema.org","@type":"WebPage","name":"Page"}</script>'
        . '<script type="application/ld+json">{ not json</script>'
        . '<script>var notData = 1;</script>'
        . '</head><body><main><title>Not the head title</title></main></body></html>';

    public function testTitleAndLanguage(): void
    {
        $head = HtmlHead::fromHtml(self::DOC);

        $this->assertSame('Page title | Site', $head->title(), 'trimmed, from the head only');
        $this->assertSame('nl-NL', $head->lang());
    }

    public function testMetaByNameOrProperty(): void
    {
        $head = HtmlHead::fromHtml(self::DOC);

        $this->assertSame('A description with ë', $head->meta('description'));
        $this->assertSame('noindex, follow', $head->meta('robots'));
        $this->assertSame('Silverstripe CMS', $head->meta('generator'), 'names compare case-insensitively');
        $this->assertSame('OG title', $head->meta('og:title'), 'property= is matched as well as name=');
        $this->assertSame(['https://example.com/a.jpg', 'https://example.com/b.jpg'], $head->metaAll('og:image'));
        $this->assertNull($head->meta('keywords'));
        $this->assertSame([], $head->metaAll('keywords'));
    }

    public function testCmsMetasAreFilteredFromTheList(): void
    {
        $head = HtmlHead::fromHtml(self::DOC);

        $names = array_column($head->metas(), 'key');
        $this->assertSame(['description', 'robots', 'generator', 'og:title', 'og:image', 'og:image'], $names);
        $this->assertNotContains('x-page-id', $names);

        $all = array_column($head->metas(true), 'key');
        $this->assertContains('x-page-id', $all);
        $this->assertContains('x-cms-edit-link', $all);

        $this->assertTrue(HtmlHead::isCmsMeta('x-page-id'));
        $this->assertTrue(HtmlHead::isCmsMeta('X-Anything'));
        $this->assertFalse(HtmlHead::isCmsMeta('description'));
        # Asked for by name it is still there: the filter is for lists, not lookups
        $this->assertSame('12', $head->meta('x-page-id'));
    }

    public function testLinksByRel(): void
    {
        $head = HtmlHead::fromHtml(self::DOC);

        $this->assertSame('https://example.com/page/', $head->link('canonical'));
        $alternates = $head->links('alternate');
        $this->assertCount(2, $alternates);
        $this->assertSame(['rel' => 'alternate', 'hreflang' => 'en', 'href' => 'https://example.com/en/page/'], $alternates[0]);
        $this->assertSame('/a.css', $head->link('preload'), 'rel is a token list');
        $this->assertNull($head->link('icon'));
    }

    public function testJsonLd(): void
    {
        $head = HtmlHead::fromHtml(self::DOC);

        $this->assertSame(
            ['{"@context":"https://schema.org","@type":"WebPage","name":"Page"}', '{ not json'],
            $head->jsonLdScripts()
        );
        $decoded = $head->jsonLd();
        $this->assertCount(2, $decoded);
        $this->assertSame('WebPage', $decoded[0]['@type']);
        $this->assertNull($decoded[1], 'invalid JSON stays in the list as null, so a check can report it');
    }

    public function testNarrowerHandsOutTheHead(): void
    {
        $this->assertSame('Page title | Site', ContentNarrower::singleton()->head(self::DOC)->title());
    }

    public function testADocumentWithoutAHead(): void
    {
        $head = HtmlHead::fromHtml('<p>Fragment</p>');

        $this->assertNull($head->title());
        $this->assertNull($head->lang());
        $this->assertSame([], $head->metas());
        $this->assertSame([], $head->jsonLd());
    }
}
