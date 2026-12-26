# Scheduled article digests

`article.batch` delivers one native MCP event for each nonempty window. For example, ask an assistant to monitor the Newsletters category daily at 08:00 America/New_York, then prepare a roundup from the digest. The same connection can still subscribe to `article.created` for feeds that warrant immediate attention.

## Enable the worker

Set `SQUIDLY_BATCH_EVENTS=1` in the FreshRSS web and Squidly worker environments, alongside your existing Squidly public URL and callback host settings. Run the bundled worker under your existing process supervisor, as the FreshRSS service user and with the same FreshRSS installation and private persistent data directory. Start the worker before offering batch subscriptions to clients.

```sh
php /var/www/FreshRSS/extensions/xExtension-Squidly/bin/batch-worker.php /var/www/FreshRSS
```

The worker checks for due digests and retries every five seconds. The FreshRSS refresh and WebSub hooks continue collecting committed entries. Digest delivery can run when no feeds are refreshing. `--once` runs one worker pass for diagnostics or tests. Restart the worker after updating the extension. For an extension rollback, stop the worker before restoring the old package. Older Squidly builds ignore pending batch deliveries, and batch collection is suspended while the old code is active.

## Subscribe and configure

Discover `article.batch` with `events/list`. Call `events/subscribe` with the standard MCP webhook delivery object and arguments like these. The client supplies and verifies its callback as usual. [MCP Events contract](https://developers.openai.com/plugins/build/mcp-events)

```json
{
  "name": "article.batch",
  "arguments": {
    "feed_ids": [42, 87],
    "category_ids": [5],
    "cadence": "daily",
    "local_time": "08:00",
    "timezone": "America/New_York"
  }
}
```

- Choose at least one owned feed or category. A matching feed **or** category is enough. An article that matches both appears once in that subscription. Use up to 50 IDs of each kind. The singular `feed_id` and `category_id` are also accepted.
- Daily windows follow the selected IANA time zone. A time skipped by a daylight saving change moves forward by the size of the gap. A repeated time uses its first occurrence. For elapsed-time windows, use `"cadence": "interval"` and `"interval_minutes": 60`. Intervals can be 1 through 10,080 minutes.
- Keep the returned subscription ID. Use `configure_event_batch` with `subscription_id` to inspect the schedule, with `paused: true` or `false` to pause or resume, or with a complete daily or interval schedule to change cadence. Pausing retains new articles while the subscription is active. A cadence change sets the next unsealed boundary and retains pending articles. The same event grant authorizes these actions.
- Renew with `events/subscribe` before `refreshBefore`, using the same event, filters, and callback. Renewal keeps the stored schedule and pause state. Squidly defaults to seven days and grants up to 30 days, subject to a one-minute minimum. Use `events/unsubscribe` with the original event name, filters, and callback to stop delivery and discard pending batches.

## Read a digest

In the standard webhook envelope, `eventId` is stable across retries. Its `data` contains `batch_id`, `window_start`, `window_end`, `article_count`, `articles` and `next_cursor`. Window boundaries are UTC timestamps and the end is exclusive. Membership starts at subscription creation. Squidly groups by when FreshRSS first observed each entry. If FreshRSS confirms a commit after a window has sealed, the next eligible window includes the entry with its original ingestion time.

The notification carries up to 20 article references. Each has `article_id`, `feed_id`, `category_id`, `published_at` (nullable) and `ingested_at`. Call `get_event_batch` with `batch_id` and pass `data.next_cursor` as `cursor` to continue. Repeat with each result’s `next_cursor` until it is `null`. Each page contains up to 100 references. Omit the cursor to read from the start. The webhook envelope’s `cursor` is `null` because historical replay through `events/subscribe` is unavailable.

Batch metadata is accessible to the same event grant for up to 48 hours after acknowledgment, while the subscription is active. Use `get_article` with the separate read scope when you need content. Digest delivery and retrieval leave FreshRSS reading state and collection schedules alone.

## Acknowledgment and recovery

The worker advances a nonempty window only after the receiver returns HTTP `2xx`. Restarting preserves pending articles, sealed windows, and retry state. Temporary failures are retried with the same event ID and body, using fresh webhook signatures. Receivers should deduplicate by `eventId` because a response can be lost after they accept a request. A receiver’s acknowledgment describes receipt, and agent execution happens separately.

Connected Apps shows queued, retried, acknowledged, exhausted, and canceled deliveries. A `410` removes the subscription. On a permanent failure or exhausted retries, an active subscription retains the sealed batch and its checkpoint until it expires or is removed. Its ID in Connected Apps can be used with `get_event_batch` to recover the metadata with the owning event grant.

Each subscription can hold 10,000 pending references, including entries in a sealed batch awaiting acknowledgment. If the backlog reaches that limit, additional entries stay available through FreshRSS search while they remain in FreshRSS. Squidly does not add them to the digest. `last_overflow_at` reports the most recent skip, or `null` if none occurred. Digests capture that value when they seal, and `configure_event_batch` shows the current value alongside the pending count and limit. Acknowledgment frees capacity for new entries. The pagination limit is independent of this storage limit.
