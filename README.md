# Silverstripe rendered content extractor

Render a CMS page **in-process**, through its own controller and templates, in the draft or live stage and as a
given member, and **extract** what came out: the HTML, the response headers, the content area and the head. Safe
to call inside a CMS request, a CLI task or a queued job: every piece of global state the render touches is put
back.

It is not an alternative renderer or a page builder, and it does not change how pages render on the site: a page
comes out exactly as its own templates make it, and this module only reads the result.

Two consumers share it, and neither needs the other:

- an SEO module checks the **rendered draft** from the CMS (headings, links, alt text, the head, response
  headers), so Elemental blocks and template text are included;
- an AI module serves a Markdown version of **live** pages, rendered as an **anonymous** visitor.

No AI dependency; Markdown conversion is not part of this module. MIT licensed.

## Requirements

- PHP 8.1+
- silverstripe/framework ^5.4 or ^6, silverstripe/cms, silverstripe/versioned (tested on 5.4 and 6.3)
- ext-dom

## Installation

```sh
composer require restruct/silverstripe-rendered-content-extractor
```

## API

Namespace `Restruct\Silverstripe\RenderedContentExtractor`. All services are Injectable singletons, so a project
can replace them through the Injector.

### Rendering: `PageRenderer`

```php
use Restruct\Silverstripe\RenderedContentExtractor\PageRenderer;
use SilverStripe\Versioned\Versioned;

$result = PageRenderer::singleton()->render(
    $page,                     # SiteTree; re-read in the stage below, so any copy will do
    Versioned::DRAFT,          # or Versioned::LIVE (the default)
    Security::getCurrentUser(), # who to render as; null = an anonymous visitor
    '',                        # a controller action ('detail', 'detail/5'); '' = index
    ['q' => 'term']            # GET variables of the render request
);

$result->getStatusCode();          # 200, 302 (init redirected or refused), 404, 500 (the page threw)
$result->isSuccessful();           # 2xx
$result->getHeader('X-Robots-Tag'); # headers the page set, case-insensitive
$result->getHeaders();
$result->getHtml();                # the full document, head included
$result->getPage();                # the record as read in that stage
$result->getStage();
$result->getError();               # the exception message, or why there was nothing to render
$result->content();                # NarrowedContent (see below)
$result->head();                   # HtmlHead (see below)
```

An exception thrown by the page does not reach the caller: the result has status 500 and the message, and a
warning is logged. An unknown stage throws `InvalidArgumentException`.

The response headers are those set by the page's controller and templates. The render does not pass through the
middleware stack, by design: headers that middlewares add to a real response (Cache-Control from
`HTTPCacheControlMiddleware`, security headers) are not there, and a check that needs them should test the
middleware configuration rather than the render.

**Side effects.** A render runs the page's own controller (`init()`, the action) and templates for real, as the
member passed in: for a draft render that is the CMS editor. Page code that counts views, sends mail, calls an
outside service or writes records does that for a render too. Check `PageRenderer::isRendering()` (true inside
`render()` and `isolated()`, nested calls included) and skip such work:

```php
if (!PageRenderer::isRendering()) {
    $this->data()->ViewCount++;
    $this->data()->write();
}
```

**Callers authorise.** The page's own access checks run as usual (a draft-only page rendered for an anonymous
visitor is refused by `ContentController::init()`), but whoever hands the HTML on decides who may see it. Render
as the member who asked, not as an administrator.

#### Your own rendering, same isolation: `isolated()`

```php
$html = PageRenderer::singleton()->isolated(Versioned::LIVE, null, function () use ($page) {
    # front-end themes, Live, anonymous, a fresh session; a ContentController is on the stack
    return (string) $page->renderWith('Page_Markdown');
});
```

### Narrowing: `ContentNarrower`

```php
$content = ContentNarrower::singleton()->narrow($html, $page);   # or $result->content(); $page is optional

$content->getHtml();     # the content's HTML (the root's children)
$content->getText();     # one line of text, words split at block boundaries, scripts left out
$content->getSource();   # the content_selectors entry that matched ('main:not([hidden])'), or 'none'
$content->getRoot();     # the DOMElement, for DOM checks
$content->xpath()->query('.//h2', $content->getRoot());
```

The content is the element the first matching `custom_content_selectors` or `content_selectors` entry finds: by
default the first visible `<main>`, else an element with `role="main"`, else the `<body>` (see
[Content area](#content-area)). A fragment (a Layout-only render) is its own content. Before choosing, everything `ignore_selectors` matches is removed.

### Content area

Which element is the content is `ContentNarrower.content_selectors`: an ordered list, and the **first entry that
matches** is the content root. The order of the list decides, not the order of the elements in the page. Entries
use the same notation as `ignore_selectors` (below), with the same parser.

| Default | Matches |
| --- | --- |
| `main:not([hidden])` | the first visible `<main>`; `<main hidden>` is how a page marks an inactive main element |
| `[role=main]` | a theme that marks its content area with the ARIA role instead of the element |
| `body` | the last resort; a fragment (a Layout-only render) lands here too |

`getSource()` returns the entry that matched, as written in config, so a check can tell a page with a content
area from one that fell back to the body. `NarrowedContent::SOURCE_MAIN`, `SOURCE_ROLE_MAIN` and `SOURCE_BODY`
are the three defaults; `SOURCE_NONE` (`'none'`) means empty input or no entry matched, which can only happen when
a project leaves `body` out.

Config lists **append**: a YAML list lands after `body`, which always matches, so it never applies. To put a
container of your own first, list it in `custom_content_selectors` (empty by default), which is tried **before**
`content_selectors`:

```yml
Restruct\Silverstripe\RenderedContentExtractor\ContentNarrower:
  custom_content_selectors:
    - '#content'
```

`getSource()` then returns `'#content'` on a page that has it, and a page without it falls through to the
defaults. Or replace the list:

```php
# app/_config.php
Config::modify()->set(ContentNarrower::class, 'content_selectors', ['#content', 'main:not([hidden])', 'body']);
```

or, per page type, prepend in the `updateContentSelectors(array &$selectors, ?SiteTree $page)` hook on
`ContentNarrower`. `$page` is the page the HTML is a render of: `RenderResult::content()` passes it, a direct
`narrow($html)` call without one passes null.

```php
class ContentNarrowerExtension extends Extension
{
    protected function updateContentSelectors(array &$selectors, ?SiteTree $page): void
    {
        if ($page instanceof LandingPage) {
            array_unshift($selectors, '.landing-content');
        }
    }
}
```

The hook changes the list for that call only. `ignore_selectors` still apply to whatever container is chosen:
they are removed first, so an ignored element is never the content root and nothing ignored is left inside it.

### The head: `HtmlHead`

```php
$head = ContentNarrower::singleton()->head($html);   # or $result->head(), or HtmlHead::fromHtml($html)

$head->title();                 # collapsed whitespace; '' when empty, null when missing
$head->lang();                  # <html lang>
$head->meta('description');     # by name or property, case-insensitive
$head->meta('og:title');
$head->metaAll('og:image');     # repeated metas
$head->metas();                 # every name/property meta, without the CMS's x-* metas
$head->metas(true);             # with them
$head->link('canonical');       # href of the first link with that rel token
$head->links('alternate');      # every such link, as attribute arrays (hreflang included)
$head->jsonLdScripts();         # raw application/ld+json, whole document
$head->jsonLd();                # decoded; null for an invalid block, at its position
HtmlHead::isCmsMeta('x-page-id'); # true
```

Silverstripe adds `x-page-id` and `x-cms-edit-link` metas when the viewer may edit the page, so a draft render
as an editor has them and an anonymous live render does not. `metas()` leaves them out so a check sees the same
head either way.

### Eligibility: `PageEligibility`

```php
PageEligibility::singleton()->isEligible($page, 'seo');   # the context is passed to the hook
```

Page types only: who may view the page, and consumer rules such as "Show in search", stay with the caller.

## Configuration

```yaml
Restruct\Silverstripe\RenderedContentExtractor\ContentNarrower:
  ignore_selectors:
    - 'aside'
    - '.share-buttons'
    - '#cookie-banner'
    - '[role="banner"]'
    - 'i.material-icons'
    - '//section[@class="related"]'

Restruct\Silverstripe\RenderedContentExtractor\PageEligibility:
  excluded_classes:
    - App\Pages\LandingRedirectPage
```

`ignore_selectors` (and `content_selectors`) entries are one CSS compound selector (tag, `*`, `.class`, `#id`,
`[attr]`, `[attr=value]`, and `:not(...)` around a compound of those, combined without spaces: `p:not(.keep)`) or
an XPath expression (starting with `/` or `(`). Combinators, other pseudo-classes, a nested `:not()` and other
attribute operators are not supported: such an entry is logged as an error and skipped. Lists append to the
defaults:

| Default | Why |
| --- | --- |
| `[data-content-ignore]` | the theme marker for "not content" (share bars, related links, notices) |
| `[data-ai-ignore]` | the same marker under its earlier name, so themes that already use it keep working |
| `[v-if]`, `[v-else-if]`, `[v-else]`, `[v-for]`, `[v-cloak]`, `[v-show]` | Vue directives: their text is template syntax (`{{ x }}`) until a browser runs them |

Note on `[v-cloak]`: it is kept for parity with silverstripe-ai, but it removes the element it sits on with
everything inside it. A theme that puts `v-cloak` on a wrapper around the whole content (a common Vue pattern
for the app root) loses all content to it. Such a theme should move the marker, or replace the defaults with
`Config::modify()->set()`.

In a template:

```html
<div class="share" data-content-ignore>...</div>
```

`excluded_classes` defaults to `RedirectorPage`, `VirtualPage` and `ErrorPage` (if installed); subclasses
follow, missing classes are ignored.

## The state it resets, and why

A front-end render reads and writes global state. Inside a CMS request that state belongs to the CMS, and a naive
render gets it wrong both ways: the page renders with the admin theme, the CMS's requirements leak into it and
the page's into the CMS response, the current page is nulled. `isolated()` saves each of these, resets it for the
render, and restores it afterwards, also when the page throws:

| State | Why |
| --- | --- |
| Versioned reading mode | set to the requested stage (`withVersionedMode()` restores it) |
| Versioned **default** reading mode | `withVersionedMode()` does not restore it; set to the rendered stage, as the CMS preview does, so draft links carry no `?stage=Stage` |
| `SSViewer` themes | the CMS swaps in `admin_themes`; reset to the configured front-end themes |
| `SSViewer` hash-link rewriting | the CMS turns it off; reset to config, so `#anchor` links come out as on the site |
| `ContentNegotiator` | the CMS turns it off; reset to config |
| i18n locale | the CMS sets the editor's interface locale; reset to `i18n.default_locale`, so `<%t %>` strings are in the site's language |
| Requirements backend | a fresh one: the page's CSS/JS stays in the page's HTML |
| `HTTPCacheControlMiddleware` | an Injector singleton page code changes; a fresh one for the render |
| Director current page | `ContentController` sets it, then nulls it instead of restoring it |
| Controller stack | a `ContentController` is pushed for code that assumes `Controller::curr()`; anything left above the caller's controller is popped (a page that throws a non-HTTP exception never pops itself) |
| Injector `HTTPRequest` and the session | the render request, with a fresh empty session: the caller's session is neither read nor written. It takes the scheme and `Host` header of the caller's request (outside any request, the scheme of `SS_BASE_URL`), so absolute URLs come out as the live site outputs them |
| Current member | `Member::actAs()`; null = anonymous |
| `$_SERVER['REQUEST_URI']` | the page's URL while its controller runs: SS5 rewrites `#anchor` links from it |
| `SSViewer::$topLevel` (SS5) | the template engine's stack, left unbalanced by a template that throws |
| `RootURLController::$is_at_root` | homepage only: true while it renders, as for a request to `/`; otherwise `ContentController::init()` answers the homepage with a 301 to the root |

Values with a "not set, use config" state (themes, hash-link rewriting, content negotiation, current page) are
saved raw, so restoring them does not pin the resolved value.

**Not covered:** state owned by other modules (a Fluent locale, a subsite). An extension on `PageRenderer` can
save and restore it in `onBeforeIsolate(string $stage, ?Member $member)` and `onAfterIsolate(...)`.
`<% cached %>` partials render from the partial cache, as they do on the site.

## Extension hooks

| Class | Hook |
| --- | --- |
| `PageRenderer` | `onBeforeIsolate($stage, $member)`, `onAfterIsolate($stage, $member)`, `updateRenderResult(&$result)` |
| `ContentNarrower` | `updateContentSelectors(&$selectors, $page)` (before the container is chosen), `updateNarrowedContent($content, $html)` |
| `PageEligibility` | `updateIsEligible(&$eligible, $page, $context)` (may narrow or widen) |

## Tests

The tests need a booted Silverstripe project with dnadesign/silverstripe-elemental. They bring their own page
types and a module-relative theme, so the host needs no `Page` class or theme. See `.github/workflows/ci.yml`
for a host built from scratch.

## Licence

MIT, see [LICENSE](LICENSE).
