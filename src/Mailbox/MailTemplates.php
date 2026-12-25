<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

use Bartekrylko\AdminMailboxBundle\Entity\MailTemplate;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ready answers and the signature, shared by everyone who uses the mailbox. HTML is kept
 * cleaned the same way as written mail, so it can go straight into the editor and out.
 */
final class MailTemplates
{
    public const MAX = 200;

    private const MAX_HTML = 100_000;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @return list<array{id:int,name:string,html:string}>
     */
    public function all(): array
    {
        $templates = $this->em->getRepository(MailTemplate::class)->findBy(['kind' => MailTemplate::TEMPLATE], ['name' => 'ASC']);

        return array_map(static fn (MailTemplate $t): array => ['id' => (int) $t->id(), 'name' => $t->name(), 'html' => $t->html()], $templates);
    }

    /**
     * @return array{id:int,name:string,html:string}
     */
    public function save(?int $id, string $name, string $html): array
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $name));
        $html = OutgoingHtml::clean($html);

        if ('' === $name || mb_strlen($name) > 120) {
            throw new MailboxError('error.template_name');
        }
        if ('' === OutgoingHtml::text($html) || \strlen($html) > self::MAX_HTML) {
            throw new MailboxError('error.template_text');
        }

        $template = null === $id ? null : $this->find($id);
        if (null !== $id && null === $template) {
            throw new MailboxError('error.template_gone');
        }
        if (null === $template) {
            if (\count($this->all()) >= self::MAX) {
                throw new MailboxError('error.too_many_templates', ['{max}' => self::MAX]);
            }
            $template = new MailTemplate(MailTemplate::TEMPLATE, $name, $html);
            $this->em->persist($template);
        } else {
            $template->change($name, $html);
        }
        $this->em->flush();

        return ['id' => (int) $template->id(), 'name' => $template->name(), 'html' => $template->html()];
    }

    public function delete(int $id): void
    {
        if (null !== $template = $this->find($id)) {
            $this->em->remove($template);
            $this->em->flush();
        }
    }

    public function signature(): string
    {
        return $this->em->getRepository(MailTemplate::class)->findOneBy(['kind' => MailTemplate::SIGNATURE])?->html() ?? '';
    }

    /** An empty text removes the signature. */
    public function saveSignature(string $html): void
    {
        $html = OutgoingHtml::clean($html);
        if (\strlen($html) > self::MAX_HTML) {
            throw new MailboxError('error.template_text');
        }

        $current = $this->em->getRepository(MailTemplate::class)->findOneBy(['kind' => MailTemplate::SIGNATURE]);
        if ('' === OutgoingHtml::text($html)) {
            if (null !== $current) {
                $this->em->remove($current);
            }
        } elseif (null === $current) {
            $this->em->persist(new MailTemplate(MailTemplate::SIGNATURE, '', $html));
        } else {
            $current->change('', $html);
        }
        $this->em->flush();
    }

    private function find(int $id): ?MailTemplate
    {
        $template = $this->em->find(MailTemplate::class, $id);

        return null !== $template && MailTemplate::TEMPLATE === $template->kind() ? $template : null;
    }
}
