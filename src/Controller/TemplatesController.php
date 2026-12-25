<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Controller;

use Bartekrylko\AdminMailboxBundle\Mailbox\MailboxError;
use Bartekrylko\AdminMailboxBundle\Mailbox\MailTemplates;
use Bartekrylko\AdminMailboxBundle\Mailbox\OutgoingHtml;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Ready answers and the signature of the mailbox. The window for writing saves a new answer
 * from its text without leaving the mail (JSON); this page edits and removes them.
 */
#[AdminRoute(path: '/mail/templates', name: 'mail_templates')]
final class TemplatesController extends AbstractController
{
    public function __construct(
        private readonly MailTemplates $templates,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        private readonly string $role,
    ) {}

    #[AdminRoute(path: '', name: 'index', options: ['methods' => ['GET']])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->role);

        $templates = $this->templates->all();
        $id = $request->query->getInt('edit');
        $editing = array_values(array_filter($templates, static fn (array $t): bool => $t['id'] === $id))[0] ?? null;

        return $this->page($templates, $editing, $this->templates->signature());
    }

    #[AdminRoute(path: '/save', name: 'save', options: ['methods' => ['POST']])]
    public function save(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->role);

        $json = '1' === $request->headers->get('X-Mail-Template');
        $id = $request->request->getInt('id') ?: null;
        $name = $request->request->getString('name');
        $html = self::html($request);

        if (!$this->isCsrfTokenValid('mail_templates', $request->request->getString('_csrf_token'))) {
            return $this->failed($json, 'flash.expired', $id, $name, $html);
        }

        try {
            $saved = $this->templates->save($id, $name, $html);
        } catch (MailboxError $e) {
            return $this->failed($json, $e->getMessage(), $id, $name, $html, $e->parameters);
        } catch (\Throwable $e) {
            $this->logger->error('Mailbox: saving a template failed.', ['exception' => $e::class]);

            return $this->failed($json, 'error.template_failed', $id, $name, $html);
        }

        if ($json) {
            return new JsonResponse(['ok' => true] + $saved);
        }
        $this->addFlash('success', $this->t('templates.saved'));

        return $this->redirectToRoute('admin_mail_templates_index');
    }

    #[AdminRoute(path: '/{id}/delete', name: 'delete', options: ['methods' => ['POST'], 'requirements' => ['id' => '\d+']])]
    public function delete(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->role);

        if ($this->isCsrfTokenValid('mail_templates', $request->request->getString('_csrf_token'))) {
            $this->templates->delete($id);
            $this->addFlash('success', $this->t('templates.deleted'));
        } else {
            $this->addFlash('warning', $this->t('flash.expired'));
        }

        return $this->redirectToRoute('admin_mail_templates_index');
    }

    #[AdminRoute(path: '/signature', name: 'signature', options: ['methods' => ['POST']])]
    public function signature(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->role);

        if (!$this->isCsrfTokenValid('mail_templates', $request->request->getString('_csrf_token'))) {
            $this->addFlash('warning', $this->t('flash.expired'));
        } else {
            try {
                $this->templates->saveSignature(self::html($request));
                $this->addFlash('success', $this->t('templates.signature_saved'));
            } catch (MailboxError $e) {
                $this->addFlash('danger', $this->t($e->getMessage(), $e->parameters));
            }
        }

        return $this->redirectToRoute('admin_mail_templates_index');
    }

    /**
     * The editor sends HTML; without script the plain text box is used.
     */
    private static function html(Request $request): string
    {
        return '1' === $request->request->getString('editor')
            ? $request->request->getString('html')
            : OutgoingHtml::fromText($request->request->getString('text'));
    }

    /**
     * @param array<string,string|int> $parameters
     */
    private function failed(bool $json, string $message, ?int $id, string $name, string $html, array $parameters = []): Response
    {
        $text = $this->t($message, $parameters);
        if ($json) {
            return new JsonResponse(['ok' => false, 'error' => $text], 422);
        }

        return $this->page($this->templates->all(), ['id' => $id ?? 0, 'name' => $name, 'html' => $html], $this->templates->signature(), $text, 422);
    }

    /**
     * @param list<array{id:int,name:string,html:string}>       $templates
     * @param array{id:int,name:string,html:string}|null         $editing
     */
    private function page(array $templates, ?array $editing, string $signature, ?string $error = null, int $status = 200): Response
    {
        $response = $this->render('@AdminMailbox/templates.html.twig', [
            'templates' => array_map(static function (array $t): array {
                $text = (string) preg_replace('/\s+/u', ' ', OutgoingHtml::text($t['html']));

                return $t + ['preview' => mb_strlen($text) > 140 ? mb_substr($text, 0, 139).'…' : $text];
            }, $templates),
            'editing' => $editing,
            // Without script the plain text box is edited; its lines come from the HTML's blocks.
            'editing_text' => null === $editing ? '' : OutgoingHtml::text($editing['html']),
            'signature' => $signature,
            'signature_text' => OutgoingHtml::text($signature),
            'error' => $error,
            'max' => MailTemplates::MAX,
        ], new Response(status: $status));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** @param array<string, string|int> $parameters */
    private function t(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'admin_mailbox');
    }
}
