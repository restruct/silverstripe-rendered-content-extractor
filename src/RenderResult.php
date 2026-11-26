<?php

namespace Restruct\Silverstripe\RenderedContentExtractor;

use SilverStripe\CMS\Model\SiteTree;

/**
 * The outcome of PageRenderer::render(): the response as the page's controller produced it, plus which record and
 * stage it was produced from.
 *
 * Headers are those the page's controller and templates set (X-Robots-Tag, Link, ...). Headers that the
 * middleware stack adds to a real response (Cache-Control from HTTPCacheControlMiddleware, security headers) are
 * not part of it: the render does not pass through the middlewares.
 */
class RenderResult
{
    private ?NarrowedContent $content = null;

    private ?HtmlHead $head = null;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private readonly int $statusCode,
        private readonly array $headers,
        private readonly string $html,
        private readonly SiteTree $page,
        private readonly string $stage,
        private readonly ?string $error = null
    ) {
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * A 2xx response. A redirect (an init() that sends the visitor elsewhere, a refused login) is not.
     */
    public function isSuccessful(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }

    /**
     * @return array<string, string> as HTTPResponse holds them
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * One header by name, case-insensitively, or null.
     */
    public function getHeader(string $name): ?string
    {
        $name = strtolower($name);
        foreach ($this->headers as $key => $value) {
            if (strtolower((string) $key) === $name) {
                return (string) $value;
            }
        }
        return null;
    }

    /**
     * The full HTML document, head included; '' when the render failed.
     */
    public function getHtml(): string
    {
        return $this->html;
    }

    /**
     * The record as read in the rendered stage (a draft title differs from the live one); the page as passed in
     * when it does not exist in that stage or the render failed before reading it.
     */
    public function getPage(): SiteTree
    {
        return $this->page;
    }

    /**
     * Versioned::DRAFT or Versioned::LIVE.
     */
    public function getStage(): string
    {
        return $this->stage;
    }

    /**
     * Why the render failed (an exception in the page, or no such page in the stage), or null.
     */
    public function getError(): ?string
    {
        return $this->error;
    }

    /**
     * The content of the page (ContentNarrower), computed once. The page is passed along, so an
     * updateContentSelectors extension can choose the container per page type.
     */
    public function content(): NarrowedContent
    {
        return $this->content ??= ContentNarrower::singleton()->narrow($this->html, $this->page);
    }

    /**
     * The head of the full document, computed once.
     */
    public function head(): HtmlHead
    {
        return $this->head ??= ContentNarrower::singleton()->head($this->html);
    }
}
