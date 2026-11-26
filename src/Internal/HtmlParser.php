<?php

namespace Restruct\Silverstripe\RenderedContentExtractor\Internal;

use DOMDocument;
use DOMNode;

/**
 * Parses rendered HTML into a DOMDocument the same way everywhere in this module.
 *
 * @internal not part of the public API; use ContentNarrower and HtmlHead
 */
final class HtmlParser
{
    /**
     * libxml's HTML 4 parser: it does not know HTML5 elements (main, header, nav) and reports them, so its errors
     * are collected and discarded instead of surfacing as PHP warnings per page. The XML declaration makes it read
     * the input as UTF-8 whatever the document's own charset meta says; it is removed again after parsing.
     */
    public static function parse(string $html): DOMDocument
    {
        $doc = new DOMDocument();
        if (trim($html) === '') {
            return $doc;
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NODEFDTD | LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        foreach (iterator_to_array($doc->childNodes) as $node) {
            if ($node->nodeType === XML_PI_NODE) {
                $doc->removeChild($node);
            }
        }
        return $doc;
    }

    /**
     * The HTML of a node's children, without the node's own tag.
     */
    public static function innerHtml(DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= $node->ownerDocument?->saveHTML($child);
        }
        return $out;
    }
}
