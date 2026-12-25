<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A ready answer inserted into a mail with one click, or the signature added to every new mail. */
#[ORM\Entity]
#[ORM\Table(name: 'mail_templates')]
class MailTemplate
{
    public const SIGNATURE = 'signature';

    public const TEMPLATE = 'template';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(type: 'string', length: 16)]
        private string $kind,
        #[ORM\Column(type: 'string', length: 120)]
        private string $name,
        #[ORM\Column(type: 'text')]
        private string $html,
    ) {}

    public function id(): ?int
    {
        return $this->id;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function html(): string
    {
        return $this->html;
    }

    public function change(string $name, string $html): void
    {
        $this->name = $name;
        $this->html = $html;
    }
}
