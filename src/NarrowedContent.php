<?php

namespace Restruct\Silverstripe\RenderedContentExtractor;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Restruct\Silverstripe\RenderedContentExtractor\Internal\HtmlParser;

/**
 * The content of a rendered page, as ContentNarrower left it: the root element (what the first matching
 * content_selectors entry found) inside the parsed document, with the ignored elements already removed. Checks can query the DOM directly (xpath(), getRoot()) or
 * take the HTML or the text.
 */
class NarrowedContent
{
    /**
     * The content root was the page's first visible <main>: the default content_selectors entry for it. getSource()
     * returns the entry as configured, so this compares equal while the defaults are in use.
     */
    public const SOURCE_MAIN = 'main:not([hidden])';

    /**
     * No visible <main>, but an element with role="main": the default content_selectors entry for it.
     */
    public const SOURCE_ROLE_MAIN = '[role=main]';

    /**
     * Neither: the content root is the <body>, the last default entry. A fragment (a Layout-only render) lands here
     * as well.
     */
    public const SOURCE_BODY = 'body';

    /**
     * Nothing to narrow: empty input, or no content_selectors entry matched.
     */
    public const SOURCE_NONE = 'none';

    /**
     * Elements whose start and end separate words in getText(), so "<h1>A</h1><p>B</p>" reads "A B".
     */
    private const BLOCK_ELEMENTS = [
        'address', 'article', 'aside', 'blockquote', 'br', 'dd', 'details', 'dialog', 'div', 'dl', 'dt',
        'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header',
        'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'summary', 'table', 'td', 'th', 'tr', 'ul',
    ];

    /**
     * Elements whose text is never read as content.
     */
    private const SILENT_ELEMENTS = ['script', 'style', 'template', 'noscript'];

    private ?DOMXPath $xpath = null;

    public function __construct(
        private readonly DOMDocument $document,
        private readonly ?DOMElement $root,
        private readonly string $source
    ) {
    }

    /**
     * Where the content root came from: the content_selectors entry that matched, as configured (trimmed); with the
     * defaults SOURCE_MAIN, SOURCE_ROLE_MAIN or SOURCE_BODY. SOURCE_NONE when there is no root.
     */
    public function getSource(): string
    {
        return $this->source;
    }

    /**
     * The parsed document. Note that it is the WHOLE page minus the ignored elements, so for the head use
     * ContentNarrower::head() on the original HTML instead.
     */
    public function getDocument(): DOMDocument
    {
        return $this->document;
    }

    public function getRoot(): ?DOMElement
    {
        return $this->root;
    }

    /**
     * An XPath on the document; pass getRoot() as the context node to stay inside the content.
     */
    public function xpath(): DOMXPath
    {
        return $this->xpath ??= new DOMXPath($this->document);
    }

    /**
     * The content's HTML: the root's children, without the root tag itself.
     */
    public function getHtml(): string
    {
        return $this->root ? HtmlParser::innerHtml($this->root) : '';
    }

    /**
     * The content as one line of plain text, words separated at block boundaries, scripts and styles left out.
     */
    public function getText(): string
    {
        if (!$this->root) {
            return '';
        }
        $text = '';
        $this->collectText($this->root, $text);
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    public function __toString(): string
    {
        return $this->getHtml();
    }

    private function collectText(DOMNode $node, string &$text): void
    {
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $text .= $child->nodeValue;
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->nodeName);
            if (in_array($tag, self::SILENT_ELEMENTS, true)) {
                continue;
            }
            $block = in_array($tag, self::BLOCK_ELEMENTS, true);
            if ($block) {
                $text .= ' ';
            }
            $this->collectText($child, $text);
            if ($block) {
                $text .= ' ';
            }
        }
    }
}
