# Integration analysis queue recovery

## Design and invariants

The five-minute recovery command no longer searches `jobs.payload`. It examines at most
20 analysis IDs per invocation (including skipped and legacy rows; `--limit` is clamped).
`(status, queue_checked_at, id)` orders least recently examined rows first, preventing
present jobs or legacy records at the start of the table from starving later entries.
The legacy total is a separate indexed count, not a fetch/examination of payloads.

New API dispatches use Laravel 6 DatabaseQueue::push, which returns the inserted ID
(PendingDispatch does not). Job insertion, dispatch token, stage, enqueue timestamp,
and retry counter commit in one transaction on the exact same connection as
integration_analyses. A different queue driver or database connection fails closed.
The analysis row is locked before checking/replacing its job. A primary-key existence
check includes reserved jobs; no payload reads or LIKE reconciliation are used.
The enqueue timestamp supplies a fresh grace period after every replacement.
Recovery retries are capped at two; invalid requests fail without dispatch.

The prepare job immediately marks its analysis running, before constructing Relevance.
Generation tokens reject stale jobs and stale failed callbacks. Running analyses are
never recovered as prepare jobs. Finish dispatch atomically updates the tracked ID and
stage with insertion of RunRelevanceAnalyseQueue; retried prepare jobs after a committed
handoff are no-ops. Framework retries before handoff may repeat prepare work; this is
not an exactly-once execution system. Recovery intentionally does not repair stuck
running/finish jobs. Existing result/status refresh remains responsible for completion.

MySQL GET_LOCK on the writer connection prevents overlapping scheduled AND manual
commands across application hosts, without expiring while a command remains alive.
It is released in finally/on session termination. Scheduler withoutOverlapping adds a
second guard. SQLite/local tests use nonblocking flock. No remote/prod queries are
needed by the regression suite.

## Legacy limitation

Queued records without queue_job_id/token are UNKNOWN, not absent. They are rotated,
counted as legacy, and deferred with an explicit warning. There is NO automatic backfill,
no one-time payload scan, and no blind requeue. Old serialized prepare jobs mark running
by indexed progress_hash when they start; old finish jobs can still be queued while the
analysis says queued, so missing progress is not sufficient proof to restart anything.
An operator may resolve abandoned legacy rows only after independently establishing
that neither a queued/reserved job nor an active worker/finish stage owns them.
Do not bulk null IDs, clear tokens, reset running, or run legacy recovery by hash.

Laravel 6 DatabaseQueue release() reinserts a job with a new ID. Once prepare has started
its analysis is running, so this does not trigger the queued recovery path. A job released
by custom worker middleware BEFORE handle would invalidate tracking; no such behavior
is added here and deployments introducing it must update the tracking protocol.

## Rollout (parent/operator; not executed here)

1. Pause scheduling of the OLD command; identify and stop all existing old overlapping
   recovery processes before enabling the new implementation. The old code does not
   respect the new advisory lock. Do not kill unrelated workers or database sessions.
2. Deploy additive migration `2026_12_01_140000_track_integration_analysis_queue_jobs`
   BEFORE new web/queue code can run (`php artisan migrate --force`, normal deployment
   owner/PHP binary). Review other pending migrations rather than blindly executing them.
   No data backfill is required; existing rows receive a checked-at sentinel.
3. Deploy application code and rebuild relevant caches through the standard deployment
   script. Restart queues: `sudo -u cabinet_titl_usr /opt/php85/bin/php artisan queue:restart`
   and supervisor restart of ALL cabinet-titlo-* groups, not relevance only.
4. Resume scheduler. Run the new command once with `--limit=20`; expect `examined <= 20`
   and a clear legacy count/warning. Do not interpret that warning as permission to requeue.
   Verify a newly created API analysis has a non-null job ID/token, starts as running,
   hands off to stage finish, and completes normally. Check SQL telemetry for primary-key
   jobs.id reads and absence of jobs.payload LIKE scans. Check `/login` HTTP smoke.
5. Rollback: stop scheduling recovery before reverting application code; NEVER enable
   the old payload-scanning command again. Leave additive tracking columns in place
   while any new jobs remain queued/running. Drain/reconcile before schema rollback.

## Local verification

Run with PHP 7.4 (repository uses Laravel 6 / PHPUnit 7):

    /opt/homebrew/opt/php@7.4/bin/php vendor/bin/phpunit tests/Feature/IntegrationQueueRecoveryTest.php

The test builds only in-memory SQLite tables, applies the real additive migration, and
uses the real DatabaseQueue. It never bootstraps the application or reads .env DB targets.
MySQL advisory locking and cross-process InnoDB concurrency still need rollout smoke;
SQLite verifies transaction rollback, sequential idempotency, and the local lock path.

## 2026-12-03 — API priority

New external API analyses and recovery replacements enqueue to `relevance_normal_priority`. The finishing job inherits the prepare queue. UI priority selection and already queued jobs are unchanged.
