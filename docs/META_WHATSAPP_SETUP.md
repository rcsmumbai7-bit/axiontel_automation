# Meta setup

Sources checked 30 November 2026: [Graph API versions](https://developers.facebook.com/docs/graph-api/changelog/versions), [Embedded Signup](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/implementation), [Tech Provider onboarding](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-customers-as-a-tech-provider), [error codes](https://developers.facebook.com/documentation/business-messaging/whatsapp/support/error-codes).

## Where the settings go
Local: run `setup-whatsapp.cmd`, which checks them with Meta and saves `.local/.env`. Server: copy `config/.env.example` to `config/.env` in `axiontel_private`, permissions 600. Order of precedence: real environment variables, `.env`, `config.php`. Test any time with `php bin/test_whatsapp.php`; it sends nothing.

`WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID` and `WHATSAPP_BUSINESS_ACCOUNT_ID` are the operator's own account. Only a super admin can test or connect them, so a customer workspace can never use the server's token. Customers enter their own in Settings.

## Your own number (fastest first test)
1. Create a Business app at developers.facebook.com and add WhatsApp.
2. Put the App ID and App Secret in `config.php`, and choose any long random `verify_token`.
3. In Business Settings create a system user, give it the app and the WhatsApp account, and generate a token with `whatsapp_business_messaging` and `whatsapp_business_management`.
4. In the app: Settings > WhatsApp > Connect with an access token. Tokens from any other Meta app are refused, because their webhooks would not reach this server.

## Other businesses (required before selling to customers)
A test number is not enough. You need:
1. Business verification and Tech Provider (or Solution Partner) status.
2. App Review with advanced access to both permissions above.
3. A Facebook Login for Business configuration of type WhatsApp Embedded Signup. Put its ID in `config_id`.
4. In Facebook Login for Business settings: Client OAuth, Web OAuth, Enforce HTTPS, Embedded Browser OAuth, Strict Mode and JavaScript SDK login all on. Add `https://automation.axiontel.co/` to allowed domains and valid redirect URIs.

The app uses Embedded Signup **v4**, whose result contains `waba_id`. It also accepts the v5 field `messaging_account_ids`. The server exchanges the code, subscribes the app to webhooks and, when a PIN is given, registers the number.

The documentation suggests a configuration with **60 day tokens**. When a token expires the account shows an error, running campaigns pause, and the customer must connect again.

## Graph version
`graph_version` is `v26.0`, the newest in Meta's changelog on the date above. Some Meta example code says v27.0, but the changelog does not list it. Check the changelog before changing this value.

## Customers without a visible phone number
WhatsApp users with a username may have no phone number in webhooks. They are stored by Meta's business-scoped user ID and replies go to that ID. The send format (`recipient`) came from a summary of Meta's page, so **test it with a real username account** before relying on it.

## Real-number checklist
Incoming message, reply, template, delivered receipt, read receipt, STOP, media both ways. None has been run against the live API yet.
