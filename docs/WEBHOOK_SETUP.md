# Webhook

1. In the Meta app: WhatsApp > Configuration.
2. Callback URL: `https://automation.axiontel.co/api/webhooks/whatsapp`. Verify token: the `verify_token` from `config.php`.
3. Subscribe to `messages`, `message_template_status_update`, `phone_number_quality_update` and `account_update`.

## How it works
- GET compares the token in constant time and echoes the challenge.
- POST checks `X-Hub-Signature-256` against the raw body with the App Secret. Invalid signatures get 401 and nothing is stored.
- The event and its queue job are saved in one transaction, then 200 is returned. If saving fails the response is 500 and Meta sends it again.
- Processing happens in the cron worker. Duplicates are dropped by body hash and by message ID. Statuses only move forward.
- The number must belong to the WhatsApp account named in the event, otherwise it is ignored.
- The payload is erased after processing. Events that fail keep theirs so they can be investigated.

Template status and phone quality events update the app. `account_update` makes the next hourly maintenance run recheck the account.

Each message in an event is processed separately, so a malformed one cannot block the rest. After five retries a failed event is kept for 30 days. Once the cause is fixed, requeue with `php bin/retry_webhooks.php`.

## Test signature by hand
```
BODY='{"entry":[]}'
SIG=$(printf %s "$BODY" | openssl dgst -sha256 -hmac "$APP_SECRET" | sed 's/.* //')
curl -X POST https://automation.axiontel.co/api/webhooks/whatsapp -H "X-Hub-Signature-256: sha256=$SIG" -d "$BODY"
```
