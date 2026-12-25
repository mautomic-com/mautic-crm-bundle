<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail;

/**
 * The CRM shows messages as text. HTML from strangers could load tracking images or run code in Mautic.
 */
final class HtmlToText
{
    private const SKIPPED = ['script', 'style', 'head', 'title', 'template', 'object', 'svg'];

    /** Elements that begin on a new line */
    private const BLOCKS = ['p', 'div', 'tr', 'table', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'hr', 'section', 'article', 'header', 'footer'];

    /** Blocks with an empty line around them */
    private const SPACED = ['p', 'table', 'ul', 'ol', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre'];

    /** Marks in the text where a block begins or ends, until it is known what is next to it */
    private const LINE  = "\x01";
    private const SPACE = "\x02";

    public function convert(string $html): string
    {
        if ('' === trim($html)) {
            return '';
        }

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded   = $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return self::breakLines($this->read($document, 0));
    }

    private static function breakLines(string $text): string
    {
        // Blocks that end and begin at the same place make one new line, or one empty line
        $text = (string) preg_replace_callback(
            '/[ ]*[\x01\x02][ \x01\x02]*/',
            static fn (array $match): string => str_contains($match[0], self::SPACE) ? "\n\n" : "\n",
            $text
        );

        return trim((string) preg_replace(['/ *\n */', '/\n{3,}/'], ["\n", "\n\n"], $text));
    }

    private function read(\DOMNode $node, int $depth): string
    {
        if ($node instanceof \DOMText) {
            return (string) preg_replace('/\s+/u', ' ', $node->data);
        }

        $name = strtolower($node->nodeName);
        if (in_array($name, self::SKIPPED, true) || $node instanceof \DOMComment || $node instanceof \DOMProcessingInstruction || $depth > 200) {
            return '';
        }
        if ('br' === $name) {
            return "\n";
        }

        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= $this->read($child, $depth + 1);
        }

        if ('a' === $name && $node instanceof \DOMElement) {
            $link = trim($node->getAttribute('href'));
            // The address too, when the text doesn't show it
            if (1 === preg_match('~^https?://~i', $link) && '' !== trim($text) && !str_contains($text, preg_replace('~^https?://|/$~i', '', $link) ?? '')) {
                return "{$text} ({$link})";
            }

            return $text;
        }
        if ('blockquote' === $name) {
            return self::LINE.preg_replace('/^/m', '> ', self::breakLines($text)).self::LINE;
        }
        if ('td' === $name || 'th' === $name) {
            return $text.' ';
        }
        if (!in_array($name, self::BLOCKS, true)) {
            return $text;
        }

        $line = in_array($name, self::SPACED, true) ? self::SPACE : self::LINE;

        return $line.('li' === $name ? '- ' : '').trim($text, ' ').$line;
    }
}
