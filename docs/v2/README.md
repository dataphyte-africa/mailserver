# Mailserver v2: current implementation

Updated 29 December 2026 for the local `version/2` implementation. This is a **codebase inventory**, not a production-data or live-worker audit. An item is "implemented" here only when there is a concrete route/service and, where noted, a focused test. Deployment, DNS, provider delivery, and historical-data parity require separate verification.

## Read by area

| Area | Current guide | Status |
| --- | --- | --- |
| Organisation, product, access, domains | [Platform](platform/README.md) | Bounded Manager/Editor team path implemented but feature-flagged off; live grants and DNS are environment-specific |
| Editorial, campaigns, audiences, delivery | [Newsletter](newsletter/README.md) | Implemented with legacy compatibility and operational caveats |
| Signup and other forms | [Forms](forms/README.md) | Hosted and legacy paths coexist; application forms remain separate |
| Reporting and remaining analytics | [Analytics](analytics/README.md) | Scoped CP/CSV campaign and audience reporting plus hosted-form funnel; provider parity and rollups remain open |
| Terms of Reference signing | [TOR signing](tor/README.md) | Invitation, acceptance, verified PDF, and recovery paths implemented; identity and production recovery limits remain |
| Deployment and verification | [Operations](operations/README.md) | Repository-supported checks, not proof of production configuration |

## Current operating model

- A relational `Organisation` owns `Product` records. A product points to an editorial collection/blueprint and, for public newsletter subscriptions, a product-owned audience. A separate organisation-private audience path exists.
- Statamic provides editorial entries, users, and the Control Panel. Relational scope records and `CpOperatorScope` constrain the custom CP surfaces; non-super operators work in one delegated organisation context at a time.
- The optional organisation-team workspace separates an organisation Manager from product-assigned Editors. An Editor can draft, publish, send, or schedule a supported newsletter issue for an assigned product. The team flag remains off until migrations, workers, and direct-route isolation are verified in the target environment.
- A valid subscription is **active immediately**. The selected public audience receives a `New / Unrated` engagement rating when the subscriber has no campaign history. Welcome-email delivery is not an activation gate. Unsubscribed and suppressed ratings are not send targets; the backend checks eligibility again when resolving recipients.
- Campaigns link editorial content, an email template, and an audience. Delivery jobs, provider webhooks, status sync, public browser view, and sent-issue archives are separate surfaces.
- Campaign From addresses must be approved for the owning organisation at write and delivery time. Provider-side approval and inbox placement require separate verification; DNS records or an application allowlist alone do not establish either.
- Hosted subscription forms use `/forms/{slug}` plus a distinct `/forms/{slug}/submit` integration endpoint. Legacy `/subscribe/{form}` integrations remain available. Application/data-collection submissions are not newsletter signups.
- Reporting currently reads operational database tables directly in CP controllers and services. The database analytics reader also provides operator-scoped campaign performance and audience growth. The analytics writer remains a placeholder.

## Source and precedence

This folder records the implementation state observed in this checkout. Older specifications and backlog notes have been moved to a local, ignored archive; they are not part of the versioned v2 contract or proof of current runtime behavior. For production readiness, verify the deployed commit, migrations, environment, workers, provider credentials, and representative data on the target host. Do not run `migrate:fresh` on this project.
