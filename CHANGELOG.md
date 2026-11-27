# Changelog

All notable changes to this module. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the module uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.2] - 2026-11-27

### Fixed

- Absolute URLs in a render came out as `http://` on an https site: the render request is a bare `HTTPRequest`,
  whose scheme defaults to http, and `Director::is_https()` asks the current request before the base URL. The
  render request now takes the scheme and `Host` header of the request it runs inside, or, outside any request
  (a CLI task, a queued job), the scheme `Director::is_https()` derives from `SS_BASE_URL`.

## [0.1.1] - 2026-11-27

### Fixed

- The homepage rendered as a 301 to the base URL: `ContentController::init()` redirects it unless
  `RootURLController` handled the request, which a render (straight through `ModelAsController`) never does.
  `PageRenderer` now sets `RootURLController::$is_at_root` while the homepage renders and puts the previous value
  back afterwards, also when the page throws. Other pages are not affected.

## [0.1.0] - 2026-11-26

First release as restruct/silverstripe-rendered-content-extractor, namespace
`Restruct\Silverstripe\RenderedContentExtractor`. It was developed (never released) as
restruct/silverstripe-page-render, namespace `Restruct\Silverstripe\PageRender`; the name now says what it does:
it renders a page as the site would and extracts the result, it is not a renderer of its own.

### Added

- `PageRenderer::render()`: in-process render of a page through its own controller, in the draft or live stage,
  as a given member or anonymously, with an action and GET variables; returns a `RenderResult` (status, headers,
  HTML, the record as read in that stage, the stage, an error message).
- `PageRenderer::isRendering()`: true while a render or `isolated()` runs, so page code can skip side effects
  (view counters, mail, outside calls) for a render that is not a real visit.
- `PageRenderer::isolated()`: the same save/reset/restore of global state for callers that render their own way.
- `ContentNarrower::narrow()`: the content area minus `ignore_selectors` (CSS compound selectors or XPath;
  defaults `[data-content-ignore]`, the `[data-ai-ignore]` alias and Vue directives).
- `ContentNarrower.content_selectors`: where the content area is, an ordered list where the first match wins, in
  the `ignore_selectors` notation; default `main:not([hidden])`, `[role=main]`, `body`. The selector parser
  understands `:not(...)` around a compound selector. `narrow($html, $page)` takes the page the HTML is a render
  of (`RenderResult::content()` passes it) for the `updateContentSelectors(&$selectors, $page)` hook, so a page
  type can name its own container. `NarrowedContent::getSource()` returns the entry that matched
  (`SOURCE_MAIN`, `SOURCE_ROLE_MAIN`, `SOURCE_BODY` for the defaults, `SOURCE_NONE` when nothing matched).
- `ContentNarrower.custom_content_selectors`: content containers tried before `content_selectors`, empty by
  default, so YAML can put a container in front (config lists append, which puts an entry added to
  `content_selectors` after `body`). The `updateContentSelectors` hook receives both lists, custom entries first.
- `HtmlHead`: title, lang, metas by name or property (x-* CMS metas filtered from lists), links by rel, JSON-LD.
- `PageEligibility`: `excluded_classes` and an `updateIsEligible` hook with a context.
