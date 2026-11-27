<?php

namespace Restruct\Silverstripe\RenderedContentExtractor\Tests\Fixtures;

use ReflectionProperty;
use SilverStripe\CMS\Controllers\ContentController;
use SilverStripe\CMS\Controllers\RootURLController;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\TestOnly;
use SilverStripe\i18n\i18n;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;
use SilverStripe\View\Requirements;
use SilverStripe\View\SSViewer;

/**
 * Does what front-end page code commonly does to global state (headers, requirements, cache control, the
 * session) and records what it saw while rendering, so a test can check the render ran in front-end
 * conditions and left nothing behind.
 */
class RenderTestPageController extends ContentController implements TestOnly
{
    /**
     * What the last render saw, keyed by aspect.
     */
    public static array $observed = [];

    private static array $allowed_actions = ['detail'];

    protected function init()
    {
        parent::init();
        if ($this->getResponse()->isFinished()) {
            return;
        }

        $request = $this->getRequest();
        $injectedRequest = Injector::inst()->has(HTTPRequest::class) ? Injector::inst()->get(HTTPRequest::class) : null;
        static::$observed = [
            'themes' => SSViewer::get_themes(),
            'rewriteHashLinks' => SSViewer::getRewriteHashLinksDefault(),
            'locale' => i18n::get_locale(),
            'stage' => Versioned::get_stage(),
            'defaultReadingMode' => Versioned::get_default_reading_mode(),
            'currentPageID' => Director::get_current_page()?->ID,
            'controller' => Controller::curr() ? get_class(Controller::curr()) : null,
            'memberID' => Security::getCurrentUser()?->ID,
            'sessionKeys' => array_keys($request->getSession()->getAll()),
            'injectedRequestIsOurs' => $injectedRequest === $request,
            'url' => $request->getURL(),
            'cache' => HTTPCacheControlMiddleware::singleton(),
            # Protected, no getter: whether ContentController::init() treats the request as one at the site root
            'isAtRoot' => (new ReflectionProperty(RootURLController::class, 'is_at_root'))->getValue(),
        ];

        $this->getResponse()->addHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->getResponse()->addHeader('Link', '<https://example.com/page.md>; rel="alternate"; type="text/markdown"');
        # An absolute URL: Requirements resolves a relative one to a file and notices when it does not exist
        Requirements::css('https://example.com/front-marker.css');
        HTTPCacheControlMiddleware::singleton()->publicCache(true, 600);
        $request->getSession()->set('front-marker', 'written by the page');
    }

    public function detail(HTTPRequest $request): array
    {
        return ['ActionMarker' => 'DETAIL ' . $request->getVar('q')];
    }
}
