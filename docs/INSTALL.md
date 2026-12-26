# Installing Squidly

**Pre-release test instructions.** Use a separate FreshRSS instance until the release is marked ready. Squidly runs in the existing FreshRSS PHP process; it does not replace the database, require a separate identity provider, or start a new network service.

## Prerequisites

- FreshRSS 1.31.x, PHP 8.2 or newer with cURL, OpenSSL, PDO SQLite, JSON and mbstring; working HTTPS on the public FreshRSS URL.
- FreshRSS form or another authenticated native sign-in, and API access enabled. Anonymous-only instances are deliberately unsupported.
- Normal FreshRSS feed refresh running on the server. Immediate events deliver after refresh. Scheduled digests use the [optional Squidly worker](BATCH-EVENTS.md).
- A persistent private FreshRSS data directory and a standard HTTPS reverse proxy, if you use one.
- Administrator access to the extension configuration and the same service identity that runs FreshRSS PHP.

Read [Security](../SECURITY.md) and [the release acceptance specification](SPEC.md) before enabling this on a live server.

## Install

1. Back up the FreshRSS data volume, extension directory, configuration and reverse-proxy configuration. Record the current version. Stop or pause the refresh process while replacing an existing Squidly installation.
2. Obtain the versioned release archive once published, or build a test archive using `scripts/package.sh` from a reviewed checkout. The artifact includes locked production PHP dependencies. Do not expose the Composer installation or private data as web files.
3. Extract `xExtension-Squidly` into the configured FreshRSS third-party extensions directory (normally `extensions/` beside `data/`, not inside the public web root). The service account must be able to read and traverse the extension. Keep source files read-only to the service account if your deployment supports that.
4. Set `SQUIDLY_PUBLIC_BASE_URL` in the FreshRSS PHP/web and CLI refresh environment. Use the exact canonical external URL, such as `https://rss.example.org` (no trailing slash required). If using events, set `SQUIDLY_EVENT_CALLBACK_HOSTS` to a comma-separated list of exact, trusted HTTPS receiver hostnames. Leave it unset to keep event delivery disabled. Do not use broad wildcard or unverified receiver destinations.
5. Create the private state and register a client as the service account. If changing container environment is inconvenient, the optional `--persist-settings` flag stores the configured URL and optional `--event-callback-hosts=receiver.example.org` in owner-only settings alongside the grant store. Existing settings are not overwritten; explicit environment values take priority. Substitute actual deployment paths and the exact redirect URI shown in the client's management page. The data directory must be the existing FreshRSS private data directory plus `/squidly`.

```sh
php /path/to/extensions/xExtension-Squidly/bin/setup.php \
  --base-url=https://rss.example.org \
  --data-dir=/path/to/freshrss/data/squidly \
  --client-id=squidly-chatgpt \
  --name="ChatGPT" \
  --redirect-uri=https://chatgpt.com/connector_platform_oauth_redirect
```

The stable ChatGPT redirect above is applicable only when the connection's actual displayed redirect matches it. For other clients register their exact displayed redirect and a distinct client ID. The client ID is not a secret; the authorization flow requires PKCE and user consent. Do not register broad redirect patterns. The private keys and databases are created owner-only and should persist across upgrades. Existing key material is never overwritten.

6. Enable Squidly in FreshRSS's Extensions administration. Squidly uses the native API extension hook and an authenticated consent controller. Prefer mounting persistent state directly rather than recreating it on container restart.
7. Publish OAuth issuer metadata at the standard well-known path. For the root example, the issuer is `https://rss.example.org/squidly`, so the issuer metadata URL is `https://rss.example.org/.well-known/oauth-authorization-server/squidly`. Use your web server's exact route mapping to `/api/misc.php?ext=Squidly&route=issuer` with the original external host, or generate a static public JSON metadata file through the setup CLI's `--discovery-file=/absolute/new/file` option and serve it at the well-known URL. For installations under a URL prefix, follow RFC 8414: the prefix goes after `/.well-known/oauth-authorization-server/`. Do not rewrite unrelated well-known routes.
8. Verify that an unauthenticated MCP request to `https://rss.example.org/api/misc.php?ext=Squidly` receives a 401 with its protected-resource metadata URL, and the two metadata documents agree on the exact issuer and resource. Verify the HTTPS certificate and normal FreshRSS feed refresh. No credentials are needed for metadata discovery.

## Connect an assistant

For ChatGPT's automatic OAuth client discovery, run the setup command as the service account with `--register-chatgpt-cimd` and a fresh `--discovery-file` path. This explicitly retrieves the stable [OpenAI client metadata document](https://chatgpt.com/oauth/client.json) over verified HTTPS, checks the exact client ID, redirect URI and supported public-client/PKCE method, and registers only that identity. Republish the issuer metadata file at the existing dedicated well-known URL. It now advertises CIMD, so the custom MCP server can be added by URL without a client secret or manual client ID. Generic untrusted metadata URLs and open dynamic registration are not enabled. For local Codex, add the separate `--register-codex-cimd` option. The verified [native Codex metadata](https://chatgpt.com/oauth/codex/client.json) permits the documented IPv4 loopback callback at `http://127.0.0.1:<ephemeral-port>/callback`; only its port can vary. Add Squidly by URL and sign in via the native FreshRSS consent flow.


In ChatGPT, add a custom remote MCP server using the canonical MCP URL and OAuth with provided client ID (public client, no client secret). Select the registered ID. The server advertises authorization and token URLs and PKCE. Confirm that the client displays the same redirect URI registered in step 5. Sign into your existing FreshRSS account and review the requested scopes on the native Squidly consent screen; only approve the access you intend.

The connected assistant can discover tools for reading, organizing saved entries, managing subscriptions and (when enabled and consented) monitoring new articles. Use the FreshRSS configuration menu's **Squidly connected apps** to remove a grant. Use separate client registrations and grants for distinct assistants as appropriate.

## Events and diagnostics

- Ask the assistant to monitor new articles from a chosen feed/category. The client must support MCP Events, and its callback must be specifically approved in the server configuration. See the [OpenAI MCP Events docs](https://developers.openai.com/plugins/build/mcp-events).
- A newly committed article is eligible for delivery after FreshRSS refresh. The event contains only its ID, brief title and feed/category identifiers. Fetching article content requires the separate read scope.
- Verification must succeed before data delivery. Signed delivery, idempotent subscription refresh and retry use the subscribed user's grant. If the receiver is temporarily unavailable, the queue is retained and retried on subsequent refreshes. Event expiry is 24 hours; delivered IDs are retained for 48 hours to aid deduplication.
- If a subscription's delivery queue is full, Squidly keeps draining due work and queues new candidates for other matching subscriptions. It retries the deferred copy on later refreshes while the candidate remains within its retention window.
- Inspect FreshRSS's own error logs for Squidly diagnostics. A single failed event must not stop FreshRSS refreshing other feeds. The existing user interface and storage remain independent.
- Open **Squidly connected apps** to see the latest 50 delivery records and counts from up to 2,000 retained records for your account. The view covers 48 hours, with time and size cleanup on refresh. It keeps event and subscription IDs, status, attempt counts and UTC times, including recent history after unsubscribe. HTTP acknowledgment records the receiver response. Assistant invocation is measured separately. This history starts with newly queued events after upgrading.
- Connected Apps shows the last successful OAuth renewal recorded for each active grant in UTC. It records successful refresh exchanges after upgrade, separately from event subscription renewal.
- Clients can renew OAuth access with a valid refresh token and renew event subscriptions before expiry. Immediate subscriptions last up to 24 hours. A client that misses renewal must register the subscription again. Reconnect after a revoked grant requires new consent.
- To enable daily or interval digests, start the bundled worker and opt in to `article.batch`. See [scheduled article digests](BATCH-EVENTS.md) for configuration, continuation, and retry behavior.
- If a user revokes the grant, future queued delivery is blocked and tokens cease to work. Do not manually alter private databases or keys; use the connected-apps screen.

See [event delivery acceptance](EVENT-ACCEPTANCE.md) for measured fixture timings and the staging verification procedure.

## Upgrade or revert

Keep the previous extension directory and backed-up private data. Pause refresh, replace only the extension directory, preserve the data directory and environment, then re-enable and rerun the health checks. If the upgrade fails, disable Squidly and restore the previous extension and state as a matching pair. Do not restore stale authentication material while keeping new state. Disable its dedicated metadata route if uninstalling, and decommission the private Squidly state once grants are no longer needed. This does not require deleting any FreshRSS feed, user, article or unrelated extension.

## References

- [FreshRSS extension installation](https://freshrss.github.io/FreshRSS/en/developers/03_Backend/05_Extensions.html)
- [OpenAI plugin OAuth](https://developers.openai.com/plugins/build/auth)
- [RFC 8414 authorization server metadata](https://www.rfc-editor.org/rfc/rfc8414)
