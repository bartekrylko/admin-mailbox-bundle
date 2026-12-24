<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Tests\Mailbox;

use Bartekrylko\AdminMailboxBundle\Mailbox\MailComposer;
use Bartekrylko\AdminMailboxBundle\Mailbox\OutgoingHtml;
use PHPUnit\Framework\TestCase;

final class OutgoingHtmlTest extends TestCase
{
    public function testOnlyFormattingEveryMailProgramShowsIsKept(): void
    {
        $clean = OutgoingHtml::clean(
            '<div style="color:red" onclick="x()">Hi <b>bold</b> <span style="font-size:40px">big</span></div>'
            .'<script>alert(1)</script><style>div{}</style><img src="https://tracker.example/p.gif">'
            .'<a href="javascript:alert(1)">js</a> <a href="https://example.com/" target="_self">ok</a> <a href="/admin">rel</a>'
            .'<blockquote><ul><li>one</li></ul></blockquote>'
        );

        self::assertSame(
            '<div>Hi <b>bold</b> big</div><a>js</a> <a href="https://example.com/">ok</a> <a>rel</a><blockquote><ul><li>one</li></ul></blockquote>',
            $clean,
        );
    }

    public function testAReceivedNewsletterKeepsItsTextOnSeparateLines(): void
    {
        $html = OutgoingHtml::fromReceived('<html><head><title>T</title><style>p{}</style></head><body><table width="600" style="x" border="0"><tr><td bgcolor="red">Left</td><td>Right</td></tr></table><h1>Head</h1><p>Para<br>line</p></body></html>');

        self::assertSame('<table border="0"><tbody><tr><td>Left</td><td>Right</td></tr></tbody></table><div><b>Head</b></div><p>Para<br />line</p>', $html, 'columns, a bold heading, no page title');
    }

    public function testPolishLettersDoNotBreakLines(): void
    {
        // The second byte of "ą" is 0x85, which a byte-wise \R takes for a line break.
        self::assertSame('<div>pojawiają się</div>', OutgoingHtml::fromText("pojawiają się\n"));
        self::assertSame("\n\nx:\n> pojawiają się", MailComposer::quote('pojawiają się', 'x:'));
    }

    public function testPreformattedTextKeepsItsLines(): void
    {
        self::assertSame("a\nb", OutgoingHtml::text(OutgoingHtml::fromReceived("<pre>a\nb</pre>")));
    }

    public function testOutlookGetsEveryStyleOnTheElement(): void
    {
        $html = OutgoingHtml::document('<p>a</p><ul><li>b</li></ul><ol><li>c</li></ol><blockquote>d</blockquote>');

        self::assertStringContainsString('<meta http-equiv="Content-Type" content="text/html; charset=utf-8">', $html);
        self::assertStringContainsString('<p style="margin:0 0 1em 0">', $html);
        self::assertStringContainsString('<ul style="margin-top:0;margin-bottom:0">', $html);
        self::assertStringContainsString('<ol style="margin-top:0;margin-bottom:0">', $html);
        self::assertStringNotContainsString('<style', $html);
        self::assertStringNotContainsString('line-height', $html);
    }

    public function testALineOfTheEditorStillWraps(): void
    {
        self::assertSame(
            "<div>Dzień dobry, <b>klucz</b> i <i>x</i> a\u{00A0}\u{00A0}b</div><div>\u{00A0}</div>",
            OutgoingHtml::clean("<div>Dzień dobry,&nbsp;<b>klucz</b>&nbsp;i&nbsp;<i>x</i> a&nbsp;&nbsp;b</div><div>&nbsp;</div>"),
        );
    }

    public function testSpacesTypedInTheEditorSurviveAndSourceIndentsDoNot(): void
    {
        self::assertSame("<div>a\u{00A0} b</div>", OutgoingHtml::clean("<div>a  b\u{200B}</div>"));
        self::assertSame('<p>Dzień dobry, poniżej</p>', OutgoingHtml::fromReceived("<p>Dzień dobry,\n      poniżej</p>"));
        self::assertSame('<p>a <b>b</b></p><ul><li>c</li></ul>', OutgoingHtml::fromReceived("<p>a <b>b</b></p>\n  <ul>\n <li>c</li>\n</ul>\n"));
    }

    public function testAPictureLeavesOnlyWhatItShows(): void
    {
        self::assertSame('<div>[Logo]x</div>', OutgoingHtml::fromReceived('<div><img src="https://example.org/l.png" alt="Logo"><img src="https://t.example/p.gif">x</div>'));
    }

    public function testPlainTextBecomesEscapedLines(): void
    {
        self::assertSame('<div>a &lt;b&gt;</div><div><br></div><div>c</div>', OutgoingHtml::fromText("a <b>\n\nc\n"));
    }

    public function testTheTextPartQuotesWithAnglesAndTheHtmlPartStylesTheQuote(): void
    {
        $body = MailComposer::quoteHtml('<div>Original</div>', '24.12.2026 10:00, Ann <ann@example.com> wrote:');

        self::assertStringStartsWith('<div><br></div><div><br></div><div>24.12.2026 10:00, Ann &lt;ann@example.com&gt; wrote:</div>', $body);
        self::assertStringContainsString('> Original', OutgoingHtml::text('<div>Mine</div>'.$body));
        self::assertTrue(MailComposer::hasOwnText(OutgoingHtml::text('<div>Mine</div>'.$body), '24.12.2026 10:00, Ann <ann@example.com> wrote:'));
        self::assertFalse(MailComposer::hasOwnText(OutgoingHtml::text($body), '24.12.2026 10:00, Ann <ann@example.com> wrote:'));
        self::assertStringContainsString('<blockquote style="margin:0 0 0 6px;border-left:1px solid #cccccc;padding-left:8px">', OutgoingHtml::document($body));
    }

    public function testAnEmptyQuoteGivesAnEmptyReply(): void
    {
        self::assertSame('', MailComposer::quoteHtml('<div><br></div>', 'x wrote:'));
    }

    public function testAForwardCarriesTheEscapedHeadersAboveTheMessage(): void
    {
        $html = MailComposer::forwardedHtml('<div>Body</div>', 'Ann <ann@example.com>', 'b@example.com', 'Hi <there>', '', [
            'title' => 'Forwarded message', 'from' => 'From', 'date' => 'Date', 'subject' => 'Subject', 'to' => 'To',
        ]);

        self::assertStringContainsString('<div>From: Ann &lt;ann@example.com&gt;</div>', $html);
        self::assertStringNotContainsString('Date:', $html, 'no date line without a date');
        self::assertStringContainsString('<div>Subject: Hi &lt;there&gt;</div>', $html);
        self::assertStringEndsWith('<div><br></div><div>Body</div>', $html);
    }

    public function testAMailWrittenInTheEditorGoesOutAsHtmlWithItsText(): void
    {
        $email = MailComposer::email('contact@example.com', 'Example', ['to' => 'a@example.org', 'subject' => 's', 'body' => 'Hello bold', 'html' => '<div>Hello <b>bold</b></div>']);

        self::assertSame('Hello bold', $email->getTextBody());
        self::assertIsString($email->getHtmlBody());
        self::assertStringContainsString('<div>Hello <b>bold</b></div>', $email->getHtmlBody());
        self::assertStringContainsString('font-family:Arial', $email->getHtmlBody());
    }

    public function testAPlainMailStaysPlain(): void
    {
        self::assertNull(MailComposer::email('contact@example.com', 'Example', ['to' => 'a@example.org', 'body' => 'x'])->getHtmlBody());
    }
}
