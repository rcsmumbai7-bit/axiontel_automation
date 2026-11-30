# API

Base: `/api/v1`. JSON in and out: `{success, message, data, errors}`. Cookie session. Every write needs `X-Requested-With: axiontel` and, once signed in, `X-CSRF-Token` from `GET /auth/me`. Lists take `page` and `per_page` (max 100). Times are UTC.

Errors: 400 bad JSON, 401 not signed in, 402 plan limit, 403 not allowed, 404 not found or another workspace, 409 conflict or no workspace, 422 invalid input (`errors` names fields), 429 rate limited, 502 Meta error.

| Method | Path | Minimum access | Handler |
|---|---|---|---|
| POST | `/auth/register` | public | AuthController::register |
| POST | `/auth/resend` | public | AuthController::resend |
| POST | `/auth/verify` | public | AuthController::verify |
| POST | `/auth/login` | public | AuthController::login |
| POST | `/auth/forgot` | public | AuthController::forgot |
| POST | `/auth/reset` | public | AuthController::reset |
| GET | `/auth/me` | public | AuthController::me |
| POST | `/auth/logout` | user | AuthController::logout |
| PUT | `/auth/profile` | user | AuthController::profile |
| PUT | `/auth/password` | user | AuthController::password |
| GET | `/auth/sessions` | user | AuthController::sessions |
| DELETE | `/auth/sessions/{id}` | user | AuthController::revoke |
| POST | `/workspaces` | user | AuthController::createWorkspace |
| POST | `/workspaces/switch` | user | AuthController::switchWorkspace |
| POST | `/invitations/accept` | user | AuthController::acceptInvite |
| GET | `/workspace` | agent | WorkspaceController::show |
| PUT | `/workspace` | admin | WorkspaceController::update |
| GET | `/members` | agent | WorkspaceController::members |
| PUT | `/members/{id}` | admin | WorkspaceController::setRole |
| DELETE | `/members/{id}` | admin | WorkspaceController::removeMember |
| POST | `/invitations` | admin | WorkspaceController::invite |
| DELETE | `/invitations/{id}` | admin | WorkspaceController::cancelInvite |
| GET | `/subscription` | admin | WorkspaceController::subscription |
| GET | `/activity` | admin | WorkspaceController::activity |
| GET | `/notifications` | agent | WorkspaceController::notifications |
| POST | `/notifications/read` | agent | WorkspaceController::readNotifications |
| GET | `/dashboard` | agent | AnalyticsController::dashboard |
| GET | `/analytics` | manager | AnalyticsController::report |
| GET | `/analytics/export` | manager | AnalyticsController::export |
| GET | `/whatsapp` | agent | WhatsAppController::index |
| GET | `/whatsapp/config` | admin | WhatsAppController::config |
| POST | `/whatsapp` | admin | WhatsAppController::connect |
| POST | `/whatsapp/server/test` | super | WhatsAppController::testServer |
| POST | `/whatsapp/server/connect` | super | WhatsAppController::connectServer |
| POST | `/whatsapp/{id}/test` | admin | WhatsAppController::testAccount |
| POST | `/whatsapp/{id}/check` | admin | WhatsAppController::check |
| DELETE | `/whatsapp/{id}` | admin | WhatsAppController::disconnect |
| GET | `/templates` | agent | WhatsAppController::templates |
| POST | `/templates` | manager | WhatsAppController::createTemplate |
| POST | `/templates/sync` | manager | WhatsAppController::syncTemplates |
| GET | `/contacts` | agent | ContactController::index |
| POST | `/contacts` | agent | ContactController::create |
| POST | `/contacts/import` | manager | ContactController::import |
| GET | `/contacts/export` | manager | ContactController::export |
| GET | `/contacts/{id}` | agent | ContactController::show |
| PUT | `/contacts/{id}` | agent | ContactController::update |
| POST | `/contacts/{id}/consent` | agent | ContactController::consent |
| DELETE | `/contacts/{id}` | manager | ContactController::delete |
| GET | `/tags` | agent | ContactController::tags |
| POST | `/tags` | manager | ContactController::createTag |
| DELETE | `/tags/{id}` | manager | ContactController::deleteTag |
| GET | `/conversations` | agent | InboxController::index |
| POST | `/conversations` | agent | InboxController::start |
| GET | `/conversations/{id}` | agent | InboxController::show |
| PUT | `/conversations/{id}` | agent | InboxController::update |
| POST | `/conversations/{id}/read` | agent | InboxController::read |
| POST | `/conversations/{id}/messages` | agent | InboxController::send |
| POST | `/conversations/{id}/media` | agent | InboxController::media |
| POST | `/conversations/{id}/notes` | agent | InboxController::note |
| GET | `/messages/{id}/media` | agent | InboxController::download |
| GET | `/campaigns` | manager | CampaignController::index |
| POST | `/campaigns` | manager | CampaignController::create |
| POST | `/campaigns/preview` | manager | CampaignController::preview |
| GET | `/campaigns/{id}` | manager | CampaignController::show |
| PUT | `/campaigns/{id}` | manager | CampaignController::update |
| POST | `/campaigns/{id}/action` | manager | CampaignController::action |
| GET | `/campaigns/{id}/export` | manager | CampaignController::export |
| GET | `/automations` | manager | AutomationController::index |
| POST | `/automations` | manager | AutomationController::create |
| GET | `/automations/executions` | manager | AutomationController::executions |
| PUT | `/automations/{id}` | manager | AutomationController::update |
| POST | `/automations/{id}/toggle` | manager | AutomationController::toggle |
| DELETE | `/automations/{id}` | manager | AutomationController::delete |
| GET | `/admin/overview` | super | AdminController::overview |
| GET | `/admin/workspaces` | super | AdminController::workspaces |
| PUT | `/admin/workspaces/{id}` | super | AdminController::updateWorkspace |

`GET /whatsapp` accounts include `token_status` (unknown, valid, invalid, expired) and `last_success_at`. Tokens are never returned. In statistics `sent` excludes messages that later failed, so attempts are `sent + failed`.

Field rules are in each handler. Sending a message needs a unique `client_key` (8 to 64 characters); repeating it returns the first message instead of sending again.

Webhook: `GET` and `POST /api/webhooks/whatsapp`, see WEBHOOK_SETUP.md.
