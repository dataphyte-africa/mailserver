# Operations and verification

This guide describes what the repository requires. It does not assert that a particular production host is configured correctly. Never run `migrate:fresh` to validate or repair this application.

## Queue and scheduler

- Manual and daily engagement requests share one checkpoint per organisation. Each default-queue job processes up to 20 members of one group and checks a 15-second budget after each member. It commits the ratings and cursor together. The final job records completion. A repeated delivery with an old page token has no effect.
- The engagement job and TOR signer CSV imports use the configured **default queue**. Campaign dispatch/stats jobs use `campaigns`, individual sends use `emails`, and provider webhooks use `webhooks`. Workers must consume every queue used in the target environment; workers restricted to `campaigns,emails,webhooks` do not consume default-queue engagement or TOR import jobs.
- `.env.example` uses `QUEUE_CONNECTION=sync`, which executes jobs in the requesting process. An asynchronous production setup needs a working `database` or `redis` queue connection and worker(s) listening to the relevant queues. The repository has a `jobs` table migration and Redis connection definition; that does not prove the selected driver, migrated table, or worker processes on production.
- `routes/console.php` registers staggered five-minute campaign dispatch/finalisation, hourly recent stats sync, daily deep stats sync at 02:00, due-engagement dispatch at 03:30, TOR signed-copy recovery every five minutes, and daily hosted-form-visit pruning. The host must run Laravel's scheduler. Verify the host timezone and actual scheduler/worker state rather than assuming a code schedule runs itself.
- Apply the nullable engagement checkpoint migration and reload all default workers before allowing new recalculations. Each page has three attempts and a 60-second job timeout. Verify that queue visibility or `retry_after` exceeds 60 seconds. Check page duration and reconcile one affected organisation’s ratings and completion timestamp before requesting the others. A manual request or the daily dispatcher can reissue a checkpoint after an hour without progress. For rollback, finish active runs and drain their page jobs before reverting workers.
- The Redis queue fallback is 720 seconds, longer than the campaign worker's 660-second timeout and its 600-second job budget. Before releasing, verify the *effective* `redis.retry_after` in cached production configuration and that every worker has been gracefully restarted onto the same configuration. A code or `.env` change alone does not update already-running workers.

## Campaign From addresses

A campaign can use an address whose domain exactly matches its organisation’s verified source domain and sending-domain assignment. A super admin binds the source domain for sending by verifying it on the organisation’s Domains screen. The existing verified Insight and Foundation assignments are carried forward by the migration. A pending verification disables domain-based sending. Provider verification is separate.

A super admin or the organisation’s Manager can set an optional default campaign From email on the Organisation Profile. A campaign override takes precedence, followed by the profile default and then the collection fallback. Configured organisation-specific mailbox exceptions and the four original collection defaults continue to work. Drafts can be saved before a sender is chosen. Test, schedule, dispatch and delivery recheck the sender.

Before rollout, reconcile the effective From address of pending campaigns against their organisation's approved mailboxes and confirm provider approval for each. Confirm ownership of legacy campaigns that have no organisation. Rebuild the Laravel config cache and restart long-lived web, scheduler and queue processes together before resuming delivery. The application checks the effective From address again in the email worker.

A due campaign with an unapproved sender moves to failed. Its From address and schedule remain available for review. For a campaign with no deliveries, reset it to draft, select an approved address, then explicitly send or schedule it again. If delivery had already begun, inspect the per-recipient failure reasons and existing deliveries before planning recovery. Historical previews and archives remain readable.

## Deployment checks

1. Identify a current recoverable Cloudways backup and verify its scope before the release. There is no project staging environment, and SSH inspection alone has not established a current snapshot or restore target. Do not treat this repository's passing local tests as a restore rehearsal.
2. Confirm the deployed commit and environment-specific configuration, including `QUEUE_CONNECTION`, database/Redis connectivity, mail provider settings, `APP_URL`, public host routing, and `CORS_ALLOWED_ORIGINS`. Do not print secrets into tickets or docs.
3. Check pending migrations with `php artisan migrate:status`, then apply reviewed forward migrations through the approved deployment process. Never replace this with `migrate:fresh` or a data reset.
4. Confirm the scheduler is active and workers listen to `default`, `campaigns`, `emails`, and `webhooks` as applicable. Check job failures and queue backlog, not just process existence.
5. Confirm organisation/product records, scoped operator grants, public audience and rating subgroups, form publication, checked-in blueprints, banners, and their migrations/provisioning in the target database. Provisioning commands have different effects and should be previewed and reviewed before `--apply`.
6. Verify each public hostname resolves and terminates TLS to this app before relying on generated form, preference, unsubscribe, browser-view, or archive URLs. Check CORS separately for website-to-mailserver integrations.
7. Run a safe test flow using controlled addresses and a non-production audience: hosted signup, immediate active/New-Unrated membership, preference/unsubscribe links, test email, CP preview, eligible campaign send, webhook status, and analytics reconciliation. Do not send to a live audience as a deployment smoke test.

## Local and automated verification

- Feature tests may use Laravel's `RefreshDatabase` trait, which can invoke `migrate:fresh` internally. Do not run a direct `php artisan test` command against the application or production database. The V2 focused tests were run against isolated disposable databases with forward migrations or transaction-only test wrappers and fake mail; repeat that isolation before any full-suite run.
- `php artisan schedule:list` shows registered schedules; it does not prove the host runs them. `php artisan queue:failed` shows recorded failures for the configured queue backend; inspect the actual worker manager for liveness.
- Local `.env` may use `sync` even when production uses real workers. Do not infer production behavior from local `npm run dev` or a locally passing feature test.

See [Analytics](../analytics/README.md) for reporting gaps and [Platform](../platform/README.md) for domain/scope boundaries.
