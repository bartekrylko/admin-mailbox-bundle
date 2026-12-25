<?php

declare(strict_types=1);

use Bartekrylko\AdminMailboxBundle\Controller\MailboxController;
use Bartekrylko\AdminMailboxBundle\Controller\TemplatesController;
use Bartekrylko\AdminMailboxBundle\Mailbox\AdminMailbox;
use Bartekrylko\AdminMailboxBundle\Mailbox\MailTemplates;
use Bartekrylko\AdminMailboxBundle\Mailbox\RemoteImages;
use Bartekrylko\AdminMailboxBundle\Mailbox\TrustedSenders;
use Bartekrylko\AdminMailboxBundle\Twig\MailboxAssets;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure()->private();

    $services->set(AdminMailbox::class)
        ->arg('$imapDsn', param('admin_mailbox.imap_dsn'))
        ->arg('$mailerDsn', param('admin_mailbox.mailer_dsn'))
        ->arg('$fromAddress', param('admin_mailbox.from_address'))
        ->arg('$markReadOnOpen', param('admin_mailbox.mark_read_on_open'));

    $services->set(RemoteImages::class)->arg('$http', service('http_client'));
    $services->set(TrustedSenders::class);
    $services->set(MailTemplates::class);
    $services->set(MailboxAssets::class)->arg('$packages', service('assets.packages'));

    $services->set(MailboxController::class)
        ->arg('$role', param('admin_mailbox.role'))
        ->arg('$fromName', param('admin_mailbox.from_name'))
        ->arg('$timezone', param('admin_mailbox.timezone'))
        ->tag('controller.service_arguments')
        ->tag('ea.admin_route_controller');

    $services->set(TemplatesController::class)
        ->arg('$role', param('admin_mailbox.role'))
        ->tag('controller.service_arguments')
        ->tag('ea.admin_route_controller');
};
