<?php

namespace Restruct\Silverstripe\RenderedContentExtractor\Tests;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Restruct\Silverstripe\RenderedContentExtractor\ContentNarrower;
use Restruct\Silverstripe\RenderedContentExtractor\NarrowedContent;
use Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures\ContentSelectorsTestExtension;
use Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures\RenderTestPage;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Config\Config;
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

        $this->assertSame(NarrowedContent::SOURCE_MAIN, $content->getSource());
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

    public function testTheDefaultContentSelectors(): void
    {
        $this->assertSame(
            ['main:not([hidden])', '[role=main]', 'body'],
            ContentNarrower::config()->get('content_selectors')
        );
        $this->assertSame('main:not([hidden])', NarrowedContent::SOURCE_MAIN, 'the constants name the default selectors');
        $this->assertSame('[role=main]', NarrowedContent::SOURCE_ROLE_MAIN);
        $this->assertSame('body', NarrowedContent::SOURCE_BODY);
    }

    public function testGetSourceReportsTheSelectorThatMatched(): void
    {
        $content = ContentNarrower::singleton()->narrow(self::PAGE);

        $this->assertSame('main:not([hidden])', $content->getSource());
        $this->assertSame('<h1>Title</h1><p>Body text with café</p>', $content->getHtml());
    }

    public function testAThemeWithoutMainFallsToRoleMain(): void
    {
        $content = ContentNarrower::singleton()->narrow(
            '<html><body><div class="menu">Menu</div><div role="main"><p>Role content</p></div></body></html>'
        );

        $this->assertSame('[role=main]', $content->getSource());
        $this->assertSame('<p>Role content</p>', $content->getHtml());
    }

    public function testAThemeWithoutMainOrRoleMainFallsToTheBody(): void
    {
        $content = ContentNarrower::singleton()->narrow(
            '<html><body><div class="menu">Menu</div><div id="content"><p>Text</p></div></body></html>'
        );

        $this->assertSame('body', $content->getSource());
        $this->assertSame('<div class="menu">Menu</div><div id="content"><p>Text</p></div>', $content->getHtml());
    }

    public function testAHiddenMainIsSkipped(): void
    {
        # Only hidden <main> elements: the next selector applies, not the hidden one
        $content = ContentNarrower::singleton()->narrow(
            '<body><main hidden><p>Inactive</p></main><div role="main"><p>Active</p></div></body>'
        );
        $this->assertSame('[role=main]', $content->getSource());
        $this->assertSame('<p>Active</p>', $content->getHtml());

        # A hidden one before a visible one: the visible one
        $content = ContentNarrower::singleton()->narrow(
            '<body><main hidden><p>Inactive</p></main><main><p>Active</p></main></body>'
        );
        $this->assertSame('main:not([hidden])', $content->getSource());
        $this->assertSame('<p>Active</p>', $content->getHtml());
    }

    public function testACustomSelectorFirst(): void
    {
        # A project that puts its own container first replaces the list (YAML would append it after 'body')
        Config::modify()->set(ContentNarrower::class, 'content_selectors', ['#content', 'main:not([hidden])', 'body']);

        $content = ContentNarrower::singleton()->narrow(
            '<body><main><div id="content"><p>Article</p></div><aside>Related</aside></main></body>'
        );

        $this->assertSame('#content', $content->getSource());
        $this->assertSame('<p>Article</p>', $content->getHtml());
    }

    public function testCustomContentSelectorsAreEmptyByDefault(): void
    {
        $this->assertSame([], ContentNarrower::config()->get('custom_content_selectors'));
    }

    public function testCustomContentSelectorsAreTriedBeforeContentSelectors(): void
    {
        # What YAML does: config lists append, so this list is the way to put a container in front
        ContentNarrower::config()->merge('custom_content_selectors', ['#content']);

        $content = ContentNarrower::singleton()->narrow(
            '<body><main><div id="content"><p>Article</p></div><aside>Related</aside></main></body>'
        );

        $this->assertSame('#content', $content->getSource());
        $this->assertSame('<p>Article</p>', $content->getHtml());
        $this->assertSame(
            ['main:not([hidden])', '[role=main]', 'body'],
            ContentNarrower::config()->get('content_selectors'),
            'content_selectors itself is unchanged'
        );
    }

    public function testACustomContentSelectorThatDoesNotMatchFallsThrough(): void
    {
        ContentNarrower::config()->merge('custom_content_selectors', ['#content', '//article']);

        $content = ContentNarrower::singleton()->narrow('<body><main><p>Main</p></main></body>');

        $this->assertSame('main:not([hidden])', $content->getSource());
    }

    public function testTheHookSeesCustomContentSelectorsInFront(): void
    {
        ContentNarrower::config()->merge('custom_content_selectors', ['#content']);
        ContentNarrower::add_extension(ContentSelectorsTestExtension::class);
        ContentSelectorsTestExtension::$pages = [];
        ContentSelectorsTestExtension::$seen = [];
        try {
            ContentNarrower::create()->narrow('<body><main><p>Main</p></main></body>', SiteTree::create());
            $this->assertSame(
                [['#content', 'main:not([hidden])', '[role=main]', 'body']],
                ContentSelectorsTestExtension::$seen
            );
        } finally {
            ContentNarrower::remove_extension(ContentSelectorsTestExtension::class);
        }
    }

    public function testTheFirstSelectorInTheListWinsNotTheFirstElementInTheDocument(): void
    {
        $html = '<body><main><p>Main</p></main><div role="main"><p>Role</p></div></body>';

        Config::modify()->set(ContentNarrower::class, 'content_selectors', ['[role=main]', 'main', 'body']);
        $content = ContentNarrower::singleton()->narrow($html);
        $this->assertSame('[role=main]', $content->getSource());
        $this->assertSame('<p>Role</p>', $content->getHtml());

        Config::modify()->set(ContentNarrower::class, 'content_selectors', ['main', '[role=main]', 'body']);
        $content = ContentNarrower::singleton()->narrow($html);
        $this->assertSame('main', $content->getSource());
        $this->assertSame('<p>Main</p>', $content->getHtml());
    }

    public function testAnXPathContentSelectorIsReportedAsConfigured(): void
    {
        Config::modify()->set(ContentNarrower::class, 'content_selectors', ['//div[@class="page"]', 'body']);

        $content = ContentNarrower::singleton()->narrow('<body><div class="page"><p>X</p></div></body>');

        $this->assertSame('//div[@class="page"]', $content->getSource());
        $this->assertSame('<p>X</p>', $content->getHtml());
    }

    public function testNoContentSelectorMatches(): void
    {
        # Without 'body' as the last resort a page can have no content area at all
        Config::modify()->set(ContentNarrower::class, 'content_selectors', ['main']);

        $content = ContentNarrower::singleton()->narrow('<body><p>No main</p></body>');

        $this->assertSame('none', $content->getSource());
        $this->assertNull($content->getRoot());
        $this->assertSame('', $content->getHtml());
    }

    public function testAnUnsupportedContentSelectorIsLoggedAndSkipped(): void
    {
        $handler = new TestHandler();
        Injector::inst()->registerService(new Logger('test', [$handler]), LoggerInterface::class);
        Config::modify()->set(ContentNarrower::class, 'content_selectors', ['main > p', '//p[', 'main', 'body']);

        $content = ContentNarrower::singleton()->narrow('<body><main><p>Keep</p></main></body>');

        $this->assertSame('main', $content->getSource());
        $this->assertTrue($handler->hasErrorThatContains("content_selectors entry 'main > p'"));
        $this->assertTrue($handler->hasErrorThatContains("content_selectors entry '//p['"));
    }

    public function testIgnoreSelectorsApplyToTheChosenContainer(): void
    {
        # Removed before the container is chosen: an ignored <main> is not the content, and nothing ignored is
        # left inside the one that is
        ContentNarrower::config()->merge('ignore_selectors', ['main.skip', '.share']);

        $content = ContentNarrower::singleton()->narrow(
            '<body><main class="skip">Old</main><div role="main"><p>Keep</p><div class="share">Share</div></div></body>'
        );

        $this->assertSame('[role=main]', $content->getSource());
        $this->assertSame('<p>Keep</p>', $content->getHtml());
    }

    public function testThePageTypeHookChangesTheSelectors(): void
    {
        ContentNarrower::add_extension(ContentSelectorsTestExtension::class);
        ContentSelectorsTestExtension::$pages = [];
        $html = '<body><header><p>Lede</p></header><main><p>Main</p></main></body>';
        $page = RenderTestPage::create();
        $other = SiteTree::create();
        try {
            $narrower = ContentNarrower::create();

            $content = $narrower->narrow($html, $page);
            $this->assertSame('header', $content->getSource(), 'this page type reads its header first');
            $this->assertSame('<p>Lede</p>', $content->getHtml());

            $this->assertSame('main:not([hidden])', $narrower->narrow($html, $other)->getSource(), 'other page types');
            $this->assertSame('main:not([hidden])', $narrower->narrow($html)->getSource(), 'no page');
            $this->assertSame([$page, $other, null], ContentSelectorsTestExtension::$pages);

            # The hook changes this call's list only, not the config
            $this->assertSame(
                ['main:not([hidden])', '[role=main]', 'body'],
                ContentNarrower::config()->get('content_selectors')
            );
        } finally {
            ContentNarrower::remove_extension(ContentSelectorsTestExtension::class);
        }
    }

    public function testNotInSelectorTranslation(): void
    {
        $narrower = ContentNarrower::singleton();

        $this->assertSame('//main[not(@hidden)]', $narrower->selectorToXPath('main:not([hidden])'));
        $this->assertSame("//*[@role='main']", $narrower->selectorToXPath('[role=main]'));
        $this->assertSame(
            "//div[not(contains(concat(' ', normalize-space(@class), ' '), ' a '))]",
            $narrower->selectorToXPath('div:not(.a)')
        );
        $this->assertSame(
            "//section[@id='x' and not(@hidden) and not(@data-y='z')]",
            $narrower->selectorToXPath('section#x:not([hidden]):not([data-y=z])')
        );
        $this->assertSame('//*[not(self::aside)]', $narrower->selectorToXPath(':not(aside)'));
        $this->assertSame(
            "//p[not(self::p and contains(concat(' ', normalize-space(@class), ' '), ' a ') and @hidden)]",
            $narrower->selectorToXPath('p:not(p.a[hidden])'),
            'a compound inside :not() must match as a whole'
        );
        $this->assertNull($narrower->selectorToXPath('main:not(:hover)'), 'only simple selectors inside :not()');
        $this->assertNull($narrower->selectorToXPath('main:not(.a .b)'), 'no combinators inside :not()');
        $this->assertNull($narrower->selectorToXPath('main:not()'));
        $this->assertNull($narrower->selectorToXPath('main:not([hidden])x'));
    }

    public function testNotInAnIgnoreSelector(): void
    {
        ContentNarrower::config()->merge('ignore_selectors', ['p:not(.keep)']);

        $content = ContentNarrower::singleton()->narrow('<main><p class="keep">A</p><p>B</p><div>C</div></main>');

        $this->assertSame('<p class="keep">A</p><div>C</div>', $content->getHtml());
    }
}
