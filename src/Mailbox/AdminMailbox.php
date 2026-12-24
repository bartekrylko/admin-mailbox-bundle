<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Mailbox;

use DirectoryTree\ImapEngine\Address;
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
     * @return array{rows:list<array<string,mixed>>,total:int,pages:int,page:int,unread:int}
     */
    public function list(string $folder, int $page, string $search = ''): array
    {
        $page = max(1, $page);
        $query = $this->folder($folder)->messages()->withHeaders()->withFlags()->newest();

        // The library sends the phrase as a quoted string or a literal, so it cannot add commands.
        $search = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($search, 'UTF-8'))), 0, 200);
        if ('' !== $search) {
            $query->text($search);
        }

        $result = $query->paginate(self::PER_PAGE, $page);
        $rows = [];

        foreach ($result->items() as $message) {
            $rows[] = $this->summary($message);
        }

        return [
            'rows' => $rows,
            'total' => $result->total(),
            'pages' => max(1, (int) ceil($result->total() / self::PER_PAGE)),
            'page' => $page,
            'unread' => $this->folder('INBOX')->messages()->unseen()->count(),
        ];
    }

    /**
     * Opening a message marks it as read, as any mail client does, unless the configuration says otherwise.
     *
     * @return array<string,mixed>|null
     */
    public function message(string $folder, int $uid): ?array
    {
        $head = $this->head($folder, $uid);

        if (null === $head) {
            return null;
        }

        $empty = ['html' => null, 'inline' => [], 'attachments' => [], 'messageId' => null, 'inReplyTo' => null, 'references' => []];

        // Set outright: a server may not mark a message read just because its body was fetched.
        $read = $this->markReadOnOpen && !$head->isSeen();
        if ($read) {
            $this->store($folder, [$uid], '\\Seen', '+');
        }

        if ($head->size() > self::MAX_BYTES) {
            return ['seen' => $head->isSeen() || $read] + $this->summary($head) + ['text' => '', 'tooLarge' => true] + $empty;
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

        return ['seen' => $message->isSeen() || $read] + $this->summary($message) + [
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
    public function send(Email $email, ?string $folder = null, ?int $uid = null, string $mode = 'new'): bool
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
        foreach ($this->loadFolders() as $f) {
            if ($role === $f['role']) {
                return $f['folder'];
            }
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
            'replyTo' => Charset::toUtf8($replyTo?->email() ?: $email),
            'to' => self::emails($message->to()),
            'cc' => self::emails($message->cc()),
            'bcc' => self::emails($message->bcc()),
            'date' => $message->date(),
            'seen' => $message->isSeen(),
            'answered' => $message->isAnswered(),
            'flagged' => $message->isFlagged(),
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

        $this->mailbox ??= new Mailbox([
            'host' => $this->settings->host,
            'port' => $this->settings->port,
            'username' => $this->settings->username,
            'password' => $this->settings->password,
            'encryption' => $this->settings->encryption,
            'timeout' => 15,
        ]);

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
                    if (in_array($flag, $flags, true) || 0 === strcasecmp($folder->name(), $specialRole)
                        || ('junk' === $specialRole && 0 === strcasecmp($folder->name(), 'spam'))) {
                        $role = $specialRole;
                        break;
                    }
                }
            }

            $folders[] = ['path' => $path, 'label' => $label, 'role' => $role, 'folder' => $folder];
        }

        $order = ['inbox' => 0, 'sent' => 1, '' => 2, 'drafts' => 3, 'junk' => 4, 'trash' => 5];
        usort($folders, static fn (array $a, array $b): int => [$order[$a['role']], $a['label']] <=> [$order[$b['role']], $b['label']]);

        return $this->folders = $folders;
    }
}
