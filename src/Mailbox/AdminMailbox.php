<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

use DirectoryTree\ImapEngine\Address;
use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\MessageInterface;
use Psr\Log\LoggerInterface;
use ZBateson\MailMimeParser\Message\IMimePart;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address as MimeAddress;
use Symfony\Component\Mime\Email;

/**
 * The site mailbox, read live over IMAP; nothing is copied to the database.
 */
final class AdminMailbox
{
    public const PER_PAGE = 25;

    /** Seconds to wait for the connection and for each answer; the page waits as long. */
    private const TIMEOUT = 10;

    /** Headers read at most to put one page of conversations together. */
    private const MAX_WINDOW = 1500;

    /** Own replies read from "Sent" to complete the conversations of the inbox. */
    private const SENT_WINDOW = 150;

    /** Messages of one conversation shown at most, the newest ones. */
    private const MAX_THREAD = 50;

    /** References searched for one conversation: the first (its start) and the latest ones. */
    private const MAX_IDS = 12;

    /** Recent messages whose addresses are offered while typing a recipient. */
    private const CONTACT_WINDOW = 200;

    /** Larger messages would not fit in PHP's memory; they are left to a desktop client. */
    private const MAX_BYTES = 15 * 1024 * 1024;

    private const MAX_INLINE_BYTES = 5 * 1024 * 1024;

    /** Messages changed by one command; more would make the command line too long. */
    private const CHUNK = 500;

    /** Special folders by the flag a server gives them; the panel names them by role. */
    private const SPECIAL = [
        '\\sent' => 'sent',
        '\\drafts' => 'drafts',
        '\\junk' => 'junk',
        '\\trash' => 'trash',
        '\\archive' => 'archive',
    ];

    /** Names of special folders on servers that do not flag them. */
    private const NAMES = [
        'sent' => ['sent', 'sent items', 'sent messages', 'wysłane'],
        'drafts' => ['drafts', 'szkice', 'robocze'],
        'junk' => ['junk', 'spam'],
        'trash' => ['trash', 'deleted items', 'kosz'],
        'archive' => ['archive', 'archives', 'archiwum'],
    ];

    private ?Mailbox $mailbox = null;

    /** @var list<array{path:string,label:string,role:string,folder:FolderInterface}>|null */
    private ?array $folders = null;

    private readonly ?MailboxSettings $settings;

    private readonly string $fromAddress;

    public function __construct(
        private readonly TransportInterface $transport,
        private readonly LoggerInterface $logger,
        ?string $imapDsn,
        ?string $mailerDsn,
        ?string $fromAddress,
        private readonly bool $markReadOnOpen,
    ) {
        $this->settings = MailboxSettings::fromDsn($imapDsn, $mailerDsn);
        $this->fromAddress = null === $fromAddress || '' === trim($fromAddress) ? '' : MimeAddress::create($fromAddress)->getAddress();
    }

    public function isConfigured(): bool
    {
        return null !== $this->settings;
    }

    /** The address mail is sent from. */
    public function address(): string
    {
        return '' !== $this->fromAddress ? $this->fromAddress : ($this->settings->username ?? '');
    }

    /** The account the mailbox is read with. */
    public function accountUser(): string
    {
        return $this->settings->username ?? '';
    }

    /** Whether the address is this mailbox: the one it sends from or the account it reads. */
    public function isOwn(string $email): bool
    {
        return '' !== $email && \in_array(mb_strtolower($email), [mb_strtolower($this->address()), mb_strtolower($this->accountUser())], true);
    }

    /**
     * @return list<array{path:string,label:string,role:string}>
     */
    public function folders(): array
    {
        return array_map(
            static fn (array $f): array => ['path' => $f['path'], 'label' => $f['label'], 'role' => $f['role']],
            $this->loadFolders()
        );
    }

    /**
     * One page of the folder as conversations, newest first. Drafts stay one per row: each opens in the editor.
     *
     * @return array{rows:list<array<string,mixed>>,total:int,page:int,more:bool,unread:int,drafts:int}
     */
    public function list(string $folder, int $page, string $search = ''): array
    {
        $page = max(1, $page);
        $role = $this->role($folder);
        $query = $this->folder($folder)->messages();
        SearchQuery::apply($query, $search);
        $uids = $query->uids()->sortDesc()->values()->all();

        $want = $page * self::PER_PAGE;
        $window = min(\count($uids), self::MAX_WINDOW, max(3 * self::PER_PAGE, 2 * $want));
        $messages = [];
        $read = 0;
        $groups = [];

        while (true) {
            array_push($messages, ...$this->heads($folder, \array_slice($uids, $read, $window - $read)));
            $read = $window;
            $groups = 'drafts' === $role ? array_map(static fn (array $m): array => [$m], $messages) : Threads::group($messages);

            if (\count($groups) > $want || $window >= \count($uids) || $window >= self::MAX_WINDOW) {
                break;
            }
            $window = min(\count($uids), self::MAX_WINDOW, 2 * $window);
        }

        $sent = \in_array($role, ['inbox', 'archive'], true) && '' === trim($search) ? $this->recentSent() : [];
        $rows = $this->conversations($groups, $sent);

        return [
            'rows' => \array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'total' => \count($uids),
            'page' => $page,
            'more' => \count($rows) > $want || $window < \count($uids),
            'unread' => $this->folder('INBOX')->messages()->unseen()->count(),
            'drafts' => null === ($drafts = $this->roleFolder('drafts')) ? 0 : $drafts->messages()->count(),
        ];
    }

    /**
     * The whole conversation of a message, from every folder except the trash and spam (unless it is
     * read there), oldest first. The chosen message, the unread ones and the latest are open;
     * $open names more as "folder:uid". Opening marks the conversation read, as webmail does.
     *
     * @param list<string> $open
     *
     * @return array{subject:string,messages:list<array<string,mixed>>,uids:list<int>,flagged:bool,reply:?array<string,mixed>}|null
     */
    public function conversation(string $folder, int $uid, array $open = []): ?array
    {
        $head = $this->head($folder, $uid);
        if (null === $head) {
            return null;
        }

        $anchor = $this->summary($head) + ['folder' => $folder];
        $found = [$folder.':'.$uid => $anchor];
        $ids = $this->threadIds($anchor);

        foreach ($this->loadFolders() as $f) {
            if ([] === $ids || (\in_array($f['role'], ['trash', 'junk'], true) && $f['path'] !== $folder)) {
                continue;
            }
            foreach ($this->threadHeads($f['folder'], $ids) as $message) {
                $found[$f['path'].':'.$message['uid']] ??= $message;
            }
        }

        // The same message can sit in two folders (sent to oneself, copied); the one in the folder being read wins.
        $byId = [];
        foreach ($found as $key => $message) {
            $id = mb_strtolower((string) $message['messageId']);
            if ('' === $id || !isset($byId[$id]) || $message['folder'] === $folder) {
                $byId['' === $id ? $key : $id] = $key;
            }
        }
        $messages = array_values(array_intersect_key($found, array_flip($byId)));
        usort($messages, static fn (array $a, array $b): int => [$a['date']?->getTimestamp() ?? 0, $a['uid']] <=> [$b['date']?->getTimestamp() ?? 0, $b['uid']]);
        $messages = \array_slice($messages, -self::MAX_THREAD);

        $last = array_key_last($messages);
        $unread = [];
        foreach ($messages as $i => $message) {
            $key = $message['folder'].':'.$message['uid'];
            $role = $this->role($message['folder']);
            if (!$message['seen'] && 'drafts' !== $role) {
                $open[] = $key;
                $unread[$message['folder']][] = $message['uid'];
            }
            $messages[$i] += ['key' => $key, 'role' => $role, 'own' => $this->isOwn($message['fromEmail'])];
            $messages[$i]['expanded'] = 'drafts' !== $role && ($i === $last || $key === $folder.':'.$uid || \in_array($key, $open, true));
        }

        // From a draft the conversation is only looked up; it is read once it is shown.
        if ($this->markReadOnOpen && 'drafts' !== $this->role($folder)) {
            foreach ($unread as $path => $uids) {
                $this->store($path, $uids, '\\Seen', '+');
            }
        }

        foreach ($messages as $i => $message) {
            if ($message['expanded']) {
                $messages[$i] = ['seen' => true] + ($this->load($message['folder'], $message['uid']) ?? []) + $message;
            }
        }

        $here = array_values(array_filter($messages, static fn (array $m): bool => $m['folder'] === $folder));
        $replyable = array_values(array_filter($messages, static fn (array $m): bool => 'drafts' !== $m['role']));
        $received = array_values(array_filter($replyable, static fn (array $m): bool => !$m['own']));

        return [
            'subject' => (string) ($messages[0]['subject'] ?? ''),
            'messages' => $messages,
            'uids' => array_column($here, 'uid'),
            'flagged' => [] !== array_filter($here, static fn (array $m): bool => (bool) $m['flagged']),
            // Answering a thread answers its last message from the other side, or the last at all.
            'reply' => end($received) ?: (end($replyable) ?: null),
        ];
    }

    /**
     * Addresses of recent correspondence, most frequent first, offered while typing a recipient.
     *
     * @return list<array{name:string,email:string}>
     */
    public function contacts(): array
    {
        $seen = [];
        $sources = [[$this->folder('INBOX'), ['From', 'Reply-To', 'Cc']]];
        if (null !== $sent = $this->roleFolder('sent')) {
            $sources[] = [$sent, ['To', 'Cc', 'Bcc']];
        }

        foreach ($sources as [$folder, $headers]) {
            $uids = \array_slice($folder->messages()->uids()->sortDesc()->values()->all(), 0, self::CONTACT_WINDOW);
            if ([] === $uids) {
                continue;
            }
            $query = $folder->messages()->withHeaders();
            $query->uid($uids);
            foreach ($query->get() as $message) {
                foreach ($headers as $header) {
                    foreach ($message->addresses($header) as $address) {
                        $email = mb_strtolower(Charset::toUtf8($address->email()));
                        if ('' === $email || $this->isOwn($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                            continue;
                        }
                        $seen[$email] ??= ['name' => '', 'email' => $email, 'count' => 0];
                        ++$seen[$email]['count'];
                        $name = trim(Charset::toUtf8($address->name()), " \t\"'");
                        if ('' === $seen[$email]['name'] && $name !== $email) {
                            $seen[$email]['name'] = $name;
                        }
                    }
                }
            }
        }

        usort($seen, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return array_map(static fn (array $c): array => ['name' => $c['name'], 'email' => $c['email']], \array_slice($seen, 0, 500));
    }

    /**
     * The message as it came, headers and all, for "show original".
     *
     * @return array{subject:string,contents:string}|null
     */
    public function raw(string $folder, int $uid): ?array
    {
        if (($this->head($folder, $uid)?->size() ?? PHP_INT_MAX) > self::MAX_BYTES) {
            return null;
        }

        $message = $this->folder($folder)->messages()->withHeaders()->withBody()->find($uid);

        return null === $message ? null : ['subject' => (string) $message->subject(), 'contents' => (string) $message];
    }

    /**
     * Opening a message marks it as read, as any mail client does, unless the configuration says otherwise.
     *
     * @return array<string,mixed>|null
     */
    public function message(string $folder, int $uid): ?array
    {
        $message = $this->load($folder, $uid);

        // Set outright: a server may not mark a message read just because its body was fetched.
        if (null !== $message && $this->markReadOnOpen && !$message['seen']) {
            $this->store($folder, [$uid], '\\Seen', '+');
            $message['seen'] = true;
        }

        return $message;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function load(string $folder, int $uid): ?array
    {
        $head = $this->head($folder, $uid);

        if (null === $head) {
            return null;
        }

        $empty = ['html' => null, 'inline' => [], 'attachments' => [], 'messageId' => null, 'inReplyTo' => null, 'references' => []];

        if ($head->size() > self::MAX_BYTES) {
            return $this->summary($head) + ['folder' => $folder, 'text' => '', 'tooLarge' => true] + $empty;
        }

        $message = $this->folder($folder)->messages()->withHeaders()->withBody()->withFlags()->find($uid);

        if (null === $message) {
            return null;
        }

        $html = $this->body($message, 'html');
        $attachments = [];
        foreach ($message->attachments() as $index => $attachment) {
            $cid = trim((string) $attachment->contentId(), '<> ');
            $attachments[] = [
                'index' => $index,
                'name' => Charset::toUtf8($attachment->filename() ?: 'attachment-'.($index + 1)),
                'type' => $attachment->contentType(),
                // A picture shown in the text is not listed again below it.
                'inline' => '' !== $cid && null !== $html && str_contains($html, 'cid:'.$cid),
            ];
        }
        $text = $this->body($message, 'text');
        if (null === $text && null !== $html) {
            $text = trim(html_entity_decode(strip_tags(
                (string) preg_replace(['#<(style|script)\b.*?</\1>#is', '#<(br|/p|/div|/tr|/li|/h\d)\b[^>]*>#i'], ['', "\n"], $html)
            ), ENT_QUOTES | ENT_HTML5));
            $text = trim((string) preg_replace("/\n\s*\n+/", "\n\n", $text));
        }

        return $this->summary($message) + [
            'folder' => $folder,
            'text' => (string) $text,
            'html' => $html,
            'inline' => null === $html ? [] : $this->inlinePictures($message),
            'attachments' => $attachments,
            'messageId' => $message->messageId(),
            'inReplyTo' => $message->inReplyTo()[0] ?? null,
            'references' => $this->references($message),
            'tooLarge' => false,
        ];
    }

    /**
     * @return array{name:string,contents:string}|null
     */
    public function attachment(string $folder, int $uid, int $index): ?array
    {
        if (($this->head($folder, $uid)?->size() ?? 0) > self::MAX_BYTES) {
            return null;
        }

        $message = $this->folder($folder)->messages()->withHeaders()->withBody()->find($uid);
        $attachment = $message?->attachments()[$index] ?? null;

        return $attachment
            ? ['name' => Charset::toUtf8($attachment->filename() ?: 'attachment-'.($index + 1)), 'contents' => $attachment->contents()]
            : null;
    }

    /**
     * Attachments of a message that travel on with a forward or a saved draft.
     *
     * @param list<int> $indexes
     *
     * @return list<array{name:string,contents:string,type:string}>
     */
    public function files(string $folder, int $uid, array $indexes): array
    {
        if ([] === $indexes || ($this->head($folder, $uid)?->size() ?? 0) > self::MAX_BYTES) {
            return [];
        }

        $message = $this->folder($folder)->messages()->withHeaders()->withBody()->find($uid);
        $files = [];
        foreach ($message?->attachments() ?? [] as $index => $attachment) {
            if (\in_array($index, $indexes, true)) {
                $files[] = [
                    'name' => Charset::toUtf8($attachment->filename() ?: 'attachment-'.($index + 1)),
                    'contents' => $attachment->contents(),
                    'type' => (string) $attachment->contentType(),
                ];
            }
        }

        return $files;
    }

    /**
     * Sends at once (not through the queue), so a failure is shown to the person writing.
     * The rest is filing: a copy in "Sent", "answered" on the original, the used draft gone.
     *
     * @param string $mode how it was written: "reply"/"replyall" answer $uid, "draft" replaces it,
     *                     anything else leaves the source message alone
     *
     * @return bool false when the mail went out but could not be filed
     */
    public function send(Email $email, ?string $folder = null, ?int $uid = null, string $mode = 'new', bool $archive = false): bool
    {
        $sent = $this->transport->send($email);

        try {
            $this->specialFolder('sent', 'Sent')->messages()->append(MailComposer::withBcc($sent?->toString() ?? $email->toString(), $email), ['\\Seen']);

            if (null !== $folder && null !== $uid) {
                if (\in_array($mode, ['reply', 'replyall'], true)) {
                    $this->store($folder, [$uid], '\\Answered', '+');
                } elseif ('draft' === $mode && 'drafts' === $this->role($folder)) {
                    $this->destroy($folder, [$uid]);
                }
            }

            $answered = Threads::ids(null, $email->getHeaders()->get('In-Reply-To')?->getBodyAsString());
            $thread = Threads::ids($email->getHeaders()->get('References')?->getBodyAsString(), null);
            $inbox = $this->folder('INBOX');
            // A saved draft no longer points at the message it answers; In-Reply-To still does.
            if ('draft' === $mode && [] !== $answered && [] !== $replied = $this->threadUids($inbox, $answered, false)) {
                $this->store('INBOX', $replied, '\\Answered', '+');
            }
            if ($archive && [] !== $thread && [] !== $done = $this->threadUids($inbox, $thread)) {
                $this->move('INBOX', $done, $this->specialFolder('archive', 'Archive')->path());
            }

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Mailbox: mail sent but not filed.', ['exception' => $e::class]);
        }

        return false;
    }

    /**
     * @return int the uid of the saved draft
     */
    public function saveDraft(Email $email, ?string $folder = null, ?int $replaces = null): int
    {
        $drafts = $this->specialFolder('drafts', 'Drafts');
        $uid = $drafts->messages()->append(MailComposer::withBcc($email->toString(), $email), ['\\Draft', '\\Seen']);

        // The new copy exists now, so the one being edited can go.
        if (null !== $folder && null !== $replaces && 'drafts' === $this->role($folder)) {
            $this->destroy($folder, [$replaces]);
        }

        return $uid;
    }

    public function draftsPath(): string
    {
        return $this->specialFolder('drafts', 'Drafts')->path();
    }

    /**
     * One action on the chosen messages. "delete" moves to the trash; only "purge", and only
     * from the trash, removes for good.
     *
     * @param list<int> $uids
     */
    public function act(string $folder, array $uids, string $action, ?string $target = null): int
    {
        $uids = array_values(array_unique(array_filter(array_map('intval', $uids), static fn (int $uid): bool => $uid > 0)));
        $role = $this->role($folder);

        if ([] === $uids) {
            return 0;
        }

        match ($action) {
            'seen' => $this->store($folder, $uids, '\\Seen', '+'),
            'unseen' => $this->store($folder, $uids, '\\Seen', '-'),
            'flag' => $this->store($folder, $uids, '\\Flagged', '+'),
            'unflag' => $this->store($folder, $uids, '\\Flagged', '-'),
            'delete' => 'trash' === $role
                ? throw new MailboxError('error.already_in_trash')
                : $this->move($folder, $uids, $this->specialFolder('trash', 'Trash')->path()),
            'junk' => $this->move($folder, $uids, $this->specialFolder('junk', 'Junk')->path()),
            'inbox' => $this->move($folder, $uids, 'INBOX'),
            'archive' => 'archive' === $role
                ? throw new MailboxError('error.already_archived')
                : $this->move($folder, $uids, $this->specialFolder('archive', 'Archive')->path()),
            'discard' => 'drafts' === $role
                ? $this->destroy($folder, $uids)
                : throw new MailboxError('error.discard_only_drafts'),
            'move' => $this->move($folder, $uids, $this->folder((string) $target)->path()),
            'purge' => 'trash' === $role
                ? $this->destroy($folder, $uids)
                : throw new MailboxError('error.purge_only_from_trash'),
            default => throw new MailboxError('error.unknown_action'),
        };

        return \count($uids);
    }

    /**
     * Removes everything in the trash or in spam for good.
     */
    public function emptyFolder(string $folder): int
    {
        if (!\in_array($this->role($folder), ['trash', 'junk'], true)) {
            throw new MailboxError('error.empty_only_trash_or_junk');
        }

        $uids = array_values(array_map('intval', $this->folder($folder)->messages()->uids()->all()));

        if ([] !== $uids) {
            $this->destroy($folder, $uids);
        }

        return \count($uids);
    }

    public function role(string $folder): string
    {
        foreach ($this->loadFolders() as $f) {
            if ($f['path'] === $folder) {
                return $f['role'];
            }
        }

        throw new MailboxError('error.no_such_folder');
    }

    /**
     * Headers and flags of the given messages of a folder, newest first.
     *
     * @param list<int> $uids
     *
     * @return list<array<string,mixed>>
     */
    private function heads(string $folder, array $uids): array
    {
        $messages = [];
        foreach (array_chunk($uids, 250) as $chunk) {
            $query = $this->folder($folder)->messages()->withHeaders()->withFlags();
            $query->uid($chunk);
            foreach ($query->get() as $message) {
                $messages[] = $this->summary($message) + ['folder' => $folder];
            }
        }
        usort($messages, static fn (array $a, array $b): int => $b['uid'] <=> $a['uid']);

        return $messages;
    }

    /**
     * The latest own messages, to show the replies inside the conversations of the inbox.
     *
     * @return list<array<string,mixed>>
     */
    private function recentSent(): array
    {
        $sent = $this->roleFolder('sent');
        if (null === $sent) {
            return [];
        }

        return $this->heads($sent->path(), \array_slice($sent->messages()->uids()->sortDesc()->values()->all(), 0, self::SENT_WINDOW));
    }

    /**
     * Rows of the list: one per conversation, ordered by its newest message of this folder.
     * Own replies from "Sent" are counted in, but only the folder's messages are acted on.
     *
     * @param list<list<array<string,mixed>>> $groups
     * @param list<array<string,mixed>>       $sent
     *
     * @return list<array<string,mixed>>
     */
    private function conversations(array $groups, array $sent): array
    {
        if ([] !== $sent) {
            $tagged = [];
            foreach ($groups as $group) {
                array_push($tagged, ...$group);
            }
            foreach ($sent as $message) {
                $tagged[] = ['extra' => true] + $message;
            }
            $groups = array_filter(Threads::group($tagged), static fn (array $g): bool => [] !== array_filter($g, static fn (array $m): bool => !isset($m['extra'])));
        }

        $rows = [];
        foreach ($groups as $group) {
            $own = array_values(array_filter($group, static fn (array $m): bool => !isset($m['extra'])));
            usort($own, static fn (array $a, array $b): int => [$b['date']?->getTimestamp() ?? 0, $b['uid']] <=> [$a['date']?->getTimestamp() ?? 0, $a['uid']]);
            usort($group, static fn (array $a, array $b): int => ($a['date']?->getTimestamp() ?? 0) <=> ($b['date']?->getTimestamp() ?? 0));

            $people = [];
            foreach ($group as $message) {
                $name = $this->isOwn($message['fromEmail']) ? '' : (string) $message['who'];
                $people[mb_strtolower($name)] = ['name' => $name, 'unread' => !$message['seen'] || ($people[mb_strtolower($name)]['unread'] ?? false)];
            }

            $ids = array_unique(array_map(static fn (array $m): string => mb_strtolower((string) $m['messageId']) ?: $m['folder'].':'.$m['uid'], $group));
            $rows[] = $own[0] + [
                'uids' => array_column($own, 'uid'),
                'count' => \count($ids),
                'people' => array_values($people),
                'threadSubject' => (string) $group[0]['subject'],
                'unseen' => [] !== array_filter($own, static fn (array $m): bool => !$m['seen']),
                'starred' => [] !== array_filter($own, static fn (array $m): bool => (bool) $m['flagged']),
                'replied' => [] !== array_filter($group, static fn (array $m): bool => (bool) $m['answered'] || isset($m['extra'])),
                'attached' => [] !== array_filter($group, static fn (array $m): bool => (bool) $m['attachment']),
                'sort' => [$own[0]['date']?->getTimestamp() ?? 0, $own[0]['uid']],
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $b['sort'] <=> $a['sort']);

        return $rows;
    }

    /**
     * The ids a conversation is found by: the start of the thread, the latest references and the message itself.
     *
     * @param array<string,mixed> $message
     *
     * @return list<string>
     */
    private function threadIds(array $message): array
    {
        $refs = $message['refs'];
        $ids = [] === $refs ? [] : [$refs[0], ...\array_slice($refs, 1 - self::MAX_IDS)];
        if (null !== $own = Threads::ids((string) $message['messageId'], null)[0] ?? null) {
            $ids[] = $own;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Messages of a folder that are, answer or follow any of the given ids.
     *
     * @param list<string> $ids
     *
     * @return list<int>
     */
    private function threadUids(FolderInterface $folder, array $ids, bool $followers = true): array
    {
        return array_column($this->threadHeads($folder, $ids, $followers), 'uid');
    }

    /**
     * IMAP finds a header by a part of it ("a1@x" also finds "xa1@x"), so the ids are compared again here.
     *
     * @param list<string> $ids
     *
     * @return list<array<string,mixed>>
     */
    private function threadHeads(FolderInterface $folder, array $ids, bool $followers = true): array
    {
        $ids = array_map(mb_strtolower(...), $ids);
        $wanted = array_flip($ids);

        return array_values(array_filter(
            $this->heads($folder->path(), $this->searchThread($folder, $ids, $followers)),
            static fn (array $m): bool => isset($wanted[Threads::ids((string) $m['messageId'], null)[0] ?? ''])
                || ($followers && [] !== array_intersect_key(array_flip($m['refs']), $wanted)),
        ));
    }

    /**
     * @param list<string> $ids
     *
     * @return list<int>
     */
    private function searchThread(FolderInterface $folder, array $ids, bool $followers): array
    {
        if ([] === $ids) {
            return [];
        }

        $query = $folder->messages();
        $query->where(static function ($query) use ($ids, $followers): void {
            foreach ($ids as $id) {
                $query->orWhere(static fn ($q) => $q->header('Message-ID', $id));
                if ($followers) {
                    $query->orWhere(static fn ($q) => $q->header('References', $id));
                    $query->orWhere(static fn ($q) => $q->header('In-Reply-To', $id));
                }
            }
        });

        return array_values(array_map('intval', $query->uids()->sortDesc()->values()->all()));
    }

    private function roleFolder(string $role): ?FolderInterface
    {
        foreach ($this->loadFolders() as $f) {
            if ($role === $f['role']) {
                return $f['folder'];
            }
        }

        return null;
    }

    /**
     * @param list<int> $uids
     */
    private function store(string $folder, array $uids, string $flag, string $mode): void
    {
        $this->folder($folder)->select(true);

        foreach (array_chunk($uids, self::CHUNK) as $chunk) {
            $this->connection()->connection()->store([$flag], $chunk, mode: $mode);
        }
    }

    /**
     * @param list<int> $uids
     */
    private function destroy(string $folder, array $uids): void
    {
        $this->store($folder, $uids, '\\Deleted', '+');
        $this->folder($folder)->expunge();
    }

    /**
     * @param list<int> $uids
     */
    private function move(string $folder, array $uids, string $target): void
    {
        if ($folder === $target) {
            return;
        }

        $this->folder($folder)->select(true);
        $connection = $this->connection()->connection();

        if (\in_array('MOVE', $this->connection()->capabilities(), true)) {
            $connection->move($target, $uids);

            return;
        }

        $connection->copy($target, $uids);
        $this->destroy($folder, $uids);
    }

    /**
     * A mailbox that has only ever been written to by the site has no "Sent", "Trash"
     * and so on yet; they are created when first needed.
     */
    private function specialFolder(string $role, string $name): FolderInterface
    {
        if (null !== $folder = $this->roleFolder($role)) {
            return $folder;
        }

        $inbox = $this->folder('INBOX');
        $folder = $this->connection()->folders()->firstOrCreate('INBOX'.$inbox->delimiter().$name);
        $this->folders = null;

        return $folder;
    }

    /**
     * Pictures the message carries itself and refers to as "cid:...".
     *
     * @return array<string,string> content id => data: URI
     */
    private function inlinePictures(MessageInterface $message): array
    {
        $pictures = [];
        $total = 0;

        foreach ($message->parse()->getAllParts() as $part) {
            $id = trim((string) $part->getContentId(), '<> ');
            $type = strtolower((string) $part->getContentType());

            if ('' === $id || !preg_match('#^image/(png|jpe?g|gif|webp|bmp)$#', $type)) {
                continue;
            }

            $bytes = (string) $part->getBinaryContentStream()?->getContents();
            $total += \strlen($bytes);

            if ('' !== $bytes && $total <= self::MAX_INLINE_BYTES) {
                $pictures[$id] = 'data:'.$type.';base64,'.base64_encode($bytes);
            }
        }

        return $pictures;
    }

    /**
     * @return list<string>
     */
    private function references(MessageInterface $message): array
    {
        return preg_split('/[\s<>]+/', (string) $message->header('References')?->getRawValue(), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * @return array<string,mixed>
     */
    private function summary(MessageInterface $message): array
    {
        $from = $message->from();
        $replyTo = $message->replyTo();
        $name = $this->rawHeader($message, 'From') ?? trim($from?->name() ?? '');
        $name = trim((string) preg_replace('/\s*<[^<>]*>\s*$/', '', $name), " \t\"'");
        $email = Charset::toUtf8($from?->email() ?? '');

        // Our own address sends both the replies and the contact-form notices; the other person is elsewhere.
        $recipient = ($message->to()[0] ?? null)?->email() ?? '';
        [$who, $toRecipient] = match (true) {
            !$this->isOwn($email) => [$name ?: $email, false],
            $replyTo && !$this->isOwn($replyTo->email()) => [$replyTo->email(), false],
            default => [$recipient, true],
        };

        return [
            'who' => $who,
            'toRecipient' => $toRecipient,
            'initial' => mb_strtoupper(mb_substr(ltrim($who, " \t\"'<"), 0, 1)) ?: '?',
            'hue' => crc32(mb_strtolower($who)) % 360,
            'uid' => $message->uid(),
            'subject' => (string) ($this->rawHeader($message, 'Subject') ?? $message->subject()),
            'from' => match (true) {
                '' === $email => '',
                '' !== $name && $name !== $email => $name.' <'.$email.'>',
                default => $email,
            },
            'fromEmail' => $email,
            'fromName' => '' !== $name && $name !== $email ? $name : '',
            'replyTo' => Charset::toUtf8($replyTo?->email() ?: $email),
            'to' => self::emails($message->to()),
            'cc' => self::emails($message->cc()),
            'bcc' => self::emails($message->bcc()),
            'date' => $message->date(),
            'seen' => $message->isSeen(),
            'answered' => $message->isAnswered(),
            'flagged' => $message->isFlagged(),
            'messageId' => $message->messageId(),
            'refs' => Threads::ids($message->header('References')?->getRawValue(), $message->header('In-Reply-To')?->getRawValue()),
            'attachment' => str_starts_with(strtolower(trim((string) $message->header('Content-Type')?->getRawValue())), 'multipart/mixed'),
        ];
    }

    /**
     * @param array<Address> $addresses
     */
    private static function emails(array $addresses): string
    {
        return Charset::toUtf8(implode(', ', array_map(static fn (Address $a): string => $a->email(), $addresses)));
    }

    private function head(string $folder, int $uid): ?MessageInterface
    {
        return $this->folder($folder)->messages()->withHeaders()->withFlags()->withSize()->find($uid);
    }

    /**
     * A header sent as raw 8-bit bytes, decoded here; null when it is properly encoded.
     */
    private function rawHeader(MessageInterface $message, string $name): ?string
    {
        $raw = $message->header($name)?->getRawValue();

        if (null === $raw || mb_check_encoding($raw, 'US-ASCII')) {
            return null;
        }

        return trim((string) preg_replace('/\r?\n[ \t]+/', ' ', Charset::toUtf8($raw)));
    }

    /**
     * The text or HTML part as UTF-8. A part without a declared charset is decoded here.
     */
    private function body(MessageInterface $message, string $kind): ?string
    {
        $parsed = $message->parse();
        $part = 'html' === $kind ? $parsed->getHtmlPart() : $parsed->getTextPart();

        if (null === $part) {
            return null;
        }

        if (!$part instanceof IMimePart || null === $part->getHeaderParameter('Content-Type', 'charset')) {
            return Charset::toUtf8((string) $part->getBinaryContentStream()?->getContents());
        }

        $content = 'html' === $kind ? $message->html() : $message->text();

        return null === $content ? null : Charset::toUtf8($content);
    }

    private function connection(): Mailbox
    {
        $this->loadFolders();

        return $this->mailbox ?? throw new \LogicException('Mailbox is not configured.');
    }

    private function folder(string $path): FolderInterface
    {
        foreach ($this->loadFolders() as $f) {
            if ($f['path'] === $path) {
                return $f['folder'];
            }
        }

        throw new MailboxError('error.no_such_folder');
    }

    /**
     * @return list<array{path:string,label:string,role:string,folder:FolderInterface}>
     */
    private function loadFolders(): array
    {
        if (null !== $this->folders) {
            return $this->folders;
        }

        if (null === $this->settings) {
            throw new \LogicException('Mailbox is not configured.');
        }

        if (null === $this->mailbox) {
            $mailbox = new Mailbox([
                'host' => $this->settings->host,
                'port' => $this->settings->port,
                'username' => $this->settings->username,
                'password' => $this->settings->password,
                'encryption' => $this->settings->encryption,
                'timeout' => self::TIMEOUT,
            ]);
            $mailbox->connect(new ImapConnection(new TimedImapStream()));
            $this->mailbox = $mailbox;
        }

        $folders = [];
        foreach ($this->mailbox->folders()->get() as $folder) {
            $flags = array_map('strtolower', $folder->flags());
            if (in_array('\\noselect', $flags, true)) {
                continue;
            }

            $path = $folder->path();
            $role = '';
            $label = mb_convert_encoding($folder->name(), 'UTF-8', 'UTF7-IMAP');

            if (0 === strcasecmp($path, 'INBOX')) {
                $role = 'inbox';
            } else {
                foreach (self::SPECIAL as $flag => $specialRole) {
                    // The server flags special folders; older ones only name them.
                    if (in_array($flag, $flags, true) || in_array(mb_strtolower($label), self::NAMES[$specialRole], true)) {
                        $role = $specialRole;
                        break;
                    }
                }
            }

            $folders[] = ['path' => $path, 'label' => $label, 'role' => $role, 'folder' => $folder];
        }

        $order = ['inbox' => 0, 'sent' => 1, 'drafts' => 2, 'archive' => 3, '' => 4, 'junk' => 5, 'trash' => 6];
        usort($folders, static fn (array $a, array $b): int => [$order[$a['role']], $a['label']] <=> [$order[$b['role']], $b['label']]);

        return $this->folders = $folders;
    }
}
