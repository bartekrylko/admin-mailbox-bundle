<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Tests\Mailbox;

use Bartekrylko\AdminMailboxBundle\Mailbox\MailComposer;
use Bartekrylko\AdminMailboxBundle\Mailbox\MailHtml;
use Bartekrylko\AdminMailboxBundle\Mailbox\SearchQuery;
use Bartekrylko\AdminMailboxBundle\Mailbox\Threads;
use PHPUnit\Framework\TestCase;

final class ConversationTest extends TestCase
{
    public function testRepliesJoinTheirConversationEvenWhenTheFirstMailIsMissing(): void
    {
        $groups = Threads::group([
            ['n' => 1, 'messageId' => 'A@x', 'refs' => []],
            ['n' => 2, 'messageId' => 'b@x', 'refs' => ['a@x']],
            ['n' => 3, 'messageId' => 'c@x', 'refs' => []],
            ['n' => 4, 'messageId' => 'd@x', 'refs' => ['gone@x', 'b@x']],
            ['n' => 5, 'messageId' => 'e@x', 'refs' => ['gone2@x']],
            ['n' => 6, 'messageId' => 'f@x', 'refs' => ['gone2@x']],
        ]);

        self::assertSame([[1, 2, 4], [3], [5, 6]], array_map(static fn (array $group): array => array_column($group, 'n'), $groups));
    }

    public function testTheSameSubjectAloneDoesNotJoinAndMailWithoutIdStandsAlone(): void
    {
        $groups = Threads::group([
            ['subject' => 'Order', 'messageId' => null, 'refs' => []],
            ['subject' => 'Order', 'messageId' => null, 'refs' => []],
            ['subject' => 'Order', 'messageId' => 'x@y', 'refs' => []],
        ]);

        self::assertCount(3, $groups);
    }

    public function testReadsTheIdsFromTheHeaders(): void
    {
        self::assertSame(['a@x', 'b@x', 'c@x'], Threads::ids("<a@x>\r\n <B@x>", '<c@x> <b@x>'));
        self::assertSame([], Threads::ids(null, null));
    }

    public function testSearchUnderstandsWebmailOperators(): void
    {
        self::assertSame([
            ['from', 'jan@example.com'],
            ['subject', 'Faktura za grudzień'],
            ['unseen'],
            ['flagged'],
            ['header', 'multipart/mixed'],
            ['since', '2026-12-01'],
            ['before', '2026-12-31'],
            ['text', 'zwrot'],
        ], SearchQuery::parse('from:jan@example.com subject:"Faktura za grudzień" is:unread is:starred has:attachment after:2026-12-01 before:2026-12-31 zwrot'));
    }

    public function testUnknownOperatorsAndBadDatesAreSearchedAsText(): void
    {
        self::assertSame(
            [['text', 'order:15'], ['text', 'after:yesterday'], ['text', 'is:important']],
            SearchQuery::parse("order:15\r\nafter:yesterday is:important"),
        );
        self::assertSame([], SearchQuery::parse('   '));
    }

    public function testTheQuotedHistoryOfAnHtmlMailFoldsAway(): void
    {
        $html = '<p>Dziękuję, działa.</p><div>W dniu 24.12 Jan napisał:</div><blockquote><p>Czy to działa?</p></blockquote>';
        $document = MailHtml::render($html, [], [], 'Show quoted text')['document'];

        self::assertMatchesRegularExpression('#Dziękuję, działa\.</p><details class="mail-quote"><summary title="Show quoted text"[^>]*>.*W dniu 24\.12 Jan napisał:.*<blockquote>#s', $document);
    }

    public function testAQuoteInTheMiddleOfTheMailStaysOpen(): void
    {
        $html = '<p>Jak pisałeś:</p><blockquote><p>cena 10 zł</p></blockquote><p>Zgadzam się.</p>';

        self::assertStringNotContainsString('<details', MailHtml::render($html, [], [], 'Show quoted text')['document']);
        self::assertStringNotContainsString('<details', MailHtml::render('<blockquote>only a quote</blockquote>', [], [], 'Show quoted text')['document']);
    }

    public function testTheQuotedLinesOfAPlainMailFoldAway(): void
    {
        $html = MailHtml::fromText("Dziękuję.\n\nJan <jan@example.com> napisał:\n> Czy to działa?\n> <b>tak</b>", 'Show quoted text');

        self::assertStringContainsString('Dziękuję.', $html);
        self::assertMatchesRegularExpression('#<details class="mail-quote">.*Jan &lt;jan@example\.com&gt; napisał:.*&gt; &lt;b&gt;tak&lt;/b&gt;#s', $html);
        self::assertStringNotContainsString('<details', MailHtml::fromText("> only a quote\n> here", 'Show quoted text'));
    }

    public function testALongConversationKeepsItsFirstMessageInReferences(): void
    {
        $references = array_map(static fn (int $n): string => "m{$n}@x", range(1, 14));
        $email = MailComposer::email('contact@example.com', 'Example', ['to' => 'jan@example.com', 'subject' => 'Re: Order', 'body' => 'Tak'], [], 'm15@x', $references);
        $kept = explode(' ', $email->getHeaders()->get('References')->getBodyAsString());

        self::assertCount(10, $kept);
        self::assertSame('<m1@x>', $kept[0]);
        self::assertSame('<m15@x>', $kept[9]);
        self::assertSame('<m7@x>', $kept[1]);
    }

    public function testTheSignatureAloneIsNotAReply(): void
    {
        $intro = 'Jan napisał:';
        $signature = "Zespół pomocy\nexample.com";
        $body = "\n\n-- \n{$signature}\n\n{$intro}\n> Pytanie";

        self::assertFalse(MailComposer::hasOwnText($body, $intro, $signature));
        self::assertTrue(MailComposer::hasOwnText("Tak, działa.\n".$body, $intro, $signature));
    }
}
