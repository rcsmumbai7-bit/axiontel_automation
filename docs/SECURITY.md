# Security

| Area | What is done |
|---|---|
| Passwords | `password_hash`, 10 to 72 bytes, reset ends all sessions |
| Sessions | Random token stored hashed; HttpOnly, Secure, SameSite=Lax cookie limited to `/api/` |
| CSRF | Session token header, custom header and Origin check on every write |
| Tenancy | Workspace comes from the session and every record is looked up with it. Other workspaces' IDs return 404 |
| Roles | Minimum role per route. Nobody can change an equal or higher role |
| SQL | Native prepared statements only |
| Tokens | AES-256-GCM with a key outside the database; never returned by the API or logged |
| Webhooks | HMAC-SHA256 over the raw body, constant-time comparison |
| Uploads | Type read from content, allow-list, size limits; files go straight to Meta and are not kept |
| Media | Proxied; only Meta hosts are fetched; only passive types display inline |
| Rate limits | Sign-in by IP and account, registration, resets, invitations, all API calls |
| CSV | Formula cells neutralised on export |
| Accounts | Registration and reset answers do not reveal whether an email exists |
| Consent | Marketing and campaigns need a recorded opt-in, checked when queued and again when sent. STOP opts out |

## Known limits
- The content policy allows inline scripts because Next.js static export needs them.
- Rate limits use the connecting IP. If Hostinger proxies traffic, many users may share one IP; **check the recorded IPs after launch** in Settings > Security.
- Login emails and activity include IP addresses. Set a privacy policy and retention period.
- No two-factor sign-in. No virus scanning of customer files.
- This was reviewed by its author and automated tests only. Get an independent review before handling real customer data.
