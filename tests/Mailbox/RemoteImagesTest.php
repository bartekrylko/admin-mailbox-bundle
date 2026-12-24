<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Tests\Mailbox;

use Bartekrylko\AdminMailboxBundle\Mailbox\RemoteImages;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class RemoteImagesTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private const HOSTS = ['img.example.com' => '93.184.216.34', 'inside.example.com' => '127.0.0.1', 'lan.example.com' => '10.0.0.5'];

    public function testOnlyPublicWebAddressesAreAllowed(): void
    {
        self::assertTrue(RemoteImages::allowed('https://img.example.com/a.png'));
        self::assertTrue(RemoteImages::allowed('http://img.example.com:80/a.png?x=1'));

        foreach ([
            'file:///etc/passwd', 'ftp://img.example.com/a', 'data:image/png;base64,AA', 'http://127.0.0.1/a', 'http://[::1]/a',
            'http://2130706433/a', 'http://localhost/a', 'http://php/a', 'http://db.internal/a', 'https://img.example.com:8085/a',
            'https://user:pass@img.example.com/a', 'http://169.254.169.254/latest/meta-data',
        ] as $url) {
            self::assertFalse(RemoteImages::allowed($url), $url);
        }
    }

    public function testKeepsOnlyRealImages(): void
    {
        $images = $this->images(static fn (string $method, string $url): MockResponse => match (parse_url($url, \PHP_URL_PATH)) {
            '/ok.png' => new MockResponse(base64_decode(self::PNG), ['response_headers' => ['Content-Type' => 'text/plain']]),
            '/page.png' => new MockResponse('<html><script>alert(1)</script>', ['response_headers' => ['Content-Type' => 'image/png']]),
            '/vector.svg' => new MockResponse('<svg xmlns="http://www.w3.org/2000/svg"/>', ['response_headers' => ['Content-Type' => 'image/svg+xml']]),
            '/huge.png' => new MockResponse(base64_decode(self::PNG).str_repeat('0', 4 * 1024 * 1024)),
            default => new MockResponse('', ['http_code' => 404]),
        });

        $result = $images->fetch(array_map(
            static fn (string $path): string => 'https://img.example.com'.$path,
            ['/ok.png', '/page.png', '/vector.svg', '/huge.png', '/gone.png']
        ));

        self::assertSame(['https://img.example.com/ok.png' => 'data:image/png;base64,'.self::PNG], $result);
    }

    public function testNeverReachesThePrivateNetwork(): void
    {
        $asked = [];
        $images = $this->images(static function (string $method, string $url) use (&$asked): MockResponse {
            $asked[] = $url;

            return str_ends_with($url, '/jump')
                ? new MockResponse('', ['http_code' => 302, 'redirect_url' => 'http://inside.example.com/secret'])
                : new MockResponse(base64_decode(self::PNG));
        });

        $result = $images->fetch(['https://inside.example.com/a', 'https://lan.example.com/b', 'https://img.example.com/jump']);

        self::assertSame([], $result);
        self::assertSame(['https://img.example.com/jump'], $asked);
    }

    public function testFollowsARedirectToAnotherPublicAddress(): void
    {
        $images = $this->images(static fn (string $method, string $url): MockResponse => str_ends_with($url, '/short')
            ? new MockResponse('', ['http_code' => 301, 'redirect_url' => 'https://img.example.com/long.png'])
            : new MockResponse(base64_decode(self::PNG)));

        self::assertSame(
            ['https://img.example.com/short' => 'data:image/png;base64,'.self::PNG],
            $images->fetch(['https://img.example.com/short'])
        );
    }

    private function images(callable $server): RemoteImages
    {
        return new RemoteImages(new MockHttpClient($server), self::HOSTS);
    }
}
