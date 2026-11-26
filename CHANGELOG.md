# Changelog

All notable changes to this module. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the module uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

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
- `ContentNarrower::narrow()`: the first visible `<main>`, else the body, minus `ignore_selectors` (CSS compound
  selectors or XPath; defaults `[data-content-ignore]`, the `[data-ai-ignore]` alias and Vue directives).
- `HtmlHead`: title, lang, metas by name or property (x-* CMS metas filtered from lists), links by rel, JSON-LD.
- `PageEligibility`: `excluded_classes` and an `updateIsEligible` hook with a context.
