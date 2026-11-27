<?php

namespace Restruct\Silverstripe\RenderedContentExtractor\Tests;

use DNADesign\Elemental\Extensions\ElementalPageExtension;
use DNADesign\Elemental\Models\ElementContent;
use InvalidArgumentException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Restruct\Silverstripe\RenderedContentExtractor\ContentNarrower;
use Restruct\Silverstripe\RenderedContentExtractor\NarrowedContent;
use Restruct\Silverstripe\RenderedContentExtractor\PageRenderer;
use Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures\BrokenTemplatePage;
use Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures\ContentSelectorsTestExtension;
use Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures\RenderTestPage;
use Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures\RenderTestPageController;
use Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures\ThrowingTestPage;
use SilverStripe\Admin\LeftAndMain;
use SilverStripe\CMS\Controllers\ContentController;
use SilverStripe\CMS\Controllers\RootURLController;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\ContentNegotiator;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;
use SilverStripe\Control\Session;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;
use SilverStripe\View\Requirements;
use SilverStripe\View\SSViewer;

/**
 * In-process rendering of a page through its own controller and templates: draft against live (with an Elemental
 * block), the global state a CMS request leaves behind and gets back, headers, who the page is rendered as, and a
 * page that throws.
 */
class PageRendererTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        RenderTestPage::class,
        ThrowingTestPage::class,
        BrokenTemplatePage::class,
    ];

    protected static $required_extensions = [
        RenderTestPage::class => [ElementalPageExtension::class],
    ];

    /**
     * The test theme (module-relative), then the module defaults; what a front-end request would use.
     *
     * The theme folder name is kept short on purpose: SS caches a compiled template in a file named after the
     * template's path, which is absolute when the module sits outside the project (a symlinked path repository,
     * as in CI), and that file name must stay under the 255 characters a filesystem allows.
     */
    private const FRONT_THEMES = ['restruct/silverstripe-rendered-content-extractor:/tests/themes/fixtures', '$default'];

    private ?LeftAndMain $cms = null;

    protected function setUp(): void
    {
        parent::setUp();
        SSViewer::config()->set('themes', self::FRONT_THEMES);
        RenderTestPageController::$observed = [];
    }

    protected function tearDown(): void
    {
        $this->cms?->popCurrent();
        $this->cms = null;
        parent::tearDown();
    }

    public function testDraftAndLiveWithAnElementalBlock(): void
    {
        [$page] = $this->publishedPageWithDraftChanges();
        $this->assertTrue($page->isModifiedOnDraft(), 'fixture: the page has unpublished changes');
        $editor = $this->logInWithPermission('ADMIN');

        $renderer = PageRenderer::singleton();
        $draft = $renderer->render($page, Versioned::DRAFT, Security::getCurrentUser());
        $live = $renderer->render($page, Versioned::LIVE);

        $this->assertSame(200, $draft->getStatusCode(), (string) $draft->getError());
        $this->assertSame(Versioned::DRAFT, $draft->getStage());
        $this->assertStringContainsString('DRAFTONLY', $draft->getHtml(), 'the draft version of the block');
        $this->assertStringNotContainsString('LIVETEXT', $draft->getHtml());
        $this->assertStringContainsString('Render page DRAFT', $draft->getHtml(), 'the draft page title');
        $this->assertStringContainsString('Heading in block A', $draft->getHtml());
        $this->assertStringContainsString('href="/about-us/"', $draft->getHtml(), 'the second block');
        $this->assertStringContainsString('element', $draft->getHtml(), 'Elemental holder markup');
        $this->assertSame('Render page DRAFT', $draft->getPage()->Title, 'the record as read in the draft stage');

        $this->assertSame(200, $live->getStatusCode(), (string) $live->getError());
        $this->assertSame(Versioned::LIVE, $live->getStage());
        $this->assertStringContainsString('LIVETEXT', $live->getHtml());
        $this->assertStringNotContainsString('DRAFTONLY', $live->getHtml());
        $this->assertStringNotContainsString('Render page DRAFT', $live->getHtml());
        $this->assertSame('Render page', $live->getPage()->Title, 'the record as read in the live stage');
        $this->assertSame($editor, Security::getCurrentUser()?->ID, 'the logged-in user is back');
    }

    public function testStateIsRestoredAfterRenderingInsideACmsRequest(): void
    {
        [$page] = $this->publishedPageWithDraftChanges();
        $other = RenderTestPage::create(['Title' => 'Page open in the CMS', 'URLSegment' => 'other']);
        $other->write();
        $this->logInWithPermission('ADMIN');
        $member = Security::getCurrentUser();

        $state = $this->simulateCmsRequest($other);
        $result = PageRenderer::singleton()->render($page, Versioned::DRAFT, $member);
        $this->assertSame(200, $result->getStatusCode(), (string) $result->getError());

        # --- What the page saw while rendering: front-end conditions ---
        $seen = RenderTestPageController::$observed;
        $this->assertSame(self::FRONT_THEMES, $seen['themes'], 'front-end themes, not admin_themes');
        $this->assertTrue($seen['rewriteHashLinks'], 'hash links rewritten as on the front end (the CMS turns it off)');
        $this->assertStringContainsString('href="/render-page#section"', $result->getHtml());
        $this->assertSame('en_US', $seen['locale'], "the site's default locale, not the editor's CMS locale");
        $this->assertSame(Versioned::DRAFT, $seen['stage']);
        $this->assertSame(Versioned::get_reading_mode(), 'Stage.' . Versioned::DRAFT, 'sanity: CMS is in draft too');
        $this->assertSame('Stage.' . Versioned::DRAFT, $seen['defaultReadingMode'], 'draft links carry no ?stage=');
        $this->assertSame($page->ID, $seen['currentPageID']);
        $this->assertSame(RenderTestPageController::class, $seen['controller']);
        $this->assertSame($member->ID, $seen['memberID']);
        $this->assertSame([], $seen['sessionKeys'], 'a fresh session: nothing of the CMS session is readable');
        $this->assertTrue($seen['injectedRequestIsOurs'], 'Injector HTTPRequest is the render request');
        $this->assertSame('render-page', $seen['url'], "the page's own URL");
        $this->assertNotSame($state['cache'], $seen['cache'], 'a fresh cache-control middleware');
        $this->assertStringContainsString('front-marker.css', $result->getHtml(), "the page's requirements are in its HTML");
        $this->assertStringNotContainsString('cms-marker.css', $result->getHtml(), "the CMS's requirements are not");

        # --- What the CMS request has afterwards: its own state, untouched ---
        $this->assertCmsStateRestored($state, $member);
    }

    public function testResponseHeadersAreCaptured(): void
    {
        [$page] = $this->publishedPageWithDraftChanges();

        $result = PageRenderer::singleton()->render($page);

        $this->assertSame('noindex, nofollow', $result->getHeader('X-Robots-Tag'));
        $this->assertSame('noindex, nofollow', $result->getHeader('x-robots-tag'), 'header names are case-insensitive');
        $this->assertStringContainsString('rel="alternate"', (string) $result->getHeader('Link'));
        $this->assertNull($result->getHeader('X-Not-Set'));
        $this->assertArrayHasKey('x-robots-tag', array_change_key_case($result->getHeaders()));
    }

    public function testAnonymousVersusMember(): void
    {
        [$page] = $this->publishedPageWithDraftChanges();
        $draftOnly = RenderTestPage::create(['Title' => 'Never published', 'URLSegment' => 'never-published']);
        $draftOnly->write();
        $editor = $this->logInWithPermission('ADMIN');
        $member = Security::getCurrentUser();
        $renderer = PageRenderer::singleton();

        # Anonymous, live: what a search engine sees; the CMS metas are not there
        $anonymous = $renderer->render($page, Versioned::LIVE, null);
        $this->assertSame(200, $anonymous->getStatusCode());
        $this->assertNull(RenderTestPageController::$observed['memberID'], 'rendered as nobody, though an editor is logged in');
        $this->assertStringNotContainsString('x-page-id', $anonymous->getHtml());

        # As the editor, draft: the CMS adds its x-* metas, which HtmlHead leaves out of lists
        $asEditor = $renderer->render($page, Versioned::DRAFT, $member);
        $this->assertSame($member->ID, RenderTestPageController::$observed['memberID']);
        $this->assertStringContainsString('x-page-id', $asEditor->getHtml());
        $this->assertSame((string) $page->ID, $asEditor->head()->meta('x-page-id'));
        $this->assertNotContains('x-page-id', array_column($asEditor->head()->metas(), 'key'));

        # A draft-only page is not shown to an anonymous visitor: the page's own access check refuses it
        $refused = $renderer->render($draftOnly, Versioned::DRAFT, null);
        $this->assertNotSame(200, $refused->getStatusCode());
        $this->assertStringNotContainsString('Never published', $refused->getHtml());
        $this->assertSame(200, $renderer->render($draftOnly, Versioned::DRAFT, $member)->getStatusCode());

        $this->assertSame($editor, Security::getCurrentUser()?->ID, 'the logged-in user is back');
    }

    public function testAnExceptionInThePageBecomesA500Result(): void
    {
        $handler = new TestHandler();
        Injector::inst()->registerService(new Logger('test', [$handler]), LoggerInterface::class);
        $page = ThrowingTestPage::create(['Title' => 'Broken', 'URLSegment' => 'broken']);
        $page->write();
        $page->publishSingle();
        $this->logInWithPermission('ADMIN');
        $member = Security::getCurrentUser();
        $state = $this->simulateCmsRequest($page);

        $result = PageRenderer::singleton()->render($page, Versioned::LIVE);

        $this->assertSame(500, $result->getStatusCode());
        $this->assertFalse($result->isSuccessful());
        $this->assertStringContainsString('Broken page', (string) $result->getError());
        $this->assertSame('', $result->getHtml());
        $this->assertTrue($handler->hasWarningThatContains('Broken page'), 'logged as a warning');
        # The controller pushed itself and never popped (ContentController pops only on HTTPResponse_Exception)
        $this->assertCmsStateRestored($state, $member);
    }

    public function testAnExceptionHalfWayThroughTheTemplate(): void
    {
        Injector::inst()->registerService(new Logger('test', [new TestHandler()]), LoggerInterface::class);
        $page = BrokenTemplatePage::create(['Title' => 'Broken template', 'URLSegment' => 'broken-template']);
        $page->write();
        $page->publishSingle();
        $this->logInWithPermission('ADMIN');
        $member = Security::getCurrentUser();
        $state = $this->simulateCmsRequest(null);
        # SS5's template engine keeps a static stack of top-level items, pushed and popped around each render
        $topLevel = property_exists(SSViewer::class, 'topLevel')
            ? (new ReflectionProperty(SSViewer::class, 'topLevel'))->getValue()
            : null;

        $result = PageRenderer::singleton()->render($page, Versioned::LIVE);

        $this->assertSame(500, $result->getStatusCode());
        $this->assertStringContainsString('Broken template', (string) $result->getError());
        if ($topLevel !== null) {
            $this->assertSame(
                $topLevel,
                (new ReflectionProperty(SSViewer::class, 'topLevel'))->getValue(),
                'the template stack is balanced again'
            );
        }
        $this->assertCmsStateRestored($state, $member);
    }

    public function testActionAndRequestVars(): void
    {
        [$page] = $this->publishedPageWithDraftChanges();

        $result = PageRenderer::singleton()->render($page, Versioned::LIVE, null, 'detail', ['q' => 'term']);

        $this->assertSame(200, $result->getStatusCode(), (string) $result->getError());
        $this->assertStringContainsString('DETAIL term', $result->getHtml());
        $this->assertSame('render-page/detail', RenderTestPageController::$observed['url']);

        $missing = PageRenderer::singleton()->render($page, Versioned::LIVE, null, 'no-such-action');
        $this->assertSame(404, $missing->getStatusCode());
    }

    public function testAPageThatIsNotInTheStage(): void
    {
        $page = RenderTestPage::create(['Title' => 'Draft only', 'URLSegment' => 'draft-only']);
        $page->write();

        $result = PageRenderer::singleton()->render($page, Versioned::LIVE);

        $this->assertSame(404, $result->getStatusCode());
        $this->assertSame($page, $result->getPage(), 'the page as passed in, since there is none in the stage');
        $this->assertSame(Versioned::LIVE, $result->getStage());
    }

    public function testOutsideAnyRequestAsInACliTaskOrQueuedJob(): void
    {
        [$page] = $this->publishedPageWithDraftChanges();
        # The test bootstrap pushes a base controller; a CLI task or queued job has none, so take it off for this test
        $base = Controller::curr();
        $base?->popCurrent();
        try {
            $this->assertNull($this->currentController(), 'fixture: no controller, as in a CLI task');
            $hadRequest = Injector::inst()->has(HTTPRequest::class);
            $currentPage = $this->rawCurrentPage();

            $result = PageRenderer::singleton()->render($page);

            $this->assertSame(200, $result->getStatusCode(), (string) $result->getError());
            $this->assertStringContainsString('LIVETEXT', $result->getHtml());
            $this->assertNull($this->currentController(), 'nothing left on the controller stack');
            $this->assertSame($hadRequest, Injector::inst()->has(HTTPRequest::class), 'no request service left behind');
            $this->assertSame($currentPage, $this->rawCurrentPage(), 'Director current page as it was');
        } finally {
            $base?->pushCurrent();
        }
    }

    public function testAnUnknownStageIsRefused(): void
    {
        [$page] = $this->publishedPageWithDraftChanges();

        $this->expectException(InvalidArgumentException::class);
        PageRenderer::singleton()->render($page, 'Preview');
    }

    public function testResultNarrowsAndReadsTheHead(): void
    {
        [$page] = $this->publishedPageWithDraftChanges();

        $result = PageRenderer::singleton()->render($page);

        $content = $result->content();
        $this->assertSame(NarrowedContent::SOURCE_MAIN, $content->getSource());
        $this->assertStringContainsString('LIVETEXT', $content->getHtml());
        $this->assertStringNotContainsString('Site menu', $content->getHtml());
        $this->assertStringNotContainsString('Share bar', $content->getHtml(), 'data-content-ignore dropped');
        $this->assertSame('Render page | Render test', $result->head()->title());
        $this->assertSame($page->AbsoluteLink(), $result->head()->link('canonical'));
        $this->assertSame('WebPage', $result->head()->jsonLd()[0]['@type'] ?? null);
    }

    public function testIsRenderingIsTrueOnlyWhileRendering(): void
    {
        $renderer = PageRenderer::singleton();
        $this->assertFalse(PageRenderer::isRendering(), 'not outside a render');
        $this->assertTrue($renderer->isolated(Versioned::LIVE, null, fn () => PageRenderer::isRendering()));
        # Nested: still true inside, false only once the outer one is done
        $nested = $renderer->isolated(Versioned::LIVE, null, function () use ($renderer) {
            $inner = $renderer->isolated(Versioned::LIVE, null, fn () => PageRenderer::isRendering());
            return [$inner, PageRenderer::isRendering()];
        });
        $this->assertSame([true, true], $nested);
        $this->assertFalse(PageRenderer::isRendering());

        try {
            $renderer->isolated(Versioned::LIVE, null, function () {
                throw new \RuntimeException('page code failed');
            });
        } catch (\RuntimeException) {
        }
        $this->assertFalse(PageRenderer::isRendering(), 'reset after an exception too');
    }

    public function testIsolatedRunsCodeUnderTheSameConditions(): void
    {
        $this->logInWithPermission('ADMIN');
        $member = Security::getCurrentUser();
        $state = $this->simulateCmsRequest(null);

        $seen = PageRenderer::singleton()->isolated(Versioned::LIVE, null, function () {
            return [
                'stage' => Versioned::get_stage(),
                'member' => Security::getCurrentUser(),
                'controller' => Controller::curr(),
                'themes' => SSViewer::get_themes(),
                'session' => Controller::curr()?->getRequest()->getSession()->getAll(),
            ];
        });

        $this->assertSame(Versioned::LIVE, $seen['stage']);
        $this->assertNull($seen['member']);
        $this->assertInstanceOf(ContentController::class, $seen['controller'], 'page code may assume a controller');
        $this->assertNotSame($this->cms, $seen['controller']);
        $this->assertSame(self::FRONT_THEMES, $seen['themes']);
        $this->assertSame([], $seen['session']);
        $this->assertCmsStateRestored($state, $member);
    }

    public function testContentPassesItsPageToTheSelectorHook(): void
    {
        [$page] = $this->publishedPageWithDraftChanges();
        ContentNarrower::add_extension(ContentSelectorsTestExtension::class);
        ContentSelectorsTestExtension::$pages = [];
        try {
            $result = PageRenderer::singleton()->render($page);
            $content = $result->content();

            # The fixture extension reads a RenderTestPage's <header> first
            $this->assertSame('header', $content->getSource());
            $this->assertStringContainsString('Site menu', $content->getHtml());
            $this->assertCount(1, ContentSelectorsTestExtension::$pages);
            $this->assertSame($result->getPage(), ContentSelectorsTestExtension::$pages[0], 'the page as read in that stage');
        } finally {
            ContentNarrower::remove_extension(ContentSelectorsTestExtension::class);
        }
    }

    public function testTheHomepageRendersAsItselfAndNotAsARedirectToTheRoot(): void
    {
        # ContentController::init() redirects the homepage to '/' unless RootURLController handled the request
        $home = RenderTestPage::create(['Title' => 'Home page', 'URLSegment' => RootURLController::get_homepage_link()]);
        $home->write();
        $home->publishSingle();
        $this->assertFalse($this->isAtRoot(), 'fixture: not inside a request RootURLController handled');

        $result = PageRenderer::singleton()->render($home);

        $this->assertSame(200, $result->getStatusCode(), 'not a 301 to the base URL: ' . $result->getHeader('Location'));
        $this->assertStringContainsString('Home page', $result->getHtml());
        $this->assertTrue(RenderTestPageController::$observed['isAtRoot'], 'rendered as a request at the root');
        $this->assertFalse($this->isAtRoot(), 'put back afterwards');

        # An action on the homepage is never redirected, and still renders
        $detail = PageRenderer::singleton()->render($home, Versioned::LIVE, null, 'detail', ['q' => 'home']);
        $this->assertSame(200, $detail->getStatusCode(), (string) $detail->getError());
        $this->assertStringContainsString('DETAIL home', $detail->getHtml());
        $this->assertFalse($this->isAtRoot());
    }

    public function testTheRootFlagIsRestoredWhenTheHomepageThrows(): void
    {
        Injector::inst()->registerService(new Logger('test', [new TestHandler()]), LoggerInterface::class);
        $home = ThrowingTestPage::create(['Title' => 'Broken home', 'URLSegment' => RootURLController::get_homepage_link()]);
        $home->write();
        $home->publishSingle();

        $result = PageRenderer::singleton()->render($home);

        $this->assertSame(500, $result->getStatusCode(), 'the page threw, it was not redirected');
        $this->assertFalse($this->isAtRoot(), 'put back, also after an exception');
    }

    public function testANonHomePageIsNotTreatedAsTheRoot(): void
    {
        [$page] = $this->publishedPageWithDraftChanges();

        $result = PageRenderer::singleton()->render($page);

        $this->assertSame(200, $result->getStatusCode(), (string) $result->getError());
        $this->assertFalse(RenderTestPageController::$observed['isAtRoot'], 'only the homepage is rendered as the root');
        $this->assertFalse($this->isAtRoot());
    }

    public function testAbsoluteLinksFollowTheSchemeAndHostOfTheRequestTheRenderRunsIn(): void
    {
        [$page] = $this->publishedPageWithDraftChanges();
        # A CMS request over https, its host as TrustedProxyMiddleware or the web server put it on the request
        $request = new HTTPRequest('POST', 'admin/pages/check');
        $request->setSession(new Session([]));
        $request->setScheme('https');
        $request->addHeader('Host', 'www.example.test');
        $hadRequest = Injector::inst()->has(HTTPRequest::class);
        $previous = $hadRequest ? Injector::inst()->get(HTTPRequest::class) : null;
        Injector::inst()->registerService($request, HTTPRequest::class);
        try {
            $result = PageRenderer::singleton()->render($page);
        } finally {
            if ($hadRequest) {
                Injector::inst()->registerService($previous, HTTPRequest::class);
            } else {
                Injector::inst()->unregisterNamedObject(HTTPRequest::class);
            }
        }

        $this->assertSame(200, $result->getStatusCode(), (string) $result->getError());
        $this->assertStringContainsString(
            '<link rel="canonical" href="https://www.example.test/render-page',
            $result->getHtml(),
            'absolute URLs as the live site would output them for this request'
        );
    }

    public function testAbsoluteLinksFollowAnHttpsBaseUrlOutsideAnyRequest(): void
    {
        [$page] = $this->publishedPageWithDraftChanges();
        Director::config()->set('default_base_url', 'https://www.example.test/');
        $hadRequest = Injector::inst()->has(HTTPRequest::class);
        $previous = $hadRequest ? Injector::inst()->get(HTTPRequest::class) : null;
        Injector::inst()->unregisterNamedObject(HTTPRequest::class);
        # Director::host() reads HTTP_HOST before the base URL; a CLI task or queued job has none of its own
        $hadHost = array_key_exists('HTTP_HOST', $_SERVER);
        $host = $_SERVER['HTTP_HOST'] ?? null;
        unset($_SERVER['HTTP_HOST']);
        try {
            $result = PageRenderer::singleton()->render($page);
        } finally {
            if ($hadHost) {
                $_SERVER['HTTP_HOST'] = $host;
            }
            if ($hadRequest) {
                Injector::inst()->registerService($previous, HTTPRequest::class);
            }
        }

        $this->assertSame(200, $result->getStatusCode(), (string) $result->getError());
        $this->assertStringContainsString(
            '<link rel="canonical" href="https://www.example.test/render-page',
            $result->getHtml(),
            'the scheme of the base URL, not the http a bare request defaults to'
        );
    }

    /**
     * RootURLController's protected flag for "this request came in at the site root".
     */
    private function isAtRoot(): bool
    {
        return (new ReflectionProperty(RootURLController::class, 'is_at_root'))->getValue();
    }

    /**
     * A published page with two content blocks, then draft-only changes to one block and the page title.
     *
     * @return array{0: RenderTestPage}
     */
    private function publishedPageWithDraftChanges(): array
    {
        $page = Versioned::withVersionedMode(function () {
            Versioned::set_stage(Versioned::DRAFT);
            $page = RenderTestPage::create(['Title' => 'Render page', 'URLSegment' => 'render-page']);
            $page->write();
            $area = $page->ElementalArea();
            $a = ElementContent::create([
                'Title' => 'Block A',
                'ShowTitle' => true,
                'HTML' => '<h2>Heading in block A</h2><p>LIVETEXT</p>',
            ]);
            $a->ParentID = $area->ID;
            $a->write();
            $b = ElementContent::create(['Title' => 'Block B', 'HTML' => '<p>See <a href="/about-us/">about us</a></p>']);
            $b->ParentID = $area->ID;
            $b->write();
            $page->publishRecursive();

            # Draft-only: a block (a separate record) and the page itself
            $a->HTML = '<h2>Heading in block A</h2><p>DRAFTONLY</p>';
            $a->write();
            $page->Title = 'Render page DRAFT';
            $page->write();
            return $page;
        });
        return [$page];
    }

    /**
     * The global state a CMS request (AdminController::init and LeftAndMain) sets up, as far as a render can
     * disturb it. Returns what to compare against afterwards.
     */
    private function simulateCmsRequest(?SiteTree $currentPage): array
    {
        $request = new HTTPRequest('POST', 'admin/pages/check');
        $session = new Session(['cms-marker' => 'keep-me']);
        $request->setSession($session);
        Injector::inst()->registerService($request, HTTPRequest::class);
        $this->cms = LeftAndMain::create();
        $this->cms->setRequest($request);
        $this->cms->pushCurrent();

        SSViewer::set_themes(LeftAndMain::config()->uninherited('admin_themes'));
        SSViewer::setRewriteHashLinksDefault(false);
        ContentNegotiator::setEnabled(false);
        i18n::set_locale('nl_NL');
        Versioned::set_stage(Versioned::DRAFT);
        Versioned::set_default_reading_mode(Versioned::get_reading_mode());
        Requirements::css('cms-marker.css');
        Director::set_current_page($currentPage);
        $cache = HTTPCacheControlMiddleware::singleton();
        $cache->privateCache(true);

        return [
            'request' => $request,
            'session' => $session,
            'themes' => SSViewer::get_themes(),
            'readingMode' => Versioned::get_reading_mode(),
            'defaultReadingMode' => Versioned::get_default_reading_mode(),
            'currentPage' => $currentPage,
            'cache' => $cache,
            'cacheState' => $cache->getState(),
            'requirements' => Requirements::backend(),
        ];
    }

    /**
     * The current controller or null. On SS5 Controller::curr() warns on an empty stack (has_curr() asks first);
     * SS6 removed has_curr() and returns null.
     */
    private function currentController(): ?Controller
    {
        if (method_exists(Controller::class, 'has_curr') && !Controller::has_curr()) {
            return null;
        }
        return Controller::curr();
    }

    /**
     * Director's own current page. get_current_page() falls back to Controller::curr() when none is set, so it
     * cannot tell "not set" from "set to the controller".
     */
    private function rawCurrentPage(): mixed
    {
        return (new ReflectionProperty(Director::class, 'current_page'))->getValue();
    }

    private function assertCmsStateRestored(array $state, Member $member): void
    {
        $this->assertSame($this->cms, Controller::curr(), 'controller stack balanced');
        $this->assertSame($state['themes'], SSViewer::get_themes(), 'admin themes back');
        $this->assertFalse(SSViewer::getRewriteHashLinksDefault(), 'hash-link rewriting off again');
        $this->assertFalse(ContentNegotiator::getEnabled(), 'content negotiation off again');
        $this->assertSame('nl_NL', i18n::get_locale(), "the editor's locale back");
        $this->assertSame($state['readingMode'], Versioned::get_reading_mode(), 'reading mode back');
        $this->assertSame($state['defaultReadingMode'], Versioned::get_default_reading_mode(), 'default reading mode back');
        $this->assertSame($state['currentPage'], $this->rawCurrentPage(), 'Director current page back');
        $this->assertSame($state['cache'], HTTPCacheControlMiddleware::singleton(), 'cache middleware back');
        $this->assertSame($state['cacheState'], $state['cache']->getState(), 'and its state untouched');
        $this->assertSame($state['request'], Injector::inst()->get(HTTPRequest::class), 'request service back');
        $this->assertSame(['cms-marker' => 'keep-me'], $state['session']->getAll(), 'CMS session untouched');
        $this->assertSame($member->ID, Security::getCurrentUser()?->ID, 'current user back');
        $this->assertSame($state['requirements'], Requirements::backend(), 'Requirements backend back');
        $this->assertSame(['cms-marker.css'], array_keys(Requirements::backend()->getCSS()), 'no front-end requirements leaked in');
    }
}
