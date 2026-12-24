<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\EventListener;

use Bartekrylko\AdminMailboxBundle\Controller\MailboxController;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Gives the mail screen the configured language when the application's default is another one.
 * Runs after the router and before Symfony's LocaleListener, which applies `_locale`.
 */
final class MailboxLocale
{
    public function __construct(private readonly string $locale)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        $controller = $event->getRequest()->attributes->get('_controller');
        if (\is_string($controller) && str_starts_with($controller, MailboxController::class.'::')) {
            $event->getRequest()->attributes->set('_locale', $this->locale);
        }
    }
}
