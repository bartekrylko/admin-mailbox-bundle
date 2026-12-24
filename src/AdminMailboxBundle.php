<?php

declare(strict_types=1);

namespace Bartekrylko\AdminMailboxBundle;

use Bartekrylko\AdminMailboxBundle\EventListener\MailboxLocale;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * The mail client of an EasyAdmin panel. Accounts come only from the configuration
 * (environment variables of the application), never from this package.
 */
final class AdminMailboxBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('imap_dsn')->defaultNull()->info('imaps://user:password@host:993 (imap:// without TLS); empty: the account of mailer_dsn')->end()
                ->scalarNode('mailer_dsn')->defaultNull()->info('smtp(s)://user:password@host whose account is read when imap_dsn is empty')->end()
                ->scalarNode('from_address')->defaultNull()->info('address the mail is sent from; empty: the mailbox user')->end()
                ->scalarNode('from_name')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('role')->defaultValue('ROLE_ADMIN')->cannotBeEmpty()->end()
                ->scalarNode('timezone')->defaultValue('Europe/Warsaw')->cannotBeEmpty()->end()
                ->scalarNode('locale')->defaultNull()->info('language of the mail screen when the application default is another one, e.g. pl')->end()
                ->booleanNode('mark_read_on_open')->defaultTrue()->info('false when another process imports unread mail from the same mailbox')->end()
            ->end();
    }

    /**
     * @param array{imap_dsn: ?string, mailer_dsn: ?string, from_address: ?string, from_name: string, role: string, timezone: string, locale: ?string, mark_read_on_open: bool} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        foreach ($config as $name => $value) {
            $container->parameters()->set('admin_mailbox.' . $name, $value);
        }
        $container->import('../config/services.php');

        if (null !== $config['locale']) {
            $container->services()->set(MailboxLocale::class)
                ->arg('$locale', $config['locale'])
                // After the router (32), before LocaleListener (16) reads `_locale`.
                ->tag('kernel.event_listener', ['event' => 'kernel.request', 'priority' => 20]);
        }
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $builder->prependExtensionConfig('doctrine', ['orm' => ['mappings' => ['AdminMailboxBundle' => [
            'type' => 'attribute',
            'is_bundle' => false,
            'dir' => __DIR__ . '/Entity',
            'prefix' => 'Bartekrylko\AdminMailboxBundle\Entity',
            'alias' => 'AdminMailbox',
        ]]]]);
    }
}
