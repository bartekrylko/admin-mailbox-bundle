<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Tests\Twig;

use Bartekrylko\AdminMailboxBundle\Twig\MailboxAssets;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Asset\Package;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Asset\VersionStrategy\EmptyVersionStrategy;
use Symfony\Component\Asset\VersionStrategy\StaticVersionStrategy;

final class MailboxAssetsTest extends TestCase
{
    public function testTheAddressCarriesTheContentsOfTheFile(): void
    {
        $assets = new MailboxAssets(new Packages(new Package(new EmptyVersionStrategy())));
        $hash = hash_file('xxh3', __DIR__ . '/../../public/mail.css');

        self::assertSame('bundles/adminmailbox/mail.css?v=' . $hash, $assets->url('mail.css'));
    }

    public function testAVersionOfTheApplicationIsKept(): void
    {
        $assets = new MailboxAssets(new Packages(new Package(new StaticVersionStrategy('7'))));

        self::assertStringStartsWith('bundles/adminmailbox/mail.js?7&v=', $assets->url('mail.js'));
    }

    public function testAMissingFileIsAnError(): void
    {
        $this->expectException(\LogicException::class);

        (new MailboxAssets(new Packages(new Package(new EmptyVersionStrategy()))))->url('missing.css');
    }

    public function testTemplatesLinkNoFileWithoutItsVersion(): void
    {
        foreach (glob(__DIR__ . '/../../templates/*.twig') ?: [] as $template) {
            self::assertStringNotContainsString("asset('bundles/", (string) file_get_contents($template), basename($template));
        }
    }
}
