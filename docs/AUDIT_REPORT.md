# Audit, 30 November 2026

Method: read the code, searched for mock data, probed the running system for faults the tests did not cover, then broke 17 protections on purpose to see whether the tests noticed.

## 1. Fully implemented (MySQL, tested locally)
Registration, email verification, login, sessions, password reset, workspaces, invitations, roles, contacts, tags, consent, CSV import and export, conversations, notes, notifications, automations, queue, analytics, admin.

## 2. Partially implemented
| Feature | What is missing |
|---|---|
| WhatsApp connection, sending, media, templates, campaigns, webhook | Only run against a mock Meta server |
| Embedded Signup | The Facebook popup has never been opened |
| Email | PHP `mail()` has never delivered a real message |
| Subscriptions | Limits work; no payments, and trial end is not enforced |
| Automations | Form editor, no visual canvas |

## 3. Mock or hardcoded data
None in the app or the upload package. Demo data came only from `database/seeders/dev.php`, which refuses to run in production. The local launcher used to run it automatically; it now needs `-Demo` and uses a separate database.

## 4 to 6. Found and fixed
| Severity | Problem | Fix |
|---|---|---|
| High | A malformed webhook item blocked valid messages in the same event | Items are processed separately; the failed event is kept |
| High | A network outage marked a healthy account as broken | Only a refusal by Meta changes the state |
| Medium | Plan limits could be exceeded by simultaneous requests | Subscription row locked first |
| Medium | Accepted-then-failed messages counted as sent and failed | Counted once; delivery rate uses sent plus failed |
| Medium | Registration could send one person 10 emails an hour | 3 an hour per address |
| Medium | Unreadable stored token caused HTTP 500 | Reported as an invalid token |
| Medium | Tests shared, and cleared, the local app's mail folder | Separate storage |
| Medium | Tests could talk to a leftover server and give false results | Refuses to start if its ports are busy |
| Medium | Failed webhooks could not be replayed and kept content forever | `bin/retry_webhooks.php`; content erased after 30 days |
| Low | No token validity or last successful connection | Migration 002 and settings page |
| Low | No Connect WhatsApp or Add contact button on empty screens | Added |
| Low | `account_update` ignored | Triggers a recheck |
| Low | `npm run dev` had no API | Forwards to the local backend |

## 5. Security risks still open
Inline scripts allowed by the content policy (Next.js static export), no two-factor sign-in, `X-Forwarded-Proto` trusted for the HTTPS check, rate limits by connecting IP, a failed media upload retried by hand can send twice, no independent review.

## 7. Deployment
Not verified: Hostinger, PHP 8.2 (tested on 8.3), cron limits, real email, real Meta, load.
