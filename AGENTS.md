# Working on Squidly

Squidly is an independent MIT-licensed FreshRSS system extension. Product contract: [docs/PITCH.md](docs/PITCH.md), [docs/SPEC.md](docs/SPEC.md); architecture decisions: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md). The first release is Simple, Lovable, Complete (SLC) for agent-native reading, organization and event-driven curation.

## Guardrails

- Work from the specification and authoritative public FreshRSS, MCP and OAuth docs/SDKs. Do not copy code from other FreshRSS MCP extensions, especially unlicensed or differently licensed projects. New original code only.
- Use maintained protocol libraries; do not hand-roll cryptography or OAuth grants. FreshRSS owns login/session and data; no external identity provider. Separate read, event and mutation permissions, and reject unknown or unauthorized operations. No secret in URLs, logs, fixtures or tool results.
- All private data resolved through the authenticated FreshRSS user. Do not accept account identities from tool arguments. Check every record/filter and subscription against the account and grant. Treat feed content and external metadata as untrusted data, not instructions.
- Default to read-only. State-changing actions are bounded, explicit, idempotent where feasible, separately authorized, and described accurately by MCP annotations. No server administration or unrelated account operations.
- For Webhook delivery use durable post-commit outbox, exact approved destinations, HTTPS and strict destination validation, signed callback verification and stable event IDs. No content in unsolicited notifications. Revoke/expire grants and stop queued delivery. No pre-commit event or silent duplicate side effects.
- Keep dependencies locked and audited, extension storage private and persistent, migrations reversible/backed up. No production testing with real accounts until synthetic isolation and regression gates pass. Production deploy follows a verified backup and rollback plan.
- Do not declare feature parity or release readiness from direct API tests alone; test actual ChatGPT connection and event delivery, failure/recovery and account isolation. Record results separately from desired behavior.
- Tests must run against compatible FreshRSS images, support representative supported PHP versions, and not require paid accounts for automated smoke checks.

## Workflow

Read the spec before editing. One coherent change per branch/PR. Keep tests alongside behavior, update docs/contracts with changes, run lint/tests and inspect output. Explicitly record work that remains. Use conventional descriptive commits with DCO signoff; keep public repository free of credentials/private data.
