# Squidly 🦑

Your FreshRSS subscriptions, in conversation with your AI assistant.

Squidly is a self-hosted, native FreshRSS extension for persistent AI assistants and other Model Context Protocol (MCP) clients. It is intended to let you connect your own FreshRSS account, curate new arrivals automatically, read and organize articles, and manage subscriptions without leaving your conversation. FreshRSS remains the authoritative reader and identity provider.

**Status: early development.** This is not a usable release yet. [Pre-release installation instructions](docs/INSTALL.md) are available for isolated testing. Production use awaits the end-to-end release gates.

## What we intend to deliver

- Native OAuth using your existing FreshRSS login, explicit consent, scoped grants and revocation.
- Conversational reading and search, stars, labels, read/unread state, categories and subscription management.
- MCP Events for opted-in, timely new-article notifications, including feed/category filters, secure delivery and retries.
- Optional MCP Apps interface for article previews, queues and practical feed management; headless tools remain useful.
- Current and handshake-era MCP transport compatibility, with portable tools and no external identity provider, additional service or cloud subscription.

## Design

Squidly uses standards-oriented, original code and maintained protocol libraries. It does not fork other FreshRSS MCP extensions. The first usable release will deliver the whole reading and curation job, not a minimal proof of concept. See [the product pitch](docs/PITCH.md), [release specification](docs/SPEC.md) and [architecture](docs/ARCHITECTURE.md).

## Contributing

Read [CONTRIBUTING.md](CONTRIBUTING.md) and [AGENTS.md](AGENTS.md). Security reports belong in the private channel described in [SECURITY.md](SECURITY.md), not public issues.

Squidly is an independent hobby project, not an official FreshRSS or ChatGPT product. Original Squidly source is licensed under [MIT](LICENSE). FreshRSS and third-party dependencies retain their own licenses.
