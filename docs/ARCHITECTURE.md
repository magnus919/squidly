# Architecture

Squidly is a FreshRSS system extension, not a fork or sidecar. Reuse the documented FreshRSS extension/controller hooks and scoped DAO methods, no unlicensed reference-project code. PHP 8.2+ baseline, FreshRSS 1.31.x with supported refresh hooks; test actual PHP versions. A native browser controller handles logged-in account consent and grant management; machine-facing routes use API hook with no web session dependence.

## Components

- **Authorization:** OAuth authorization-code + S256 PKCE via maintained League OAuth server; existing FreshRSS session proves identity. Resource metadata and issuer discovery route, exact HTTPS configured public base; explicit client registration and bounded client types. Assess CIMD for frictionless ChatGPT/Claude; only advertise verified supported modes. Persist grant, token IDs/revocation and encrypted library state/keys in owner-restricted data outside the webroot. Grant identifier survives access token rotation. No external provider.
- **Protocol:** Official MCP PHP SDK for current and handshake revisions, PSR-7 adapter for the FreshRSS API hook; scope checks precede dispatch. Extend only where documented SDK support is missing, e.g. MCP Events. Use standard SDK schema/annotations and explicit result/error shapes.
- **Reading and mutations:** FreshRSS authenticated account context; read methods independent of mutations; use the same validation/permissions as native FreshRSS operations. No global record access, no broad administrative capability. Stable canonical IDs and bounded pagination.
- **Events:** the account-specific durable outbox stages entry identities for post-commit confirmation. Immediate events deliver after refresh. The optional batch worker seals accumulated references on schedule and commits the next checkpoint with receiver acknowledgment. Both modes share grant checks, callback verification, signed delivery, retries, and history. The batch worker reads the local outbox and does not refresh feeds. See [scheduled article digests](BATCH-EVENTS.md).
- **MCP Apps:** portable widget assets bundled with extension and registered as app resources, sanitized model-facing content and structured tool results. Mutation controls explicit and use corresponding scoped tools; no browser secret persistence.
- **Deployment:** source and build lockfile in repo; extension artifact includes reviewed dependency licenses and adaptable discovery route instructions. Initial testing in disposable network-isolated FreshRSS containers with synthetic fixtures. Production only after backup/rollback and acceptance gates.

## Design source links

- [FreshRSS extensions](https://freshrss.github.io/FreshRSS/en/developers/03_Backend/05_Extensions.html)
- [MCP authorization](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization)
- [Official PHP MCP SDK](https://github.com/modelcontextprotocol/php-sdk)
- [League OAuth server](https://oauth2.thephpleague.com/)
- [OpenAI OAuth](https://developers.openai.com/plugins/build/auth), [MCP Events](https://developers.openai.com/plugins/build/mcp-events), [MCP Apps UI](https://developers.openai.com/plugins/build/chatgpt-ui)
- [Claude custom connectors](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp)
