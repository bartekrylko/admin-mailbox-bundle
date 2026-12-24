# Admin mailbox bundle

A mail client for an EasyAdmin 5 panel (texts in Polish and English) (Symfony 7.4 or 8): folders, search, reading, replies,
forwarding, drafts and attachments. Mail is written in a formatting editor (bold, italics, lists, quotes,
links) and goes out as simple HTML with a plain text part. The mailbox is read live over IMAP; nothing is
copied to the database except the senders whose outside pictures are shown without asking.

The package holds no account data. The application gives the mailbox through its environment.

## Install

```bash
composer config repositories.admin-mailbox vcs https://github.com/bartekrylko/admin-mailbox-bundle.git
composer require bartekrylko/admin-mailbox-bundle
```

Enable the bundle in `config/bundles.php`:

```php
Bartekrylko\AdminMailboxBundle\AdminMailboxBundle::class => ['all' => true],
```

Configure it in `config/packages/admin_mailbox.yaml`:

```yaml
admin_mailbox:
    imap_dsn: '%env(default::MAILBOX_DSN)%'   # imaps://user:password@host:993; empty: the account of mailer_dsn
    mailer_dsn: '%env(MAILER_DSN)%'           # optional: its SMTP account is read when imap_dsn is empty
    from_address: ~                           # optional: address mail is sent from (default: the mailbox user)
    from_name: 'My shop'                      # name in the From header
    role: ROLE_ADMIN                          # every action checks it
    timezone: Europe/Warsaw
    locale: ~                                 # e.g. pl when the application's default language is another one
    mark_read_on_open: true                   # false when another process imports unread mail from the same mailbox
```

Then:

- add the menu item in the dashboard: `MenuItem::linkToRoute('Mail', 'fa fa-inbox', 'admin_mail_index')`
  (routes are `<dashboard route name>_mail_*`; the templates assume the dashboard route is `admin`);
- create the table with a migration (`php bin/console doctrine:migrations:diff`): `mail_trusted_senders`;
- publish the styles and script: `php bin/console assets:install`;
- to match the panel's colours, set the `--mailbox-*` variables of `public/mail.css` on `body.mail-page` in a stylesheet of the panel.

Mail goes out through the application's mailer transport, so the transport must be allowed to send as
`from_address`.

## Security

- Received HTML is cleaned and shown in a sandboxed iframe with a policy that allows no network.
- Outside pictures load only when asked, fetched by the server from public addresses only.
- Attachments are always downloads, never shown on the panel's origin.
- Every state change is a POST with a CSRF token; every action checks `role`.
- Errors of the IMAP connection are logged by class only: their text can quote the login.
- Written HTML is cleaned twice: in the browser by DOMPurify, on the server by `symfony/html-sanitizer`,
  down to blocks, line breaks, bold, italics, underline, strikethrough, lists, quotes and http(s)/mailto
  links. Quotes get their style inline, because Outlook ignores stylesheets.

## Bundled scripts

`public/vendor/` holds [Squire](https://github.com/neilj/Squire) 2.4.11 (MIT), the editor, and
[DOMPurify](https://github.com/cure53/DOMPurify) 3.5.2 (Apache-2.0, dual-licensed with MPL-2.0), with their
licence files. Without script the form falls back to a plain text box.

## Development

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse
```
