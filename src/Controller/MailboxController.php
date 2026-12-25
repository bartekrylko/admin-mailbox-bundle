<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Controller;

use Bartekrylko\AdminMailboxBundle\Mailbox\AdminMailbox;
use Bartekrylko\AdminMailboxBundle\Mailbox\MailboxError;
use Bartekrylko\AdminMailboxBundle\Mailbox\MailComposer;
use Bartekrylko\AdminMailboxBundle\Mailbox\MailHtml;
use Bartekrylko\AdminMailboxBundle\Mailbox\MailTemplates;
use Bartekrylko\AdminMailboxBundle\Mailbox\OutgoingHtml;
use Bartekrylko\AdminMailboxBundle\Mailbox\RemoteImages;
use Bartekrylko\AdminMailboxBundle\Mailbox\TrustedSenders;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The mail screen of the panel. Every action first checks the configured role: an admin route is not
 * covered by the dashboard's own access check.
 */
#[AdminRoute(path: '/mail', name: 'mail')]
final class MailboxController extends AbstractController
{
    /** Attachments of one outgoing mail, uploaded and forwarded together. */
    private const MAX_ATTACHMENTS = 15 * 1024 * 1024;

    private const MODES = ['new', 'reply', 'replyall', 'forward', 'draft'];

    private const DOMAIN = 'admin_mailbox';

    public function __construct(
        private readonly AdminMailbox $mailbox,
        private readonly RemoteImages $images,
        private readonly TrustedSenders $trusted,
        private readonly MailTemplates $templates,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        private readonly string $role,
        private readonly string $fromName,
        private readonly string $timezone,
    ) {}

    #[AdminRoute(path: '', name: 'index', options: ['methods' => ['GET']])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->role);

        return $this->client($this->where($request));
    }

    /**
     * The conversation of a message. "open" opens one more of its messages, "images" loads the
     * outside pictures of one, "draft" goes on with a saved reply (all "folder:uid").
     */
    #[AdminRoute(path: '/{uid}', name: 'show', options: ['methods' => ['GET'], 'requirements' => ['uid' => '\d+']])]
    public function show(int $uid, Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->role);

        return $this->reader($this->where($request), $uid, $request->query->getString('open'), $request->query->getString('images'), $request->query->getString('draft'));
    }

    /**
     * Addresses of recent correspondence for the recipient fields.
     */
    #[AdminRoute(path: '/contacts', name: 'contacts', options: ['methods' => ['GET']])]
    public function contacts(): JsonResponse
    {
        $this->denyAccessUnlessGranted($this->role);

        try {
            $contacts = $this->mailbox->isConfigured() ? $this->mailbox->contacts() : [];
        } catch (\Throwable $e) {
            $this->logger->error('Mailbox: reading contacts failed.', ['exception' => $e::class]);
            $contacts = [];
        }

        return new JsonResponse($contacts, 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * The message as it came, for checking its headers; always a download.
     */
    #[AdminRoute(path: '/{uid}/original', name: 'original', options: ['methods' => ['GET'], 'requirements' => ['uid' => '\d+']])]
    public function original(int $uid, Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->role);

        try {
            $raw = $this->mailbox->raw($request->query->getString('folder', 'INBOX'), $uid);
        } catch (\Throwable $e) {
            $this->logger->error('Mailbox: reading the original failed.', ['exception' => $e::class]);
            $raw = null;
        }

        if (null === $raw) {
            throw $this->createNotFoundException();
        }

        $name = mb_substr(trim((string) preg_replace('#[\x00-\x1F\x7F/\\\\:*?"<>|]+#', ' ', $raw['subject'])), 0, 80) ?: 'message';

        return new Response($raw['contents'], 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name.'.eml', 'message.eml'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Outside pictures are shown on request only, so opening a mail tells its sender nothing.
     */
    #[AdminRoute(path: '/{uid}/images', name: 'images', options: ['methods' => ['POST'], 'requirements' => ['uid' => '\d+']])]
    public function images(int $uid, Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->role);

        $where = $this->where($request);
        // The thread stays open at $uid; the pictures belong to one of its messages, maybe in another folder.
        $in = $request->request->getString('in', $where['folder']);
        $of = $request->request->getInt('of', $uid);
        $show = $this->redirectToRoute('admin_mail_show', ['uid' => $uid] + $this->query($where));

        if (!$this->isCsrfTokenValid('mail_images', $request->request->getString('_csrf_token'))) {
            $this->addFlash('warning', $this->t('flash.expired'));

            return $show;
        }

        $choice = $request->request->getString('choice');
        if ('once' === $choice) {
            return $this->redirectToRoute('admin_mail_show', ['uid' => $uid, 'images' => $in.':'.$of] + $this->query($where));
        }

        try {
            $email = $this->mailbox->message($in, $of)['fromEmail'] ?? '';
            'always' === $choice ? $this->trusted->add($email) : $this->trusted->remove($email);
        } catch (\Throwable $e) {
            $this->addFlash('danger', $this->failure($e));
        }

        return $show;
    }

    /**
     * Everything done to existing messages, one or many at once.
     */
    #[AdminRoute(path: '/action', name: 'action', options: ['methods' => ['POST']])]
    public function action(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->role);

        $where = $this->where($request);
        $back = $this->redirectToRoute('admin_mail_index', $this->query($where));

        if (!$this->isCsrfTokenValid('mail_action', $request->request->getString('_csrf_token'))) {
            $this->addFlash('warning', $this->t('flash.expired'));

            return $back;
        }

        // A conversation is chosen as one box holding all its messages: "12,15,19".
        $uids = [];
        foreach ((array) ($request->request->all()['uids'] ?? []) as $value) {
            foreach (\is_scalar($value) ? explode(',', (string) $value) : [] as $uid) {
                if ((int) $uid > 0) {
                    $uids[] = (int) $uid;
                }
            }
        }
        $uids = array_values(array_unique($uids));
        $action = $request->request->getString('action');
        $target = $request->request->getString('target');
        $confirmed = '1' === $request->request->getString('confirmed');

        if ([] === $uids && 'empty' !== $action) {
            $this->addFlash('warning', $this->t('flash.choose_first'));

            return $back;
        }

        try {
            // In the trash "delete" can only mean for good.
            if ('delete' === $action && 'trash' === $this->mailbox->role($where['folder'])) {
                $action = 'purge';
            }

            if (\in_array($action, ['purge', 'empty'], true) && !$confirmed) {
                return $this->client($where, confirm: [
                    'action' => $action,
                    'uids' => $uids,
                    'question' => 'empty' === $action
                        ? $this->t('confirm.empty')
                        : $this->t('confirm.purge', ['{count}' => \count($uids)]),
                ]);
            }

            if ('empty' === $action) {
                $this->addFlash('success', $this->t('done.purge', ['{count}' => $this->mailbox->emptyFolder($where['folder'])]));

                return $back;
            }

            if ('move' === $action && '' === $target) {
                $this->addFlash('warning', $this->t('flash.choose_target'));

                return $back;
            }

            $done = $this->mailbox->act($where['folder'], $uids, $action, $target);
        } catch (\Throwable $e) {
            $this->addFlash('danger', $this->failure($e));

            return $back;
        }

        // A star or "unread" set on the open conversation keeps it open.
        $open = $request->request->getInt('open');
        if ('reader' === $request->request->getString('from') && $open > 0 && \in_array($action, ['flag', 'unflag'], true)) {
            return $this->redirectToRoute('admin_mail_show', ['uid' => $open] + $this->query($where));
        }

        $this->addFlash('success', $this->t('done.'.$action, ['{count}' => $done]));

        return $back;
    }

    #[AdminRoute(path: '/compose', name: 'compose', options: ['methods' => ['GET', 'POST']])]
    public function compose(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->role);

        $where = $this->where($request);
        $mode = $request->query->getString('mode', 'new');
        $mode = \in_array($mode, self::MODES, true) ? $mode : 'new';
        $uid = 'new' === $mode ? 0 : max(0, $request->query->getInt('uid'));
        // The answered message can be in another folder than the list behind the window ("Sent" in a thread).
        $in = $request->query->getString('in', $where['folder']);
        $thread = max(0, $request->query->getInt('thread'));
        $part = 'composer' === $request->headers->get('X-Mail-Part');
        $source = null;

        if ('new' !== $mode) {
            try {
                $source = $this->mailbox->message($in, $uid);
            } catch (\Throwable $e) {
                $this->addFlash('danger', $this->failure($e));

                return $this->redirectToRoute('admin_mail_index', $this->query($where));
            }

            if (null === $source) {
                $this->addFlash('warning', $this->t('flash.gone'));

                return $this->redirectToRoute('admin_mail_index', $this->query($where));
            }
        }

        $form = $this->prefill($mode, $source, $request);
        $errors = [];

        if ($request->isMethod('POST')) {
            if (0 === $request->request->count() && (int) $request->server->get('CONTENT_LENGTH') > 0) {
                // PHP drops the whole body when it is over post_max_size.
                $errors[] = $this->t('error.attachments_too_large');
            } else {
                foreach (['to', 'cc', 'bcc', 'subject'] as $field) {
                    $form[$field] = trim($request->request->getString($field));
                }
                $form['body'] = $request->request->getString('body');
                // Only the editor sets "editor": without script the HTML field still holds the prefilled quote.
                $form['html'] = '1' === $request->request->getString('editor') ? OutgoingHtml::clean($request->request->getString('body_html')) : '';
                if ('' !== $form['html']) {
                    $form['body'] = OutgoingHtml::text($form['html']);
                    // An emptied editor still holds an empty line; such a mail has no text at all.
                    $form['html'] = '' === $form['body'] ? '' : $form['html'];
                }
                $form['keep'] = array_values(array_map('intval', array_filter((array) ($request->request->all()['keep'] ?? []), 'is_scalar')));

                if (!$this->isCsrfTokenValid('mail_compose', $request->request->getString('_csrf_token'))) {
                    $errors[] = $this->t('flash.expired');
                } elseif (null !== $response = $this->submit($request, $where, $in, $thread, $mode, $uid, $source, $form, $errors)) {
                    return $response;
                }
                if ('1' === $request->headers->get('X-Mail-Autosave')) {
                    return new JsonResponse(['ok' => false, 'errors' => $errors], 422);
                }
            }
        }

        if ([] !== $errors && [] !== array_filter((array) ($request->files->all()['files'] ?? []))) {
            $errors[] = $this->t('error.choose_files_again');
        }

        $compose = [
            'mode' => $mode,
            'uid' => $uid,
            'in' => $in,
            'thread' => $thread,
            'form' => $form,
            'files' => \in_array($mode, ['forward', 'draft'], true) ? $source['attachments'] : [],
            // A reply can file the conversation away in one step, as "Send and archive" in webmail.
            'archivable' => null !== $source && ('' !== (string) ($source['inReplyTo'] ?? '') || \in_array($mode, ['reply', 'replyall'], true)),
            'templates' => $this->templates->all(),
            'errors' => $errors,
        ];

        if ($part) {
            $response = $this->render('@AdminMailbox/_composer.html.twig', ['compose' => $compose, 'here' => $this->query($where), 'folder' => $where['folder']], new Response(status: [] === $errors ? 200 : 422));
            $response->headers->set('X-Mail-Composer', '1');
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }

        // Without script an answer is written on the page, under the conversation it belongs to.
        $behind = null;
        if (null !== $source && ('draft' !== $mode || $thread > 0)) {
            try {
                $behind = $thread > 0 ? $this->thread($where['folder'], $thread, '', '') : $this->thread($in, $uid, '', '');
                $behind = null === $behind ? null : ['readonly' => true] + $behind;
            } catch (\Throwable) {
                $behind = null;
            }
        }

        return $this->client($where, $behind, compose: $compose, status: [] === $errors ? 200 : 422);
    }

    #[AdminRoute(path: '/{uid}/attachment/{index}', name: 'attachment', options: ['methods' => ['GET'], 'requirements' => ['uid' => '\d+', 'index' => '\d+']])]
    public function attachment(int $uid, int $index, Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->role);

        try {
            $file = $this->mailbox->attachment($request->query->getString('folder', 'INBOX'), $uid, $index);
        } catch (\Throwable $e) {
            $this->logger->error('Mailbox: attachment failed.', ['exception' => $e::class]);
            $file = null;
        }

        if (null === $file) {
            throw $this->createNotFoundException();
        }

        $name = trim((string) preg_replace('#[\x00-\x1F\x7F/\\\\]+#', ' ', $file['name'])) ?: 'attachment';
        $fallback = (string) preg_replace('/[^A-Za-z0-9._ -]/', '_', $name);

        // Always a download: a received file must never render on this origin.
        return new Response($file['contents'], 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, $fallback),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Sends or saves what the compose form holds; null when it has to be shown again.
     *
     * @param array{folder:string,page:int,q:string} $where
     * @param array<string,mixed>|null              $source
     * @param array<string,mixed>                   $form
     * @param list<string>                          $errors
     */
    private function submit(Request $request, array $where, string $in, int $thread, string $mode, int $uid, ?array $source, array $form, array &$errors): ?Response
    {
        $intent = $request->request->getString('intent');
        $draft = 'draft' === $intent;
        $autosave = $draft && '1' === $request->headers->get('X-Mail-Autosave');
        $reply = \in_array($mode, ['reply', 'replyall'], true);

        $uploads = [];
        $size = 0;
        foreach ((array) ($request->files->all()['files'] ?? []) as $upload) {
            if (!$upload instanceof UploadedFile) {
                continue;
            }
            if (!$upload->isValid()) {
                $errors[] = $this->t('error.upload_failed', ['{name}' => $upload->getClientOriginalName()]);
                continue;
            }
            $size += $upload->getSize();
            $uploads[] = $upload;
        }

        if (!$draft) {
            if ('' === $form['to'].$form['cc'].$form['bcc']) {
                $errors[] = $this->t('error.no_recipient');
            }
            if ($reply && null !== $source && !MailComposer::hasOwnText($form['body'], $this->intro($source), OutgoingHtml::text($this->templates->signature()))) {
                $errors[] = $this->t('error.no_reply_text');
            }
            if ('new' === $mode && '' === trim($form['body']) && [] === $uploads) {
                $errors[] = $this->t('error.no_text');
            }
        }

        if ([] !== $errors) {
            return null;
        }

        try {
            $files = \in_array($mode, ['forward', 'draft'], true) ? $this->mailbox->files($in, $uid, $form['keep']) : [];
            $size += array_sum(array_map(static fn (array $f): int => \strlen($f['contents']), $files));

            if ($size > self::MAX_ATTACHMENTS) {
                $errors[] = $this->t('error.attachments_too_large');

                return null;
            }

            foreach ($uploads as $upload) {
                $files[] = ['name' => $upload->getClientOriginalName(), 'contents' => $upload->getContent(), 'type' => (string) $upload->getMimeType()];
            }

            // A reply continues the thread of what is answered; a draft keeps the thread it was saved with.
            [$inReplyTo, $references] = match (true) {
                null === $source => [null, []],
                $reply => [$source['messageId'] ?? null, $source['references'] ?? []],
                'draft' === $mode => [$source['inReplyTo'] ?? null, $source['references'] ?? []],
                default => [null, []],
            };
            $email = MailComposer::email($this->mailbox->address(), $this->fromName, $form, $files, $inReplyTo, $references);

            if ($draft) {
                $editing = 'draft' === $mode;
                $saved = $this->mailbox->saveDraft($email, $editing ? $in : null, $editing ? $uid : null);
                $drafts = $this->mailbox->draftsPath();
                $next = ['mode' => 'draft', 'in' => $drafts, 'uid' => $saved] + ($thread > 0 ? ['thread' => $thread] : []) + $this->query($where);

                if ($autosave) {
                    // The window keeps going as the saved draft: the next save replaces it, sending removes it.
                    return new JsonResponse([
                        'ok' => true,
                        'uid' => $saved,
                        'folder' => $drafts,
                        'action' => $this->generateUrl('admin_mail_compose', $next),
                        'files' => array_map(
                            static fn (array $f): array => ['index' => $f['index'], 'name' => $f['name']],
                            array_values(array_filter($this->mailbox->message($drafts, $saved)['attachments'] ?? [], static fn (array $f): bool => !$f['inline']))
                        ),
                    ], 200, ['Cache-Control' => 'private, no-store']);
                }

                $this->addFlash('success', $this->t('flash.draft_saved'));

                return $this->redirectToRoute('admin_mail_compose', $next);
            }

            $archive = 'send_archive' === $intent;
            $filed = $this->mailbox->send($email, 'new' === $mode ? null : $in, $uid ?: null, $mode, $archive);
            $this->addFlash(
                $filed ? 'success' : 'warning',
                $this->t($filed ? ($archive ? 'flash.sent_archived' : 'flash.sent') : 'flash.sent_not_filed')
            );

            // After answering in a conversation it stays open with the answer in it, as in webmail.
            return $thread > 0 && !$archive
                ? $this->redirectToRoute('admin_mail_show', ['uid' => $thread] + $this->query($where))
                : $this->redirectToRoute('admin_mail_index', $this->query($where));
        } catch (RfcComplianceException) {
            $errors[] = $this->t('error.bad_address');
        } catch (MailboxError $e) {
            $errors[] = $this->t($e->getMessage(), $e->parameters);
        } catch (\Throwable $e) {
            $this->logger->error('Mailbox: sending or saving failed.', ['exception' => $e::class]);
            $errors[] = $this->t($draft ? 'error.draft_failed' : 'error.send_failed');
        }

        return null;
    }

    /**
     * @param array<string,mixed>|null $source
     *
     * @return array{to:string,cc:string,bcc:string,subject:string,body:string,html:string,keep:list<int>}
     */
    private function prefill(string $mode, ?array $source, Request $request): array
    {
        $form = ['to' => '', 'cc' => '', 'bcc' => '', 'subject' => '', 'body' => '', 'html' => '', 'keep' => []];
        $signature = 'draft' === $mode ? '' : $this->templates->signature();

        if (null === $source) {
            return self::signed(['to' => trim($request->query->getString('to'))] + $form, $signature);
        }

        $all = array_column($source['attachments'], 'index');

        if ('draft' === $mode) {
            return [
                'to' => $source['to'], 'cc' => $source['cc'], 'bcc' => $source['bcc'], 'subject' => $source['subject'],
                'body' => $source['text'], 'html' => $this->quotable($source), 'keep' => $all,
            ];
        }

        if ('forward' === $mode) {
            $labels = [
                'title' => $this->t('forward.title'),
                'from' => $this->t('forward.from'),
                'date' => $this->t('forward.date'),
                'subject' => $this->t('forward.subject'),
                'to' => $this->t('forward.to'),
            ];
            $date = $this->when($source['date']);

            return self::signed([
                'subject' => MailComposer::forwardSubject($source['subject']),
                'body' => MailComposer::forwarded($source['text'], $source['from'], $source['to'], $source['subject'], $date, $labels),
                'html' => MailComposer::forwardedHtml($this->quotable($source), $source['from'], $source['to'], $source['subject'], $date, $labels),
                'keep' => $all,
            ] + $form, $signature);
        }

        // In "Sent" the other side of the conversation is the recipient.
        $own = $this->mailbox->isOwn($source['fromEmail']) && $source['replyTo'] === $source['fromEmail'];
        $form['to'] = $own ? $source['to'] : $source['replyTo'];
        $form['subject'] = MailComposer::replySubject($source['subject']);
        $form['body'] = MailComposer::quote($source['text'], $this->intro($source));
        $form['html'] = MailComposer::quoteHtml($this->quotable($source), $this->intro($source));

        if ('replyall' === $mode) {
            $seen = [mb_strtolower($this->mailbox->address()) => true, mb_strtolower($this->mailbox->accountUser()) => true];
            foreach (['to' => [$form['to'], $source['to']], 'cc' => [$source['cc']]] as $field => $lists) {
                $addresses = [];
                foreach ($lists as $list) {
                    foreach (array_filter(array_map('trim', explode(',', $list))) as $address) {
                        if (!isset($seen[mb_strtolower($address)])) {
                            $seen[mb_strtolower($address)] = true;
                            $addresses[] = $address;
                        }
                    }
                }
                $form[$field] = implode(', ', $addresses);
            }
        }

        return self::signed($form, $signature);
    }

    /**
     * The signature goes under the space for writing and above any quoted message, as webmail puts it.
     *
     * @param array{to:string,cc:string,bcc:string,subject:string,body:string,html:string,keep:list<int>} $form
     *
     * @return array{to:string,cc:string,bcc:string,subject:string,body:string,html:string,keep:list<int>}
     */
    private static function signed(array $form, string $signature): array
    {
        if ('' === $signature) {
            return $form;
        }
        $form['body'] = "\n\n-- \n".OutgoingHtml::text($signature).$form['body'];
        $room = '<div><br></div><div><br></div>';
        $form['html'] = '<div><br></div><div>-- </div>'.$signature.(str_starts_with($form['html'], $room) ? substr($form['html'], \strlen('<div><br></div>')) : $form['html']);

        return $form;
    }

    /**
     * @param array{folder:string,page:int,q:string} $where
     */
    private function reader(array $where, int $uid, string $open, string $images, string $draft): Response
    {
        try {
            $thread = $this->thread($where['folder'], $uid, $open, $images);
            if (null !== $thread && 'drafts' === $this->mailbox->role($where['folder'])) {
                return $this->draft($where, $uid, $thread);
            }
        } catch (\Throwable $e) {
            $this->addFlash('danger', $this->failure($e));

            return $this->redirectToRoute('admin_mail_index', $this->query($where));
        }

        if (null === $thread) {
            $this->addFlash('warning', $this->t('flash.gone'));

            return $this->redirectToRoute('admin_mail_index', $this->query($where));
        }

        return $this->client($where, $thread + ['draft' => $draft]);
    }

    /**
     * A saved answer opens in its conversation; a new mail, or an answer to a mail that is gone, on its own.
     *
     * @param array{folder:string,page:int,q:string} $where
     * @param array<string,mixed>                    $thread
     */
    private function draft(array $where, int $uid, array $thread): Response
    {
        $home = null;
        foreach ($thread['messages'] as $message) {
            if ('drafts' !== $message['role'] && ('inbox' === $message['role'] || 'inbox' !== ($home['role'] ?? ''))) {
                $home = $message;
            }
        }

        return null === $home
            ? $this->redirectToRoute('admin_mail_compose', ['mode' => 'draft', 'in' => $where['folder'], 'uid' => $uid] + $this->query($where))
            : $this->redirectToRoute('admin_mail_show', ['folder' => $home['folder'], 'uid' => $home['uid'], 'draft' => $where['folder'].':'.$uid]);
    }

    /**
     * The conversation with every open message made ready for its frame.
     *
     * @return array<string,mixed>|null
     */
    private function thread(string $folder, int $uid, string $open, string $images): ?array
    {
        $thread = $this->mailbox->conversation($folder, $uid, array_values(array_filter([$open, $images])));
        if (null === $thread) {
            return null;
        }

        foreach ($thread['messages'] as $i => $message) {
            if ($message['expanded'] && isset($message['text']) && !$message['tooLarge'] && (null !== $message['html'] || '' !== $message['text'])) {
                $thread['messages'][$i] = $this->present($message, $images === $message['key']);
            }
        }

        return $thread + ['anchor' => $uid, 'key' => $folder.':'.$uid];
    }

    /**
     * @param array<string,mixed> $message
     *
     * @return array<string,mixed>
     */
    private function present(array $message, bool $withImages): array
    {
        // Spam never loads anything by itself, whoever it claims to be from.
        $junk = 'junk' === $message['role'];
        $message['trusted'] = !$junk && $this->trusted->has($message['fromEmail']);
        $message['mayTrust'] = !$junk && '' !== $message['fromEmail'];

        // Plain text goes through the same frame, so its links behave the same way.
        $fold = $this->t('quote.show');
        $html = $message['html'] ?? MailHtml::fromText($message['text'], $fold);
        $view = MailHtml::render($html, $message['inline'], [], $fold);
        $loaded = [];
        if ([] !== $view['remote'] && ($withImages || $message['trusted'])) {
            $loaded = $this->images->fetch($view['remote']);
            $view = MailHtml::render($html, $message['inline'], $loaded, $fold);
        }

        $message['document'] = $view['document'];
        $message['remote'] = \count($view['remote']);
        $message['loaded'] = \count($loaded);
        $message['asked'] = $withImages || $message['trusted'];

        return $message;
    }

    /**
     * Folders, the list of conversations and the open one share one screen; the window for writing floats over them.
     *
     * @param array{folder:string,page:int,q:string} $where
     * @param array<string,mixed>|null              $thread
     * @param array<string,mixed>|null              $compose
     * @param array<string,mixed>|null              $confirm
     */
    private function client(array $where, ?array $thread = null, ?array $compose = null, ?array $confirm = null, int $status = 200): Response
    {
        $data = $where + [
            'here' => $this->query($where), 'thread' => $thread, 'compose' => $compose, 'confirm' => $confirm,
            'folders' => [], 'role' => '', 'list' => null, 'error' => null, 'address' => $this->mailbox->address(),
        ];

        if (!$this->mailbox->isConfigured()) {
            $data['error'] = $this->t('error.not_configured');
        } else {
            try {
                $data['folders'] = $this->mailbox->folders();
                $data['role'] = $this->mailbox->role($where['folder']);
                $data['list'] = $this->mailbox->list($where['folder'], $where['page'], $where['q']);
            } catch (\Throwable $e) {
                $data['error'] = $this->failure($e);
            }
        }

        $response = $this->render('@AdminMailbox/client.html.twig', $data + ['timezone' => $this->timezone], new Response(status: $status));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * @return array{folder:string,page:int,q:string}
     */
    private function where(Request $request): array
    {
        return [
            'folder' => $request->query->getString('folder', 'INBOX'),
            'page' => max(1, $request->query->getInt('page', 1)),
            'q' => mb_substr(trim($request->query->getString('q')), 0, 200),
        ];
    }

    /**
     * The address parameters that keep the reader in the same place.
     *
     * @param array{folder:string,page:int,q:string} $where
     *
     * @return array<string,string|int>
     */
    private function query(array $where): array
    {
        return ['folder' => $where['folder']]
            + ($where['page'] > 1 ? ['page' => $where['page']] : [])
            + ('' !== $where['q'] ? ['q' => $where['q']] : []);
    }

    private function failure(\Throwable $e): string
    {
        // The message of a failed login can quote the command, so only the class is logged.
        $this->logger->error('Mailbox: IMAP failed.', ['exception' => $e::class]);

        return $e instanceof MailboxError ? $this->t($e->getMessage(), $e->parameters) : $this->t('error.connection');
    }

    /**
     * The line above a quoted message: "20.12.2026 10:00, Jan <jan@example.com> wrote:".
     *
     * @param array<string,mixed> $source
     */
    private function intro(array $source): string
    {
        $date = $this->when($source['date']);
        $author = '' !== $source['from'] ? $source['from'] : $this->t('unknown_sender');

        return '' === $date ? $this->t('compose.wrote', ['{author}' => $author]) : $this->t('compose.wrote_on', ['{date}' => $date, '{author}' => $author]);
    }

    /**
     * The received message as editor HTML: its own formatting when it has HTML, otherwise its text.
     *
     * @param array<string,mixed> $source
     */
    private function quotable(array $source): string
    {
        return \is_string($source['html']) ? OutgoingHtml::fromReceived($source['html']) : OutgoingHtml::fromText((string) $source['text']);
    }

    private function when(?\DateTimeInterface $date): string
    {
        return null === $date ? '' : \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone($this->timezone))->format('d.m.Y H:i');
    }

    /** @param array<string, string|int> $parameters */
    private function t(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, self::DOMAIN);
    }
}
