<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

use Bartekrylko\AdminMailboxBundle\Entity\TrustedSender;
use Doctrine\ORM\EntityManagerInterface;

final class TrustedSenders
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function has(string $email): bool
    {
        return null !== $this->find($email);
    }

    public function add(string $email): void
    {
        $email = mb_strtolower(trim($email));

        if ('' !== $email && mb_strlen($email) <= 190 && null === $this->find($email)) {
            $this->em->persist(new TrustedSender($email));
            $this->em->flush();
        }
    }

    public function remove(string $email): void
    {
        if (null !== $sender = $this->find($email)) {
            $this->em->remove($sender);
            $this->em->flush();
        }
    }

    private function find(string $email): ?TrustedSender
    {
        return $this->em->getRepository(TrustedSender::class)->findOneBy(['email' => mb_strtolower(trim($email))]);
    }
}
