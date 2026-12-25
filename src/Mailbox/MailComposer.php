<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\InvalidArgumentException as MimeInvalidArgument;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Component\Mime\Header\MailboxListHeader;

/**
 * Turns what was typed into the panel into a message, and builds the texts of
 * replies and forwards.
 */
final class MailComposer
{
    public const MAX_RECIPIENTS = 25;

    public static function replySubject(string $original): string
    {
        $original = trim($original);

        return preg_match('/^(re|odp)\s*:/i', $original) ? $original : trim('Re: '.$original);
    }

    public static function forwardSubject(string $original): string
    {
        $original = trim($original);

        return preg_match('/^(fwd?|pd)\s*:/i', $original) ? $original : trim('Fwd: '.$original);
    }

    /**
     * @param string $intro the line above the quoted text ("…, Jan wrote:")
     */
    public static function quote(string $text, string $intro): string
    {
        if ('' === trim($text)) {
            return '';
        }

        $lines = array_map(
            static fn(string $line): string => '> ' . $line,
            preg_split('/\R/u', rtrim($text)) ?: [],
        );

        return "\n\n" . $intro . "\n" . implode("\n", $lines);
    }

    /**
     * @param array{title: string, from: string, date: string, subject: string, to: string} $labels
     */
    public static function forwarded(string $text, string $from, string $to, string $subject, string $date, array $labels): string
    {
        return "\n\n---------- " . $labels['title'] . " ----------\n"
            . $labels['from'] . ': ' . $from . "\n"
            . ('' !== $date ? $labels['date'] . ': ' . $date . "\n" : '')
            . $labels['subject'] . ': ' . $subject . "\n"
            . $labels['to'] . ': ' . $to . "\n\n"
            . rtrim($text);
    }

    /**
     * The reply as it opens in the editor: room to write on top, then the quoted message, as webmail does.
     *
     * @param string $quoted editor HTML of the answered message (OutgoingHtml)
     */
    public static function quoteHtml(string $quoted, string $intro): string
    {
        if ('' === trim(strip_tags($quoted))) {
            return '';
        }

        return '<div><br></div><div><br></div><div>'.self::escape($intro).'</div><blockquote>'.$quoted.'</blockquote>';
    }

    /**
     * @param array{title: string, from: string, date: string, subject: string, to: string} $labels
     */
    public static function forwardedHtml(string $quoted, string $from, string $to, string $subject, string $date, array $labels): string
    {
        $lines = ['---------- '.$labels['title'].' ----------', $labels['from'].': '.$from];
        if ('' !== $date) {
            $lines[] = $labels['date'].': '.$date;
        }
        $lines[] = $labels['subject'].': '.$subject;
        $lines[] = $labels['to'].': '.$to;

        return '<div><br></div><div><br></div>'
            .implode('', array_map(static fn (string $line): string => '<div>'.self::escape($line).'</div>', $lines))
            .'<div><br></div>'.$quoted;
    }

    /**
     * Whether the reply has something of its own besides the quoted text and its intro line.
     */
    public static function hasOwnText(string $body, string $intro, string $signature = ''): bool
    {
        if ('' !== trim($signature)) {
            $body = str_replace(trim($signature), '', $body);
        }
        $own = array_filter(
            preg_split('/\R/u', $body) ?: [],
            static fn(string $line): bool => !str_starts_with(ltrim($line), '>') && trim($line) !== trim($intro) && '--' !== trim($line),
        );

        return mb_strlen(trim(implode("\n", $own))) >= 2;
    }

    /**
     * "a@x.pl, "Kowalski, Jan" <b@y.pl>; c@z.pl". Address::create() rejects anything
     * that is not an address, so a header cannot be smuggled in.
     *
     * @return list<Address>
     */
    public static function recipients(string $list): array
    {
        preg_match_all('/(?:"(?:\\\\.|[^"\\\\])*"|<[^<>]*>|[^,;"<]+)+/', $list, $matches);
        $addresses = [];

        foreach ($matches[0] as $entry) {
            if ('' !== $entry = trim($entry)) {
                try {
                    $address = Address::create($entry);
                } catch (MimeInvalidArgument $e) {
                    // Newer symfony/mime refuses control characters with this exception instead.
                    throw new RfcComplianceException($e->getMessage(), 0, $e);
                }
                $addresses[strtolower($address->getAddress())] = $address;
            }
        }

        // Anything the pattern could not take apart (an unclosed quote or bracket) must not be dropped silently.
        if ('' !== trim((string) preg_replace('/(?:"(?:\\\\.|[^"\\\\])*"|<[^<>]*>|[^,;"<]+)+|[,;\s]+/', '', $list))) {
            throw new RfcComplianceException('Unreadable recipient list.');
        }

        if (\count($addresses) > self::MAX_RECIPIENTS) {
            throw new MailboxError('error.too_many_recipients', ['{max}' => self::MAX_RECIPIENTS]);
        }

        return array_values($addresses);
    }

    /**
     * @param array{to?:string,cc?:string,bcc?:string,subject?:string,body?:string,html?:string} $form html: cleaned by OutgoingHtml, body: its text
     * @param list<array{name:string,contents:string,type:string}>                 $files
     * @param list<string>                                                         $references message ids without angle brackets, oldest first
     */
    public static function email(string $from, string $fromName, array $form, array $files = [], ?string $inReplyTo = null, array $references = []): Email
    {
        $email = (new Email())
            ->from(new Address($from, $fromName))
            ->subject(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $form['subject'] ?? '')))
            ->text($form['body'] ?? '');

        if ('' !== ($form['html'] ?? '')) {
            $email->html(OutgoingHtml::document($form['html']));
        }

        foreach (['to', 'cc', 'bcc'] as $field) {
            if ([] !== $addresses = self::recipients($form[$field] ?? '')) {
                $email->{$field}(...$addresses);
            }
        }

        foreach ($files as $file) {
            $name = trim((string) preg_replace('#[\x00-\x1F\x7F/\\\\"]+#', ' ', $file['name'])) ?: 'attachment';
            $type = preg_match('#^[\w.+-]+/[\w.+-]+$#', $file['type']) ? $file['type'] : 'application/octet-stream';
            $email->attach($file['contents'], $name, $type);
        }

        $inReplyTo = self::messageId($inReplyTo);
        if (null !== $inReplyTo) {
            $email->getHeaders()->addTextHeader('In-Reply-To', '<'.$inReplyTo.'>');
            $chain = array_values(array_unique(array_filter(array_map(self::messageId(...), [...$references, $inReplyTo]))));
            // The first id names the start of the conversation; mail programs thread by it.
            $kept = \count($chain) > 10 ? [$chain[0], ...\array_slice($chain, -9)] : $chain;
            $email->getHeaders()->addTextHeader('References', implode(' ', array_map(
                static fn (string $id): string => '<'.$id.'>',
                $kept
            )));
        }

        return $email;
    }

    /**
     * The copy kept in "Sent" or "Drafts" has to remember the hidden recipients,
     * which the message put on the wire leaves out.
     */
    public static function withBcc(string $raw, Email $email): string
    {
        return [] === $email->getBcc() ? $raw : (new MailboxListHeader('Bcc', $email->getBcc()))->toString()."\r\n".$raw;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE);
    }

    private static function messageId(?string $id): ?string
    {
        $id = trim((string) $id, " \t<>");

        return preg_match('/^[^\s<>]+$/', $id) ? $id : null;
    }
}
