<?php

namespace Restruct\Silverstripe\RenderedContentExtractor;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use ReflectionException;
use ReflectionProperty;
use SilverStripe\CMS\Controllers\ContentController;
use SilverStripe\CMS\Controllers\ModelAsController;
use SilverStripe\CMS\Controllers\RootURLController;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\ContentNegotiator;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse_Exception;
use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\i18n\i18n;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;
use SilverStripe\View\Requirements;
use SilverStripe\View\Requirements_Backend;
use SilverStripe\View\SSViewer;
use Throwable;

/**
 * Renders a page in-process, through its own controller and templates, in a given stage and as a given member,
 * without an HTTP round trip (so it works for drafts, behind basic auth, on non-public environments, and needs no
 * SSRF guard) and without leaving a trace in the request it runs inside.
 *
 * Global state a front-end render reads or writes, and what isolated() does with it (each is saved, reset for the
 * render, and restored afterwards, also when the page throws):
 * - Versioned reading mode: set to the requested stage (withVersionedMode() restores it).
 * - Versioned DEFAULT reading mode: withVersionedMode() does NOT restore it. Set to the stage being rendered, as
 *   the CMS does for its preview, so links in a draft render carry no ?stage=Stage.
 * - SSViewer themes: AdminController::init() swaps in admin_themes; without a reset the page renders with the
 *   admin theme's templates (framework's bare Page.ss). Reset to the configured front-end themes.
 * - SSViewer hash-link rewriting: AdminController::init() turns it off; reset to config, as on the front end.
 * - ContentNegotiator: AdminController::init() turns it off; reset to config.
 * - i18n locale: AdminController::init() sets the editor's CMS locale; reset to i18n.default_locale, so <%t %>
 *   strings come out in the site's language.
 * - Requirements backend: a fresh one, so the page's CSS/JS ends up in its own HTML and not in the CMS response,
 *   and the CMS's requirements do not end up in the page.
 * - HTTPCacheControlMiddleware: an Injector singleton page code changes (publicCache, disableCache); a fresh one
 *   for the render.
 * - Director current page: ContentController::handleRequest() sets it and then NULLS it rather than restoring it.
 * - Controller stack: a ContentController is pushed (page code commonly assumes Controller::curr()), and
 *   anything left above the caller's controller is popped (ContentController pops itself only on an
 *   HTTPResponse_Exception, not on other exceptions).
 * - Injector HTTPRequest service and the session: the render request, with a fresh empty Session, so the
 *   CMS session is neither read nor written. It takes the scheme and Host header of the request it runs inside
 *   (or, outside any request, the scheme of SS_BASE_URL), so absolute URLs match the live site's.
 * - Current member: Member::actAs(), null for an anonymous visitor.
 * - $_SERVER['REQUEST_URI']: the page's URL while its controller runs; SS5 rewrites '#anchor' links from it.
 * - SS5's SSViewer::$topLevel: the template engine's stack, left unbalanced by a template that throws.
 * - RootURLController::$is_at_root, for the homepage only: true while it renders, as when RootURLController
 *   handles a request for '/'. Without it ContentController::init() answers the homepage with a 301 to the root.
 *
 * Not covered: state owned by other modules (a Fluent locale, a subsite), which an extension can save and restore
 * in onBeforeIsolate / onAfterIsolate; <% cached %> partials, which render from the partial cache as on the front
 * end.
 *
 * Side effects: the page's controller (init() and the action) and its templates run for real, as the member
 * passed in. Code that counts views, sends mail, calls outside services or writes records does so for a render
 * too, unless it checks isRendering().
 *
 * Callers authorise: this renders whatever it is asked to. The page's own access checks still run (a draft-only
 * page rendered for an anonymous visitor is refused by ContentController::init()), but a caller that hands out
 * the HTML must decide who may see it.
 *
 * Extension hooks: onBeforeIsolate(string $stage, ?Member $member), onAfterIsolate(string $stage, ?Member $member),
 * updateRenderResult(RenderResult &$result).
 */
class PageRenderer
{
    use Injectable;
    use Configurable;
    use Extensible;

    /**
     * How many renders (or isolated() calls) are running: they can nest.
     */
    private static int $depth = 0;

    /**
     * Whether code is running inside a render or isolated(): true for the page's controller, its init() and
     * templates. A render runs the page's own code as the member passed in (the CMS editor, for a draft), so
     * page code with side effects (view counters, mail, calls to outside services, writes) can check this and
     * skip them for a render that is not a real visit.
     */
    public static function isRendering(): bool
    {
        return static::$depth > 0;
    }

    /**
     * Render the page and return the response as its controller produced it.
     *
     * @param string $stage Versioned::LIVE (what visitors see) or Versioned::DRAFT
     * @param Member|null $member Who to render as; null for an anonymous visitor ("as a search engine sees it")
     * @param string $action A controller action (and further URL segments, 'detail/5'); '' for the index
     * @param array<string, mixed> $vars GET variables of the render request
     */
    public function render(
        SiteTree $page,
        string $stage = Versioned::LIVE,
        ?Member $member = null,
        string $action = '',
        array $vars = []
    ): RenderResult {
        $this->assertStage($stage);
        try {
            $result = $this->isolated($stage, $member, function () use ($page, $stage, $action, $vars) {
                # Re-read in the chosen stage: the caller may hold a live, stale or other-stage copy
                $record = Versioned::get_by_stage(SiteTree::class, $stage)->byID($page->ID);
                if (!$record) {
                    return new RenderResult(404, [], '', $page, $stage, sprintf(
                        'Page #%d does not exist in stage %s',
                        $page->ID,
                        $stage
                    ));
                }
                return $this->handle($record, $stage, $action, $vars);
            });
        } catch (Throwable $e) {
            # State is already restored here (isolated()'s finally ran)
            Injector::inst()->get(LoggerInterface::class)->warning(sprintf(
                '[rendered-content-extractor] Rendering page #%d (%s) failed: %s: %s',
                $page->ID,
                $stage,
                get_class($e),
                $e->getMessage()
            ), ['exception' => $e]);
            $result = new RenderResult(500, [], '', $page, $stage, $e->getMessage());
        }
        $this->extend('updateRenderResult', $result);
        return $result;
    }

    /**
     * Run $fn under the conditions render() uses (front-end themes, the given stage and member, a fresh session,
     * Requirements backend and cache control, a ContentController on the stack) and put everything back afterwards.
     * For callers that render in their own way, e.g. through a different template, but need the same isolation.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function isolated(string $stage, ?Member $member, callable $fn): mixed
    {
        $this->assertStage($stage);
        $injector = Injector::inst();

        # --- Save ---
        $themes = $this->readStatic(SSViewer::class, 'current_themes', SSViewer::get_themes());
        $rewriteHashLinks = $this->readStatic(
            SSViewer::class,
            'current_rewrite_hash_links',
            SSViewer::getRewriteHashLinksDefault()
        );
        $negotiator = $this->readStatic(ContentNegotiator::class, 'current_enabled', ContentNegotiator::getEnabled());
        $locale = i18n::get_locale();
        # SS5 only: the template engine's stack of top-level items, which a render that throws leaves unbalanced
        $topLevel = $this->readStatic(SSViewer::class, 'topLevel', null);
        $backend = Requirements::backend();
        $defaultReadingMode = Versioned::get_default_reading_mode();
        # Raw: get_current_page() falls back to Controller::curr(), and restoring that would pin the controller
        $currentPage = $this->readStatic(Director::class, 'current_page', null);
        $cache = HTTPCacheControlMiddleware::singleton();
        $hadRequest = $injector->has(HTTPRequest::class);
        $request = $hadRequest ? $injector->get(HTTPRequest::class) : null;
        $top = $this->currentController();

        static::$depth++;
        try {
            # --- Reset to what a front-end request starts with ---
            # The configured front-end themes, explicitly: an empty list means "config" on SS6 but "the defaults"
            # on SS5. null = the configured default for the two after it
            SSViewer::set_themes((array) SSViewer::config()->uninherited('themes'));
            SSViewer::setRewriteHashLinksDefault(null);
            ContentNegotiator::setEnabled(null);
            i18n::set_locale(i18n::config()->uninherited('default_locale'));
            Requirements::set_backend(Requirements_Backend::create());
            Director::set_current_page(null);
            $injector->registerService(HTTPCacheControlMiddleware::create(), HTTPCacheControlMiddleware::class);

            $renderRequest = $this->newRequest('');
            $injector->registerService($renderRequest, HTTPRequest::class);
            # A bare front-end controller, for page code that assumes Controller::curr() (Link() implementations
            # reading the current request); the page's own controller goes on top of it in render()
            $controller = ContentController::create();
            $controller->setRequest($renderRequest);
            $controller->pushCurrent();

            return Versioned::withVersionedMode(function () use ($stage, $member, $fn) {
                Versioned::set_stage($stage);
                Versioned::set_default_reading_mode(Versioned::get_reading_mode());
                return Member::actAs($member, function () use ($stage, $member, $fn) {
                    $this->extend('onBeforeIsolate', $stage, $member);
                    try {
                        return $fn();
                    } finally {
                        $this->extend('onAfterIsolate', $stage, $member);
                    }
                });
            });
        } finally {
            static::$depth--;
            # --- Restore, in reverse ---
            # Pop whatever is above the caller's controller: our ContentController, and a page controller that
            # threw before popping itself
            while (($current = $this->currentController()) !== null && $current !== $top) {
                $current->popCurrent();
            }
            if ($hadRequest) {
                $injector->registerService($request, HTTPRequest::class);
            } else {
                $injector->unregisterNamedObject(HTTPRequest::class);
            }
            $injector->registerService($cache, HTTPCacheControlMiddleware::class);
            Director::set_current_page($currentPage);
            Versioned::set_default_reading_mode($defaultReadingMode);
            Requirements::set_backend($backend);
            i18n::set_locale($locale);
            ContentNegotiator::setEnabled($negotiator);
            SSViewer::setRewriteHashLinksDefault($rewriteHashLinks);
            # As read: SS5 keeps null for "not set", SS6 an empty array
            SSViewer::set_themes($themes);
            if ($topLevel !== null) {
                $this->writeStatic(SSViewer::class, 'topLevel', $topLevel);
            }
        }
    }

    /**
     * Hand a request for the page's URL (plus action) to the page's own controller, as routing would after
     * ModelAsController matched the page: the page's segments are already shifted off, the action remains.
     */
    protected function handle(SiteTree $record, string $stage, string $action, array $vars): RenderResult
    {
        $action = trim($action, '/');
        $path = trim((string) parse_url((string) $record->RelativeLink($action !== '' ? $action : null), PHP_URL_PATH), '/');
        $request = $this->newRequest($path, $vars);
        # The page's own segments (a locale prefix or parents included) are consumed; the action is left to match
        $pageSegments = ($path === '' ? 0 : count(explode('/', $path))) - ($action === '' ? 0 : count(explode('/', $action)));
        if ($pageSegments > 0) {
            $request->shift($pageSegments);
        }
        Injector::inst()->registerService($request, HTTPRequest::class);

        # Templates read it: SS5 rewrites '#anchor' links from REQUEST_URI alone, SS6 when rewriting for PHP output
        $hadRequestUri = array_key_exists('REQUEST_URI', $_SERVER);
        $requestUri = $_SERVER['REQUEST_URI'] ?? null;
        $_SERVER['REQUEST_URI'] = Director::baseURL() . $path . ($vars ? '?' . http_build_query($vars) : '');

        $controller = ModelAsController::controller_for($record);
        # The homepage, reached via ModelAsController and not RootURLController, would be redirected to the root
        $atRoot = $this->enterRootFor($record);
        try {
            $response = $controller->handleRequest($request);
        } catch (HTTPResponse_Exception $e) {
            # httpError() and permission failures in init() arrive this way
            $response = $e->getResponse();
        } finally {
            if ($hadRequestUri) {
                $_SERVER['REQUEST_URI'] = $requestUri;
            } else {
                unset($_SERVER['REQUEST_URI']);
            }
            if ($atRoot !== null) {
                $this->writeStatic(RootURLController::class, 'is_at_root', $atRoot);
            }
        }
        return new RenderResult(
            $response->getStatusCode(),
            $response->getHeaders(),
            (string) $response->getBody(),
            $record,
            $stage
        );
    }

    /**
     * For the homepage: mark the request as one at the site root, as RootURLController::handleRequest() does for
     * '/', and return the previous value of the flag for the caller to put back. ContentController::init()
     * otherwise sees should_be_on_root() and answers with a 301 to the base URL. Null (nothing changed) for any
     * other page, or when the flag is not there to set.
     */
    private function enterRootFor(SiteTree $record): ?bool
    {
        if (!class_exists(RootURLController::class) || !RootURLController::should_be_on_root($record)) {
            return null;
        }
        $previous = $this->readStatic(RootURLController::class, 'is_at_root', null);
        if ($previous === null) {
            # Renamed or removed in a later CMS version: leave it alone rather than guess
            return null;
        }
        $this->writeStatic(RootURLController::class, 'is_at_root', true);
        return (bool) $previous;
    }

    /**
     * A GET request with a fresh session, so nothing of the session of the request we run inside is read or written.
     *
     * It carries the scheme and Host header of the request it runs inside, so absolute URLs in the render come out
     * as the live site would output them. Director::is_https() and Director::host() ask the current request before
     * the base URL, and a bare HTTPRequest says http and has no Host. Outside any request (a CLI task, a queued
     * job) the scheme is the one Director::is_https() derives without a request: SS_BASE_URL (default_base_url).
     * alternate_base_url, when set, overrides both in Director either way.
     */
    protected function newRequest(string $url, array $vars = []): HTTPRequest
    {
        # Read before anything is registered: inside isolated() this is the render request, which already carries
        # what it took from the outer request, so nested renders keep it too
        $current = Injector::inst()->has(HTTPRequest::class) ? Injector::inst()->get(HTTPRequest::class) : null;
        $https = Director::is_https($current);

        $request = new HTTPRequest('GET', $url, $vars);
        $request->setSession(new Session([]));
        $request->setScheme($https ? 'https' : 'http');
        # The Host header as the web server or TrustedProxyMiddleware (X-Forwarded-Host) put it on the request;
        # without one Director::host() falls back to HTTP_HOST and the base URL, as it would anyway
        $host = $current?->getHeader('Host');
        if ($host) {
            $request->addHeader('Host', $host);
        }
        return $request;
    }

    /**
     * The current controller, or null when the stack is empty. SS5's Controller::curr() warns on an empty stack
     * (has_curr() tells first); SS6 removed has_curr() and returns null.
     */
    private function currentController(): ?Controller
    {
        if (method_exists(Controller::class, 'has_curr') && !Controller::has_curr()) {
            return null;
        }
        return Controller::curr();
    }

    private function assertStage(string $stage): void
    {
        if ($stage !== Versioned::DRAFT && $stage !== Versioned::LIVE) {
            throw new InvalidArgumentException(sprintf(
                "Stage must be Versioned::DRAFT ('%s') or Versioned::LIVE ('%s'), got '%s'",
                Versioned::DRAFT,
                Versioned::LIVE,
                $stage
            ));
        }
    }

    /**
     * The raw value of a protected static. The public getters resolve "not set" to the config default, and
     * restoring that resolved value would pin it: a later config change (or a test's) would no longer apply.
     * Falls back to the getter's value if the property is ever renamed.
     */
    private function readStatic(string $class, string $property, mixed $fallback): mixed
    {
        try {
            return (new ReflectionProperty($class, $property))->getValue();
        } catch (ReflectionException) {
            return $fallback;
        }
    }

    /**
     * Put back a protected static that has no setter. Only called for a property readStatic() found.
     */
    private function writeStatic(string $class, string $property, mixed $value): void
    {
        (new ReflectionProperty($class, $property))->setValue(null, $value);
    }
}
