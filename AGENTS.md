# Guide for AI coding agents

MarkSurvey turns Markdown files into web forms. Read [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) before changing code and [docs/FORMAT.md](docs/FORMAT.md) before writing a survey.

## Commands

```bash
composer install
composer test                       # PHPUnit on SQLite
composer lint                       # surveys, their languages, brand contrast
php -S 127.0.0.1:8000               # local site, not for public use
npm install --no-save playwright-core && node tests/browser/smoke.mjs   # needs the local site and Chrome
```

Run the suite on another database with `TEST_DB_DRIVER`, `TEST_DB_DSN`, `TEST_DB_USER` and `TEST_DB_PASS`; see `.github/workflows/ci.yml`. The tests delete data in that database.

## Rules

- PHP 8.4+, strict types, no runtime Composer dependencies, no build step.
- Bind every SQL value. Escape every output with `Html`. Never print survey or visitor text directly.
- Keep `sqlite.sql`, `pgsql.sql` and `mysql.sql` in step.
- The form must work without JavaScript, with a keyboard and at a width of 320 px.
- No inline scripts and no external requests: the Content Security Policy blocks them. The only exception is the site owner's own `analytics` block in the config.
- Agents and scripts must never tick consent fields or submit for the visitor.
- A new interface text goes into every file in `lang/`.
- The browser's own form validation stays on: do not add `novalidate`. The server check and its error list are the fallback.
- A new field type touches `Field`, `SurveyParser`, `FormRenderer` (including `agentTool`), `AnswerValidator`, `ResponseStore`, `docs/FORMAT.md` and all demo surveys.
- Never commit `config.local.php` or anything from `data/`.

## Creating a survey

1. Copy the structure of `surveys/demo.en.md` to `surveys/{name}.{locale}.md`.
2. Write short English keys and never rename them after publishing.
3. Keep keys and option values identical in every language.
4. Run `composer lint` and fix all warnings.
