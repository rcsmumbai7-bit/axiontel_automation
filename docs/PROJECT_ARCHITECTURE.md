# Architecture

```
Browser -> Apache -> static Next.js files
                  -> /api/v1/*                PHP front controller -> Guard -> Controller -> Service -> PDO
                  -> /api/webhooks/whatsapp   verify, store, queue, 200
Cron    -> process_queue.php                  webhooks, sends, automations, campaigns
        -> maintenance.php                    cleanup, account checks, template sync
```

- `backend/app/Core`: config, database, requests, sessions, encryption, rate limits.
- `backend/app/Middleware/Guard.php`: origin, CSRF, sign-in, workspace and role, before every handler.
- `backend/app/Services`: business rules. `Sender` is the only path for outgoing messages.
- `backend/routes/api.php`: every endpoint with its minimum role.
- `frontend/src/lib`: API client and sign-in state. `components`: UI kit. `app`: screens.

## Local development
`run-local.cmd` starts a clean local database, the API and the worker on port 8000. `run-local.cmd -Demo` uses a separate database with fictional data. With it running, `npm run dev` on port 3000 forwards `/api` to it. Nothing of this is in the upload package.

## Where configuration lives
Meta app ID, app secret, webhook verify token and Graph version are platform-wide in `config.php`. The WhatsApp Business account ID, phone number ID and access token belong to each workspace and are entered in Settings; the token is encrypted.

## Decisions
- Anything that counts against a plan locks the subscription row first, inside its transaction.
- An account's status changes only on a definite answer from Meta, never because Meta could not be reached.
- **No Models or Repositories layer.** SQL lives in services and controllers through a small PDO helper. One database and one query style did not justify two more layers.
- **No Composer packages.** Nothing to install on shared hosting.
- **Sessions in the database**, so they can be listed and revoked. Workspace and role are read from the server on each request.
- **Queue in MySQL.** One atomic UPDATE claims jobs; a named lock keeps one worker running.
- **At most once sending.** If Meta gives no answer, the message is marked unconfirmed and never resent. Each send carries a reference, so a later webhook can still confirm it.
- **Polling**: open chat 5 s, list 8 s, paused in hidden tabs.
- **Detail pages use `?id=`** because static export cannot serve unknown paths.
- Agents can see every conversation in their workspace.
- Adding a tag through an automation, or importing contacts, does not trigger other automations.
- The visual workflow builder was left out; automations use a form editor. The engine is done, so it can be added later.
- No payment provider. Super admins set plans and limits by hand. Trial end dates are shown but do not block use.
