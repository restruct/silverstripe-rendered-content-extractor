<?php

namespace Restruct\Silverstripe\RenderedContentExtractor;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Restruct\Silverstripe\RenderedContentExtractor\Internal\HtmlParser;

/**
 * Read-only access to the head of a full rendered document, for checks on what a search engine reads there:
 * the title, metas by name or property, links by rel, and the JSON-LD blocks.
 *
 * Silverstripe adds x-page-id and x-cms-edit-link metas when the viewer may edit the page (SiteTree::MetaComponents),
 * so a draft render as a CMS user carries them and an anonymous live render does not. metas() leaves every x-*
 * meta out unless asked, so a check that lists or counts metas sees the same head either way.
 */
class HtmlHead
{
    private DOMXPath $xpath;

    public function __construct(private readonly DOMDocument $document)
    {
        $this->xpath = new DOMXPath($document);
    }

    public static function fromHtml(string $html): static
    {
        return new static(HtmlParser::parse($html));
    }

    /**
     * Whether a meta name is one of the x-* metas, which are about the CMS, not the page.
     */
    public static function isCmsMeta(string $name): bool
    {
        return str_starts_with(strtolower(trim($name)), 'x-');
    }

    public function getDocument(): DOMDocument
    {
        return $this->document;
    }

    /**
     * The <title>, whitespace collapsed: '' when it is there but empty, null when there is none.
     */
    public function title(): ?string
    {
        $title = $this->xpath->query('//head/title')->item(0);
        return $title ? $this->clean($title->textContent) : null;
    }

    /**
     * The lang attribute of <html>, or null.
     */
    public function lang(): ?string
    {
        $html = $this->document->documentElement;
        if (!$html instanceof DOMElement || !$html->hasAttribute('lang')) {
            return null;
        }
        return trim($html->getAttribute('lang'));
    }

    /**
     * The content of the first meta with this name or property (case-insensitive), or null. Any meta can be
     * asked for by name, x-* ones included.
     */
    public function meta(string $key): ?string
    {
        return $this->metaAll($key)[0] ?? null;
    }

    /**
     * The contents of every meta with this name or property, in document order (og:image may repeat).
     *
     * @return list<string>
     */
    public function metaAll(string $key): array
    {
        $key = strtolower(trim($key));
        $out = [];
        foreach ($this->metas(true) as $meta) {
            if ($meta['key'] === $key) {
                $out[] = $meta['content'];
            }
        }
        return $out;
    }

    /**
     * Every meta that has a name or property, in document order, keys lowercased. Without $includeCmsMetas the
     * x-* metas are left out (see the class docblock). Metas with only charset or http-equiv are not listed.
     *
     * @return list<array{key: string, attribute: string, content: string}>
     */
    public function metas(bool $includeCmsMetas = false): array
    {
        $out = [];
        foreach ($this->xpath->query('//head/meta') as $meta) {
            /** @var DOMElement $meta */
            $attribute = $meta->hasAttribute('name') ? 'name' : ($meta->hasAttribute('property') ? 'property' : null);
            if ($attribute === null) {
                continue;
            }
            $key = strtolower(trim($meta->getAttribute($attribute)));
            if ($key === '' || (!$includeCmsMetas && static::isCmsMeta($key))) {
                continue;
            }
            $out[] = ['key' => $key, 'attribute' => $attribute, 'content' => trim($meta->getAttribute('content'))];
        }
        return $out;
    }

    /**
     * The href of the first <link> whose rel includes this token (rel="stylesheet preload" has both), or null.
     */
    public function link(string $rel): ?string
    {
        $link = $this->links($rel)[0] ?? null;
        return $link['href'] ?? null;
    }

    /**
     * Every <link> in the head whose rel includes this token, each as its attributes in document order.
     *
     * @return list<array<string, string>>
     */
    public function links(string $rel): array
    {
        $rel = strtolower(trim($rel));
        $out = [];
        foreach ($this->xpath->query('//head/link[@rel]') as $link) {
            /** @var DOMElement $link */
            $tokens = preg_split('/\s+/', strtolower(trim($link->getAttribute('rel')))) ?: [];
            if (!in_array($rel, $tokens, true)) {
                continue;
            }
            $attributes = [];
            foreach ($link->attributes as $attr) {
                $attributes[$attr->name] = $attr->value;
            }
            $out[] = $attributes;
        }
        return $out;
    }

    /**
     * The raw text of every application/ld+json script, in document order. Read from the whole document, not
     * only the head: JSON-LD is valid in the body too, and templates often put it there.
     *
     * @return list<string>
     */
    public function jsonLdScripts(): array
    {
        $out = [];
        foreach ($this->xpath->query('//script[@type]') as $script) {
            /** @var DOMElement $script */
            if (strtolower(trim($script->getAttribute('type'))) === 'application/ld+json') {
                $out[] = trim($script->textContent);
            }
        }
        return $out;
    }

    /**
     * jsonLdScripts() decoded; an entry that is not valid JSON (or not an object or array) stays in the list as
     * null, so a check can report it at its position.
     *
     * @return list<array<mixed>|null>
     */
    public function jsonLd(): array
    {
        return array_map(function (string $json): ?array {
            $data = json_decode($json, true);
            return is_array($data) ? $data : null;
        }, $this->jsonLdScripts());
    }

    private function clean(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
