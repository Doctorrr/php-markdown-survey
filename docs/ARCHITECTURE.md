# Architecture

Plain PHP without a framework. `index.php` builds a `Request`, passes it to `App` and sends the `Response`.

| Path | Responsibility |
| --- | --- |
| `src/App.php` | Routing, showing a form, autosave, submission |
| `src/Parser/` | Markdown file to `Survey`, `Section` and `Field` objects |
| `src/Render/` | HTML, brand colors, limited Markdown |
| `src/I18n/`, `lang/` | Interface texts |
| `src/Security/` | Form token, rate limits, sanitizing, validation |
| `src/Storage/` | PDO wrapper, responses, schemas, backup |
| `src/Notify/` | Queue, email and Telegram |
| `assets/app.js` | Local draft, autosave, WebMCP |
| `bin/` | Linter, backup, notification worker |

## Life of a response

1. `GET /{survey}/` shows the form with a CSRF token and a random private response token. The browser keeps the response token and the draft in `localStorage`.
2. When a field changes, the browser sends the whole form with `_action=autosave`. Invalid values are skipped and a draft row is saved.
3. On submit the browser checks required fields and email. The server then validates all answers. Errors return the form with status 422; success redirects to the thank-you page.
4. The response is matched by its private token, or by email if `match_by_email` is on, and is then updated or created.
5. Notifications go into a queue and a background process sends them after the response.

Without JavaScript only steps 1, 3, 4 and 5 happen, and the form still works.

## Decisions

- **Finished responses change only through a submission.** A stale autosave must not overwrite them.
- **Only a keyed hash of the response token is stored.** A leaked database does not let anyone edit responses.
- **SQL values are always bound and output is always escaped.** `Sanitizer` is an extra layer, not the protection itself.
- **Consent is not restored from the draft** and has to be given for every submission.
- **WebMCP uses a JavaScript tool, not form attributes.** Attributes would offer consent checkboxes and the honeypot to agents. The API is still changing: the code supports `window.toolManager`, `document.modelContext` and `navigator.modelContext`.
- **Bootstrap is stored locally**, so the page makes no external requests unless the site owner adds a counter in `analytics`.
- **No versions of a survey.** `data_text` keeps the questions as the visitor saw them.

## Database

`responses`, `rate_limits` and `notifications` are defined in `src/Storage/schema/`. A new driver needs a schema file and an entry in `Database::DRIVERS`.
