# Eventbrite sync for Symfony

[![CI](https://github.com/lingtalfi/eventbrite-sync-symfony/actions/workflows/ci.yml/badge.svg)](https://github.com/lingtalfi/eventbrite-sync-symfony/actions/workflows/ci.yml)

An open-source sample application that copies Eventbrite events and attendees into a multi-tenant
Symfony app. Each account links its Eventbrite organisation; webhooks bring changes in quickly,
and a scheduled command catches whatever they missed.

It is a portfolio project that shows how I build third-party integrations: distrust the input,
make every write repeatable, keep the business rules in one place, test each of them.

**Stack:** PHP 8.4, Symfony 6.4 LTS, Doctrine ORM 3, Messenger (Doctrine transport), HttpClient,
Monolog, PHPUnit 13, PHPStan level 8, MariaDB 10.11 (SQLite for fast local tests).

## How it works

```mermaid
flowchart LR
    EB[Eventbrite] -- "webhook: 'attendee 777 changed' + api_url" --> WH
    subgraph App["Your Symfony app"]
      WH["Webhook endpoint<br/>check key, webhook id,<br/>allow-listed URL, duplicates"] -- "IDs only" --> Q[("Messenger queue<br/>Doctrine transport")]
      Q --> H["Consumer<br/>re-fetch from the API<br/>with the org's own token"]
      H --> S["RegistrationSync<br/>idempotent upsert"]
      S --> P{"AttendancePolicy<br/>manual entry has priority"}
      P --> DB[("Registrations")]
      R["Reconcile command<br/>(cron / Scheduler)"] --> S
    end
    H -- "GET /v3/... (fixed host)" --> EB
```

Webhooks give speed, reconciliation gives reliability: a lost webhook is picked up by the next
`app:eventbrite:reconcile` run.

## Design choices, and the tests behind them

| Choice | Where | Test |
|---|---|---|
| The webhook body is only a hint: the object is read again from the Eventbrite API | `EventbriteWebhookController`, `ProcessEventbriteWebhookHandler` | `WebhookSecurityTest`, `WebhookSyncTest` |
| The `api_url` in the body is parsed, never called: host and path are checked against an allow-list, then the request is rebuilt from the IDs | `ApiPath`, `config/packages/eventbrite.yaml` | `ApiPathTest` (11 refused URLs: other host, look-alike host, http, credentials, port, query, path traversal...) |
| Eventbrite does not sign webhooks, so each connection gets its own secret URL (stored as a SHA-256) and an expected webhook ID | `EventbriteConnection`, controller | `WebhookSecurityTest::testARejectedWebhookIsAcknowledgedButChangesNothing` |
| Refused and duplicate webhooks get the same 202 as valid ones, and stop there | controller | same test (8 cases) + `testAReplayedWebhookIsRejected` |
| The HTTP response never waits for Eventbrite: work goes through Messenger, consumed from cron | `config/packages/messenger.yaml` | `testAValidWebhookIsAcknowledgedAndQueuedWithoutCallingEventbriteInline` |
| Upserts are keyed by Eventbrite IDs with unique indexes, so reprocessing is harmless | `RegistrationSync` | `testReprocessingAWebhookIsIdempotent` |
| Presence has two sources, door scans and manual entries; manual entries have priority and contradictions raise a review flag | `AttendancePolicy` | `AttendancePolicyTest`, `testAManualEntrySurvivesALaterScan` |
| Tenant isolation: lookups are scoped by connection, API calls use that connection's token | `RegistrationSync`, `EventbriteClient` | `testAccountsAreIsolated` |
| Permanent errors (404, access revoked) fail at once; temporary ones (429, 5xx, network) are retried with exponential backoff, then parked in a `failed` queue | `EventbriteClient`, handler, Messenger retry strategy | `testADeletedObjectIsNotRetried`, `testARateLimitIsATemporaryErrorSoMessengerRetriesWithBackoff` |
| API tokens are encrypted with libsodium before they reach the database | `TokenCipher` | `TokenCipherTest`, `testTheTokenIsNotStoredInPlainText` |
| Logs contain identifiers, never personal data or secrets | `eventbrite` log channel | `testLogsHoldIdsButNoTokensNamesOrEmails` |
| The scheduled command reads attendees page by page, survives a failing event and cleans up old receipts | `ReconcileCommand` | `ReconcileCommandTest` |

## Run it

```bash
composer install
php vendor/bin/phpunit                  # 52 tests, SQLite, no network (Eventbrite is faked)
php bin/console cache:warmup --env=test && php vendor/bin/phpstan analyse
```

Against MariaDB:

```bash
docker compose up -d
echo 'DATABASE_URL=mysql://app:app@127.0.0.1:3306/app?serverVersion=10.11.2-MariaDB&charset=utf8mb4' > .env.test.local
php vendor/bin/phpunit
```

CI runs the suite on both SQLite and MariaDB, applies the migration to a real MariaDB and checks
that it matches the mapping exactly, and runs PHPStan.

In production, two cron lines (no daemon to supervise):

```cron
* * * * *    php bin/console messenger:consume async --time-limit=55 --limit=500
*/15 * * * * php bin/console app:eventbrite:reconcile
```

The token key is generated once and set in the server environment:
`php -r "echo base64_encode(random_bytes(32));"` → `EVENTBRITE_TOKEN_KEY`.

## Scope

A sample, not a product: there is no UI, no OAuth connect screen and no webhook registration.
It concentrates on the parts where integrations usually break: untrusted input, duplicates,
conflicting data and failures.

## How it was built

I work with AI coding agents under close supervision: I write the plan, the rules and the
architecture decisions, the agents write code and tests, and I review every line and own the
result. This repository was built that way in one working session.

Author: Talfi, [komin.fr](https://komin.fr). License: MIT.
