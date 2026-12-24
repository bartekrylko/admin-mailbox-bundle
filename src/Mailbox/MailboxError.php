<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

/**
 * Something the person can fix or should know (a folder that is gone, an action that does not fit);
 * the message is a key of the "admin_mailbox" translation domain.
 */
final class MailboxError extends \InvalidArgumentException
{
    /** @param array<string, string|int> $parameters */
    public function __construct(string $key, public readonly array $parameters = [])
    {
        parent::__construct($key);
    }
}
