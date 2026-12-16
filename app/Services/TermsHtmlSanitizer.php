<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMNode;

class TermsHtmlSanitizer
{
    /**
     * Allowlist of safe rich-text elements for Terms & Conditions.
     *
     * @var list<string>
     */
    private const ALLOWED_TAGS = [
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'p', 'br', 'hr',
        'strong', 'b', 'em', 'i', 'u',
        'ul', 'ol', 'li',
        'blockquote', 'a',
    ];

    /**
     * Tags whose entire subtree must be dropped (never unwrapped).
     *
     * @var list<string>
     */
    private const DROP_SUBTREE_TAGS = [
        'script', 'style', 'iframe', 'frame', 'frameset',
        'object', 'embed', 'applet', 'svg', 'math',
        'form', 'input', 'button', 'textarea', 'select',
        'link', 'meta', 'base', 'noscript', 'template',
    ];

    /**
     * Sanitize rich-text HTML using a strict allowlist.
     */
    public function sanitize(string $rawContent): string
    {
        $trimmed = trim($rawContent);
        if ($trimmed === '') {
            return '';
        }

        // If plain text with no HTML tags was submitted, wrap paragraphs safely.
        if (! str_contains($trimmed, '<') && ! str_contains($trimmed, '>')) {
            return $this->plainTextToHtml($trimmed);
        }

        $previousState = libxml_use_internal_errors(true);

        $dom = new DOMDocument('1.0', 'UTF-8');
        $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><div id="terms-root">'
            . $trimmed
            . '</div></body></html>';

        $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previousState);

        $root = $dom->getElementById('terms-root');
        if (! $root) {
            return '';
        }

        $this->sanitizeNodeChildren($root, $dom);

        $output = '';
        foreach ($root->childNodes as $child) {
            $output .= $dom->saveHTML($child);
        }

        return trim($output);
    }

    /**
     * Determine whether sanitized content has any meaningful visible text.
     */
    public function isEmpty(string $content): bool
    {
        $sanitized = $this->sanitize($content);
        $plain = html_entity_decode(strip_tags($sanitized), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = str_replace("\u{00A0}", ' ', $plain);

        return trim($plain) === '';
    }

    private function sanitizeNodeChildren(DOMNode $parent, DOMDocument $dom): void
    {
        $children = [];
        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child->nodeType === XML_COMMENT_NODE) {
                $parent->removeChild($child);
                continue;
            }

            if ($child->nodeType !== XML_ELEMENT_NODE || ! ($child instanceof DOMElement)) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROP_SUBTREE_TAGS, true)) {
                $parent->removeChild($child);
                continue;
            }

            // Recursively sanitize descendants first.
            $this->sanitizeNodeChildren($child, $dom);

            if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                // Unwrap unknown/layout tags while keeping their sanitized children.
                while ($child->firstChild !== null) {
                    $parent->insertBefore($child->firstChild, $child);
                }
                $parent->removeChild($child);
                continue;
            }

            $this->sanitizeAttributes($child, $tag);
        }
    }

    private function sanitizeAttributes(DOMElement $element, string $tag): void
    {
        $safeHref = null;
        if ($tag === 'a' && $element->hasAttribute('href')) {
            $safeHref = $this->sanitizeUrl($element->getAttribute('href'));
        }

        while ($element->attributes->length > 0) {
            $attr = $element->attributes->item(0);
            if ($attr !== null) {
                $element->removeAttributeNode($attr);
            }
        }

        if ($tag === 'a' && $safeHref !== null) {
            $element->setAttribute('href', $safeHref);
            $element->setAttribute('rel', 'noopener noreferrer');
        }
    }

    private function sanitizeUrl(string $url): ?string
    {
        // Strip control characters and whitespace tricks like "java\tscript:".
        $cleaned = preg_replace('/[\x00-\x1F\x7F\s]+/u', '', trim($url));
        if ($cleaned === null || $cleaned === '') {
            return null;
        }

        $parsed = parse_url($cleaned);
        if ($parsed === false || ! isset($parsed['scheme'])) {
            return null;
        }

        $scheme = strtolower($parsed['scheme']);
        if (! in_array($scheme, ['http', 'https', 'mailto'], true)) {
            return null;
        }

        return $cleaned;
    }

    private function plainTextToHtml(string $text): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        $paragraphs = preg_split("/\n{2,}/", $normalized) ?: [];
        $htmlParts = [];

        foreach ($paragraphs as $paragraph) {
            $trimmed = trim($paragraph);
            if ($trimmed === '') {
                continue;
            }
            $escaped = htmlspecialchars($trimmed, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $htmlParts[] = '<p>' . str_replace("\n", '<br>', $escaped) . '</p>';
        }

        return implode("\n", $htmlParts);
    }
}
