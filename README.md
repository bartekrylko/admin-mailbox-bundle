# Admin mailbox bundle

A mail client for a support inbox in an EasyAdmin 5 panel (texts in Polish and English) (Symfony 7.4 or 8).
The mailbox is read live over IMAP; the database keeps only reply templates, the signature and the senders
whose outside pictures are shown without asking.

- **Conversations.** Mail is grouped by Message-ID, In-Reply-To and References (never by subject alone),
  across folders: a thread shows the customer's mail together with the replies from Sent. Older messages
  are folded; the newest and the unread ones are open, and the quoted history hides behind "•••".
- **Answers on the page**, under the message being answered, as in webmail: reply, reply all and forward open
  in the conversation with the quoted mail behind "•••", and can be moved to a window. A saved answer goes on
  in its conversation, also when opened from Drafts.
- **Writing window** in the lower right corner for new mail: it stays open while you move around the mailbox,
  can be minimised, enlarged or resized with the mouse, and remembers its size.
- **Drafts and undo.** Drafts are saved as you type; closing keeps the draft, the bin icon drops it. Sending
  waits five seconds and can be undone. "Send and archive" clears the conversation from the inbox.
- **Formatting editor** (bold, italics, lists, quotes, links); mail goes out as simple HTML that Outlook
  shows as written, with a plain text part.
- **Reply templates and a signature**, shared by everyone who works on the mailbox.
- **Search operators** (`from:`, `to:`, `subject:`, `is:unread`, `is:starred`, `has:attachment`,
  `after:2026-12-01`, `before:`) and quick filters; address suggestions from recent mail.
- **Archive**, star, read/unread, spam, move and delete on a conversation, from the list on hover or in bulk.
- **Keyboard shortcuts** (`?` lists them), drag and drop of attachments, download of the original `.eml`.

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
- create the tables with a migration (`php bin/console doctrine:migrations:diff`): `mail_trusted_senders`
  and `mail_templates`;
- the archive folder is found by its special-use flag or its name (`Archive`, `Archiwum`); without one,
  the first archiving creates `Archive` under the inbox;
- publish the styles and script: `php bin/console assets:install` (after every update of the package too; their
  addresses change with their contents, so a long browser cache is safe);
- to match the panel's colours, set the `--mailbox-*` variables of `public/mail.css` on `body.mail-page` in a stylesheet of the panel.

Mail goes out through the application's mailer transport, so the transport must be allowed to send as
`from_address`.

## Security

- Received HTML is cleaned and shown in a sandboxed iframe with a policy that allows no network and no
  script. The sandbox lets the panel read the frame (`allow-same-origin`) only to fit its height and fold
  the quote; with scripts blocked by both the sandbox and the policy, the mail itself cannot use that.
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
licence files. Without script the mailbox still works with whole pages: the writing window becomes a page
and the form falls back to a plain text box.

## Development

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse
```
