<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

/**
 * Puts messages together into conversations by their Message-ID, In-Reply-To and References,
 * the way mail programs thread them. The subject alone never joins two messages: unrelated
 * mail often shares one ("Question", "Order").
 */
final class Threads
{
    /** @var array<string,string> */
    private array $parent = [];

    /**
     * @param list<array<string,mixed>> $messages each with "messageId" (?string) and "refs" (list<string>)
     *
     * @return list<list<array<string,mixed>>> conversations, each in the order the messages were given
     */
    public static function group(array $messages): array
    {
        $threads = new self();
        $nodes = [];

        foreach ($messages as $index => $message) {
            $own = self::id($message['messageId'] ?? null);
            $node = null === $own ? '#'.$index : $own;
            $nodes[$index] = $node;
            $threads->find($node);

            foreach ($message['refs'] ?? [] as $reference) {
                if (null !== $reference = self::id($reference)) {
                    $threads->union($node, $reference);
                }
            }
        }

        $groups = [];
        foreach ($messages as $index => $message) {
            $groups[$threads->find($nodes[$index])][] = $message;
        }

        return array_values($groups);
    }

    /**
     * The ids that link a message to its conversation, as written in References and In-Reply-To.
     *
     * @return list<string>
     */
    public static function ids(?string $references, ?string $inReplyTo): array
    {
        $ids = preg_split('/[\s<>,]+/', (string) $references.' '.(string) $inReplyTo, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter(array_map(self::id(...), $ids))));
    }

    private static function id(mixed $id): ?string
    {
        $id = \is_string($id) ? mb_strtolower(trim($id, " \t<>")) : '';

        return preg_match('/^[^\s<>]{1,250}$/', $id) ? $id : null;
    }

    private function find(string $node): string
    {
        $this->parent[$node] ??= $node;

        while ($this->parent[$node] !== $node) {
            // Path halving keeps the chains short.
            $this->parent[$node] = $this->parent[$this->parent[$node]];
            $node = $this->parent[$node];
        }

        return $node;
    }

    private function union(string $a, string $b): void
    {
        $a = $this->find($a);
        $b = $this->find($b);

        if ($a !== $b) {
            $this->parent[$b] = $a;
        }
    }
}
