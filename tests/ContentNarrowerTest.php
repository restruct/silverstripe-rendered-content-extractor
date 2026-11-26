<?php

namespace Restruct\Silverstripe\RenderedContentExtractor\Tests;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Restruct\Silverstripe\RenderedContentExtractor\ContentNarrower;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

/**
 * Narrowing rendered HTML to its content: the root that is kept, the ignore selectors that are dropped, and the
 * selector syntax that config accepts.
 */
class ContentNarrowerTest extends SapphireTest
{
    protected $usesDatabase = false;

    private const PAGE = '<!DOCTYPE html><html lang="en"><head><title>T</title></head><body>'
        . '<header><nav>Site menu</nav></header>'
        . '<main id="main"><h1>Title</h1><p>Body text with café</p></main>'
        . '<footer>Site footer</footer></body></html>';

    public function testKeepsMainWhenThePageHasOne(): void
    {
        $content = ContentNarrower::singleton()->narrow(self::PAGE);

        $this->assertSame('main', $content->getSource());
        $this->assertSame('<h1>Title</h1><p>Body text with café</p>', $content->getHtml(), 'inner HTML of <main>, UTF-8 intact');
        $this->assertStringNotContainsString('Site menu', $content->getHtml());
        $this->assertStringNotContainsString('Site footer', $content->getHtml());
        $this->assertSame('main', $content->getRoot()?->nodeName);
        $this->assertSame('Title', $content->xpath()->query('.//h1', $content->getRoot())->item(0)?->textContent);
        $this->assertSame('Title Body text with café', $content->getText());
    }

    public function testFallsBackToTheBodyWithoutMain(): void
    {
        $content = ContentNarrower::singleton()->narrow(
            '<html><body><header>Menu</header><article><p>Only an article</p></article></body></html>'
        );

        $this->assertSame('body', $content->getSource());
        $this->assertSame('<header>Menu</header><article><p>Only an article</p></article>', $content->getHtml());
    }

    public function testAFragmentIsItsOwnContent(): void
    {
        # A Layout-only render has no <html> or <body>; the parser wraps it in a body
        $content = ContentNarrower::singleton()->narrow('<h2>Block</h2><p>Text</p>');

        $this->assertSame('body', $content->getSource());
        $this->assertSame('<h2>Block</h2><p>Text</p>', $content->getHtml());
    }

    public function testEmptyInput(): void
    {
        $content = ContentNarrower::singleton()->narrow("  \n");

        $this->assertSame('none', $content->getSource());
        $this->assertSame('', $content->getHtml());
        $this->assertNull($content->getRoot());
    }

    public function testDefaultMarkersAndTheAiAlias(): void
    {
        $content = ContentNarrower::singleton()->narrow(
            '<main><p>Keep</p>'
            . '<div data-content-ignore>Share bar</div>'
            . '<div data-ai-ignore="">Old marker</div>'
            . '<p v-if="open">{{ a }}</p><p v-else-if="x">{{ b }}</p><p v-else>{{ c }}</p>'
            . '<ul><li v-for="i in items">{{ i }}</li></ul>'
            . '<div v-show="y">{{ d }}</div><div v-cloak>{{ e }}</div>'
            . '</main>'
        );

        $this->assertSame('<p>Keep</p><ul></ul>', $content->getHtml());
    }

    public function testEachSelectorKindFromConfig(): void
    {
        ContentNarrower::config()->merge('ignore_selectors', [
            'aside',
            '.share',
            '#cookie-banner',
            '[role="banner"]',
            "[data-kind='promo']",
            '[data-x=plain]',
            'i.material-icons',
            '//section[@class="related"]',
            '(//p[@class="first-only"])[1]',
        ]);

        $content = ContentNarrower::singleton()->narrow(
            '<main><h1>Keep</h1>'
            . '<aside>Sidebar</aside>'
            . '<div class="box share wide">Share</div><div class="shared">Kept: not the whole word</div>'
            . '<div id="cookie-banner">Cookies</div>'
            . '<div role="banner">Banner</div><div role="note">Kept: other value</div>'
            . '<div data-kind="promo">Promo</div>'
            . '<div data-x="plain">Plain</div>'
            . '<i class="material-icons">home</i><span class="material-icons">Kept: not an i</span>'
            . '<section class="related">Related</section>'
            . '<p class="first-only">One</p><p class="first-only">Kept: second</p>'
            . '</main>'
        );

        $this->assertSame(
            '<h1>Keep</h1><div class="shared">Kept: not the whole word</div><div role="note">Kept: other value</div>'
            . '<span class="material-icons">Kept: not an i</span><p class="first-only">Kept: second</p>',
            $content->getHtml()
        );
    }

    public function testSelectorTranslation(): void
    {
        $narrower = ContentNarrower::singleton();

        $this->assertSame('//aside', $narrower->selectorToXPath('aside'));
        $this->assertSame('//*[@data-content-ignore]', $narrower->selectorToXPath('[data-content-ignore]'));
        $this->assertSame("//*[@id='share']", $narrower->selectorToXPath('#share'));
        $this->assertSame("//*[@role='presentation']", $narrower->selectorToXPath('[role="presentation"]'));
        $this->assertSame(
            "//i[contains(concat(' ', normalize-space(@class), ' '), ' material-icons ')]",
            $narrower->selectorToXPath('i.material-icons')
        );
        $this->assertSame(
            "//div[contains(concat(' ', normalize-space(@class), ' '), ' a ') and @id='b' and @data-c]",
            $narrower->selectorToXPath('div.a#b[data-c]')
        );
        $this->assertSame('//*', $narrower->selectorToXPath('*'));
        $this->assertSame('//aside', $narrower->selectorToXPath('  //aside '), 'XPath passes through, trimmed');
        $this->assertSame('(//p)[1]', $narrower->selectorToXPath('(//p)[1]'));
        $this->assertNull($narrower->selectorToXPath('main > p'), 'combinators are not supported');
        $this->assertNull($narrower->selectorToXPath('a:hover'), 'pseudo-classes are not supported');
        $this->assertNull($narrower->selectorToXPath('[href^="http"]'), 'operators other than = are not supported');
        $this->assertNull($narrower->selectorToXPath(''));
    }

    public function testAnUnsupportedSelectorIsLoggedAndSkipped(): void
    {
        $handler = new TestHandler();
        Injector::inst()->registerService(new Logger('test', [$handler]), LoggerInterface::class);
        ContentNarrower::config()->merge('ignore_selectors', ['main > p', '//p[', '.drop']);

        $content = ContentNarrower::singleton()->narrow('<main><p>Keep</p><p class="drop">Drop</p></main>');

        $this->assertSame('<p>Keep</p>', $content->getHtml(), 'the valid entry still applies');
        $this->assertTrue($handler->hasErrorThatContains("'main > p'"));
        $this->assertTrue($handler->hasErrorThatContains("'//p['"));
    }

    public function testIgnoredMainFallsBackToTheBody(): void
    {
        # An ignore selector that matches <main> itself leaves the body as the content
        ContentNarrower::config()->merge('ignore_selectors', ['main.skip']);

        $content = ContentNarrower::singleton()->narrow('<body><main class="skip">x</main><p>Rest</p></body>');

        $this->assertSame('body', $content->getSource());
        $this->assertSame('<p>Rest</p>', $content->getHtml());
    }
}
