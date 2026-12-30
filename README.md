# MarkSurvey: PHP survey builder powered by Markdown

[![CI](https://github.com/Doctorrr/php-markdown-survey/actions/workflows/ci.yml/badge.svg)](https://github.com/Doctorrr/php-markdown-survey/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-0f766e.svg)](LICENSE)

A lightweight, self-hosted **survey and form builder in PHP**. Write a questionnaire as a Markdown file, upload it, and get an accessible responsive web form with autosave, spam protection and notifications. No build step, no framework, no runtime dependencies to install.

Surveys can be written in **any language**. The interface is translated into English, Russian, Spanish and Chinese, and adding another language takes one file.

![A survey made with MarkSurvey](docs/screenshots/light.png)

## From Markdown to a form

```markdown
---
title: Customer survey
minutes: 3
---

## About you

- [text*] name | Your name | As you would like to be addressed
- [email*] email | Email
- [radio] size | Team size
  - solo: Just me
  - team: A team

## Consent

- [consent] consent | I agree to the [privacy policy](privacy.pdf)

# @thanks

**Thank you.** We will be in touch.
```

Save it as `surveys/customers.en.md` and open `https://example.com/customers/`.

## Features

- **14 field types**: text, textarea, email, link, list of links, phone, number, select, radio, checkbox, checkboxes, scale, required consent and optional invitation consent.
- **Multilingual**: `customers.en.md`, `customers.es.md`, `customers.zh.md` and so on get a language menu automatically.
- **Nothing is lost**: answers are saved on every field change, on the server and in the browser.
- **Accessible**: keyboard navigation, linked labels and errors. The browser points at a missed field before sending; the server checks again and lists what is left. Brand color contrast is checked against WCAG 2.2 AA.
- **Your brand**: logo, footer, colors, font and radius in `brand.json`. The dark theme follows the device.
- **Protected**: form tokens, honeypot, rate limits, bound SQL values, escaped output and a strict Content Security Policy.
- **Your data**: SQLite by default, PostgreSQL and MySQL/MariaDB through the config. No external requests from the page unless you add a counter.
- **Notifications**: email (SMTP with a `mail()` fallback) and Telegram, sent in the background so visitors do not wait.
- **Optional counters**: Google Analytics, Yandex Metrica or another service through the config, limited to the addresses you list.
- **AI agents**: browsers with WebMCP can fill in the form for the visitor. Agents cannot give consent or submit.

| Dark theme | Phone | Errors |
| --- | --- | --- |
| ![Dark theme](docs/screenshots/dark.png) | ![Phone](docs/screenshots/mobile-dark.png) | ![Error summary](docs/screenshots/errors.png) |

## Requirements

PHP 8.4 or newer with `intl`, `mbstring` and `pdo_sqlite` (or `pdo_pgsql` / `pdo_mysql`), and Apache with `mod_rewrite` and `.htaccess` enabled. `curl` is recommended for Telegram. For nginx see [Operations](docs/OPERATIONS.md#nginx).

## Installation

1. Copy the files to the site directory. A subdirectory works too.
2. Make `data/` writable by PHP.
3. Create `config.local.php` with your changes to [`config.php`](config.php):

   ```php
   <?php
   return [
       'default_survey' => 'customers',
       'notify' => [
           'email' => ['to' => 'you@example.com', 'from' => 'survey@example.com'],
       ],
   ];
   ```

4. Edit `brand.json` and your survey. Put your logo, images and privacy policy PDF into `assets/`.
5. Check everything with `php bin/lint.php`.
6. Add the cron jobs:

   ```cron
   # Backup of the SQLite database every night
   15 3 * * * /usr/bin/php /path/to/marksurvey/bin/backup.php
   # Retry failed notifications
   */5 * * * * /usr/bin/php /path/to/marksurvey/bin/worker.php
   ```

7. Go through the [deployment checklist](docs/OPERATIONS.md#deployment-checklist).

To try it on your computer, run `php -S 127.0.0.1:8000` and open <http://127.0.0.1:8000/demo/>. PHP's built-in server ignores `.htaccess`, so never use it on a public address.

## Before you collect real answers

- The consent text in the demo and `assets/demo-privacy.pdf` are placeholders. Ask a lawyer to prepare yours.
- By default, unfinished answers reach the server **before** consent is ticked. Set `autosave_requires_consent` to `true` to change that.
- By default, a new submission with the same email replaces the earlier one, and email ownership is not verified. Set `match_by_email` to `false` to change that.

## Documentation

- [Survey format](docs/FORMAT.md)
- [Operations](docs/OPERATIONS.md): deployment, reading answers, backups, databases
- [Architecture](docs/ARCHITECTURE.md)
- [Guide for AI coding agents](AGENTS.md)

Examples with every field type: [English](surveys/demo.en.md), [Русский](surveys/demo.ru.md), [Español](surveys/demo.es.md), [中文](surveys/demo.zh.md).

## Tests

```bash
composer install
composer test
```

CI runs the suite on SQLite, PostgreSQL and MySQL and checks the form in Chrome on every push.

## License

[MIT](LICENSE). Bootstrap is included under its own [MIT license](assets/vendor/bootstrap.LICENSE.txt).
