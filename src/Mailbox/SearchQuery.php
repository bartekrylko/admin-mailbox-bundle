<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

use DirectoryTree\ImapEngine\MessageQueryInterface;

/**
 * The search box understands the operators people know from webmail: from:, to:, cc:, subject:,
 * is:unread, is:read, is:starred, is:answered, has:attachment, after:2026-12-01, before:2026-12-31.
 * Everything else is searched as text. The library sends every value as a quoted string or a
 * literal, so nothing typed here can add an IMAP command.
 */
final class SearchQuery
{
    private const FIELDS = ['from', 'to', 'cc', 'subject'];

    private const FLAGS = ['unread' => 'unseen', 'read' => 'seen', 'starred' => 'flagged', 'answered' => 'answered', 'unanswered' => 'unanswered'];

    /**
     * @return list<array{0:string,1?:string}> library calls: [method, argument]
     */
    public static function parse(string $search): array
    {
        $search = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($search, 'UTF-8'))), 0, 200);
        preg_match_all('/(?:([a-z]+):)?(?:"([^"]*)"|(\S+))/i', $search, $matches, PREG_SET_ORDER);
        $calls = [];

        foreach ($matches as $match) {
            $operator = strtolower($match[1] ?? '');
            $value = trim('' !== ($match[2] ?? '') ? $match[2] : ($match[3] ?? ''));

            if ('' === $value) {
                continue;
            }

            $lower = mb_strtolower($value);
            $call = match (true) {
                \in_array($operator, self::FIELDS, true) => [$operator, $value],
                'is' === $operator && isset(self::FLAGS[$lower]) => [self::FLAGS[$lower]],
                'has' === $operator && \in_array($lower, ['attachment', 'attachments', 'załącznik'], true) => ['header', 'multipart/mixed'],
                \in_array($operator, ['after', 'before'], true) && null !== self::date($value) => ['after' === $operator ? 'since' : 'before', $value],
                default => ['text', '' === $operator ? $value : $match[0]],
            };
            $calls[] = $call;
        }

        return $calls;
    }

    public static function apply(MessageQueryInterface $query, string $search): void
    {
        foreach (self::parse($search) as $call) {
            match ($call[0]) {
                'header' => $query->header('Content-Type', $call[1] ?? ''),
                'since', 'before' => $query->{$call[0]}(self::date($call[1] ?? '')),
                'unseen', 'seen', 'flagged', 'answered', 'unanswered' => $query->{$call[0]}(),
                default => $query->{$call[0]}($call[1] ?? ''),
            };
        }
    }

    private static function date(string $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return false === $date || $date->format('Y-m-d') !== $value ? null : $date;
    }
}
