# Operations

## Deployment checklist

1. `php bin/lint.php` reports no errors.
2. `/demo/` or your survey opens, and the language menu works.
3. These addresses return 403 or 404: `/config.php`, `/data/survey.sqlite`, `/surveys/demo.en.md`, `/brand.json`. If any file is shown, the server ignores `.htaccess`: **do not publish the site** until this is fixed.
4. HTTPS works; then uncomment the redirect in `.htaccess`.
5. `php bin/worker.php test` reports success for every channel, and a test response arrives by email and in Telegram. If not, see [Messages do not arrive](#messages-do-not-arrive).
6. Both cron jobs from the README run, and a file appears in `data/backups/`.
7. The consent text and the PDF are your own.

If your hosting allows it, move the data out of the web root:

```php
'data_dir' => '/home/account/marksurvey-data',
'db' => ['dsn' => 'sqlite:/home/account/marksurvey-data/survey.sqlite'],
```

Behind a reverse proxy, list its address in `trusted_proxies`. Otherwise all visitors share one rate limit.

## Reading answers

There is no page for viewing answers, on purpose. Copy the database file or a backup and open it in any SQLite client.

Each row of `responses` holds the same answers twice:

- `data`: keys and values, for example `{"size":"solo"}`;
- `data_text`: questions and answers in the visitor's language, for example `[{"q":"Team size","a":"Just me"}]`.

`completed_at` is empty for unfinished responses. Times are in UTC.

Finished responses as a table:

```sql
CREATE VIEW IF NOT EXISTS demo_answers AS
SELECT id, locale, completed_at,
       json_extract(data, '$.name')       AS name,
       json_extract(data, '$.email')      AS email,
       json_extract(data, '$.difficulty') AS difficulty,
       consent_invite_at IS NOT NULL      AS wants_invite
FROM responses
WHERE survey = 'demo' AND completed_at IS NOT NULL;
```

How often each option was chosen in a `checkboxes` field:

```sql
SELECT option.value, count(*) AS answers
FROM responses, json_each(responses.data, '$.channels') AS option
WHERE survey = 'demo' AND completed_at IS NOT NULL
GROUP BY option.value
ORDER BY answers DESC;
```

Delete one person's data, including unfinished responses (write the address in lowercase):

```sql
DELETE FROM notifications WHERE response_id IN (SELECT id FROM responses WHERE lower(email) = 'ann@example.com');
DELETE FROM responses WHERE lower(email) = 'ann@example.com';
```

Backups keep deleted data until they expire (`backup_keep_days`, 14 days by default).

## Backups

`bin/backup.php` makes a consistent copy with `VACUUM INTO`. If that fails, it copies the file. Copies are stored in `data/backups/` on the same server, so download them regularly.

To restore, stop the site, replace `data/survey.sqlite` with a copy, delete `survey.sqlite-wal` and `survey.sqlite-shm` if they exist, and check that PHP can write to the file. Keep `data/secret.key`: without it, visitors cannot update earlier responses from their browser.

## PostgreSQL and MySQL

Copy `config.pgsql.example.php` or `config.mysql.example.php` to `config.local.php` and change the values. Tables are created on first use. Back up with `pg_dump` or `mysqldump`; `bin/backup.php` prints an example. Existing SQLite answers are not moved.

## Notifications

Every submission is queued, then sent by a separate process for each channel. If the hosting does not allow starting processes, or its command-line PHP cannot run MarkSurvey, the web process sends them after replying to the visitor and writes the reason to `data/app.log`. Cron repeats failed messages, up to 6 attempts in total.

- Email: use a `from` address on your own domain, with SPF and DKIM configured. An empty SMTP host means PHP `mail()`.
- Telegram: create a bot with @BotFather and set `bot_token` and `chat_id`. Answers are not included unless you enable `include_answers`, because Telegram is a third-party service.

### Messages do not arrive

1. Run `php bin/worker.php test` on the server as the site user, not as root (files created by root in `data/` may become read-only for the site). It sends a test message through every channel and prints the exact reason of a failure. It also shows which PHP the site uses for background sending.
2. Submit a response and look at the end of `data/app.log`.
3. If the log says that background PHP does not work, set `notify.php_cli` to the full path of PHP 8.4 or newer, for example `/usr/bin/php8.4`. Use the same path in cron.
4. Send everything that is still unsent: `php bin/worker.php retry`.

### Servers with several IP addresses

Set `outgoing_ip` in `config.local.php` to choose the address for connections to SMTP and Telegram, for example when SPF or a firewall allows only one:

```php
'outgoing_ip' => '203.0.113.10',
```

- The address must belong to the server; `hostname -I` lists them on Linux. Behind NAT, use the internal address.
- An IPv4 address connects only to IPv4 servers, and an IPv6 address only to IPv6 servers.
- If the address cannot be used, nothing is sent from another one: the reason goes to `data/app.log`, and Telegram messages are retried.
- PHP `mail()` ignores this setting, because the hosting's own mail server makes the connection. This includes the fallback after an SMTP error.
- Database connections are not affected.

## Counters

Put the code from your analytics service into `analytics.code` in `config.local.php` and list the addresses it uses in `analytics.hosts`. The page's Content Security Policy blocks every other address. `php bin/lint.php` reports addresses written incorrectly.

Google Analytics without advertising features:

```php
'analytics' => [
    'code' => <<<'HTML'
        <script async src="https://www.googletagmanager.com/gtag/js?id=G-XXXXXXXXXX"></script>
        <script>
          window.dataLayer = window.dataLayer || [];
          function gtag(){dataLayer.push(arguments);}
          gtag('js', new Date());
          gtag('config', 'G-XXXXXXXXXX');
        </script>
        HTML,
    'hosts' => [
        'https://www.googletagmanager.com', 'https://*.google-analytics.com', 'https://*.google.com',
    ],
],
```

For Yandex Metrica, paste its code the same way and start with these addresses:

```php
'hosts' => ['https://mc.yandex.ru', 'https://mc.yandex.com', 'https://yastatic.net', 'wss://mc.yandex.ru', 'wss://mc.yandex.com'],
```

Services change their addresses: see the current lists of [Google](https://developers.google.com/tag-platform/security/guides/csp) and [Yandex](https://yandex.ru/support/metrica/en/code/install-counter-csp). If the counter shows no visits, open the browser console: it names every blocked address.

- To count submissions, use the thank-you page as a goal: its address contains `done=1`.
- Counters load **before** the visitor gives consent and send data to a third party. Ask your lawyer whether you may do that and what the privacy policy must say.
- The code runs on the page with the answers, so add only services you trust. Session recording can show answers: typed text is marked as private for Yandex Metrica, but chosen options are not. Keep recording (Session Replay) off, or check what it stores.

## Another interface language

Copy `lang/en.php` to `lang/{code}.php`, translate the values and run `composer test`, which checks that no text is missing.

## nginx

`.htaccess` does not work in nginx. The equivalent for a site in the domain root:

```nginx
location ~* ^/assets/[A-Za-z0-9_./-]+\.(css|js|png|jpe?g|webp|svg|pdf)$ { try_files $uri =404; }
location / {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_param SCRIPT_NAME /index.php;
    fastcgi_pass unix:/run/php/php8.4-fpm.sock;
}
```

This nginx example is not covered by automated tests; go through the checklist above after setting it up.
