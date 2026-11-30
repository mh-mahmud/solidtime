# ANSWERS.md

### 1. Why should a recalculation job read the current rates from the database instead of carrying the new rate in its payload?

Because the payload is a snapshot and snapshots go stale. If the job carries the rate, and the rate changes again before the job runs, the job writes an old value. Reading from the DB means whatever runs last still sees the current hierarchy, so the final state is correct regardless of order.

Example: rate is 1000. Job A is dispatched with 2000. Before it runs, the rate changes to 3000 and Job B is dispatched with 3000. If B runs first (writes 3000) and A runs after (writes 2000), the DB ends at 2000 — wrong. With DB reads, both jobs read 3000 when they run, so the last one still writes 3000.

### 2. What does the database guarantee protect against that the cache lock does not, and the other way round?

The unique index catches things the lock can't: concurrent requests on different app servers with no shared cache, direct DB writes (imports, scripts), lock expiry during a slow request, and the read-then-write window itself. The index is checked at commit time, so it's the real guarantee.

The lock is a fast path. It stops most concurrent requests before they hit the DB, which keeps latency down and avoids noisy `QueryException` logging. It also gives a cleaner error earlier.

Neither replaces the other. I kept both.

### 3. `time_entries` holds 20 million rows. How would you deploy the Task 3 migration without locking the table or downtime?

Two steps. First, resolve duplicates in batched updates (small chunks, commit between them, short sleep to avoid hammering the DB). In practice duplicates are rare, but the code shouldn't assume that. Second, `CREATE UNIQUE INDEX CONCURRENTLY`, which builds without a table-level write lock.

In Laravel this means the migration can't run in a transaction, because Postgres forbids `CONCURRENTLY` inside one. The migration commits its open transaction before the DDL and reopens it after. A failed `CONCURRENTLY` leaves an invalid index, so the migration needs `DROP INDEX CONCURRENTLY IF EXISTS` on retry. On 20M rows I'd probably split it into a separate command for the cleanup and a migration for the index, so a slow cleanup doesn't sit inside the index build.

### 4. 3 app servers and 10 queue workers — what changes, and what would you monitor?

The cache driver has to be shared (Redis) across all 3 servers, otherwise `ShouldBeUnique` and `WithoutOverlapping` are per-server and the merging doesn't work. `uniqueFor` has to outlive a normal job run. I'd give the `rates` queue a bounded worker pool (say 4 of 10) so a big org's job doesn't starve the default queue. Set a generous `--timeout` (the job can run for minutes on 5M rows) — memory is fine because of `chunkById`.

Monitoring: queue depth for `rates`, job failure rate, `failed_jobs` entries (these mean the DB is silently wrong), p95 job duration (signals index drift), lock waits on `time_entries`, and end-to-end lag from rate change to final state. I'd also run a periodic sample check that recomputes a few entries and compares — that's the only way to catch "job ran, wrote wrong thing".

### 5. Teammate opens a 40-file AI PR. 30 minutes. What do you look at, in what order?

Tests first. Do they actually assert something that can fail? Are the required cases covered (out-of-order, duplicate, merging, DB refusal, API response, migration over duplicates)? If a required test is missing, that's request-changes immediately.

Then migrations. Read the SQL, not the PHP. `CONCURRENTLY`? Is `"end"` quoted? Transaction handling? What happens to existing duplicates — does it delete anything? A migration mistake is the hardest to undo.

Then the write path. Does the controller still return the same response? Is the old synchronous call actually gone, or did the AI add the new path and leave the old one? Grep for the old method names.

Then the job. Does it read from the DB or carry the rate? `chunkById` vs `chunk`? Is `ShouldBeUnique` wired with a stable key? Can it silently do nothing on failure?

Then call-site completeness — Filament is the usual miss. Then scope: what's in the diff that has nothing to do with the task? I'd ask the author to revert unrelated changes or split the PR.

What I don't do in 30 minutes is read every file line by line. I'd rather read the 8 files that matter carefully and ask about the rest on a call. If the PR is too big to review, the answer is "split it", not "skim it".
