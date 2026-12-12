# Calendar events and candidate API

Bot implementers: see [BOT_INTEGRATION.md](BOT_INTEGRATION.md) for the short client guide.

Module enablement is included in exported configuration. Public event discovery
is available whenever the module is enabled and needs no authentication.
Participation remains disabled by default.
Protected operation routes use Drupal's `key_auth` authentication provider and
require `use candidate participation api` in addition to `use key authentication`.
The caller must supply its key_auth API key in the `api-key` header over HTTPS.
Area authorization is assigned separately to that Drupal account;
this module has no API-key storage or key generation implementation.

## Staging setup

Use an isolated Azure app or slot with its own database, public files, hash salt,
secrets and sanitized fixtures. Disable outgoing notifications. Do not copy live
integration secrets or use the Production deployment workflow. No staging host or
credential has been provisioned by this change.

Start a clean feature checkout from the live baseline and apply only calendar API changes.
Keep the candidate bundle, maintainer fields and registration module. In particular,
do not import the unrelated working-tree deletions of candidate configuration.
Back up attendance before enabling the module. Installation audits duplicate
(event, candidate) pairs and refuses duplicates; resolve those explicitly first.
Installation adds a database unique constraint, event metadata fields, event lock
rows and durable operation and account-scope tables. Include the generated field/form
configuration when exporting staging config for subsequent deployments.

On staging only:

```sh
vendor/bin/drush en calendar_api -y
vendor/bin/drush php:script scripts/calendar_api_candidates.drush.php > candidates.csv
```

`district` is the region taxonomy term's **`field_official_id` code**, not its
Drupal taxonomy term ID. For example, use `district=09`, preserving leading zeros.
Event places and their municipalities supply region membership directly. No mapping
configuration is needed. All public events in the area are eligible.
Cancelled events remain published to advertise cancellation. Unpublishing or
removing anonymous view access removes them from discovery entirely. Registration
is enabled by default until start, optionally limited by a
positive capacity or an earlier UTC-stored deadline. Older events without a stored
registration-enabled value are treated as enabled, and their edit-form checkbox
starts checked. An explicitly saved disabled value is preserved; this change does
not bulk-enable events previously saved with the checkbox off. Attendance withdrawal remains
possible after closure/cancellation/unpublication while still within scope.

Create a dedicated active Drupal service user. Grant `use key authentication` and
`use candidate participation api` through a dedicated role, then generate/manage
its API key using the existing key_auth user-account UI. Deliver that key through
your secret manager. Do not give the new permission to all authenticated users.
Existing authenticated-role permissions still apply to this account: this site's
baseline grants event-creation API access to authenticated users, so a participation
role alone does not remove those inherited permissions.

Set `CALENDAR_API_IDENTITY` (stable integration name), `CALENDAR_API_UID` (that
Drupal user's numeric ID), `CALENDAR_API_DISTRICT` in the process environment. Run:

```sh
vendor/bin/drush php:script scripts/calendar_api_scope.drush.php
```

This assigns authorization scope only; it neither accepts nor stores a secret.
Use key_auth to rotate the key on the same account; operation ownership remains
unchanged. Revoke participation by blocking the user, removing either required
permission, or setting its `calendar_api_scope.enabled` column to 0. Pending work
revalidates these controls during recovery. Never commit keys or pass them in
query parameters. Cookie authentication alone is not accepted on protected routes.
The roster CSV is private administrator output; candidate IDs are numeric calendar
node IDs serialized as strings, not user IDs. Verify Discord identity linking out
of band; names alone are not identifiers.

After discovery testing, enable staging participation separately:

```sh
vendor/bin/drush cset calendar_api.settings participation_enabled true -y
```

Give the bot operator the **actual** HTTPS staging hostname and district. Base URL:
`https://<staging-host>/api/v1`. No production credential or integration flag
should be enabled as part of this test rollout.

## Wire contract and bot adapter

- `GET /events?district=09`: complete `{"events": [...]}`.
- `GET /events/{event-uuid}?district=09`: `{"event": {...}}`.
- `PUT /candidates/operations/{uuid}`: authenticated JSON with string `event_id`, string numeric
  `candidate_id`, boolean `registered`, string `district`.
- `GET /candidates/operations/{uuid}`: authenticated durable result, or HTTP 200
  `{"id":"...","state":"not_found"}` if never accepted.

Events use node UUIDs, offset-bearing Helsinki timestamps (including DST), HTTPS
canonical URLs, title/location and contract fields. `public` is always true.
Private/unpublished detail requests return 404. The district filter matches the official region code directly. Responses use `no-store` to prevent stale
public copies or cross-credential operation caching. New metadata fields are
editable on the event form. All anonymously viewable events in the requested area are included.

The bot repository is not present here. Update its adapter to omit credentials
on discovery, retain them on operations, and treat omission from a **successful
complete** snapshot as unavailable: remove the card and stop registration/reminders.
Absence is not cancellation; failed HTTP requests are not empty snapshots. Only
explicit `cancelled` status should announce cancellation. Before withdrawing from
a formerly public event, the bot must allow authenticated cancellation even if its
public detail endpoint now returns 404. Reminders at 7 days/24 hours stay in the bot.

Identical operation retries return the stored result. UUID/payload conflicts return
409. Invalid credentials/scope return 403; malformed requests return 400. Business
rejections are durable `failed` envelopes with HTTP 200 and a machine-readable
`error`. `registered` always echoes the request. Pending results use HTTP 202.
Participation-disabled new writes return 503; existing results remain readable.
Pending acceptance commits before execution. Attendance and terminal result commit
in one transaction; exceptions leave the original pending row and roll back changes.
Cron recovers up to 100 pending operations per run; configure regular Drupal cron
and monitor the `calendar_api` log. Existing operation rows have no TTL. Keep database
backups; do not uninstall this module or delete its ledger after accepting writes.

The existing event-creation API keeps its authenticated `POST /api/v1/events`
route. The new discovery route uses `GET` on the same path; creation permissions
and behavior are unchanged.

Calendar form saves/deletes share per-event transactional locks with operations;
the database additionally prevents duplicate attendance. Existing organiser views
remain the authoritative attendance UI. Business rules apply to new event form
registrations too. Existing notes are retained by desired-state no-op operations.

## Verification

```sh
php /path/to/phpunit-11.phar --bootstrap web/modules/custom/calendar_api/tests/bootstrap.php \
  --no-configuration --do-not-cache-result web/modules/custom/calendar_api/tests/src/Unit
```

Tests use an actual SQLite operation ledger with mocked Drupal entity storage.
They cover public filtering, scope, credentials, secret rotation, wire types,
registration policy, confirmed registration/cancellation, successful no-ops,
UUID conflicts, durable failure and crash rollback/recovery. Before live rollout,
run a full Drupal staging smoke test and two-process MySQL capacity/duplicate
races involving both forms and API. Verify migrations with existing attendance,
private/unpublished events, cancelled events, deadline/start boundaries and DST.
The repository does not include the bot source or authenticated Azure access;
external provisioning and bot end-to-end testing require those environments.

The manual `Calendar API isolated staging` GitHub workflow targets only the proposed
separate app `vihreattapahtumat-calendar-api-staging`; it cannot deploy to the existing
Production app. Provision that app first and configure the `calendar-api-staging` GitHub
environment with `AZURE_CALENDAR_API_STAGING_CLIENT_ID`, `AZURE_CALENDAR_API_STAGING_TENANT_ID`, and
`AZURE_CALENDAR_API_STAGING_SUBSCRIPTION_ID` for a federated principal scoped only to that
app. Configure its Drupal database/files/environment and startup settings before
running the workflow. Module installation and staging flag changes are explicit
post-deployment steps, not implicit workflow side effects. Keep production config
sync free of the staging-only flags and credentials.
