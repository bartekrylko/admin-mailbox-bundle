<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Tests\Mailbox;

use Bartekrylko\AdminMailboxBundle\Mailbox\Charset;
use Bartekrylko\AdminMailboxBundle\Mailbox\MailboxError;
use Bartekrylko\AdminMailboxBundle\Mailbox\MailboxSettings;
use Bartekrylko\AdminMailboxBundle\Mailbox\MailComposer;
use Bartekrylko\AdminMailboxBundle\Mailbox\MailHtml;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Exception\RfcComplianceException;

final class MailboxTest extends TestCase
{
    public function testUsesTheSendingAccountForImap(): void
    {
        $settings = MailboxSettings::fromDsn(null, 'smtps://contact%40example.com:p%40ss@mail.example.com:465');

        self::assertSame(
            ['mail.example.com', 993, 'contact@example.com', 'p@ss', 'ssl'],
            [$settings->host, $settings->port, $settings->username, $settings->password, $settings->encryption]
        );
    }

    public function testOverrideAndMissingAccount(): void
    {
        $settings = MailboxSettings::fromDsn('imap://a%40b.pl:x@localhost:1143', 'null://null');

        self::assertSame(['localhost', 1143, ''], [$settings->host, $settings->port, $settings->encryption]);
        self::assertNull(MailboxSettings::fromDsn(null, 'null://null'));
        self::assertNull(MailboxSettings::fromDsn('', 'smtp://localhost:25'));
    }

    public function testReadsPolishTextWithoutADeclaredCharset(): void
    {
        $text = 'Zażółć gęślą jaźń ŁÓDŹ Śląsk';

        self::assertSame($text, Charset::toUtf8($text));
        self::assertSame($text, Charset::toUtf8((string) iconv('UTF-8', 'CP1250', $text)));
        self::assertSame($text, Charset::toUtf8((string) iconv('UTF-8', 'ISO-8859-2', $text)));
    }

    public function testReplyKeepsTheThread(): void
    {
        $email = MailComposer::email('contact@example.com', 'Example', ['to' => 'jan@example.com', 'subject' => "Re: Order\r\nBcc: x@y.pl", 'body' => 'Dzień dobry'], [], '<b@x>', ['<a@x>']);

        self::assertSame('<b@x>', $email->getHeaders()->get('In-Reply-To')->getBodyAsString());
        self::assertSame('<a@x> <b@x>', $email->getHeaders()->get('References')->getBodyAsString());
        self::assertSame('Re: Order Bcc: x@y.pl', $email->getSubject());
        self::assertSame([], $email->getBcc());
    }

    public function testReadsRecipientLists(): void
    {
        $list = MailComposer::recipients('a@x.pl, "Kowalski, Jan" <b@y.pl>; A@X.pl');

        self::assertSame(['A@X.pl', 'b@y.pl'], array_map(static fn ($a) => $a->getAddress(), $list));
        self::assertSame('Kowalski, Jan', $list[1]->getName());
        self::assertSame([], MailComposer::recipients(' , '));
    }

    public function testKeepsHiddenRecipientsInTheStoredCopy(): void
    {
        $email = MailComposer::email('contact@example.com', 'Example', ['to' => 'a@x.pl', 'bcc' => 'ukryty@y.pl', 'subject' => 's', 'body' => 'b']);

        self::assertStringStartsWith("Bcc: ukryty@y.pl\r\n", MailComposer::withBcc($email->toString(), $email));
        self::assertStringNotContainsString('ukryty@y.pl', $email->toString());
    }

    public function testAttachmentNamesAndTypesAreCleaned(): void
    {
        $email = MailComposer::email('contact@example.com', 'Example', ['to' => 'a@x.pl'], [['name' => "..\r\n/x\".pdf", 'contents' => 'x', 'type' => "bad\r\nX: y"]]);
        $file = $email->getAttachments()[0];

        self::assertSame('.. x .pdf', $file->getFilename());
        self::assertSame('application/octet-stream', $file->getMediaType().'/'.$file->getMediaSubtype());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRecipients')]
    public function testRejectsAnInvalidRecipient(string $list): void
    {
        $this->expectException(RfcComplianceException::class);
        MailComposer::recipients($list);
    }

    public static function invalidRecipients(): iterable
    {
        yield 'header injection' => ["jan@example.com\r\nBcc: x@y.pl"];
        yield 'not an address' => ['jan'];
        yield 'unclosed bracket' => ['a@x.pl, <b@y.pl'];
        yield 'unclosed quote' => ['"Jan a@x.pl'];
    }

    public function testSubjectQuoteForwardAndOwnText(): void
    {
        self::assertSame('Re: Pytanie', MailComposer::replySubject('Pytanie'));
        self::assertSame('RE: Pytanie', MailComposer::replySubject('RE: Pytanie'));
        self::assertSame('Fwd: Pytanie', MailComposer::forwardSubject('Pytanie'));
        $labels = ['title' => 'Przekazana wiadomość', 'from' => 'Od', 'date' => 'Data', 'subject' => 'Temat', 'to' => 'Do'];
        self::assertStringContainsString("---------- Przekazana wiadomość ----------\nOd: Jan\nTemat: Temat\n", MailComposer::forwarded('Treść', 'Jan', 'a@x.pl', 'Temat', '', $labels));

        $intro = '20.12.2026 10:00, Jan napisał(a):';
        $quote = MailComposer::quote("Cześć\nJan", $intro);
        self::assertStringContainsString($intro . "\n> Cześć\n> Jan", $quote);
        self::assertFalse(MailComposer::hasOwnText($quote, $intro));
        self::assertTrue(MailComposer::hasOwnText('Dziękuję.' . $quote, $intro));
        self::assertSame('', MailComposer::quote(" \n", $intro));
    }

    public function testTheSenderNameComesFromTheApplication(): void
    {
        $email = MailComposer::email('hello@example.org', 'Example Shop', ['to' => 'a@x.pl', 'subject' => 's', 'body' => 'b']);

        self::assertSame('"Example Shop" <hello@example.org>', $email->getFrom()[0]->toString());
    }

    public function testTooManyRecipientsIsAMailboxError(): void
    {
        try {
            MailComposer::recipients(implode(',', array_map(static fn(int $i): string => "a{$i}@x.pl", range(1, MailComposer::MAX_RECIPIENTS + 1))));
            self::fail('Expected a MailboxError.');
        } catch (MailboxError $e) {
            self::assertSame('error.too_many_recipients', $e->getMessage());
            self::assertSame(['{max}' => MailComposer::MAX_RECIPIENTS], $e->parameters);
        }
    }

    public function testReceivedHtmlCannotRunOrLoadAnything(): void
    {
        $view = MailHtml::render(
            '<html><head><meta http-equiv="refresh" content="0;url=https://evil.example"><base href="https://evil.example/">'
            .'<style>.a{background:url(https://cdn.example/bg.png)}</style></head><body onload="x()">'
            .'<script>alert(1)</script><iframe src="https://evil.example"></iframe>'
            .'<img src="https://tracker.example/p.gif?a=1&amp;b=2" srcset="https://tracker.example/2x.gif 2x" onerror="x()">'
            .'<img src="cid:logo@x"><img src="/admin/logo.png">'
            .'<a href="javascript:alert(1)">js</a><a href=" JaVa&#9;script:alert(1)">js2</a><a href="/admin">rel</a><a href="https://example.com/" target="_self">ok</a>'
            .'<p style="background-image:url(\'//cdn.example/x.png\')">Zażółć</p></body></html>',
            ['logo@x' => 'data:image/png;base64,AAAA']
        );
        $document = $view['document'];

        self::assertStringContainsString("default-src 'none'", $document);
        foreach (['<script', '<iframe', 'refresh', 'evil.example', 'onload', 'onerror', 'srcset', 'javascript:', 'href="/admin', 'src="/admin', 'tracker.example', 'cdn.example', '_self'] as $unwanted) {
            self::assertStringNotContainsStringIgnoringCase($unwanted, $document, $unwanted);
        }
        self::assertStringContainsString('src="data:image/png;base64,AAAA"', $document);
        self::assertStringContainsString('href="https://example.com/" target="_blank" rel="noopener noreferrer"', $document);
        self::assertSame('Zażółć', html_entity_decode(preg_match('#<p[^>]*>(.*?)</p>#', $document, $m) ? $m[1] : '', \ENT_QUOTES | \ENT_HTML5));
        self::assertEqualsCanonicalizing(
            ['https://cdn.example/bg.png', 'https://tracker.example/p.gif?a=1&b=2', 'https://cdn.example/x.png'],
            $view['remote']
        );
    }

    public function testStylesSurviveTheCleaning(): void
    {
        $view = MailHtml::render('<html><head><style>.a > b::after { content: "&" }</style></head><body><p>x</p></body></html>');

        self::assertStringContainsString('.a > b::after { content: "&" }', $view['document']);
    }

    public function testRequestedPicturesGoInline(): void
    {
        $view = MailHtml::render('<img src="https://cdn.example/a.png">', [], ['https://cdn.example/a.png' => 'data:image/png;base64,BBBB']);

        self::assertStringContainsString('src="data:image/png;base64,BBBB"', $view['document']);
        self::assertStringNotContainsString('cdn.example', $view['document']);
    }

    public function testPlainTextIsEscapedAndLinked(): void
    {
        $view = MailHtml::render(MailHtml::fromText('<b>x</b> zobacz https://example.com/item/1?a=1&b=2.'));

        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $view['document']);
        self::assertStringContainsString('href="https://example.com/item/1?a=1&amp;b=2" target="_blank"', $view['document']);
    }
}
