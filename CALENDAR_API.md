# Calendar events and candidate API contract

The calendar implementation lives in `web/modules/custom/calendar_api`. Public
event reads are available whenever the module is enabled; participation is disabled
by default. See that module's README for
staging configuration and known verification limits.

Endpoints are relative to `/api/v1`. Event discovery and detail are public,
without authentication, and include only published events viewable anonymously.
Participation and operation lookup use the existing Drupal `key_auth` module:
send the dedicated service user's API key in the `api-key` header over HTTPS.
The user requires `use key authentication`, `use candidate participation api`,
and an enabled account scope for the configured area. Query-string keys are not accepted.
Invalid credentials return 403; out-of-scope writes/operation lookups return 403.
Any published calendar candidate is eligible, without candidate district restrictions.

## Discovery

All public events in the requested area are eligible. There is no campaign field
or campaign filter. `district` is the region taxonomy's `field_official_id` code, e.g. `09`,
preserving leading zeros. It is not the taxonomy term ID; no mapping is required.

`GET /events?district=09`

Return HTTP 200 with a complete, non-paginated snapshot:

```json
{
  "events": [{
    "id": "event-123",
    "title": "Event day",
    "start": "2027-03-20T10:00:00+02:00",
    "location": "Market square",
    "url": "https://calendar.example/events/123",
    "district": "09",
    "status": "scheduled",
    "public": true,
    "registration_open": true,
    "registration_closes": "2027-03-19T18:00:00+02:00"
  }]
}
```

IDs are stable strings of at most 100 characters. Titles are at most 256 characters,
locations at most 1000. Timestamps must include timezone offsets. `public` means published and viewable anonymously, and is always true for returned events. Both boolean fields are mandatory and must be JSON booleans.

Include cancelled and changed events previously advertised by this integration;
`status` is `scheduled` or `cancelled`. `registration_closes` may be null or omitted.
An absent event becomes unavailable in the bot, with registration disabled and no
reminders. Absence alone never implies cancellation. Restricted or unpublished events are omitted entirely; the bot removes previously
published cards on omission from a successful complete snapshot. Failed snapshot
requests must never be treated as empty snapshots.

`GET /events/{percent-encoded-event-id}?district=09`

Return `{"event": {...}}` with the same fields. This endpoint supplies live state
before each registration. Withdrawal of previously confirmed participation may
proceed through authenticated operations even after public details return 404. Return 404 for unavailable events.

## Participation operations

`PUT /candidates/operations/{uuid}`

```json
{
  "event_id": "event-123",
  "candidate_id": "456",
  "registered": true,
  "district": "09"
}
```

`registered: false` cancels participation. Apply the desired state atomically with
a unique registration per event/candidate. Repeated registrations and cancellations
are successful no-ops when the desired state already holds.

The UUID is an idempotency key, persisted by the bot before transmission. Persist
its payload and result atomically with the participation change. An identical
retry returns the same operation; a different payload for the UUID returns 409.
Do not queue an operation without first persisting its status. Validate scope,
candidate eligibility, capacity, deadline and event status on the server. A rejected
business operation must be recorded as `failed` and returned with HTTP 200 so the
bot can distinguish rejection from an uncertain transport failure.

Return HTTP 200 for terminal results or 202 for pending:

```json
{
  "id": "operation-uuid",
  "event_id": "event-123",
  "candidate_id": "456",
  "registered": true,
  "state": "confirmed"
}
```

States: `pending`, `confirmed`, `failed`. `registered` echoes the **requested** state,
including for failed operations. Confirmation means the participation change has
committed; it is never an optimistic acknowledgement.

`GET /candidates/operations/{uuid}` returns the same envelope. It must be read-after-write
consistent. For an unknown operation return HTTP 200 with
`{"id":"operation-uuid","state":"not_found"}`. A previously accepted operation
must never become `not_found`. Operation records must be retained for later recovery.
The bot can retry an unknown request with its original UUID after reauthorisation.
It never automatically resubmits pending writes in the background.

The server also owns canonical attendance lookup for organisers (outside this bot's
UI). The bot uses operation lookup to reconcile each request and retains request
history, not a separate authoritative attendance list.

## Rollout

Implement and test these endpoints in the calendar repository. Verify filters,
credential scope, candidate identifiers, deadline/capacity handling, atomic
idempotency and request status recovery in staging. Test public discovery first,
then enable participant registration with `participation_enabled`. Do not point
the adapter at an assumed participant endpoint on the production calendar.
