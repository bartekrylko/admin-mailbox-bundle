<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

/**
 * IMAP access to the mailbox: imap_dsn (imaps://user:pass@host:993), or else the SMTP account
 * of mailer_dsn, so an application that sends from that mailbox keeps no second password.
 */
final class MailboxSettings
{
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $username,
        public readonly string $password,
        public readonly string $encryption,
    ) {
    }

    public static function fromDsn(?string $mailboxDsn, ?string $mailerDsn): ?self
    {
        $override = null !== $mailboxDsn && '' !== $mailboxDsn;
        $parts = parse_url($override ? $mailboxDsn : (string) $mailerDsn);
        $allowed = $override ? ['imap', 'imaps'] : ['smtp', 'smtps'];

        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', $allowed, true)
            || empty($parts['host']) || empty($parts['user']) || empty($parts['pass'])) {
            return null;
        }

        $plain = $override && 'imap' === $parts['scheme'];

        return new self(
            $parts['host'],
            $override ? ($parts['port'] ?? ($plain ? 143 : 993)) : 993,
            rawurldecode($parts['user']),
            rawurldecode($parts['pass']),
            $plain ? '' : 'ssl',
        );
    }
}
