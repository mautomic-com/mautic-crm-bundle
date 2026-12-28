<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Mail;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A message as the CRM keeps it: its text without HTML, and its attachments.
 */
#[Exclude]
final class ParsedMail
{
    /**
     * @param list<array{name: string, email: string}>                            $to
     * @param list<array{name: string, email: string}>                            $cc
     * @param array{name: string, email: string}|null                             $from
     * @param array{name: string, email: string}|null                             $replyTo
     * @param string[]                                                            $references  IDs of earlier messages, the closest one first
     * @param list<array{name: string, type: string, size: int, content: string}> $attachments
     */
    public function __construct(
        public readonly ?string $id,
        public readonly array $references,
        public readonly ?array $from,
        public readonly ?array $replyTo,
        public readonly array $to,
        public readonly array $cc,
        public readonly string $subject,
        public readonly ?\DateTimeImmutable $date,
        public readonly string $text,
        public readonly array $attachments,
    ) {
    }
}
