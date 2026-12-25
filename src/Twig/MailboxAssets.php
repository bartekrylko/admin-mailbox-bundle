<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Twig;

use Symfony\Component\Asset\Packages;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Addresses of the package's styles and scripts. They change with the contents of the file, so a browser
 * that keeps them for days never shows a new page with old styles, whatever the application does with assets.
 */
final class MailboxAssets extends AbstractExtension
{
    private const PUBLIC_DIR = __DIR__ . '/../../public/';

    public function __construct(private readonly Packages $packages) {}

    public function getFunctions(): array
    {
        return [new TwigFunction('mailbox_asset', $this->url(...))];
    }

    public function url(string $file): string
    {
        $path = self::PUBLIC_DIR . $file;
        if (!is_file($path)) {
            throw new \LogicException(\sprintf('The package has no file "%s".', $file));
        }

        $url = $this->packages->getUrl('bundles/adminmailbox/' . $file);

        return $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . hash_file('xxh3', $path);
    }
}
