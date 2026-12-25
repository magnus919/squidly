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

The ChatGPT Dot reported the same 19 event IDs across five native wakes. Four wakes covered the 18 Hacker News events in groups of 1, 1, 13, and 3. The Medium event generated its own wake. Every reported ID matched a receiver acknowledgment, with no missing, unexpected, or duplicated IDs in this sample.

| Ingestion | Event timestamp to ChatGPT receipt, seconds | Samples | p50 | p95 | Max |
|---|---|---:|---:|---:|---:|
| Native poll | Hacker News test feed | 18 | 6.3 | 65.1 | 65.1 |
| WebSub | Medium test feed | 1 | 1.0 | 1.0 | 1.0 |

These durations use the event timestamps and receipt times reported by the Dot. They exclude publisher-to-ingestion latency. The single WebSub observation cannot establish a steady-state percentile. The test reused the pre-existing Hacker News subscription after the extension upgrade. Separate evidence is required for automatic OAuth refresh and subscription renewal.

## Live acceptance procedure

Use an explicitly approved FreshRSS staging instance, test account, and ChatGPT connector with a non-sensitive public feed. Record the package commit and instance version. Confirm that the full CI run for the candidate main commit passed, including the packaged upgrade and rollback rehearsal. Download the `squidly-tested-<commit>` artifact from that run and verify `squidly.tar.gz` using the bundled SHA-256 checksum before deploying. The artifact contains the tested extension archive and expires after 14 days.

1. Connect through native OAuth and record the subscribed filter and initial subscription identifier. Use a second isolated test account when checking visibility.
2. Observe sequential entries and a short burst for WebSub and ordinary polling. Use a second feed or category as a negative control. Record publication, commit or first observation, queue time, send attempt, HTTP acknowledgment, and the assistant-side receipt or wake when observable. Use UTC and reconcile by stable event ID. Record any client batching or rate limits alongside the counts.
3. Reconcile matching committed entries with unique acknowledged IDs and assistant receipts. Report missing, unexpected, retried, duplicate-attempt, and terminal events. Calculate sample count, p50, p95, and maximum per observed stage. Record unobservable stages as unknown.
4. Confirm ordinary OAuth renewal and subscription renewal on the same approved connection. Observe whether renewal preserves one logical subscription. Separately restart staging with pending work and verify recovery. Check documented container recreation with the persistent data volume if the staging configuration permits it.
5. Revoke a grant or let a test subscription expire with pending work. Confirm delivery stops, then reconnect with fresh consent and check that only the new grant can read or subscribe. Clean up the fixture connections and record the final state.

Keep the live release gates open if receiver acknowledgment, assistant receipt, or recovery cannot be verified. For troubleshooting, see [Connected Apps diagnostics](INSTALL.md#events-and-diagnostics).
