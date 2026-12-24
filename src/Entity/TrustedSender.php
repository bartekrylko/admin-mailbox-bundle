<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A sender whose outside pictures the mail reader shows without asking. */
#[ORM\Entity]
#[ORM\Table(name: 'mail_trusted_senders')]
#[ORM\UniqueConstraint(name: 'uniq_mail_trusted_sender', columns: ['email'])]
class TrustedSender
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(type: 'string', length: 190)]
        private string $email,
    ) {}

    public function email(): string
    {
        return $this->email;
    }
}
