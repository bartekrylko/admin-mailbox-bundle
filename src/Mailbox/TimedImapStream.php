<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

use DirectoryTree\ImapEngine\Connection\Streams\ImapStream;

/** The library limits only connecting; without this a silent server is waited for as long as default_socket_timeout says. */
final class TimedImapStream extends ImapStream
{
    /** @param array<string, mixed> $options */
    public function open(string $transport, string $host, int $port, int $timeout, #[\SensitiveParameter] array $options = []): bool
    {
        return parent::open($transport, $host, $port, $timeout, $options) && $this->setTimeout($timeout);
    }
}
