<?php

namespace Restruct\Silverstripe\RenderedContentExtractor;

use DOMElement;
use DOMNodeList;
use DOMXPath;
use Psr\Log\LoggerInterface;
use Restruct\Silverstripe\RenderedContentExtractor\Internal\HtmlParser;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;

/**
 * Narrows a rendered page to its content: the element the first matching custom_content_selectors or
 * content_selectors entry finds (by default the first visible <main>, else [role=main], else the <body>), with
 * everything ignore_selectors matches removed first. What is left is what a reader (a search engine's content analysis, an AI summary, a Markdown version)
 * should treat as the page's text; site chrome and template syntax that only a browser turns into text are gone.
 *
 * The head is not part of the content: read it from the full document with head().
 *
 * Extension hooks:
 * - updateContentSelectors(array &$selectors, ?SiteTree $page), before the content root is chosen, so a page type
 *   can name its own container;
 * - updateNarrowedContent(NarrowedContent $content, string $html), after narrowing.
 */
class ContentNarrower
{
    use Injectable;
    use Configurable;
    use Extensible;

    /**
     * Elements removed before the content root is chosen, site-wide. Each entry is one CSS compound selector (tag,
     * *, .class, #id, [attr], [attr=value], :not(...) around any of those, combined without spaces:
     * 'i.material-icons', 'p:not(.keep)') or an XPath expression (starting with '/' or '('). Combinators, other
     * pseudo-classes and attribute operators other than '=' are not supported; such an entry is logged as an error
     * and skipped. Lists append, so a project adds its own after these defaults:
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
     * Where the content is, in order: the first entry that matches an element is the content root, so the order of
     * this list decides, not the order of the elements in the page. Same notation as ignore_selectors (the same
     * parser); getSource() on the result returns the entry that matched, as written here. Defaults:
     * - main:not([hidden]): the first visible <main>; <main hidden> is how a page marks an inactive main element;
     * - [role=main]: a theme that marks its content area with the ARIA role instead of the element;
     * - body: the last resort, which also catches a fragment (a Layout-only render).
     *
     * Config lists append, so a YAML list lands after 'body', which always matches: to put a container first,
     * add it to custom_content_selectors, replace the list (Config::modify()->set() in _config.php) or prepend in
     * updateContentSelectors. Without 'body' at the end a page can have no content root at all (getSource()
     * 'none').
     *
     * @config
     */
    private static array $content_selectors = [
        'main:not([hidden])',
        '[role=main]',
        'body',
    ];

    /**
     * Content containers tried before content_selectors, in order; empty by default. This is the YAML way to put
     * a container in front: config lists append, so the same entry in content_selectors would come after 'body'
     * and never apply. Same notation as content_selectors.
     *
     * @config
     */
    private static array $custom_content_selectors = [];

    /**
     * XPath per selector already translated in this request; a page has many checks, the config few entries.
     *
     * @var array<string, string|null>
     */
    private array $translated = [];

    /**
     * The content of a rendered page. Pass the page it is a render of, so updateContentSelectors can choose a
     * container per page type; RenderResult::content() does.
     */
    public function narrow(string $html, ?SiteTree $page = null): NarrowedContent
    {
        $doc = HtmlParser::parse($html);
        if (!$doc->documentElement) {
            return new NarrowedContent($doc, null, NarrowedContent::SOURCE_NONE);
        }
        $xpath = new DOMXPath($doc);

        foreach ((array) static::config()->get('ignore_selectors') as $selector) {
            $nodes = $this->query($xpath, (string) $selector, 'ignore_selectors');
            if ($nodes === null) {
                continue;
            }
            # Copied first: removing while iterating a live node list skips nodes
            foreach (iterator_to_array($nodes) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        # The container is chosen after the removal above, so an ignored element is never the content root
        # The project's own containers first, then the defaults; the hook sees (and may change) the whole list
        $selectors = array_values(array_map('strval', array_merge(
            (array) static::config()->get('custom_content_selectors'),
            (array) static::config()->get('content_selectors')
        )));
        $this->extend('updateContentSelectors', $selectors, $page);

        $root = null;
        $source = NarrowedContent::SOURCE_NONE;
        foreach ($selectors as $selector) {
            foreach ($this->query($xpath, $selector, 'content_selectors') ?? [] as $node) {
                # An XPath entry can select attributes or text; only an element can be the content root
                if ($node instanceof DOMElement) {
                    $root = $node;
                    $source = trim($selector);
                    break 2;
                }
            }
        }
        # <main hidden> is how a page marks an inactive main element; the default 'main:not([hidden])' skips it
        $content = new NarrowedContent($doc, $root, $source);

        $this->extend('updateNarrowedContent', $content, $html);
        return $content;
    }

    /**
     * The nodes a config entry selects, or null (logged) when the entry is not a supported selector or not valid
     * XPath. $setting names the config list in the log message.
     */
    private function query(DOMXPath $xpath, string $selector, string $setting): ?DOMNodeList
    {
        $query = $this->selectorToXPath($selector);
        # @: an invalid expression is reported once below, not as a PHP warning
        $nodes = $query === null ? false : @$xpath->query($query);
        if ($nodes === false) {
            Injector::inst()->get(LoggerInterface::class)->error(sprintf(
                "[rendered-content-extractor] ContentNarrower.%s entry '%s' is not a supported selector; skipped",
                $setting,
                $selector
            ));
            return null;
        }
        return $nodes;
    }

    /**
     * The head of a full rendered document (title, metas, links, JSON-LD).
     */
    public function head(string $html): HtmlHead
    {
        return HtmlHead::fromHtml($html);
    }

    /**
     * XPath for an ignore_selectors or content_selectors entry: XPath as-is, or one CSS compound selector
     * translated. Null when it is neither.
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
        # :not() takes one compound of its own (a tag or *, then simple selectors), never empty, never nested
        $not = ':not\((?=[^)])(?:' . $name . '|\*)?' . $simple . '*\)';
        # Optional tag or *, then any number of .class / #id / [attr] / [attr=value] / :not(...); nothing else
        if (!preg_match('/^(' . $name . '|\*)?((?:' . $simple . '|' . $not . ')*)$/', $selector, $m) || ($m[1] === '' && $m[2] === '')) {
            return null;
        }

        $tag = $m[1] !== '' ? $m[1] : '*';
        $conditions = $this->conditions($m[2], $name, $value);
        return '//' . $tag . ($conditions ? '[' . implode(' and ', $conditions) . ']' : '');
    }

    /**
     * XPath conditions for the simple selectors after the tag, in the order written; a :not() becomes not(...)
     * around the conditions of its own compound (all of them together, as in CSS: :not(p.a) is "not a p.a").
     *
     * @return string[]
     */
    private function conditions(string $simples, string $name, string $value, bool $inNot = false): array
    {
        $conditions = [];
        $pattern = '/:not\(((?:' . $name . '|\*)?(?:[.#]' . $name . '|\[' . $name . '(?:=' . $value . ')?\])*)\)'
            . '|([.#])(' . $name . ')|\[(' . $name . ')(?:=(' . $value . '))?\]/';
        preg_match_all($pattern, $simples, $parts, PREG_SET_ORDER);
        foreach ($parts as $part) {
            if (($part[1] ?? '') !== '' && !$inNot) {
                # The compound inside :not(): its own tag (as self::tag) and simple selectors
                preg_match('/^(' . $name . '|\*)?(.*)$/s', $part[1], $inner);
                $innerConditions = ($inner[1] ?? '') !== '' ? ['self::' . $inner[1]] : [];
                $innerConditions = array_merge($innerConditions, $this->conditions($inner[2] ?? '', $name, $value, true));
                $conditions[] = 'not(' . implode(' and ', $innerConditions) . ')';
            } elseif (($part[2] ?? '') === '.') {
                # Whole-word class match, as CSS does: .share matches class="box share" but not class="shared"
                $conditions[] = "contains(concat(' ', normalize-space(@class), ' '), ' " . $part[3] . " ')";
            } elseif (($part[2] ?? '') === '#') {
                $conditions[] = "@id='" . $part[3] . "'";
            } elseif (isset($part[5]) && $part[5] !== '') {
                $literal = trim($part[5], '"\'');
                # XPath 1 has no escaping: a value with a ' is quoted with " (the regex rules out both in one value)
                $conditions[] = '@' . $part[4] . '=' . (str_contains($literal, "'") ? '"' . $literal . '"' : "'" . $literal . "'");
            } elseif (($part[4] ?? '') !== '') {
                $conditions[] = '@' . $part[4];
            }
        }
        return $conditions;
    }
}
