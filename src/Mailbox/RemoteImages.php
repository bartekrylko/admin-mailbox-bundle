<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fetches the outside pictures of a mail on the reader's behalf, so the sender
 * never sees the reader's address, cookies or browser. The addresses come from
 * strangers: only public web servers, only real raster images, limited in size.
 */
final class RemoteImages
{
    public const MAX_IMAGES = 50;
    private const MAX_BYTES = 3 * 1024 * 1024;
    private const MAX_TOTAL = 8 * 1024 * 1024;
    private const MAX_REDIRECTS = 3;
    private const DEADLINE = 15.0;
    private const TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp', 'image/avif', 'image/x-icon', 'image/vnd.microsoft.icon'];

    private readonly HttpClientInterface $http;

    /**
     * @param array<string,string> $resolve host => IP, for tests; the private network check applies to it as well
     */
    public function __construct(HttpClientInterface $http, private readonly array $resolve = [])
    {
        $this->http = new NoPrivateNetworkHttpClient($http);
    }

    public static function allowed(string $url): bool
    {
        $parts = parse_url($url);
        if (false === $parts || !\in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || !\in_array($parts['port'] ?? 443, [80, 443], true)) {
            return false;
        }

        $host = strtolower(rtrim($parts['host'] ?? '', '.'));

        // A real domain name: no bare IP, no single label, nothing that only means something locally.
        return str_contains($host, '.')
            && preg_match('/\.[a-z][a-z0-9-]+$/', $host)
            && !preg_match('/\.(local|localhost|internal|lan|home|arpa)$/', $host);
    }

    /**
     * @param list<string> $urls
     *
     * @return array<string,string> address => data: URI, only for pictures that arrived intact
     */
    public function fetch(array $urls): array
    {
        $pending = [];
        foreach (array_unique($urls) as $url) {
            if (\count($pending) < self::MAX_IMAGES && self::allowed($url)) {
                $pending[$url] = $url;
            }
        }

        $pictures = [];
        $total = 0;
        $deadline = microtime(true) + self::DEADLINE;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS && [] !== $pending && microtime(true) < $deadline; ++$hop) {
            $responses = [];
            foreach ($pending as $original => $url) {
                try {
                    $responses[] = $this->http->request('GET', $url, [
                        'max_redirects' => 0,
                        'timeout' => 5,
                        'max_duration' => max(1.0, $deadline - microtime(true)),
                        'headers' => ['Accept' => 'image/*', 'User-Agent' => 'Mozilla/5.0 (compatible; MailImageFetcher)'],
                        'user_data' => $original,
                    ] + ([] === $this->resolve ? [] : ['resolve' => $this->resolve]));
                } catch (ExceptionInterface) {
                    // Refused address (private network) or a malformed one: the picture stays blocked.
                }
            }

            $pending = [];
            $bodies = [];
            foreach ($this->http->stream($responses) as $response => $chunk) {
                $original = (string) $response->getInfo('user_data');

                try {
                    if ($chunk->isTimeout()) {
                        $response->cancel();
                    } elseif ($chunk->isFirst()) {
                        $status = $response->getStatusCode();
                        $next = (string) $response->getInfo('redirect_url');
                        if ($status >= 300 && $status < 400 && self::allowed($next)) {
                            $pending[$original] = $next;
                        }
                        if (200 !== $status) {
                            $response->cancel();
                        }
                    } else {
                        $piece = $chunk->getContent();
                        $bodies[$original] = ($bodies[$original] ?? '').$piece;
                        $total += \strlen($piece);

                        if (\strlen($bodies[$original]) > self::MAX_BYTES || $total > self::MAX_TOTAL) {
                            unset($bodies[$original]);
                            $response->cancel();
                        } elseif ($chunk->isLast()) {
                            // The bytes decide what it is, not the header the sender's server chose.
                            $type = (new \finfo(\FILEINFO_MIME_TYPE))->buffer($bodies[$original]);
                            if (\in_array($type, self::TYPES, true)) {
                                $pictures[$original] = 'data:'.$type.';base64,'.base64_encode($bodies[$original]);
                            }
                            unset($bodies[$original]);
                        }
                    }
                } catch (ExceptionInterface) {
                    unset($bodies[$original]);
                    $response->cancel();
                }
            }
        }

        return $pictures;
    }
}
