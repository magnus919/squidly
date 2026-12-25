# Event delivery acceptance

## Controlled measurements

The packaged FreshRSS 1.31.1 integration job prints `LATENCY` and `NATIVE_LATENCY` records. Each record gives the sample count, p50, p95, and maximum in milliseconds. Use a single run when comparing the stages and keep sequential, burst, and retried samples separate.

| Fixture | Interval | Samples | p50 | p95 | Max |
|---|---|---:|---:|---:|---:|
| Sequential | Commit to durable queue | 5 | 0.4 | 0.5 | 0.5 |
| Sequential | Queue to send attempt | 5 | 2 | 3 | 3 |
| Burst | Commit to durable queue | 54 | 53.9 | 67.2 | 68.3 |
| Burst | Queue to send attempt | 54 | 23 | 52 | 61 |
| Signed WebSub | Push start to refresh return | 4 | 14.9 | 55.6 | 55.6 |
| Native poll | Fixture publication to refresh return | 4 | 10.7 | 26.5 | 26.5 |

The [stage timing run](https://github.com/magnus919/squidly/actions/runs/51731448133/job/159921197485) uses a recording receiver. The [native timing run](https://github.com/magnus919/squidly/actions/runs/51732041543/job/159923107315) uses an isolated receiver address that cannot be reached and confirms that the first delivery attempt occurs before refresh returns. The native poll starts immediately after the fixture publishes. On a deployed server the polling interval adds a separate publication-to-ingestion delay. WebSub has a separate publisher-to-hub and hub-to-FreshRSS interval. Neither fixture measures a real assistant wake.

FreshRSS temporarily switches off browser authentication within its WebSub handler. Squidly now checks the persisted installation policy in that refresh context and attempts eligible queued deliveries after the signed push commits. This removes a path that could defer the attempt until another refresh. The cause of the roughly 110-second event-to-Dot receipt interval recorded in the [initial live test](https://github.com/magnus919/squidly/pull/1) remains open.

## Production receiver observations

A December 25, 2026 test on [the verified package](https://github.com/magnus919/squidly/actions/runs/51733274895) observed 19 receiver HTTP acknowledgments. A scoped native poll of the public Hacker News test feed produced 18 delivery records, each acknowledged on its first attempt. The native refresh attempted 12 and left six queued. Subsequent processing drained the six. One Medium WebSub delivery was also acknowledged on its first attempt.

| Ingestion | Interval, seconds | Samples | p50 | p95 | Max |
|---|---|---:|---:|---:|---:|
| Native poll | Observed to queued | 18 | 2 | 3 | 3 |
| Native poll | Queued to send attempt | 18 | 4 | 62 | 62 |
| Native poll | Send attempt to HTTP acknowledgment | 18 | 0 | 1 | 1 |
| Native poll | Queued to HTTP acknowledgment | 18 | 4 | 62 | 62 |
| WebSub | Observed to queued | 1 | 0 | 0 | 0 |
| WebSub | Queued to HTTP acknowledgment | 1 | 1 | 1 | 1 |

The server timestamps have one-second resolution. The native polling tail includes waiting for a subsequent delivery pass after the per-refresh budget was reached.

Across the full 20-minute window, production recorded 36 first-attempt HTTP acknowledgments, 18 from each test feed. Archie reported 36 distinct event records across 20 native wakes. The four Hacker News wakes contained groups of 1, 1, 13, and 3 events. The 18 Medium events arrived across 16 wakes. The receipt and acknowledgment cohorts reconciled without missing, unexpected, or duplicated IDs. Two Medium receipts outside the window were excluded. After cleanup, the pre-existing Hacker News subscription remained active and the temporary Medium subscription was absent from the active set.

| Ingestion | Interval, seconds | Samples | p50 | p95 | Max |
|---|---|---:|---:|---:|---:|
| Native poll | Event timestamp to ChatGPT receipt | 18 | 6.3 | 65.1 | 65.1 |
| WebSub | Queued to HTTP acknowledgment | 18 | 1.0 | 1.0 | 1.0 |
| WebSub | Event timestamp to ChatGPT receipt | 18 | 1.1 | 2.5 | 2.5 |
| Native poll | Feed publication timestamp to ChatGPT receipt | 18 | 2,311.5 | 3,745.5 | 3,745.5 |
| WebSub | Feed publication timestamp to ChatGPT receipt | 18 | 2.6 | 571.0 | 571.0 |

Percentiles use nearest rank. Publication-to-receipt uses the timestamp stored from the public feed. The publication timestamp does not establish when the item became available to the poller or hub. The polling sample came from a targeted refresh and included existing publisher entries. The WebSub tail included an item whose published timestamp was several minutes earlier than FreshRSS observation. Event-to-receipt isolates the post-observation portion of the path and uses the timestamps reported by Archie. These are observations from one test window.

The test reused the pre-existing Hacker News subscription after the extension upgrade. The subsequent lifecycle trial measured OAuth refresh separately from delivery.

## Lifecycle and recovery evidence

The [OAuth verification matrix](https://github.com/magnus919/squidly/actions/runs/51737339645) covers PHP 8.2, 8.4, and 8.5. A separate PHP process reopens the existing private store, renews the original grant, and records its successful refresh time. The suite checks refresh rotation, replay handling, and account isolation.

The packaged integration job on FreshRSS 1.31.1 uses the same persistent volume across separate baseline, candidate, and rollback containers. The test stages a committed event and encounters a temporary receiver failure before replacing the container. The replacement reads through the existing grant and extends the original subscription expiry without changing its ID. The event's attempt count and retry deadline persist. The test checks that the delivery waits until due, then advances the fixture retry schedule and reconciles one acknowledgment of the original event ID. Separate fixtures verify that expired or revoked authority stops pending delivery, fresh consent restores only the newly granted access, and extension rollback preserves the article and revocation.

In production on FreshRSS 1.31.1 and PHP 8.5.13, the existing ChatGPT connection continued reading after an [extension-only swap](https://github.com/magnus919/squidly/actions/runs/51735140748). On December 25, 2026 at 06:36:00 UTC, Squidly recorded a successful OAuth refresh on the grant bound to the existing Hacker News subscription. Archie reported a successful connector read at 06:36:00.648 UTC without reconnecting. The original Hacker News subscription stayed active with its original expiry, and the temporary Medium subscription stayed inactive.

Connected Apps records successful OAuth refresh independently of event subscription renewal. The explicit same-ID subscription renewal and expiry extension were verified in the packaged FreshRSS fixture. ChatGPT exposes active and paused state and an in-place update, but the tested interface offered no explicit expiry-extension control. Automatic platform subscription renewal was outside the observed live window. If a client does not renew before expiry, it must register a subscription again.

## Live acceptance procedure

Use an explicitly approved FreshRSS staging instance, test account, and ChatGPT connector with a non-sensitive public feed. Record the package commit and instance version. Confirm that the full CI run for the candidate main commit passed, including the packaged upgrade and rollback rehearsal. Download the `squidly-tested-<commit>` artifact from that run and verify `squidly.tar.gz` using the bundled SHA-256 checksum before deploying. The artifact contains the tested extension archive and expires after 14 days.

1. Connect through native OAuth and record the subscribed filter and initial subscription identifier. Use a second isolated test account when checking visibility.
2. Observe sequential entries and a short burst for WebSub and ordinary polling. Use a second feed or category as a negative control. Record publication, commit or first observation, queue time, send attempt, HTTP acknowledgment, and the assistant-side receipt or wake when observable. Use UTC and reconcile by stable event ID. Record any client batching or rate limits alongside the counts.
3. Reconcile matching committed entries with unique acknowledged IDs and assistant receipts. Report missing, unexpected, retried, duplicate-attempt, and terminal events. Calculate sample count, p50, p95, and maximum per observed stage. Record unobservable stages as unknown.
4. Confirm ordinary OAuth renewal and subscription renewal on the same approved connection. Observe whether renewal preserves one logical subscription. Separately restart staging with pending work and verify recovery. Check documented container recreation with the persistent data volume if the staging configuration permits it.
5. Revoke a grant or let a test subscription expire with pending work. Confirm delivery stops, then reconnect with fresh consent and check that only the new grant can read or subscribe. Clean up the fixture connections and record the final state.

Keep the live release gates open if receiver acknowledgment, assistant receipt, or recovery cannot be verified. For troubleshooting, see [Connected Apps diagnostics](INSTALL.md#events-and-diagnostics).
