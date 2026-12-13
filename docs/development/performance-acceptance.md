# Performance and availability acceptance (#18)

## Export behavior

Append `async=1` to a report or portable dataset CSV URL, or use **Export in background** from the report/data screens. The request creates a queued export and redirects an interactive user to `/notifications`; JSON clients receive an export ID and status URL. A worker writes the CSV to private storage. Only the requesting user with current export permission can check or download it. Run `php artisan queue:work --queue=exports,default --tries=3` under a supervisor. Synchronous exports remain available for smaller requests.

## AT-21 measurement protocol

Use an isolated staging database with 25,000 active SKUs, representative historical sale and purchase lines, five registers and 20 concurrent test users. Record the host CPU, memory, database version, application commit, PHP version, network latency, data distribution, warm-up count and each raw timing. Use at least 100 operations per endpoint and report the 95th percentile, including unsuccessful operations separately. The targets are item lookup below 1 second, a valid 50-line sale below 2 seconds, and common dashboard/monthly reports below 5 seconds. Include a final-unit race and forced-interruption retry using the same request key. Do not interpret a local developer run as staging acceptance.

The 25,000-SKU capacity dataset and benchmark harness are still pending. `PosController::index` currently loads all active variants and performs identifier, availability and serial queries while mapping each item. This path needs measurement and likely pagination before the capacity target can be accepted; the separate `/pos/items` search endpoint already limits its result page.

| Check | Target | Result |
| --- | --- | --- |
| Item lookup p95 | < 1 s | Pending capacity run |
| 50-line sale p95 | < 2 s | Pending capacity run |
| Dashboard and monthly report p95 | < 5 s | Pending capacity run |
| Final-unit race and interrupted posting | One valid posting, clear rejection or safe retry | Existing `CounterPosAcceptanceTest`; staging run pending |

## Availability

Monitor `/up` from an authenticated synthetic probe where hosting permits it, and alert on failed checks. Target 99.5% availability per calendar month, excluding agreed maintenance. The hosting owner must record who manages the web process, queue worker, scheduler, database, backups, alerts and incident response. No hosted availability measurement has been supplied yet.
