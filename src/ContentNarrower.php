<?php

namespace Restruct\Silverstripe\RenderedContentExtractor;

use DOMXPath;
use Psr\Log\LoggerInterface;
use Restruct\Silverstripe\RenderedContentExtractor\Internal\HtmlParser;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;

/**
 * Narrows a rendered page to its content: the first visible <main> if the page has one, otherwise the <body>, with
 * everything ignore_selectors matches removed first. What is left is what a reader (a search engine's content
 * analysis, an AI summary, a Markdown version) should treat as the page's text; site chrome and template syntax
 * that only a browser turns into text are gone.
 *
 * The head is not part of the content: read it from the full document with head().
 *
 * Extension hook: updateNarrowedContent(NarrowedContent $content, string $html), after narrowing.
 */
class ContentNarrower
{
    use Injectable;
    use Configurable;
    use Extensible;

    /**
     * Elements removed before the content root is chosen, site-wide. Each entry is one CSS compound selector (tag,
     * *, .class, #id, [attr], [attr=value], combined without spaces: 'i.material-icons') or an XPath expression
     * (starting with '/' or '('). Combinators, pseudo-classes and attribute operators other than '=' are not
     * supported; such an entry is logged as an error and skipped. Lists append, so a project adds its own after
     * these defaults:
     * - [data-content-ignore]: the per-element theme marker;
     * - [data-ai-ignore]: the same marker under its earlier name (restruct/silverstripe-ai), so themes that use it
     *   keep working;
     * - Vue directives: their text is template syntax until a browser runs them ({{ x }}, v-for items).
     *
     * @config
     */
    private static array $ignore_selectors = [
        '[data-content-ignore]',
        '[data-ai-ignore]',
        '[v-if]',
        '[v-else-if]',
        '[v-else]',
        '[v-for]',
        '[v-cloak]',
        '[v-show]',
    ];

    /**
     * XPath per selector already translated in this request; a page has many checks, the config few entries.
     *
     * @var array<string, string|null>
     */
    private array $translated = [];

    public function narrow(string $html): NarrowedContent
    {
        $doc = HtmlParser::parse($html);
        if (!$doc->documentElement) {
            return new NarrowedContent($doc, null, NarrowedContent::SOURCE_NONE);
        }
        $xpath = new DOMXPath($doc);

        foreach ((array) static::config()->get('ignore_selectors') as $selector) {
            $query = $this->selectorToXPath((string) $selector);
            # @: an invalid expression is reported once below, not as a PHP warning
            $nodes = $query === null ? false : @$xpath->query($query);
            if ($nodes === false) {
                Injector::inst()->get(LoggerInterface::class)->error(sprintf(
                    "[rendered-content-extractor] ContentNarrower.ignore_selectors entry '%s' is not a supported selector; skipped",
                    $selector
                ));
                continue;
            }
            # Copied first: removing while iterating a live node list skips nodes
            foreach (iterator_to_array($nodes) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        # <main hidden> is how a page marks an inactive main element; the visible one is the content
        $root = $xpath->query('//main[not(@hidden)]')->item(0);
        $source = NarrowedContent::SOURCE_MAIN;
        if (!$root) {
            $root = $xpath->query('//body')->item(0);
            $source = NarrowedContent::SOURCE_BODY;
        }
        $content = $root
            ? new NarrowedContent($doc, $root, $source)
            : new NarrowedContent($doc, null, NarrowedContent::SOURCE_NONE);

        $this->extend('updateNarrowedContent', $content, $html);
        return $content;
    }

    /**
     * The head of a full rendered document (title, metas, links, JSON-LD).
     */
    public function head(string $html): HtmlHead
    {
        return HtmlHead::fromHtml($html);
    }

    /**
     * XPath for an ignore_selectors entry: XPath as-is, or one CSS compound selector translated. Null when it is
     * neither.
     */
    public function selectorToXPath(string $selector): ?string
    {
        $selector = trim($selector);
        if (!array_key_exists($selector, $this->translated)) {
            $this->translated[$selector] = $this->translate($selector);
        }
        return $this->translated[$selector];
    }

    private function translate(string $selector): ?string
    {
        if ($selector === '') {
            return null;
        }
        if ($selector[0] === '/' || $selector[0] === '(') {
            return $selector;
        }

        $name = '[A-Za-z_][\w-]*';
        $value = '(?:"[^"]*"|\'[^\']*\'|[\w-]+)';
        $simple = '(?:[.#]' . $name . '|\[' . $name . '(?:=' . $value . ')?\])';
        # Optional tag or *, then any number of .class / #id / [attr] / [attr=value]; nothing else
        if (!preg_match('/^(' . $name . '|\*)?(' . $simple . '*)$/', $selector, $m) || ($m[1] === '' && $m[2] === '')) {
            return null;
        }

        $conditions = [];
        preg_match_all('/([.#])(' . $name . ')|\[(' . $name . ')(?:=(' . $value . '))?\]/', $m[2], $parts, PREG_SET_ORDER);
        foreach ($parts as $part) {
            if ($part[1] === '.') {
                # Whole-word class match, as CSS does: .share matches class="box share" but not class="shared"
                $conditions[] = "contains(concat(' ', normalize-space(@class), ' '), ' " . $part[2] . " ')";
            } elseif ($part[1] === '#') {
                $conditions[] = "@id='" . $part[2] . "'";
            } elseif (isset($part[4]) && $part[4] !== '') {
                $literal = trim($part[4], '"\'');
                # XPath 1 has no escaping: a value with a ' is quoted with " (the regex rules out both in one value)
                $conditions[] = '@' . $part[3] . '=' . (str_contains($literal, "'") ? '"' . $literal . '"' : "'" . $literal . "'");
            } else {
                $conditions[] = '@' . $part[3];
            }
        }
        $tag = $m[1] !== '' ? $m[1] : '*';
        return '//' . $tag . ($conditions ? '[' . implode(' and ', $conditions) . ']' : '');
    }
}
