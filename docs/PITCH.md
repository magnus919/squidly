# A reader that works for you

## Problem

People with self-hosted FreshRSS and persistent assistants want to retain ownership of their feeds while getting timely, selective insight. Current workflows repeatedly poll or scrape publications, waste tokens, and force the reader to move between systems to manage the actual reading queue.

## Intended user and trigger

A reader/admin with an existing FreshRSS account and a compatible assistant wants to stay informed as articles arrive, and read or organize the actual subscriptions in conversation. Today's alternative is using FreshRSS manually and giving an assistant separate scheduled scraping jobs. The trigger and finished result are concrete: after connecting, the reader can receive a relevant incoming article, open its source, decide what to do, and update the same FreshRSS library without leaving the conversation.

## The bet

Ship one complete, self-hosted reading and curation experience. No public launch until the whole job works. Keep internal milestones small: establish safe native identity; verify read/search and live events; complete ordinary reading and subscription management plus useful MCP Apps UI; verify failure recovery and operational setup. No separate external identity platform. Stop rather than ship an insecure or incomplete feature, and revisit scope if verification cannot converge.

- **Simple:** installer and connection guide use an existing HTTPS FreshRSS instance and login; no secondary account or manual token copying for OAuth.
- **Lovable (hypothesis):** users choose Squidly over scheduled scrapes because event-driven curation saves attention and tokens while maintaining control over reading state. Interactive queues aid inspection, selection, and decisions.
- **Complete:** authenticated read/search, labeled and starred items, read/unread, feed and category management, events, revocation, installation/upgrade and recovery all work in the same account. Disconnect must stop unauthorized delivery. Include real client use and restart/error recovery, not only synthetic previews.

## No-gos

No general-purpose OAuth platform, vendor lock-in, FreshRSS core fork, new cloud subscription, arbitrary server administration, private feed disclosure without consent, undisclosed read-state changes, automatic external subscriptions, or unbounded scraping. We do not need to replicate the FreshRSS web UI or every administrator configuration. Prefer self-contained native integration and real completion over feature count.
