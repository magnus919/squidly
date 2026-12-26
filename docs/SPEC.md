# Squidly v0.1 SLC specification

Status: proposed contract for implementation; no release claim.

## Scope and acceptance

| ID | User outcome / acceptance criterion |
|---|---|
| AUTH-1 | A user with a normal FreshRSS account uses ChatGPT's custom MCP OAuth connection, is redirected to a protected FreshRSS consent page, approves explicitly, and receives renewable authorization with no copied static password. |
| AUTH-2 | A second user cannot see, search, mutate or subscribe to the first user's records; expired/revoked/wrong-audience credentials and insufficient scopes are rejected consistently. |
| AUTH-3 | Users can list and revoke connected grants. Revocation invalidates access and refresh tokens and blocks pending events. Restart/recreation preserves valid grants; token renewal does not duplicate subscriptions. |
| AUTH-4 | Public client uses authorization code + S256 PKCE, exact registered redirect, resource/audience binding, issuer metadata, and least scopes. Consent is tied to authenticated session with CSRF protection. Use verified maintained OAuth library with resource binding and atomic storage; no password/implicit grant. |
| MCP-1 | Modern MCP 2026-07-28 discovery and handshake protocol clients can discover and call tools with accurate schema, structured output, safe metadata, errors, bounded pagination and authentication. |
| READ-1 | Query actual feeds/categories and unread/starred/label-filtered entries; fetch a single stored article with attribution and source link without modifying state. Empty data and missing items return distinct truthful outcomes. |
| READ-2 | Search by keyword, date and feed/category/label with stable bounded navigation; no accidental full corpus exposure, hidden system information or feed contents treated as instructions. |
| MUT-1 | A separately consented mutation scope permits explicit mark read/unread, star/unstar and labels for owned entries; read-only token cannot do so; repeated same state is harmless. |
| MUT-2 | Authorized user can add/rename/move/delete subscriptions and categories, manage labels, with clear destructive-action annotations and bounded operations; validate sources using FreshRSS's safe feed workflow; no cross-account or arbitrary internal URLs. |
| EVENT-1 | ChatGPT can subscribe to new articles, optionally filtered by feed or category, over documented MCP Events. Callback registered only after verified authorization and signed challenge. |
| EVENT-2 | A genuinely new committed article causes a stable, signed event delivered to the authorized receiver after FreshRSS refresh. Updates do not duplicate it; restart preserves queued events. Revoked/expired subscriptions cease delivery. Bounded retry, dedupe and safe callback validation are exercised. |
| EVENT-3 | An opted-in `article.batch` subscription combines selected feeds and categories on a daily local schedule or elapsed interval. One native event carries references for each nonempty window. The owning grant can page through the sealed batch and manage cadence and pause state. The worker preserves pending state across restarts and advances a nonempty window only on acknowledgment. See [scheduled article digests](BATCH-EVENTS.md). |
| UI-1 | Where supported, MCP Apps interactive reading queue/preview renders useful structured results and offers explicit read/star actions with same authorization; headless clients remain useful. |
| OPS-1 | FreshRSS 1.31.x installation and upgrades preserve user data and durable grants, with compatible PHP, standard HTTPS route, connection diagnostics and documented rollback. FreshRSS remains usable independently. |
| OPS-2 | Real, separate test accounts and failure/recovery checks prove behavior. CI tests synthetic data and does not require production secrets. The real ChatGPT connection, event arrival, and useful workflow must pass before public release. |

## Threat and failure acceptance

Account identity comes from verified authorization, not tool input; exact scopes used by service methods, not merely annotations. Validate inputs and cap request sizes, pages, query scope and event queue limits. No secrets in URLs/logs or unverified callbacks; deny unauthenticated/unknown methods, fail closed on invalid state or unavailable grant storage. Never fetch attacker-chosen private network URLs. Honor user- and system-level API disablement. Consent must be explicit, cross-site requests rejected, callback redirect destinations constrained and verified. Authorization codes and refresh rotation are atomic, bound to client and resource, and never logged. Security scope cannot be reduced to meet the release date.

## Verification

Automated unit and isolated FreshRSS integration tests; dual account fixtures; regression tests for malformed requests, scope restrictions, revocation, post-commit event/outbox retry, duplicate protection, installation persistence, and UI behavior. Actual client verification against a user-authorized FreshRSS instance follows synthetic tests and requires user's explicit account consent. A failed or incomplete acceptance criterion blocks the release; document evidence instead of inventing success.
