<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Tests\Mailbox;

use Bartekrylko\AdminMailboxBundle\Mailbox\TimedImapStream;
use PHPUnit\Framework\TestCase;

final class TimedImapStreamTest extends TestCase
{
    public function testReadingFromASilentServerStopsAfterTheTimeout(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);

        $stream = new TimedImapStream();
        $stream->open('tcp', '127.0.0.1', $port, 1);
        $start = microtime(true);
        $line = $stream->fgets();

        self::assertFalse($line);
        self::assertLessThan(3.0, microtime(true) - $start);
        $stream->close();
    }
}
