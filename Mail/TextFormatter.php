<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail;

/**
 * The text of a message as safe HTML: everything is escaped, and only web addresses become links.
 */
final class TextFormatter
{
    public function toHtml(string $text): string
    {
        $html = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $html = (string) preg_replace(
            '~\bhttps?://(?:[^\s<>&()]|&amp;)+(?<![.,;:!?])~iu',
            '<a href="$0" target="_blank" rel="noopener noreferrer nofollow">$0</a>',
            $html
        );

        return nl2br($html, false);
    }
}
