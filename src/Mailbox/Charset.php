<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

/**
 * Text from mail that does not say (or lies about) its encoding. In Polish mail
 * that is UTF-8, Windows-1250 or ISO-8859-2; the parser would assume Latin-1.
 */
final class Charset
{
    public static function toUtf8(string $bytes): string
    {
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }

        // Bytes that are Polish letters only in Windows-1250 (ą Ą Ś Ź ś ź).
        $from = preg_match('/[\xB9\xA5\x8C\x8F\x9C\x9F]/', $bytes) ? 'CP1250' : 'ISO-8859-2';
        $converted = iconv($from, 'UTF-8//IGNORE', $bytes);

        return false === $converted ? mb_scrub($bytes, 'UTF-8') : $converted;
    }
}
