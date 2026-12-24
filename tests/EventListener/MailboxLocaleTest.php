<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle\Tests\EventListener;

use Bartekrylko\AdminMailboxBundle\Controller\MailboxController;
use Bartekrylko\AdminMailboxBundle\EventListener\MailboxLocale;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class MailboxLocaleTest extends TestCase
{
    public function testOnlyTheMailScreenGetsTheConfiguredLanguage(): void
    {
        $mail = $this->request(MailboxController::class.'::index');
        $other = $this->request('App\\Controller\\Admin\\DashboardController::index');

        (new MailboxLocale('pl'))($this->event($mail));
        (new MailboxLocale('pl'))($this->event($other));

        self::assertSame('pl', $mail->attributes->get('_locale'));
        self::assertFalse($other->attributes->has('_locale'));
    }

    private function request(string $controller): Request
    {
        $request = new Request();
        $request->attributes->set('_controller', $controller);

        return $request;
    }

    private function event(Request $request): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
