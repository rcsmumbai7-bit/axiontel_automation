# Progress (30 November 2026)

| Phase | State |
|---|---|
| 1 Foundation, database, sign-in | Built and tested locally |
| 2 Workspaces, roles, dashboard | Built and tested locally |
| 3 WhatsApp connection, webhook, sending | Built; tested against a mock Meta server only |
| 4 Inbox and contacts | Built and tested locally |
| 5 Automations | Built and tested locally. Form editor, no visual canvas |
| 6 Templates and campaigns | Built; tested against a mock Meta server only |
| 7 Analytics, admin, subscriptions | Built and tested locally. No online payment |
| 8 Production | Package, guides and tests ready. **Not deployed, not connected to Meta** |

## Phase 2 audit
See AUDIT_REPORT.md for findings and fixes. New files: `database/migrations/002_account_health.sql`, `backend/app/Core/CredentialException.php`, `backend/bin/retry_webhooks.php`, `docs/AUDIT_REPORT.md`. Commands run: PHP lint, `tests/run.php`, `npm test`, `tsc`, `eslint`, `npm run build`, `deploy/package.mjs`.

## Checks run
- Backend: 332 checks on MySQL 8.0.44 and on MariaDB 10.11.16, all passing.
- Frontend: 9 tests passing, type check clean, lint 0 errors and 5 intentional warnings, static build passing.
- 17 protections broken on purpose in a copy; the backend tests caught all 17.
- Upgrade from migration 001 to 002 with data on both databases; `schema.sql` matches the migrations.
- Browser, empty production database: registration, emailed verification, empty screens, contact create, edit, delete, consent, import, export, search, paging, connect and disconnect (mock).
- Browser: the packaged build under Apache 2.4 with the production `.htaccess`, PHP 8.3 and MariaDB, walked through in Edge. Sign-in, every screen, connecting an account (mock), inbound message, automatic reply, agent reply, notes, campaign, dark mode, phone width, 404 page, sign-out. All passing.

Not tested: Hostinger, the real Meta API, Facebook sign-in popup, real email delivery, sustained load, other browsers, screen readers.

## Files changed from the original starter
`frontend`: `next.config.ts` (static export; server-only cache options removed), `layout.tsx`, `page.tsx`, `globals.css`, `package.json`, `@types/node` 20 to 22. Everything else is new.

## Needed from the owner
Hostinger database and document root, mailbox with SPF and DKIM, Meta app ID and secret, Embedded Signup configuration ID, Meta business verification and App Review.

## Acceptance criteria still open
2, 3 and 4 (on Hostinger), 8, 10 and 11 with real Meta, 9 and 15 in production, and review of the deployment steps on the real account.

## Next
Deploy, run the real-number checklist, then consider a payment provider, a visual automation builder, two-factor sign-in and SMTP email.
