# Changelog

All notable changes to Torque will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Parity
- Reviewed Horizon v5.52.0 and the unreleased 5.x branch through 2026-12-30, and framework v13.50.0; nothing to port (#1870 is a setup-php bump; `Queue\Worker` no longer sleeping before it stops on an empty queue does not apply, Torque has no `stopWhenEmpty`; the new `QueueBusy` fields do not apply, Torque does not dispatch that event; `DatabaseQueue::deleteReserved()` does not apply, Torque does not use the database queue; all worker events are still covered).
- Reviewed Horizon v5.52.0 and the unreleased 5.x branch through 2026-12-28; nothing to port (#1866, forget job timers on release, does not apply: there is no shared stopwatch, `WorkerProcess` keeps the start time in a local variable per attempt; #1867, clear the last pushed job, is covered: no job object is kept, `StreamQueue::push()` clears `$createdPayload` before enqueueing and `pushRaw()` reads tags from its own payload; #1868, metrics in one Redis call, does not apply: `MetricsCollector` counts in process and `MetricsPublisher` flushes in batches, with no Redis call per job; the setup-php, vite, axios and changelog commits never apply).
- Reviewed Horizon v5.52.0 and the unreleased 5.x branch through 2026-12-23, and framework v13.49.0; nothing to port (the `Queue\Worker` change is docblocks and a removed `= null`; all 19 worker events are covered).
- Reviewed Horizon v5.52.0 and the unreleased 5.x branch through 2026-12-17; nothing to port (changelog and a dashboard vite bump, #1860).

## [2.7.1] - 2026-12-15

### Fixed
- The boot WARN about a default cache store that can stall the event loop estimated the wait too low, so it could stay silent. It took the longer of the connect and the read timeout, but a call on a cold connection can wait for both. It now adds them for phpredis, Predis and Memcached, and over TLS counts the connect timeout twice, since the TLS handshake gets its own. Predis with `timeout` 3 and `read_write_timeout` 3 counts as 6s instead of 3s. An app whose timeouts add up to `loop_stall_kill_seconds` or more now gets the WARN at boot.
- The same estimate reads an empty Predis `timeout` or `read_write_timeout` as unset, as Predis does (5s and `default_socket_timeout`), instead of as 0. A negative Predis `timeout` counts as `default_socket_timeout` and a negative phpredis `timeout` as unbounded.

### Changed
- The WARN says its figure is per attempt: retries by the client or the framework repeat the wait and are not counted.

## [2.7.0] - 2026-12-08

### Added
- A callback registered with `Worker::reportUsing()` (framework 13.46.0) receives every job exception Torque reports, with its job, whatever `Worker::$reportJobExceptions` says, as in the stock worker's `runJob()`. A throwing callback is logged, never fatal to the slot. On illuminate/queue below 13.46 nothing changes.

### Parity
- Reviewed Horizon v5.52.0 and the unreleased 5.x branch through 2026-12-08; nothing to port (changelog only).
- Framework v13.46.0: `Worker::reportUsing()` carried; the rest of the queue delta (docblock removal, constructor promotion in `WorkerOptions`, `QueueManager` and `DatabaseJobRecord`, `$x::class` for `get_class()`, `??=` in `JobRetryRequested`, `??` in the max-tries checks) changes no signature, payload or behaviour Torque mirrors, consumes or implements.

## [2.6.2] - 2026-12-02

### Changed
- `JobAttempted` carries the worker's peak memory in MB as `memoryUsage` (`memory_get_peak_usage(true)`, process-wide and never reset, as the stock worker since framework 13.45.0). On illuminate/queue below 13.45 the extra argument is ignored.

### Parity
- Framework v13.45.0: JobAttempted memoryUsage carried; Horizon v5.52.0 and 5.x through 2026-12-02 reviewed, nothing to port.

## [2.6.1] - 2026-11-27

### Changed
- String-literal function callables (`array_map('trim', ...)`, `array_filter($x, 'is_string')`) are first-class callables (`trim(...)`), which PHP 8.6 compiles to a plain loop. No behaviour change.

## [2.6.0] - 2026-11-27

### Changed
- The long-wait alert command waits for a step's result with PHP 8.6 `Io\Poll` (poll(2) backend) instead of `stream_select()`; a stream that cannot be polled, or a failing wait, falls back to a 10 ms read loop until the deadline.
- PHP 8.6 idioms, no behaviour change: `clamp()` for the retry delay that stays short of a job's deadline; the jobs screen sorts on the native `SortDirection` enum internally (`JobMetricsData::get()` also accepts the enum, the legacy `'asc'`/`'desc'` string still works, and the Livewire `direction` property stays a string); partial function application and first-class callables replace forwarding closures in `StreamQueue`, `MasterProcess`, `WorkerProcess` and `OverviewData`.
- `JobStream::tail()` takes its timeout as a PHP 8.6 `Time\Duration` as well as float seconds (`Duration|float`; a float behaves as before). The worker's fixed heartbeat and stalled-job timers are built as a `Duration`. Requires `webpatser/fledge-loop` ^0.1.1.

## [2.5.1] - 2026-11-25

### Fixed
- The leading master now renews its leader lease after housekeeping and before the long-wait check. A slow housekeeping pass that outlived the lease could let two masters both send the same long-wait alert.
- Three name patterns no longer accept a trailing newline: the metrics host name, the queue name in `torque:flush` and the queue name on dead-letter retry.

## [2.5.0] - 2026-11-25

### Added
- Multi-host support. Each host runs its own `torque:start` against one Redis under a node name: `--node`, then `TORQUE_NODE` (`node` config key), then the hostname (normalised when it is long or has characters outside `[A-Za-z0-9._-]`). Masters and workers get ids of the form `{node}-{pid}-{hex8}`.
- `nodes` config: per node name or `fnmatch` pattern (exact name first, then the first matching pattern), with `queues`, `workers`, `slots_per_worker`, `autoscale`, `max_jobs_per_worker`, `max_worker_lifetime`, `memory_limit` and `groups`. CLI options win over the node block, the node block over the flat keys.
- Worker groups: `nodes.{pattern}.groups` runs several queue sets under one master, each with its own workers, slots and autoscaler, respawn and backoff. `--queues` replaces the groups with one group named `default`; `--workers` or `--concurrency` without `--queues` is refused when several groups are configured. `torque:status`, the dashboard and the master's log show groups.
- `torque:pause --node=` and `--queue=` (repeatable, comma lists allowed) pause one node or one queue; `continue --all` lifts the global, node and queue pauses and closes the breakers.
- Remote control through Redis: `torque:stop --node=` / `--all` (with `--timeout`, `--force` to skip the `--all` confirmation) and `torque:reload --node=` / `--all`. A remote reload only drains and is refused for an unsupervised master. `TORQUE_SUPERVISED` marks a supervised master, and `torque:supervisor` writes it into the generated config.
- `control.enabled` (`TORQUE_REMOTE_CONTROL`) and `control.command_ttl_seconds` config keys.
- `torque:start --node=` and `torque:supervisor --node=`.
- A master registry and a cluster leader lease. `torque:status` lists the masters (node, PID, state, version, supervised, leader) and the pause scopes, with `--node=` to filter; `torque:monitor` shows the node count and whether this node is paused.
- The dashboard's workers page shows each node's paused or draining state, version and supervised flag (read-only), and groups workers by node and group.
- Upgrade steps claim `{prefix}upgrade:lock`, so masters starting together on several hosts run them once.
- Optional OpenTelemetry metrics through `webpatser/fledge-apm`: `metrics.otel` config key (`TORQUE_OTEL_METRICS`, default false). Each worker reports `torque.worker.slots.active`, `torque.worker.slots.limit` (`{slot}`) and `torque.worker.slots.usage` (`1`, 0 to 1) as observable gauges, read from the snapshot its publish timer already builds; the master reports `torque.master.workers` (`{worker}`) and `torque.queue.circuit.open` (`{circuit}`, 1 or 0 per queue with a breaker, read from Redis every 5 seconds) as observable gauges and `torque.queue.long_waits` (`{alert}`) as a counter of long-wait alerts started, not distinct long waits: the 300 second retry of a failed alert and the 900 second repeat of a continuing wait each count again. Attributes are `laravel.queue.connection` and, per queue, `messaging.destination.name`. Torque depends only on the `MeterProviderInterface` fledge-apm binds while its metrics are on (`APM_METRICS_ENABLED=true`); without that binding or without `open-telemetry/api` nothing is built. Workers call fledge-apm's `Metrics::markLongRunning('torque')` from inside their event loop and export on fledge-apm's timer. The master marks itself from outside the event loop and exports from its maintenance tick through fledge-apm's `Metrics::collectDue()`: synchronously, at most once per interval, bounded by the OTLP timeouts and discounted by the stall watchdog. With a fledge-apm that lacks `collectDue()` the master's instruments export only at shutdown. Across a fleet, average `torque.worker.slots.usage` (or divide summed active by summed limit) rather than summing it. `open-telemetry/api` and `webpatser/fledge-apm` are in `suggest`; `open-telemetry/api` and `open-telemetry/sdk` are dev dependencies for the tests.

### Changed
- Dead-letter trimming, the consumer sweep, the redelivery prune and long-wait alerts run once per cluster, on the master holding the leader lease, instead of once per host.
- A drain pause is a per-master key (`{prefix}drain:{masterId}`) instead of `drain:<pid>` in the shared `{prefix}paused`; the legacy value is still honoured during a rolling deploy.
- The per-host metrics row is keyed by the node name, which equals the hostname until a node name is set. Renaming a node starts a new history row.
- Workers apply the node block's `max_jobs_per_worker`, `max_worker_lifetime` and `memory_limit`.

### Fixed
- A worker of another host with the same PID was counted as a master's own (for example in containers). It skewed autoscaling, the fleet-idle check, readiness and the aggregate metrics; workers are now matched by master id.
- A drain pause was one shared key. A master starting on one host could delete a live drain of another, a worker on another host could obey a drain that was not its master's, two reloads at once lost a pause, and a reload during a deliberate `torque:pause` replaced the pause with an expiring one. A drain now has its own key per master and never overwrites the global pause.
- Long-wait alerts fired once per host for the same episode.

## [2.4.0] - 2026-11-22

### Breaking Changes
- PHP requirement raised to `^8.6`; PHP 8.5 is no longer supported.
- The event loop is `webpatser/fledge-loop` (`Fledge\Loop`) instead of `revolt/event-loop` (`Revolt\EventLoop`), which Torque no longer requires and which cannot be installed next to it. Code of your own that calls `Revolt\EventLoop` (job classes, listeners, service providers) has to move to `Fledge\Loop`: same static methods, no alias layer. Drain queues whose serialized payloads reference Revolt classes before deploying.
- Requires `webpatser/fledge-fiber` `^13.43.0.3`, the first release on fledge-loop.

### Added
- `event_loop` config key (`FLEDGE_EVENT_LOOP`): `auto` (default: `poll`, PHP 8.6 `Io\Poll` on kqueue or epoll, where available, otherwise `select`), `poll` or `select` (the rollback). `torque:start` installs it for the master and refuses a value the workers could not start on, instead of leaving a fleet that dies and respawns; every worker installs it during its own setup. Both log `Event loop: <driver>`.
- An integration test that runs a real fleet through `torque:start` and `torque:worker` on each driver: two workers process jobs, a SIGTERM to the master drains them gracefully within the drain grace, and no process is left behind.
- `FLEDGE_EVENT_LOOP` in the process environment takes precedence over `torque.event_loop`: the environment variable, when set in the process environment, takes precedence over the cached configuration. After `config:cache`, the documented rollback (`FLEDGE_EVENT_LOOP=select`) works without a config rebuild. The master, every worker and the long-wait alert steps follow the same rule, and `torque:start` and each worker log which setting decided (`Event loop: select (from FLEDGE_EVENT_LOOP from the process environment)`).
- Respawn backoff for workers that die young. A worker that ends within 10 seconds of its spawn, other than by an orderly stop (status 0, or 12 for the memory limit) or a kill of the stall watchdog, is replaced after 1 second, doubling per such death up to 30 seconds, logged once per step; the backoff ends once a worker spawned since then has run 10 seconds. After three in a row the master logs an error naming the last exit status and its usual cause (a failed exec, a setting refused at boot, an exception while booting). The master keeps supervising, as it does after failed forks. A fleet whose PHP binary went away after an upgrade, or whose `.env` gained an unusable `FLEDGE_EVENT_LOOP`, used to fork and lose a worker ten times a second, forever.

### Changed
- Upgrade path versus non-release installs: a Composer path repository (which reports whatever version it guessed or was given, often `1.0.0`), Torque as the root package, a branch and `1.0.0+no-version-set` now count as a dev install. A dev install runs the upgrade steps, records nothing in `{prefix}version` and says so once per start; it used to store its version, so a path install recorded `1.0.0` and every later start refused with "last upgraded by 1.0.0, below 1.4.0". The gate for a stored release below 1.4.0 is unchanged. A key that already holds such a `1.0.0` keeps refusing until it is set to a real release (`SET {prefix}version 1.4.0`, as the refusal says).
- The long-wait alert steps, which run in forks of the alert process, start on a fresh event loop of their own (`Fledge\Loop::afterFork()`), so a listener or notification channel that awaits (a Fledge Redis, cache or HTTP client) works there instead of running into the parent's loop.
- `clamp()` and first-class callables in a few places where they are equivalent (respawn backoff, the stall watchdog's clock-jump threshold, the slot retry backoff, the dashboard gauge, `Narrow::string(...)` in `array_map`).
- CI runs on PHP 8.6 with assertions enabled (`zend.assertions=1`, `assert.exception=1`), once per loop driver (`poll`, `select`); `composer test` enables them too.
- Dev dependency `pestphp/pest` raised to `^5.0` (Pest 4 does not install on PHP 8.6).

### Fixed
- A worker or long-wait alert child whose `pcntl_exec()` failed went on as a copy of the master. In a Laravel app the exec warning became an `ErrorException` (the framework's error handler), which unwound the copy through the master's own code: its `finally` blocks removed the master's PID file, the console rendered the error, and the copy exited with status 0, which the master took for an orderly stop and replaced at once, about 18 forks a second with a binary gone after a PHP upgrade. Without such a handler the worker child ended with `exit(1)`, which ran the master's shutdown functions and destructors a second time (log flushers and reporters again; destructors closing or writing on connections shared with the master). Both children now mute the warning, write `[Torque] Worker exec of <binary> failed: <reason>` (or `Long-wait alert exec ...`) to stderr and end with SIGKILL.
- A worker that cannot use `FLEDGE_EVENT_LOOP` (or `torque.event_loop`) while the fleet runs, for example after an edit of `.env`, exits with status 78 and one `[torque:worker] FATAL` line on the stderr it shares with the master, naming the variable, its value and the accepted values (`auto`, `poll`, `select`), instead of an uncaught exception; the master's fast-death error names the status as a setting refused at boot.
- Long-wait alert steps: `Loop::afterFork()` now runs first in the fork, before the fork closes its end of the socket pair, and the fork forgets the Redis, database and cache connections the parent process had already opened (for example during the application's boot) without closing them, so a step builds its own. A Fledge Redis connection inherited that way had lost its loop callbacks with the fresh loop, so a listener or channel using it hung until the step was killed; `purge()` is not used, as it sends QUIT or COM_QUIT on the socket the parent still uses.
- The takeover readiness signal (a worker's metrics hash, which `torque:reload` waits for before it stops the old fleet) is only written from inside the worker's event loop, after the tick that installs its SIGTERM handler; this was already so and is now documented at both places and covered by an integration test that sends SIGTERM to a worker the moment it shows up as ready and expects a graceful exit.
- `JobLimitsTest` "dead-letters a real release() loop once its limit has passed" failed about once in 20 runs: the release deadline and the worker lifetime both count whole seconds, so a 1 second limit and a 3 second lifetime could end on the same second, and the worker then stopped before the pickup that dead-letters the job. Torque was right in that case: the job stays in the stream (not claimed, not delayed) and the next worker fails it without running it. The test now runs the worker until that failure (`stop_on_failure` in the fixture), with the lifetime only as a backstop.
- `StreamQueueSerializerTest`: the igbinary header sniff test expects a valid payload only when ext-igbinary is loaded; without it the blob is a serializer mismatch (quarantined, recoverable), which `StreamQueue::isValidPayload()` already did correctly and a new test pins.

### Notes
- Workers are started with `pcntl_fork()` followed at once by `pcntl_exec()` of `artisan torque:worker`, from the master's `{main}`, so a worker inherits no loop state and uses `Fledge\Loop::install()`, never `afterFork()`.
- Fledge's async layer started as a port of amphp and its event loop as a port of Revolt, both MIT licensed; Fledge goes its own way and does not track either project. The README says so where it lists the dependencies.

## [2.3.2] - 2026-11-19

### Fixed
- Dead-letter retry: a job that declares its retry window with `#[RetryFor]` (illuminate/queue 13.43) and has no `retryUntil()` method gets a `retryUntil` counted from the retry, as stock `queue:retry` does, instead of keeping the stale deadline it failed with and expiring on its first attempt. On illuminate/queue below 13.43 nothing changes.

### Parity
- Reviewed Horizon v5.52.0 and the unreleased 5.x branch through 2026-11-19; nothing to port (#1848 dependency floors and the ClearCommand guard in Horizon-only code, #1850 asset build). Framework v13.43.0: RetryFor reaches the worker through the payload via StreamQueue's parent createPayloadArray, the dead letter retry now refreshes it; WorkCommand output change and releaseUsingBackoff() need nothing.

## [2.3.1] - 2026-11-18

### Changed
- `torque:flush` warns with the number of claimed (in-flight) stream entries it removed: those jobs still finish, but a worker that dies while running one leaves nothing to reclaim. `--force` is unchanged.

## [2.3.0] - 2026-11-18

### Changed
- `torque:prune --deep` without `--consumer-idle` now uses the same 3600 seconds as the routine pass (it was 0, which deleted every consumer without pending work).
- `torque:prune --dead-letter-max` defaults to the configured `dead_letter.max_entries` (it was a fixed 100000).
- `torque:prune --consumer-idle` rejects values that are not whole numbers of seconds, 0 or more.
- `torque:flush` no longer sweeps every `job:*` key; orphaned keys are left to their TTL and `torque:prune --deep`.
- `torque:status` shows a `Respawns owed` line when any master owes worker forks.
- With `workers` below `autoscale.min_workers` the fleet now grows to `min_workers` (when autoscale is enabled).
- A message handed back to the stream gets a new id at the tail and loses its place in order.
- **Fleet metrics are published per host.** Each master writes `{prefix}metrics:live:{host}` (30 second TTL) and the `{prefix}metrics:live` index instead of the shared `{prefix}metrics` hash, and records `avg_latency_ms`, `concurrent`, `memory_mb` and `worker_memory_peak_mb` gauges under `{bucket}:{host}:{metric}`. The dashboard overview and `torque:status` combine the hosts at read time and fall back to the old layout when no host has published in the new one. A new `{prefix}metrics:hosts:first` index records each host's first sighting, so the gauge read asks a host only for the buckets it was live in and its cost follows the hosts live in the range, not every host the index still lists. Tooling that reads these keys directly must follow; see `UPGRADE.md`.
- `MetricsPublisher::publishAggregate()`, `publishAggregatedMetrics()` and `recordGauges()` take an optional host; new static `readAggregate()`, `combineAggregates()` and `localHost()`, and `fieldsRequested()`, the hash fields an instance has read in range reads.
- Pruning of the shared rollup and gauge hashes is claimed per key and bucket with `SET NX`, so one master prunes each bucket instead of every master, and walks the hash with `HSCAN` instead of `HKEYS`.
- Workers register in the sorted set `{prefix}metrics:workers` and readers use it instead of scanning the keyspace; a publish is two round trips (one script writes the worker hash with its TTL, one adds the worker to the index). While masters on the previous release are still running (the old shared `{prefix}metrics` hash exists) readers also scan, so workers of both releases are listed; the scan stops by itself 30 seconds after the last old master stopped writing that hash.
- The jobs screen reads all job classes of a range in one pipelined batch and only the fields inside the selected window (new `MetricsPublisher::jobSeriesMulti()`).
- The dead-letter count reads only the shorter side of the time window, in growing pages (50 entries, doubling to 500), and takes the total from `XLEN`; the count is unchanged.
- Recording a job event is one round trip: on a single node one script writes the event and both dashboard indexes (`jobs:recent`, `jobs:active`) together; in cluster mode the one-key script and the index commands are pipelined. A job's lifecycle costs three round trips where it cost nine. The script is sent by its SHA (`EVALSHA`, with an `EVAL` fallback on `NOSCRIPT`).
- If the three-key script is rejected with CROSSSLOT (a Redis Cluster reached without the cluster flag), the event is recorded through the cluster path, later events use it directly, and one warning asks for `redis.cluster` (`TORQUE_CLUSTER=true`).

### Fixed
- Master: a failed fork while respawning or scaling up no longer ends the master. It is logged and retried from the monitor tick with a backoff that starts at 1 second and doubles up to 30 seconds, and owed respawns keep the loop alive. The monitor loop survives Redis errors in the autoscale pass (logged at most every 5 minutes while it lasts) and always removes its PID file on exit.
- Master: its Redis clients for metrics, the depth probe, the long-wait check and its own reads use `redis.read_timeout_seconds` instead of waiting forever; after a timeout the client is rebuilt on the next tick.
- Autoscaler: workers being scaled down no longer count toward the fleet; a fleet below `min_workers` is grown to it; a scale-down cancels an owed respawn before it stops a live worker; no scale-up while the fleet is paused with `torque:pause`.
- Worker: a prefetched message is only handed to a read for its own queue, so pause, max concurrency, the circuit breaker and `popUsing` filters hold for buffered messages. A buffered message of a paused queue (or any message while the worker is paused) is handed back to the stream, as is one held longer than the lesser of 5 seconds and a quarter of the queue's `retry_after`; one held for half of `retry_after` or more is checked for ownership in one Lua step before it runs, and dropped when another consumer holds it.
- `torque:prune`: consumer deletes are atomic (the pending list is checked again in the same Lua step), so a job taken between the check and the delete is not lost.
- `torque:flush`: only the selected queues' keys and the job keys of their unclaimed and delayed jobs are removed (claimed and dead-lettered jobs keep theirs); the command works in pages of 500 with batched deletes; an empty or invalid `--queues` value stops the command with an error.
- Dashboard: the inspector's Retry finds the dead-letter entry by job uuid and shows an error when a retry fails; the dead-letter screen reports failed retries and purges, including how many of a bulk action succeeded.
- Metrics: host name normalisation is idempotent; the workers screen groups a host under its normalised name.
- On a multi-host fleet the overview showed per-host means as fleet figures: busy slots, memory, workers, slots, throughput and job counts from whichever master published last, and gauge sparklines averaged across hosts. They are now summed across live hosts; the largest worker memory is the largest anywhere, latency is weighted by jobs, and queue depth is no longer averaged in with them. Single-host installs show the same numbers as before.
- `TorqueJob` no longer fatals on load: the typed `$connection` property clashed with `Queueable`. The `torque` connection now comes from a `#[Connection]` class attribute, so subclasses declare their own constructor without calling `parent::__construct()`; an explicit `onConnection()` still wins.
- Workers forked by the master start with an empty signal mask and default handlers, so respawned and scaled-up workers react to SIGTERM, SIGINT and SIGUSR2 again.
- `torque:stop` verifies that the PID in the PID file is a Torque master before every signal. A live non-master PID, a symlinked PID file or an unreadable process is reported and left alone, and the PID file is only removed when it still holds the stopped PID.
- `torque:stop` on a stale PID file whose number now belongs to a live non-master process warns, keeps the file, sweeps orphaned workers and exits 0 instead of 1, like `horizon:terminate` when nothing runs. A symlinked PID file or an unreadable process still exits 1.

## [2.2.1] - 2026-11-11

### Parity
- Reviewed Horizon v5.51.0 and the unreleased 5.x branch through 2026-11-11; nothing to port (security policy, dashboard asset and dependency floor bumps). Framework v13.42.0 BeanstalkdJob change is docblock only.

## [2.2.0] - 2026-11-09

Two boot warnings can now be silenced where an app knows better.

### Added
- **`shared_scoped_bindings`** (`TORQUE_SHARED_SCOPED_BINDINGS`, comma-separated, default empty) lists scoped bindings that are safe to share between concurrent slots. They are left out of the boot WARN about shared scoped bindings; sharing and resets are unchanged. A published config without the key behaves as before.
- **Per-stream `warn_strict_attempts`** (default true). `false` silences the `strict_attempts` WARN about a low `max_retries` on a stream whose jobs all declare their own `$tries`.

### Fixed
- The `strict_attempts` boot WARN said `max_retries is 1` for any value of 1 or lower; it now prints the configured value.

## [2.1.0] - 2026-11-08

Supervisor configs now survive Deployer releases, and a low `max_retries` under `strict_attempts` is flagged at boot.

### Added
- **`torque:supervisor --php`** sets the PHP binary written into `command=` (default `PHP_BINARY`, falling back to `php`).
- **`torque:supervisor --app-path`** overrides the application root used for the artisan and log paths. Without it, a Deployer layout (`releases/N` next to a `current` symlink that resolves to the same release) uses `current`.
- **`torque:supervisor --stdout`** prints the config instead of writing a file, so it can be piped: `php artisan torque:supervisor --stdout | sudo tee /etc/supervisor/conf.d/torque.conf`.
- **Boot WARN** when `strict_attempts` is on and a stream's `max_retries` is 1 or lower, since a worker death then dead-letters the job without a re-run.

### Fixed
- The generated Supervisor config wrote the Deployer release path (`releases/N`) instead of `current`, and a bare `php`. Both went stale or pointed at the wrong binary after a deploy.
- The log path now follows the resolved app root only when storage lives inside the app.
- A relative `--app-path` is rejected, as are `%` in `--php` and `--app-path` values (Supervisor expands it) and quotes or control characters.

### Changed
- `drain_grace_seconds` docs (config and README) are scoped to takeover restarts; `--drain` restarts are unaffected.
- `strict_attempts` docs note the `max_retries` 1 case.
- The `--path` help text mentions `--stdout`.
- PHPStan now runs at level 10 on `src/` (no baseline). Redis replies and other untyped values are narrowed through a new internal `Webpatser\Torque\Support\Narrow` helper that matches PHP's cast semantics, so malformed replies read as empty instead of throwing.

## [2.0.0] - 2026-11-06

Safer defaults, a time limit on `release()` loops, a derived drain window, six renamed config keys and a dashboard that is off until you enable it. Upgrading from before 1.4.0 is refused at start; `UPGRADE.md` has the path, the new config keys and the per-app notes.

### Changed
- **`strict_attempts` is on by default.** A job is checked against its tries and `retryUntil` before it runs, and a delivery after the first counts against the limit.
- **Timeouts are on by default** (`timeouts.enabled`). Only jobs that declare a `$timeout` are limited; no stream timeout is added. Audit `$timeout` values that were ignored until now.
- **`memory_limit` defaults to 512.** A boot WARN fires when PHP's ini `memory_limit` is below it.
- **`loop_stall_kill_seconds` defaults to a derived value:** `max(300, longest retry_after)`, 300 at package defaults. `0` is off.
- **Self-releases no longer use up tries.** `RateLimited`, `WithoutOverlapping`, `ThrottlesExceptions` and your own `release()` count against the new `release_limit_seconds` instead. Worker-issued retries still count as tries.
- **`drain_grace_seconds` is derived:** `min(300, longest stream timeout or retry_after)`, 60 at package defaults. An explicit value wins and a worker WARNs when it is below the derived one. Regenerate Supervisor configs: `stopwaitsecs` follows the worst case (85 at defaults).
- **`cache:clear` no longer drains the fleet.** A cache baseline going from set to empty is adopted with one log line. `queue:restart` still drains.
- **Renamed config keys** (the old keys and env vars still work for one version and WARN at master boot; Torque 3.0 makes them a boot failure): `coroutines_per_worker` to `slots_per_worker` (`TORQUE_SLOTS_PER_WORKER`), `block_for` to `poll_interval_ms` (`TORQUE_POLL_INTERVAL_MS`), `redis.read_timeout` to `redis.read_timeout_seconds`, `takeover_ready_timeout` to `takeover_ready_timeout_seconds`, `job_streams` to `job_events`, `job_limits` to `honour_job_limits` (`TORQUE_HONOUR_JOB_LIMITS`). The connection's `block_for` is unchanged.
- **The dashboard is off by default.** Set `TORQUE_DASHBOARD=true` or `dashboard.enabled`.
- **`StreamQueue`, `StreamJob` and `WorkerProcess` are `@internal`.** The public API is listed in `UPGRADE.md`.
- **A stored version below 1.4.0 refuses to start**, with a message naming the path. `SET {prefix}version 1.4.0` is the documented escape hatch.

### Added
- **`release_limit_seconds`** (`TORQUE_RELEASE_LIMIT`, default 86400, per-stream override, `0` is off). Past it a job dead-letters with reason `release_limit`. `retryUntil` replaces it and `$tries = 0` opts out.
- **`drain_grace_seconds` derivation, `reload_pause_seconds`** (`TORQUE_RELOAD_PAUSE`, 10), **`timeouts.release_delay_seconds`** (10) and **`timeouts.settle_seconds`** (5), read through one resolver.
- **Stream env vars** for the shipped `default` stream: `TORQUE_QUEUE`, `TORQUE_RETRY_AFTER`, `TORQUE_MAX_RETRIES`, `TORQUE_BACKOFF`, `TORQUE_STREAM_TIMEOUT`.
- **Boot WARNs** for ini `memory_limit` below the setting, an effective grace below the derived one, and renamed keys in use.

### Removed
- **The 0.16.0 and 1.0.0 upgrade steps and `LEGACY_BUCKETS_SUFFIX`.** Delete an old `{prefix}metrics:buckets` by hand with `DEL`.
- **The `{host}-{pid}` worker id form.** Only canonical ids parse with a pid.
- **The legacy Slack message.** Slack alerts need `laravel/slack-notification-channel` 3.6 or newer, enforced by a composer conflict.

### Fixed
- **A job that keeps releasing no longer loops forever.** Always-throttled jobs (`ThrottlesExceptions`) dead-letter at the release limit.

See `UPGRADE.md` for the steps from 1.4.x.

## [1.4.1] - 2026-11-05

### Added
- **`intervals` config (internal, leave it alone in production).** The worker's stop, maintenance, pause, watchdog and delayed-job timer periods, the slots' wait while paused, and the drain and `torque:reload` slack can now be lowered so the test suite does not wait out real timers. The defaults are today's values, so nothing changes without the key. Worker periods are floored at 0.05 seconds.

### Fixed
- **A long-wait alert step that threw an exception with the message `ok` counted as success.** The fork now reports its outcome in a frame the message cannot imitate.
- **A raised `intervals.drain_slack_seconds` did not reach `stopwaitsecs`.** The file `torque:supervisor` generates now uses the configured value.

### Removed
- **`AttemptDeferredCallbacks::beginAttempt()` and `endAttempt()`.** Delegates to `AttemptScope` that only a test still called. The class is internal and undocumented, not public API; the methods were public in earlier releases, so code calling them directly should move to `AttemptScope::begin()` and `end()`.

## [1.4.0] - 2026-11-05

Security fix for the dashboard, plus long-wait alerts, a Batches page, job tags and silenced jobs. Read Security first; `UPGRADE.md` has the new config keys and the job stream changes.

### Security
- **The dashboard's `viewTorque` gate was checked on page load but not on Livewire update requests.** A signed-in user holding a valid page snapshot, such as an admin whose access was revoked, could keep calling dashboard actions on the affected versions, including `Dead` retry and purge. Confirmed in git: the Livewire dashboard components first shipped in v0.12.0, and no release from v0.12.0 through v1.3.0 checks the gate on updates. Upgrade to 1.4.0.
- **Fixed:** the check now runs on every mount and every update, before any property update or action, and fails closed. A host page that embeds a `torque.*` component gets a 403 on mount when the user fails the gate.

### Added
- **Long-wait alerts.** Set `waits` per queue in seconds (off by default, `['emails' => 60]`). The master checks every 30 seconds, only the listed queues, and compares the age of the oldest waiting job. A queue over its threshold dispatches `LongWaitDetected` and sends notifications once per episode. It alerts again after 15 minutes while still over, after 5 minutes if the alert failed, or after it recovered. Route notifications from a service provider with `Torque::routeMailNotificationsTo()` and `Torque::routeSlackNotificationsTo()`.
- **Slack alerts** need `laravel/slack-notification-channel` (listed under `suggest`). A webhook URL route gets the legacy Slack message, any other route gets Block Kit. Without the package the Slack step is skipped with a log line.
- **Batches page** in the dashboard (`torque.batches`): read-only list with a detail panel. It needs `php artisan make:queue-batches-table`. The detail panel shows at most 100 failed job ids.
- **Job tags.** Tags are computed at dispatch on the real job object and stored in the payload. A `tags()` method wins and runs in the dispatching process, so it can run queries there. Without it, public properties holding an Eloquent model or a collection of models become `Model:key` tags; protected properties, arrays and nested objects do not. At most 50 tags of 191 characters. `ShouldBeEncrypted` jobs have no tags. Jobs queued before the upgrade have none until they drain. The live feed has an exact-match tag filter over its latest 100 jobs.
- **`Silenced`** contract, plus `silenced` (job classes) and `silenced_tags` config. A silenced job's success is omitted from the job records: it shows as queued or running until it finishes, then vanishes from the feed. Failures are always recorded. Metrics and `JobProcessed` are unaffected, and `silenced_tags` cannot match encrypted jobs.

### Changed
- **Long-wait alerts run in a short-lived child process** that boots the app fresh, so the master never waits on a listener or a mail server. Register `LongWaitDetected` listeners and notification routes in a service provider. One alert can take up to 60 seconds, shared across its steps (event, mail, Slack); a step that hangs is killed. A throwing listener can run again for the same episode. Failures appear in the master's output and the app log. Each host's master alerts on its own, and a master restart may re-fire once for an ongoing episode.

### Behaviour changes
- **Job stream history is stricter.** A self-release no longer records `completed`. A job failed with `fail()` no longer records `completed` after `failed`. A permanently failed job's status is `failed` rather than `exception`, and a second exception thrown after `fail()` is not written to the stream.
- **A job waiting longer than `job_streams.ttl` loses its `queued` event**, since the queued event now carries the stream's TTL until a worker starts the job.
- **`job_streams.enabled = false` also skips the tag inspection.**
- **A query error in `tags()` inside a database transaction now propagates to the dispatcher**, because on Postgres it has aborted the transaction and swallowing it would turn the `COMMIT` into a silent `ROLLBACK`. Any other `tags()` failure still warns and dispatches without tags.
- **A silenced job that succeeds drops its whole record**, including events of earlier failed attempts.

### Parity
- Horizon feature gaps recorded in the 1.2.0 review (long-wait alerts, batches list, tags, silenced jobs) are now covered, each built from documented behaviour.
- No new Horizon release was reviewed for this entry.

## [1.3.0] - 2026-11-04

Job timeouts, redelivery counting and a blocked-loop watchdog, all opt-in. Two changes apply without opting in: entries a stopping worker never started return to the stream, and `Queue::popUsing()` works. `UPGRADE.md` has the new keys and what 2.0 will flip.

### Added
- **Job timeouts** (`timeouts.enabled`, `TORQUE_TIMEOUTS`, off by default). A job gets `$job->timeout() ?? streams.<name>.timeout`; `0` is no limit. At expiry the job gets `interrupted()`, then fails if `$failOnTimeout` is set or its attempts are up, and is otherwise released with a delay of at least `drain_grace_seconds`. `JobTimedOut` and `JobExceptionOccurred` are dispatched.
- **A timeout rotates the whole worker** (exit 1). Other slots get `drain_grace_seconds`; survivors are redelivered, so duplicates happen. Keep concurrency low on hang-prone streams and timeouts below `retry_after` (boot WARN).
- **`loop_stall_kill_seconds`** (`TORQUE_LOOP_STALL_KILL`, off at 0): the master SIGKILLs a worker whose local heartbeat file in `storage/framework/torque-heartbeats` is older than the limit. No Redis is involved. A worker with no heartbeat yet is never killed.
- **Redelivery counting under `strict_attempts`**: steals, pending re-reads, failed releases, survivors abandoned by a drain, rotation or timeout, and entries lost with a crashed worker count against `$tries` or `max_retries`. A job over the limit goes to the dead-letter stream with reason `redelivery_limit`. A job with `retryUntil` is limited only by its deadline.
- **`Queue::popUsing('torque', ...)`** is honoured; the callback receives the comma-joined eligible queues.

### Changed
- **Entries a stopping worker never started return to the stream**, in every mode: prefetched entries and ones a `popUsing` callback held back. They move to the tail, so order changes, and they are not charged as redeliveries.
- **The timer spans `handle()` only.** Stock's alarm also covers the `JobProcessing` and `JobProcessed` listeners; Torque's does not. `interrupted()` and timeout listeners share `min(drain_grace_seconds / 2, 5)` seconds.
- **A timeout with other jobs in flight skips stock's rollback** of the failed-jobs and batch connections, so it cannot destroy the other slots' transactions. A timeout on the only job in flight keeps the stock rollback.
- **The master opens new Redis connections each housekeeping tick**, so an idle dropped connection cannot freeze it. A pending re-read gives up after `redis.read_timeout`, or 30 seconds when none is set, with a WARN.

### Fixed
- **A worker leaving the consumer group could drop a delivery that landed while it was leaving**, permanently losing that job. `releaseConsumer` now checks and deletes atomically. This affects every version before 1.3.0.
- **Entries a worker hands back at drain are never also run by that worker.** Entries from a failing stream no longer stop the other streams' handback.
- **At `drain_grace_seconds` 0 a timed-out attempt still settles**, as the grace is floored at 1 second while it does.

### Behaviour changes
- **New WARN lines.** A timeout with other jobs in flight and an open transaction on the failed-jobs connection warns that the `failed_jobs` row may be lost unless that transaction commits. A stream's failed handback and a read that never ended each log a WARN too.
- **Only a job suspended on the event loop can time out.** Blocking code needs the watchdog. An abandoned job's code may run briefly until the worker exits.
- **Shared transactions are a documented risk.** If a job hangs in a transaction while another runs, the other nests in it and is rolled back silently at exit; see the Concurrency contract.
- **A job running past `retry_after` on a live worker is charged when stolen**, under `strict_attempts`.
- **A killed or SIGSTOPped worker is hit by the watchdog**, and a job that always blocks loops forever without `strict_attempts`.

### Parity
- Worker event parity against framework v13.40.0: every event the stock `Worker` imports is now dispatched or referenced by Torque. `JobTimedOut` is dispatched when `timeouts.enabled` is on.
- Reviewed Horizon v5.50.1 and the unreleased 5.x branch through 2026-11-04; nothing new since the 1.2.0 review (#1819 and #1817 need no port).

## [1.2.0] - 2026-11-04

Limits declared on jobs now apply, `size()` changes meaning, and workers honour `artisan down`. Read the behaviour changes before deploying; `UPGRADE.md` has the new config keys and what 2.0 will flip.

### Added
- **`torque:forget {id?} {--all} {--queue=} {--force}`** deletes dead-letter entries by stream id (not uuids or `queue:failed` ids), the counterpart of `horizon:forget`. Only `database-uuids` `failed_jobs` rows go with them; `--all` leaves rows with no dead-letter entry. `DeadLetterHandler::forget()` and `forgetAll()` back it.
- **Worker events:** `WorkerStarting`, `WorkerStopping` (after the drain, or at the force exit; `memoryUsage` in MB; a hung listener blocks exit), `WorkerIdle`, `WorkerQueuePaused` and `WorkerQueueResumed`, plus `JobPopping`, `JobPopped`, `JobReleased` and `JobReleasedAfterException`. `JobPopping` fires on every poll, about 25 per second at 50 slots.
- **`memory_limit`** (`TORQUE_MEMORY_LIMIT`, megabytes, default off): a worker at that real memory usage drains and exits with status 12, and the master starts a replacement. The drain waits for running jobs with no grace force exit, as `queue:work --memory` does, so a hung job holds the worker until a signal, `queue:restart`, the lifetime or `max_jobs_per_worker` ends it; the stall watchdog only warns. Timeouts arrive in 1.3.0.
- **`force`** (`TORQUE_FORCE`) to keep processing during `artisan down`.
- **`job_limits` and `strict_attempts`**; see Behaviour changes.
- **Per-attempt isolation** of `Log` context on every channel, `Auth` guards (including `async()` children) and `Cache::memo()`. The README documents what stays shared in a new Concurrency contract section, and workers log a boot WARN at more than one slot naming scoped bindings that stay shared.
- **Dead-letter retry** resets attempts, refreshes `retryUntil`, clears the `maxExceptions` counter, refuses when the job class is gone, and deletes the `failed_jobs` row (`database-uuids` failer only).
- `WorkerOptions` in worker events carries real values: `memory` is 0 when the limit is off, `maxTries` defaults to 3.
- `creationTimeOfOldestPendingJob` means the oldest waiting job; `depths()` and `consumers()` are public; the dashboard has a Consumers column.
- A README "Not planned" list and a Horizon-to-Torque mapping in `UPGRADE.md`.

### Changed
- **`size()` is waiting plus delayed plus reserved and `pendingSize()` is waiting only**, as in the stock Redis queue. `pendingSize()` used to equal `reservedSize()` and `size()` left out delayed jobs. Autoscalers and alerts built on them see new numbers; the dashboard gauges and Overview now show waiting jobs. The `torque:monitor` and `torque:status` columns follow the same meaning, and `size()` after `queue:clear` still counts a running job.

### Behaviour changes
- **Workers honour `artisan down`.** Slots stop polling and claiming; in-flight jobs finish, and jobs wait in the stream. Set `force` to keep the old behaviour.
- **Per-job limits win over the stream's** when `job_limits` is `job` (the default): `retryUntil`, `$tries` (0 is unlimited), `maxExceptions` and `$backoff`. A job that declares nothing behaves as before. `job_limits: stream` is the kill switch. A non-default stream `backoff` now takes effect, exponential retries (`2**attempts`) are capped at 1 hour, also under `job_limits: stream`, and stop 2 seconds short of `retryUntil`. A declared `$backoff` or stream `backoff` stays as set.
- **`strict_attempts` is off by default**, so a job that calls `release()` is never stopped, which keeps `RateLimited` and `WithoutOverlapping` working. Workers log a line at boot saying so.
- **`JobExceptionOccurred` fires after `JobFailed` on the fail path**, as in stock.
- **A throwing listener on the four job events does not change the job's outcome**, unlike stock. `Looping` honours a false return.
- **A self-release followed by a throw does not count against `maxExceptions`**, where stock counts it.
- **A delivery after a worker died never counts as an attempt**, in either `strict_attempts` mode, so only `maxExceptions` limits a job whose worker keeps dying, until 1.3.0.
- **Laravel Cloud:** its queue listeners hold one process-wide job, so exception attribution is unreliable at more than one slot. `Looping` and `WorkerStopping` flush its job context.

### Parity
- Worker event parity against framework v13.40.0: of the events the stock `Worker` imports, `JobTimedOut` is the only one Torque does not dispatch. It needs timeouts first, which arrive in 1.3.0 (opt-in, `timeouts.enabled`). `WorkerStarting`, `WorkerStopping`, `WorkerIdle`, `WorkerQueuePaused`, `WorkerQueueResumed`, `JobPopping`, `JobPopped`, `JobReleased` and `JobReleasedAfterException` are now dispatched (see Added).
- Reviewed Horizon v5.50.1 and the unreleased 5.x branch through 2026-11-04, comparing #1819 (v5.50.0, "Delayed Until" shown as "Pushed" for `DateInterval` delays) and #1817 (v5.49.0, Redis Cluster CI fix) at the level of their descriptions: #1819 is a dashboard front-end bug in how Horizon renders an interval; Torque's dashboard shows delayed counts rather than a per-job "Delayed Until", and `StreamQueue` turns an interval into a timestamp server-side with the framework's `availableAt()`, so there is no behaviour to port. #1817 is CI setup for Horizon's own cluster tests and never applies.

## [1.1.2] - 2026-11-04

Upgrade if you rely on `Context` for tenancy or anything similar: on any install with more than one slot per worker (`coroutines_per_worker` defaults to 50), jobs could read each other's data. Read the behaviour changes below before deploying.

### Fixed
- **`Context` is now kept per attempt.** With more than one slot, concurrent jobs shared one `Context`, so a job could overwrite another's values and a child job dispatched from it could carry another job's tenant. A job starting in one slot also flushed `Context` in every other running slot. Each attempt now gets its own `Context`, including for child fibers started through `async()`.
- **`queue:restart` now stops Torque workers.** It used to have no effect on them.
- **`queue:clear` works.** It trims the stream with `XTRIM`, so the consumer group survives.
- **A slot no longer dies for good when a stream read or a listener throws**, and thrown exceptions reach the exception reporter.
- **`max_concurrency` is no longer exceeded under bursts.** A slot only counted against the cap after claiming a job, so every slot polling at the same time could claim too, and the cap could be passed by a wide margin. Slots now hold their place before reading.
- **A worker no longer steals its own running job** while claiming idle entries.
- **A dead consumer's message behind running entries is now reached.** The steal scan moves past the entries this worker is running instead of stopping at them.
- **Pending entries trimmed from the stream are acknowledged**, so they no longer stay pending forever. One a slot is still running is left for that job to acknowledge.
- **A half-open Redis connection no longer holds a slot.** A read that never got a reply waited until TCP gave up, and on a stream with `max_concurrency` 1 stopped that stream in the worker. Slot reads now give up after `redis.read_timeout` (`TORQUE_REDIS_READ_TIMEOUT`, default 30 seconds) and reconnect.
- **Release-then-throw is handled once.** `StreamQueue::release()` is atomic, so a failed re-add no longer loses the job, and the failed attempt is not counted.
- **Corrupt igbinary entries move to the dead-letter stream** with reason `undecodable` instead of looping.
- **`interrupted()` and `JobInterrupted` see the job's `Context`.**
- **Cluster mode:** per-stream settings (`max_concurrency`, `max_retries`, circuit breaker) were ignored for queues named `{q}`; dead-letter entries written under `{q}` can now be retried; `torque:flush` and `torque:monitor` use the tagged key.

### Behaviour changes
- **More errors reach your error tracker.** Thrown job exceptions, `failed()` callback errors and failer errors are now reported, unless `Worker::$reportJobExceptions` is off. Stream read failures and failing resets are reported even with it off, at most once a minute. Expect higher volume; adjust grouping or alert rules if needed.
- **`queue:restart` in a deploy script now drains workers.** A job still running after `drain_grace_seconds` (default 10) is abandoned and re-run after `retry_after`, where the stock worker waits for it. Raise `drain_grace_seconds` if you run long jobs. As in stock, `cache:clear` or eviction of the restart key also triggers it.
- **The stock reset closure runs when a job starts with nothing else in flight**, so scoped instances and boot-time `Log::shareContext()` are dropped at that point. At one slot that is every job; at more than one it depends on load, so behaviour differs between quiet and busy periods. Workers log a boot WARN at more than one slot naming scoped bindings that stay shared across slots. Resolve such state per job instead of at boot.
- **Fewer re-adds and dead-letters after a throw.** Release-then-throw on the last attempt re-adds the job with no dead-letter entry; fail-then-throw no longer dead-letters at the retry limit; delete-then-throw and a throwing `JobProcessed` listener no longer re-add or dead-letter the job.
- **`queue:clear` counts in-flight entries in its total.** Those jobs still finish.
- **Cluster mode reports `q`, not `{q}`.** `$job->getQueue()`, circuit breaker events, metrics, `failed_jobs` and the dashboard's queues screen use the bare name. A queue configured as `{q}` now matches `queue:pause` on `q`, so re-issue any existing pause on `{q}` as `q`.

## [1.1.1] - 2026-11-04

### Fixed
- **`WorkerProcess` now dispatches `JobAttempted`.** The stock worker fires it for every attempt, but Torque never did, so existing `JobAttempted` listeners and the new `Queue::whenJobRunsLongerThan` (laravel/framework v13.40.0) stayed silent. It now fires once per attempt, after the job was released or failed so listeners see its final state, with the exception (if any) and the handler's run time in milliseconds; the duration is null when the attempt ends before the handler runs, as in the stock worker. A throwing listener is logged to STDERR and reported through the exception handler (unless `Worker::$reportJobExceptions` is off), and does not cost the worker its slot. A corrupt payload discarded before a job object exists fires nothing, and neither does a job abandoned by the worker exiting: a forced exit at the end of the drain window destroys the suspended job, which is not an attempt that ended, and its redelivery fires the event in its own right. The `illuminate/*` floor stays `^13.34`: before v13.39.0 the event simply has no `duration` property.
- **`defer()` callbacks in jobs now run under Torque, per attempt.** They used to sit in the framework's shared collection for the life of the worker and never ran: nothing dispatched `JobAttempted`, and the worker's hard exit skips `CommandFinished`. The framework's listener assumes one job at a time, so with `JobAttempted` dispatched, jobs in concurrent slots would have run, dropped or doubled each other's callbacks. `WorkerProcess` now binds `AttemptDeferredCallbacks`, which keeps every attempt's callbacks apart: `JobAttempted` runs only that attempt's, by the stock rule (the attempt succeeded, or the callback is `always()`). A `defer()` in a child fiber started through `async()` counts for the attempt that started it; code without that link, like a raw `Fiber` or an event loop timer, does not belong to any attempt and its callbacks do not run with one.

### Parity
- Reviewed Horizon v5.50.1 and the unreleased 5.x branch through 2026-11-04: #1842 and #1844 dashboard dependency bumps; nothing to port.
- Reviewed Horizon v5.50.1 and the unreleased 5.x branch through 2026-10-20: the security policy removal in favor of the org-wide default and a follow-redirects dashboard dependency bump; nothing to port.
- Reviewed framework v13.39.0: `JobAttempted` gained a `duration` (ms) property, computed in a `finally` around `fire()`; at that review Torque's `WorkerProcess` did not dispatch `JobAttempted` and already timed `fire()` for `JobProcessed`, so nothing carried (the dispatch, with this `duration`, arrives under Fixed above). The other touched queue files (`Queue.php`, `CallQueuedHandler.php`, `Jobs/Job.php`, `Jobs/FakeJob.php`) were docblock-only.

## [1.1.0] - 2026-10-27

No change to the public API. The behavior differences below are small edge cases; everything else is a Larastan level 8 pass.

### Added
- **Larastan level 8 static analysis.** `larastan/larastan ^3.10` is a dev dependency, `phpstan.neon.dist` configures it, `composer analyse` runs it, and CI has a `Static analysis` step.
- `tests/Feature/RetryCommandTest.php`, a regression test for `queue:retry`, and `phpunit.xml.dist` pins `CACHE_STORE=array`.

### Changed
- `MysqlPool::query()` with parameters now runs them as a one-off prepared statement through the inner pool's `execute()`; the inner `query()` bound nothing. Without parameters it is still a plain query.
- `JobStreamRecorder` records the `started` event's queue as `default` when `getQueue()` returns an empty string, not only when it returns `null`, and `extractUuid()` returns `null` for a non-object job instead of calling `method_exists()` on it.
- `TorqueServiceProvider` casts the stream names it hands the dead-letter handler's retry whitelist to strings, so numeric stream names match its strict comparison.
- `StreamQueue` throws a `RuntimeException` when `igbinary_serialize()` fails to encode or transcode a payload, instead of passing `false` on.
- `ConnectionPool`, `HttpPool` and `MysqlPool` validate their size in the constructor and throw the same `ValueError` / `Error` the underlying semaphore or pool threw before.
- `MasterProcess` skips autoscaling when the scaler or metrics publisher is not set, and treats a failed `getmypid()` as not stale in the drain pause check.
- `torque:stop` and `torque:reload` poll the old master through the new `ProcessInspector::isAlive()` (`posix_kill($pid, 0)`).
- Type-only: PHPDoc array shapes, return types on the dashboard Livewire `render()` methods and `Dead::retry()`, redundant null and `array_values()` checks dropped, and the worker's shared pause state built in a `newPauseState()` helper.

## [1.0.0] - 2026-10-24

First stable release. From here on Torque follows semantic versioning strictly: breaking changes wait for 2.0. See UPGRADE.md for the 0.18 to 1.0 notes.

### Added
- **`1.0.0` data upgrade step.** On the first `torque:start` after the deploy, `UpgradeRunner` deletes the pre-rollup `{prefix}metrics:buckets` hash once (only under the configured prefix) and logs it as `legacy keys`. A second start at the same version does not run it again, and an already missing key reports 0.

### Removed
- **The on-the-fly `metrics:buckets` migration.** `MetricsPublisher` no longer checks for the 0.15.x hash on its first write or read to move it into the minute tier, and `StreamHousekeeper::deepClean()` no longer deletes it. Installs coming from 0.15.x or older should start any 0.16 to 0.18 release once first to keep the last day of minute history.

### Changed
- `StreamHousekeeper::deepClean()` reports the stale worker hash sweep as `worker_hashes` instead of `legacy_keys`, and `torque:prune --deep` labels it `Stale worker hashes`. The sweep itself is unchanged.

## [0.18.4] - 2026-10-24

### Security
- **Dashboard payloads no longer show secrets stored on the serialized job.** `PayloadSanitizer` only matched `key=value` / `key: value` text, so properties inside the PHP-serialized `data.command` (`s:8:"password";s:7:"hunter2";`) were rendered verbatim to every dashboard user. Serialized commands (including nested `chained` jobs) are now walked property by property: public, protected and private properties with a secret-sounding name show `***`, string leaves get the usual pattern redaction, and every `s:N` length is recomputed so the result is still valid serialized data. Unparseable serialized data is hidden entirely. `Authorization: Basic <base64>` credentials are redacted too (previously only the word `Basic` was), as is a standalone `Basic <base64>` that decodes to `user:pass`.
- **Exception messages, traces and job events are redacted in the dashboard.** The dead-letter screen, the inspector (exception tab and timeline) and the legacy job inspector's Livewire snapshot rendered exception messages and traces without passing them through `PayloadSanitizer`.

### Fixed
- **igbinary payloads are only decoded when `torque.serializer` is `igbinary`.** `StreamQueue::decodePayload()` used to hand any stream entry that began with the igbinary header to `igbinary_unserialize()`, whatever the configured serializer. It now requires `serializer === 'igbinary'` and an array type tag after the header, and `isValidPayload()` sniffs the header (and validates JSON with `json_validate()`) instead of fully decoding. Both take an optional `$serializer` argument that defaults to `torque.serializer`. Behaviour change: on a JSON-configured install, leftover igbinary entries from a previous `TORQUE_SERIALIZER=igbinary` run are never unserialized; the worker moves them, undecoded, to the dead-letter stream with reason `serializer_mismatch` instead of running them.
- **The master PID temp file can no longer be redirected through a symlink.** `writePidFile()` wrote `storage/torque.pid.<pid>.tmp` with `file_put_contents()`, which follows symlinks, so a local user who could write to `storage/` could plant a link there and have the master truncate another file (`.env`, say). The temp file is now created with `fopen('x')` (`O_CREAT|O_EXCL`, group-writable via umask instead of a `chmod()`), a stale or planted temp path is unlinked first, and the master lock file path is refused when it is a symlink.
- **Queue enumeration no longer uses `KEYS`.** `StreamQueue::allQueueNames()`, behind `allPendingJobs()`, `allReservedJobs()` and `allDelayedJobs()` and so every dashboard load, ran `KEYS {prefix}*`, which blocks Redis for the whole sweep on a large keyspace. It now walks the prefix with incremental `SCAN ... COUNT 500` (glob characters in the prefix are escaped).

## [0.18.3] - 2026-10-24

### Fixed
- **`afterCommit` jobs dispatched inside a database transaction no longer throw a `TypeError`.** `StreamQueue::push()` and `later()` returned `enqueueUsing()`'s result under a `string` return type, but the framework's `Queue::enqueueUsing()` returns null when a job that dispatches after commit (`->afterCommit()`, `$afterCommit = true` or the connection's `after_commit` option) is deferred to the open transaction. Any such dispatch inside `DB::transaction()` failed with `Return value must be of type string, null returned`. Both methods are now typed `?string`: they return the message id or payload UUID as before for a regular job, and null for an after-commit job, whose id the framework's transactions manager discards; such a job is enqueued on commit (or at once when no transaction is open) and dropped on rollback, as with Laravel's own drivers.

## [0.18.2] - 2026-10-22

### Changed
- Raised the `webpatser/fledge-fiber` constraint floor to `^13.38`.

### Parity
- Reviewed the unreleased Horizon 5.x branch through 2026-10-20: nothing to port.

## [0.18.1] - 2026-10-21

### Fixed
- **`queue:retry` and job batches no longer crash on PHP 8.5.** `StreamQueue::push()`, `pushRaw()` and `later()` implement the framework's `Queue` contract, whose callers routinely ignore the returned id (`RetryCommand::retryJob()`, the inherited `Queue::bulk()` behind `Bus::batch()`, packages and app code calling `Queue::connection('torque')->push(...)`). The `#[\NoDiscard]` attribute on them turned each such call into a warning that Laravel's error handler raises as an `ErrorException`, so `php artisan queue:retry all` failed on a Torque connection. The attribute is removed from the three contract methods; the returned message id and payload UUID are unchanged.

### Parity
- Reviewed the unreleased Horizon 5.x branch through 2026-10-01: the moment and axios dashboard-asset bumps only, nothing to port.
- Reviewed Horizon v5.50.1 and the unreleased 5.x branch through 2026-10-13: dashboard asset and CI bumps, a chokidar 5 file-watcher fix (Torque has no watcher), and changelog commits; nothing to port.

## [0.18.0] - 2026-09-30

### Added
- **Laravel 13.34 `JobProcessed::$duration`.** `WorkerProcess` times the handler (`$job->fire()` only, not event dispatch or the stream acknowledgement) per slot and passes the run time in milliseconds, rounded to two decimals, to `JobProcessed`, so listeners written for the stock worker get the same value on Torque.
- **Laravel 13.34 `#[CountCrashesAsExceptions]`.** For a job carrying the flag and a `maxExceptions` limit, a processing marker (`job-processing:<uuid>` in the default cache store) is set before the handler runs and removed when the attempt ends, whether it completed, released or failed. Finding the marker on pickup means the previous worker died mid-job and the message came back through the PEL; that counts as one exception, and once `maxExceptions` is reached the job fails permanently with `MaxAttemptsExceededException` (dead letter, `failed()` callback, `JobFailed`) instead of taking down the next worker too, whatever `max_retries` the stream allows. Fitted to the coroutine-slot model: the marker stores the attempt number, so a job released with no delay and picked up by another slot before the releasing slot has cleaned up is not mistaken for a crash, and a late cleanup never clears a newer attempt's marker. A forced drain exit abandons its in-flight jobs on purpose, the way the stock worker's timeout kill does, and clears their markers so the redelivery is not counted. Thrown exceptions keep following the stream's `max_retries` as before. A cache outage skips the check rather than blocking the job. Unlike the stock worker, crashes have their own counter: thrown exceptions keep following the stream's `max_retries` and are not added to it. Known limitation: a job still running past the stream's `retry_after` can be stolen through XAUTOCLAIM by another worker; the steal reuses the attempt number, finds the live attempt's marker and counts it as a crash (the stock worker has the same exposure through `retry_after`). Set `retry_after` longer than the longest job on the stream.

### Fixed
- **A pending re-read no longer hands a running job to a second slot.** Every slot in a worker shares one consumer name, so reading this consumer's PEL from `0-0` (on a slot's first loop and every 50th idle one) could return a message another slot was still processing, and the job ran twice concurrently. The pending read now skips messages that are in flight or prefetched in this worker. It also skips messages a slot finished while the read was awaiting Redis, since the reply can be built before that slot's XACK lands; otherwise the acked job ran a second time.

### Changed
- The `illuminate/*` constraints are now `^13.34` (the `JobProcessed` duration argument and the payload flag need it). The `class_exists` guard around the 13.31 `JobInterrupted` dispatch is gone, since the event now always exists.
- `StreamJob::uuid()` and `maxExceptions()` read the payload decoded at construction instead of decoding the raw body again.

### Parity
- Reviewed laravel/framework v13.34.0 against `WorkerProcess`: `JobProcessed::$duration` and `#[CountCrashesAsExceptions]` are carried (see Added). The SIGALRM handler now also notifies the job of the signal before failing it on timeout; Torque has no per-job alarm (fibers share one process), so there is nothing to mirror.
- Reviewed Horizon v5.50.0 and the unreleased 5.x branch through 2026-10-01: changelog commit only, plus the 2026-10-01 moment 2.31.0 and axios 1.20.0 dashboard asset bumps, nothing to port. Earlier review through 2026-09-22: the logarithmic auto-scaling strategy (#1818) has no counterpart because Torque scales the fleet on coroutine-slot utilisation rather than per-queue process pools; the Vue "Delayed Until" fix (#1819) touches dashboard columns Torque does not have.
- Reviewed Laravel v13.35.0 framework drift: `Worker::memoryExceeded` (and `WorkerOptions` / `WorkCommand --memory`) now accepts a percentage (`int|string`); Torque's `WorkerProcess` has no memory-limit logic, so nothing carried.
- Framework v13.33.0 adds `Worker::$killOnTimeout` and `Worker::killUsing()` around the SIGALRM job timeout; `WorkerProcess` has no per-job alarm or kill path, so nothing to port.

## [0.17.3] - 2026-09-10

### Changed
- Re-release of 0.17.2 with no code changes. The v0.17.2 tag was moved after it had been published, so Packagist saw two commits for one version; 0.17.3 is the clean tag to depend on.

## [0.17.2] - 2026-09-10

### Changed
- **Laravel 13.31 `JobInterrupted` event.** After SIGTERM/SIGINT has been forwarded to an in-flight command implementing `Interruptible`, `WorkerProcess::notifyInterrupted()` now dispatches `Illuminate\Queue\Events\JobInterrupted` with the connection name, the `StreamJob` and the signal, once per command told, so listeners written for the stock worker (laravel/framework 13.31.0, PR #61412) fire the same way on Torque. A command whose `interrupted()` threw is logged and not announced, matching upstream where the exception skips the dispatch. The event class is guarded with `class_exists`, so the `illuminate/*` constraints stay at `^13.25` and the dispatch is a no-op on 13.25 through 13.30.

### Parity
- Reviewed the laravel/framework v13.31.0 changes to `Illuminate\Queue\Worker`, which `WorkerProcess` mirrors. The `JobInterrupted` dispatch is carried (see Changed). Its companion, PR #61408 (`WorkerStopping` carrying connection and queue when the SIGALRM timeout handler kills the worker), has no counterpart here: Torque has no per-job `pcntl_alarm`, the stalled-job watchdog only logs, and a worker exits through its drain timer without dispatching `WorkerStopping` at all. Noted as a possible standalone enhancement, not carried.
- Reviewed Horizon v5.49.0 (2026-09-08) and the unreleased 5.x branch through 2026-09-10; no code changes required. Upstream #1811 (CSP nonce escaping) has been in place here since 0.13.0 (`Torque::cspNonce()` escapes with `e()`). Upstream #1814 (immutable/sass bumps) and #1817 (Redis Cluster CI tests) are asset and CI changes that never apply to Torque. Upstream #1815 adds a JSON logs option for the supervised `queue:work` processes (`SupervisorOptions::$json` / `QueueCommandString`); Torque spawns its own `torque:worker` and has no equivalent flag, so this is not parity work, but a JSON log mode for `torque:worker` is noted as a possible standalone enhancement. The only commit after v5.49.0 on 5.x is a changelog update.

## [0.17.1] - 2026-09-01

### Changed
- **A publish tick touches the host index once instead of twice.** `recordHostOutcomes()` and `recordHostGauges()` both index the hosts they saw, and the master calls them back to back with the same fleet, so the second `ZADD` on `metrics:hosts` repeated what the first had just written. The touch is now skipped for an identical host set inside the same second. The guard keys on the set, never on the clock alone, so a host that only the gauges carry still reaches the index, and the documented cost of the per-host rollups (seven round trips a tick) is now what the code actually does.

### Fixed
- **The 0.17.0 note about the glued Blade directives described a bug that was never released.** `ago@endif` and `dead@if` were introduced and fixed inside 0.17.0's own work, so no tag ever carried them. What did ship, from 0.12.0 to 0.16.7, was `@endif@if` on the workers screen, and that one was latent rather than fatal: Livewire's morph pass appends its `<!--[if ENDBLOCK]-->` machinery straight after an `@endif`, which un-glues the directive behind it before Blade's own pass gets there. Hence a green suite and a working screen for five releases. The entry now says that.
- **The glued-directive test walks the whole view tree.** Its directory list had already lost `views/dashboard.blade.php`, the root layout, which is exactly the file a hand-kept list loses first. It now recurses from the views root and asserts the layout is among the files it checked.
- **The `metrics` config comment claimed three round trips a tick for the per-host rollups**, against the seven the 0.17.0 notes claimed and the eight the code did. All three now agree on seven, with the split spelled out (three tiers of counters, three of gauges, one index touch).
- **The per-host gauge constants documented a key per host** (`metrics:gauge:{tier}:host:{host}`), contradicting the one-hash-per-tier design two lines below them. The key is `metrics:gauge:{tier}:host` with the host inside the field, which is what makes the write cost independent of fleet size.


## [0.17.0] - 2026-09-01

### Added
- **One time range for the whole dashboard, in the topbar.** The 1h / 24h / 7d / 90d switch used to sit inside two card heads, each driving only its own card and neither remembered anywhere. It is now a picker next to the refresh interval, remembered for the session, and every screen reads it: the throughput chart and its sparklines, the jobs table, the queues counters, the workers cards, the live feed and the dead-letter list. Like the refresh selector it is a `wire:ignore`'d panel driven by the nonce'd chrome script through `Livewire.find().call()`, because a `wire:click` carrying an argument is the one thing Livewire's CSP-safe build cannot be relied on to interpret. The `set-poll` hook is generalised into one `data-torque-action="call"` that both pickers use.
- **Per-host metric rollups, so the workers screen has a history.** The master now records processed/failed and slot, memory and fleet-size gauges per host into the same minute / hour / day tiers the cluster and per-stream rollups use. History hangs off the host, not the worker id: a worker mints a fresh `{host}-{pid}-{hex}` name on every start, so with a 24 hour lifetime a 16-worker fleet would produce some 5800 of them a year. Every host shares one hash per tier (field `{bucket}:{host}`), which keeps a publish tick at seven extra round trips whatever the fleet size, and a `metrics:hosts` sorted set scored by last-seen answers "which hosts were alive in this range" in one call. `MetricsPublisher::recordHostOutcomes()`, `recordHostGauges()`, `hostsSeen()`, `hostSeriesMulti()` and `hostGaugeSeriesMulti()` expose it.
- The queues screen's per-stream sparkline is real for the first time. `QueuesData` returned `'history' => []` and the Livewire component filled it in one poll at a time; it now reads the per-stream rollup that has always been written but never read, so it survives a reload.

### Fixed
- **The overview throughput chart no longer spills out from under its card.** `mini-bars` rendered a literal `width="760"`, and the card's grid track is fluid while `.card` carries `min-width: 0` and must never clip (that would cut off the popovers), so on any viewport narrower than 760px the bars ran on under the neighbouring card. The component gains the `full` prop `sparkline` has had all along: `width="100%"` over the same `viewBox`, so the bars scale to whatever track they are given.
- Two Blade directives glued to the word before them (`ago@endif`, `dead@if`) in markup written for this release. Blade only compiles a directive at a non-word boundary, so those `@endif`s stayed literal text while their `@if` stayed open, and the screen died with a PHP parse error a long way from the cause. Caught before tagging, so no release carried them, and a test now asserts the views against the whole class of mistake.

### Changed
- **The workers screen is a card per host, not per worker process**, with the live processes listed inside it. `WorkersData::get()` takes a range and returns `hosts`; the ranged columns come from the per-host rollups and the live columns (busy slots, memory now, pid) still come from the heartbeat hashes. A host that ran inside the range but has no live worker shows as `gone` with its last-seen time instead of disappearing. `Workers::$history` and `Queues::$history`, the last two client-accumulated arrays on the dashboard, are gone.
- The queues screen's `processedToday` / `failedToday` are now `processed` / `failed` over the selected range, and `throughput` is jobs per minute across that range rather than a fixed five-minute window, so the column reads the same at 1h as at 90d (matching the jobs screen).
- The live feed and the dead-letter list apply the range in Redis (`ZREVRANGEBYSCORE` on the job index, which is scored by timestamp; a millisecond-epoch low id on the dead-letter stream) rather than filtering after the fact. Both are bounded by their own retention, which the card headers now say.
- The range table lived twice, in `OverviewData` and `JobMetricsData`, with the labels inlined in two Blade files on top. It is now one `Dashboard\Support\Range` that owns the tier, bucket count, window length and copy; both read models delegate to it.
- `StreamHousekeeper::deepClean()` reports a `host_index` count and sweeps hosts the rollups have not seen inside the day tier's retention, catching up an index a master never got round to.
- The `metrics` config comment's memory estimate is corrected: hashes this size are never listpack-encoded, so the real cost is roughly 100 bytes per field, not the ~14 a payload count suggests.


## [0.16.7] - 2026-09-01

### Fixed
- **The shutdown commands no longer carry deadlines shorter than the drain they wait for.** `torque:reload` waited `--timeout` (30) + 5 seconds and then signalled regardless, `torque:stop` waited a hard-coded 30 seconds, and `torque:supervisor` wrote a fixed `stopwaitsecs=60`. None of the three knew about `drain_grace_seconds`, which is the same class of bug 0.16.5 and 0.16.6 fixed inside the worker and the master. All three now derive their default from `MasterProcess::drainWorstCaseSeconds()`, which covers both halves of a drain (the master waiting for an idle fleet, then each worker finishing the job it holds) plus slack. At the default grace of 10 the numbers are unchanged.
- **`torque:stop` was the only one of the three that actually killed jobs.** Its 30-second window ends in `SIGKILL` on the whole process group, so on an installation sizing the grace for long jobs every stop cut in-flight work off mid-job. It now waits out a full drain, with `--timeout` for operators who want a bounded stop and `--force` unchanged for an immediate kill.
- **`stopwaitsecs` in a generated Supervisor config now scales with the grace.** With `killasgroup=true` supervisord SIGKILLs the fleet the moment it expires, so the fixed 60 had the same effect as the `torque:stop` window on any `supervisorctl restart`. 60 stays the floor.

### Changed
- **`torque:reload` only escalates to SIGTERM when the master is past its own ceiling.** A shorter explicit `--timeout` now means "stop watching", not "cut the drain short": the command reports that the master is still draining and returns successfully without signalling, leaving it to the `drain_grace_seconds` it already enforces. This is what a deploy wants when the deploy tool has a run timeout of its own. To be clear about the old behaviour: that SIGTERM did not kill jobs. It reached the master, which forwarded it to the workers, and a worker on SIGTERM still gets its own full grace to finish what it holds. What it did do was give up on a drain that was proceeding normally, while reporting success.
- The magic `+ 5` on the reload deadline is now a named constant, and `--timeout` has no hard-coded default, so "not given" and "explicitly 30" are finally distinguishable.

## [0.16.6] - 2026-08-31

### Fixed
- **A draining master no longer sleeps out the drain window with an idle fleet.** `MasterProcess::handleDrainTick()` had the same defect 0.16.5 fixed in the worker: after SIGUSR2 it paused pickup and then waited the full `drain_grace_seconds` regardless of whether anything was still running, so on an installation sizing the grace for long jobs (7200 s on scrpr) every `torque:reload` parked the queue for two hours. It now escalates as soon as the fleet's own heartbeats report no active slot, and falls back to the timer when those heartbeats cannot be read (no metrics publisher, Redis unreachable) so a blip can never cut a drain short. `drain_grace_seconds` is a ceiling on both sides now, not a wait.
- **A corrupt job payload leaked one active slot per occurrence.** The discard branch acknowledged the message and continued without ever balancing its `recordJobStarted()`, so `activeSlots` climbed for the life of the process. That inflated the dashboard's concurrency and, with the new master-side check reading the same gauge, would have kept a drain waiting forever on any worker that had seen one.

### Added
- **`max_worker_lifetime_jitter`** (`TORQUE_MAX_LIFETIME_JITTER`, default `0.1`). The master forks its whole fleet inside one second, so an unjittered lifetime expires on every worker in the same second and the fleet rotates in lockstep: on scrpr all 16 workers started at 18:23:17 and all 16 hit their 24 h lifetime at 18:23:17 the next day, taking the queue down together. Each worker now subtracts a random slice of up to this ratio from its own lifetime. It only ever subtracts, so an effective lifetime never exceeds the configured one, which the master's stale-consumer threshold depends on. Set to `0.0` for the old behaviour.

### Changed
- The limit check the reader Fibers run is now `hasReachedLimits()` itself rather than a duplicated inline copy of it, so the stop condition exists in exactly one place.
- `drain_grace_seconds` is documented as a ceiling, and its guidance is now "size it for the longest job you are willing to wait for", not for how long a rotation or deploy should take.

## [0.16.5] - 2026-08-30

### Fixed
- **Rotating workers no longer sleep out the drain window with nothing to drain.** After `max_jobs_per_worker` / `max_worker_lifetime` (or a stop signal) the reader Fibers stop polling, but the hard-exit timer still waited the full `drain_grace_seconds` before exiting, even with every slot idle. With a grace sized for long jobs (7200 s on scrpr) that parked each rotated worker, and the draining master behind a deploy, for two hours. The timer now exits as soon as no slot is processing a job; the window only applies while a job is actually in flight.

## [0.16.4] - 2026-08-28

### Added
- **CSP self-check.** The dashboard inspects its own responses: a `script-src` (or `default-src`) without `'unsafe-eval'` while `livewire.csp_safe` is off means Alpine and `wire:` expressions fail silently, so the shell now shows a warning banner and the log gets one line per hour explaining what to set. Clears itself as soon as the policy or config is fixed.

## [0.16.3] - 2026-08-28

### Fixed
- **Refresh interval could not be changed on CSP-restricted hosts.** The popover options were `wire:click="setPollInterval(N)"`, which Livewire's CSP-safe build has to interpret; on the affected host the call never reached the component. The options now call the component from the chrome script through `Livewire.find(id).call('setPollInterval', N)`, plain JS with nothing to interpret. Two follow-on quirks are fixed with it: the polled region carries `wire:key="poll-{interval}"` so Livewire starts a fresh `wire:poll` timer instead of keeping the old one after the interval changes, and the chosen interval is remembered in the session across screens and reloads (values outside `dashboard.poll_intervals` fall back to the default).

## [0.16.2] - 2026-08-28

### Fixed
- **Dashboard works under a Content-Security-Policy without `'unsafe-eval'`.** The chrome (refresh popover, theme and sidebar toggles, copy button, row links) no longer uses Alpine expressions, which Alpine evaluates with `new Function`; a nonce'd vanilla script drives them instead. Under such a policy the popover was stuck open, both theme icons showed and clicks did nothing.
- **A new master clears a `drain:<pid>` pause key whose master is no longer running, instead of honouring it for the rest of its TTL** (with `drain_grace_seconds` at 7200 that parked the fleet for two hours after a killed reload). A drain pause belongs to the one master that wrote it; when that PID is gone (killed by the supervisor, OOM, hard exit) the pause has no owner, so the next master deletes it at boot and logs `Cleared stale drain pause left by master PID N (not running)`. The delete is a compare-and-delete on the exact value, only ever touches `drain:<pid>` values, and never a deliberate `torque:pause` (TTL-less, an operator resumes it). `torque:status` now names the reason while paused: manual, a drain from a live master, or a drain whose master is gone.

## [0.16.1] - 2026-08-28

### Fixed
- **Multi-stream `XREADGROUP` stranded every message but the first.** A worker polls all eligible streams in one `XREADGROUP ... COUNT 1 STREAMS a b c`, and Redis returns up to `COUNT` entries *per stream*. `parseXreadgroupResponse()` returned only the first stream's entry, so the other entries were delivered to the consumer (in its PEL) and never handed to a Fiber; they waited until `retry_after` let another worker steal them (30 minutes on scrpr's `slowSync`, 2 hours on `slowScrpr`) and, if that worker was busy on a hot stream, were stranded again. Every delivered entry is now parsed and queued in a per-worker prefetch buffer that `readNextMessage()` drains before issuing the next read (same for the periodic own-PEL read). No config or data changes.
- **`failed_jobs` works with `TORQUE_SERIALIZER=igbinary`.** The worker's `JobFailed` listener handed the raw igbinary body to the framework's failed-job provider, and `database-uuids` reads `json_decode($payload, true)['uuid']`, so every permanent failure logged `failed-jobs log threw: Trying to access array offset on null` and the table stayed empty (seen on a production instance: one line per dead-letter). The listener now passes `WorkerProcess::failerPayload()`, which re-encodes an igbinary body as JSON and leaves JSON untouched, so `queue:failed` and `queue:retry` work on igbinary sites too; a retried job is transcoded back to igbinary on push by the existing `transcodeIncomingPayload()`.

## [0.16.0] - 2026-08-28

### Added
- **Hard cap on the dead-letter stream.** New `dead_letter.max_entries` (default `100000`, `TORQUE_DEAD_LETTER_MAX`, `0` = uncapped) is enforced at write time: `DeadLetterHandler::handle()` issues `XADD ... MAXLEN ~ {max}`, which keeps the write O(1) and makes unbounded growth impossible. `trim()` now applies the full policy (TTL via `XTRIM MINID`, then `XTRIM MAXLEN ~`) instead of the TTL alone. Sizing math lives in the config comment: at the ~6 KB per entry seen in the 2026-08-27 incident, the default is ~600 MB worst case. Existing published configs keep working through `?? default` fallbacks at both construction sites.
- **Master-driven housekeeping, no cron dependency.** The master runs the new `StreamHousekeeper` on its first monitor tick after start and then every `dead_letter.prune_interval` seconds (default `300`, `0` disables it): dead-letter TTL trim, cap trim, and a sweep of consumer names left behind by exited workers. It is best-effort and logged through the master logger, so a Redis outage never keeps the master from supervising workers. This finally gives `dead_letter.ttl` an owner in production, where it had never been called by anything.
- **`torque:prune` command** for manual or scheduled runs of the same housekeeping (`--dead-letter-max`, `--consumer-idle`, `--dry-run`). After the master-driven pass it is optional belt and braces.
- **Workers clean up their own consumer.** Every worker start mints a fresh `{host}-{pid}-{hex}` consumer name; nothing ever removed the old ones (124k per stream were found on the affected instance). On shutdown a worker now `XGROUP DELCONSUMER`s itself on every stream it served, but only when its PEL is empty, so pending entries stay claimable by the next worker's `XAUTOCLAIM`. Names left by a crashed worker are swept by the housekeeper.
- **Per-stream circuit breaker.** A stream whose permanent-failure ratio crosses `circuit_breaker.threshold` over the last `window` outcomes (never below `min_samples`) stops being polled for `cooldown` seconds, then lets up to `half_open_max` probe jobs through: all failing re-opens it, the first success closes it and resets the window. Only permanent failures count as failures, completions count as successes, and a release/retry is neutral. State is shared across the fleet in Redis, every key carries an expiry, and an open breaker is expressed as a paused queue in the same set `queue:pause <name>` feeds, so only the tripped stream stops while the rest of the fleet keeps working. Configure globally under `circuit_breaker`, override per stream with `streams.<queue>.circuit_breaker`, or set that to `false` to opt a stream out. New `QueueCircuitOpened` / `QueueCircuitClosed` events, a WARN log line, a `torque:status` line per tripped stream, and `CircuitBreaker::state($queue)` for reading it back. Both `torque:pause continue` and the framework's `queue:resume` force a breaker closed, so an operator never has to wait out a cooldown.

- **Damped throughput gauge and exact hourly counts.** The instantaneous per-second `throughput` (jobs completed in the last publish tick) made bursty workloads read as 0 and then spike: 1500 jobs landing inside a few seconds every five minutes showed as 90K/min. The master now also records every tick's completed and failed deltas into minute buckets, and the aggregate hash carries `throughput_1m`, `throughput_5m`, an EMA-smoothed `throughput_smoothed` (alpha 0.3 per tick) and `jobs_last_hour`. The overview gauge shows the smoothed five-minute jobs/min with the exact "N jobs in the last hour" underneath, and its scale auto-fits the busiest minute of the hour (`dashboard.gauge_max`, `null` = auto, an integer freezes it). The old `throughput` field is unchanged.
- **Long-term metric rollups, cluster-wide and per stream.** Three Redis hashes per scope hold `processed,failed` per bucket: minute (`metrics.retention`, now 86400 = 24h), hour (`metrics.rollups.hourly_days`, 90) and day (`metrics.rollups.daily_days`, 730, `0` = forever). About 60 KB for the cluster plus the same per stream; an idle tick costs zero commands. Workers report per-queue counters in their snapshot, so the Queues page finally has processed today, failed today and jobs/min per stream, and the overview throughput chart gets a 1h / 24h / 7d / 90d range switch that survives page reloads. `MetricsPublisher::series()` and `totalsSince()` expose the history programmatically.
- **Per-job-class metrics and a Jobs page.** Workers now report processed, failed, total and peak runtime per job class in their snapshot; the master rolls the deltas into the same minute / hour / day tiers under `metrics:rollup:{tier}:job:{class}` (value `processed,failed,runtimeSumMs,runtimeMaxMs`). The new Jobs page (sidebar, Inspect) lists every class active in the selected 1h / 24h / 7d / 90d range with throughput, average and peak runtime, processed, failed, fail rate and a per-minute sparkline, sortable per column. Memory is deliberately not tracked per job: fibers run many jobs inside one process, so a per-job memory delta would mostly measure the neighbours. `MetricsPublisher::jobClasses()`, `jobSeries()` and `jobTotals()` expose the data.
- **Every overview sparkline survives a reload.** Latency, concurrent, memory, peak worker memory, pending and delayed are sampled once per tick into a per-tier gauge hash (`sum,count,max` per minute, hour and day) and the overview reads them back for the selected range, instead of accumulating in the Livewire component and starting empty on every page load. The Delayed tile, which was showing the latency sparkline, now shows delayed jobs.
- Queues page shows a badge on streams with an open circuit breaker ("circuit open, resumes in 4m") and on paused streams.

### Changed
- `metrics.retention` default raised from 3600 to 86400 so the minute tier covers a full day; the hour and day tiers take over beyond that.
- `MetricsPublisher` takes the `metrics` config block as a constructor argument (`settings`) instead of reading the container; direct constructions without it fall back to the package defaults.
- `MetricsCollector::recordJobCompleted()` / `recordJobFailed()` accept an optional queue name; `WorkerSnapshot` gained `perQueue`.
- Queue enumeration on the inspector (`allPendingJobs()` and friends) skips Torque's own key namespaces (`worker`, `metrics`, `job`, `jobs`, `dead-letter`, `cb`, `version`) instead of only `paused`.
- **One-off data upgrade on the first master start.** Deploying over an older Torque leaves keys behind that the new code no longer writes or expires. The master now runs the version's cleanup steps once, right after the paused-key check, and records the installed version in `{prefix}version`; later starts on the same version do nothing, a newer stored version is left alone. The sweep (`StreamHousekeeper::deepClean()`) covers per-job event streams that never got their terminal `EXPIRE` (only terminal events set one, so every job killed mid-flight by an OOM restart or a deploy leaked its stream forever), `jobs:active` / `jobs:recent` members pointing at streams that are gone, the dead-letter TTL and cap, stale consumers, and legacy metric keys (the pre-rollup `metrics:buckets` hash, only once its replacement exists, plus worker hashes without a recent heartbeat). It uses `SCAN` with batched `UNLINK`, never `KEYS`, is entirely best-effort, and reports a count per category. The same sweep is available on demand as `torque:prune --deep` (with `--dry-run`), and `torque:status` shows the recorded data version.

### Fixed
- Dashboard: refresh popover and theme toggle no longer reset on every poll (Livewire morph vs `x-show`), tables scroll inside their cards and two-column grids stack below 1180px.

### Upgrading

See [UPGRADE.md](UPGRADE.md) for the full list of new keys and behaviour changes. Nothing to do: the cleanup of 0.15.0 leftovers runs automatically on the first `torque:start` after the deploy, and logs a count per category through the master logger.

To see what it would remove first, run it yourself before restarting the fleet:

```bash
php artisan torque:prune --deep --dry-run   # report only
php artisan torque:prune --deep             # actually clean up
```

The dead-letter cap bounds Redis only. The framework's `failed_jobs` table grew the same 3.9M rows during the incident, so schedule `queue:prune-failed --hours=168` for the MySQL side.

### Parity
- Reviewed Horizon v5.48.2 (2026-08-04), v5.48.3 (2026-08-11), and the unreleased 5.x branch through 2026-08-23; no code changes required. Upstream #1798/#1810 fix a `RedisQueue::later()` version-shim typo that dropped the delay on older Laravel versions, while `StreamQueue` passes the delay unconditionally and requires Laravel 13.25+ (Torque fixed its own equivalent earlier, mirroring #1759). Upstream #1801 fixes `horizon:clear-metrics` on phpredis 6.1+, but Torque has no such command and its metrics are TTL-expiring hashes flushed via `SCAN`. Upstream's pending CSP nonce escaping fix (#1811) has been in place here since 0.13.0 (`Torque::cspNonce()` escapes with `e()`). The remaining upstream changes are axios/postcss/actions bumps that do not apply to the Livewire dashboard.

## [0.15.0] - 2026-08-17

### Added
- Workers honor Laravel 13.25's framework queue pause switches: `php artisan queue:pause --all` pauses the whole worker (dispatching `WorkerPausing` once), pausing an individual queue (`queue:pause <name>` on the `torque` connection) makes reader fibers skip just that stream, and `queue:resume` reverses either. Torque's own `torque:pause` remains an independent switch, mirroring upstream's pause/pauseAll independence. The paused state is polled from the framework cache by the existing 2s timer, guarded by `Worker::$pausable`; a cache outage keeps the last known state instead of silently resuming a paused fleet.
- `StreamQueue` accepts `\UnitEnum|string|null` queue names everywhere the first-party drivers do, normalized through `getQueue()` via `enum_value()`.
- The dashboard queues screen shows the framework paused state per stream.
- `Torque::CONNECTION` constant replaces the hardcoded `'torque'` connection name in the worker and dashboard.

### Changed
- `illuminate/*` constraints raised to `^13.25` (required for the global pause flag; per-queue pause works from 13.8).
- `StreamQueue::getQueue('')` now falls back to the default queue instead of producing the bare-prefix stream key, matching the first-party drivers' `enum_value($queue) ?: $this->default` semantics.

## [0.14.5] - 2026-07-30

### Fixed
- `Torque::registerDevCommands()` now excludes the framework's default `queue` dev command (`DevCommands::except('queue')`), so `composer dev` runs only `torque:start` instead of two competing consumers. Mirrors Horizon v5.48.1.

## [0.14.4] - 2026-07-25

### Added
- **Per-stream `max_concurrency` caps.** A stream can declare `max_concurrency` in `config/torque.php`: a worker skips polling that stream while it already has that many of its jobs in flight, so bulk work (API backfills, scrapes) cannot monopolize the fiber fleet or hammer an external service, while other streams keep full throughput. The cap is per worker process (fleet-wide = workers x cap) and approximate under bursts, overshooting by at most the number of concurrently polling fibers.

## [0.14.3] - 2026-07-25

### Fixed
- **The master survives a deploy-time chown of its runtime files.** Deploy tooling that chowns `storage/` to the web user (Deployer with `writable_mode=chown` and an `http_user` differing from the worker user) left the supervised master unable to reopen its own lock file: `fopen` failed with `EACCES`, which was reported as "another Torque master holds the lock" while the program went FATAL. The lock, reload-lock and PID files are now created group-writable (0664), and a lock file that cannot be opened is reported as exactly that, permissions included.

## [0.14.2] - 2026-07-25

### Fixed
- **Jobs enqueued by another driver are no longer shown as `(unknown)`.** The display name is now recorded on the `started` event too, so a job whose per-job stream begins at `started` (a classic `queue:work` draining a legacy redis list during a migration to Torque) is named in the dashboard.

## [0.14.1] - 2026-07-25

### Added
- `torque:start --replace` absorbs a live master through the takeover handshake without detaching, so the process stays the supervisor's child and a supervisor respawn converges on exactly one supervised master instead of failing to FATAL. Stale PID files fall through to a normal start. `torque:supervisor` now generates the program command with `--replace` and `startretries=10`.
- `torque:reload --if-running` exits 0 when no live master is found (missing or stale PID file), so deploy scripts can drop their own PID-file guards.

### Changed
- `torque:reload` in default mode refuses a supervised master (parent PID other than 1) instead of only warning, pointing at `--drain`; `--force` keeps the deliberate escape hatch. A manual default-mode reload against a supervised master used to spawn a detached master that escaped supervision.

## [0.14.0] - 2026-07-25

### Added
- **Takeover handshake: the default self-spawn `torque:reload` actually works now.** Previously the spawned replacement always died against the alive-master refusal (its error swallowed by `/dev/null`) and every default-mode reload timed out. The reload now spawns `torque:start --takeover=<oldPid>`, which bypasses the refusal only for that exact PID, detaches into its own session (`posix_setsid`), forks its fleet, waits for its own workers' first metrics heartbeat (`takeover_ready_timeout`, default 30 s), and only then claims the PID file and signals the old master to drain (idempotent with the reload command's own signal, covering a reload that dies mid-flow). A fleet that never becomes healthy aborts the takeover with the old master untouched, and the replacement's captured stderr is surfaced in the reload output. Concurrent reloads fail fast on a `storage/torque.reload.lock` mutex, and the reload warns when the target master looks supervised (use `--drain` there; the supervisor owns the respawn).
- **PID-file lease.** Masters hold a lifetime `flock` on `storage/torque.lock` (kernel-released on any exit, including SIGKILL) as the real mutual exclusion, and maintain their lease every second: rewrite the PID file if missing, reclaim it from a stale PID, and self-demote into a drain when another live master owns it. Readers (`readPid()`) no longer delete stale PID files, which could race a takeover's atomic rename and delete the new master's entry.
- **Scoped drain pause.** A draining master writes `drain:<pid>` (with the existing TTL) instead of a timestamp; workers ignore any TTL-carrying pause that is not their own master's, so the old fleet of a takeover drains without pausing the replacement. A deliberate `torque:pause` stays TTL-less and pauses every fleet.
- **Master-published aggregate metrics.** The master publishes the aggregated fleet hash every `metrics.publish_interval` seconds (gated on `metrics.enabled`, finally consumed), with real throughput computed from processed-counter deltas and a TTL so a dead publisher reads as no data instead of stale numbers. Worker hashes now carry `pid` and `host` fields.
- **Failed jobs finally reach `queue:failed`.** The worker registers the same `JobFailed` listener `queue:work` installs, so failures land in the framework's failed-jobs provider (they previously only reached the dead-letter stream, and the duplicate manual `JobFailed` dispatch was removed to avoid double rows). A throwing `$job->fail()` is logged to stderr instead of being swallowed silently.
- **Parent-death watchdog.** Workers detect their master vanishing without a SIGTERM (kill -9, OOM) via a 2-second `getppid` check and drain out instead of consuming forever as orphans.

### Changed
- **Process sweeps are parentage-filtered and master hunting is gone.** `torque:start` no longer pgrep-SIGKILLs other master process groups (the flock is the mutual exclusion) and sweeps only workers whose parent is not a live torque master, unconditionally (a SIGKILLed master previously left its fleet alive to double on respawn, and the old sweep would have killed a takeover's draining fleet). `torque:stop` is scoped to the PID file's master and no longer hunts or kills unrelated `torque:start` processes on the host (which could kill another release, another app, or a mid-takeover replacement).
- **Worker-metrics wipes removed.** Neither boot nor shutdown deletes `{prefix}worker:*` globally anymore; workers clean their own key on graceful exit and the 60-second heartbeat TTL expires crash ghosts, so an exiting old master can no longer delete the replacement fleet's metrics.
- **Autoscale correctness.** Scale decisions skip drain windows, only consider the master's own children (two fleets coexist during a takeover), and scale-down victim selection actually matches worker ids now (it looked metrics up by bare PID against `{host}-{pid}-{hex}` ids and always fell through to an arbitrary victim).
- **`torque:status` tells the truth.** Master row goes through `readPid()` (symlink, identity, and recycled-PID handling); worker rows show real PIDs (published `pid` field, `WorkerId` parser fallback), the correct `avg_latency_ms` field (latency always rendered 0 before), and a Failed column; the summary reads the master aggregate with a live worker fallback plus live queue depth (`XLEN` + delayed `ZCARD`) and dead-letter count over a single Redis connection. The dashboard's worker PID display shares the new `WorkerId` parser (real 3-segment ids previously hid every PID there).
- `processIsTorqueMaster()` falls back to `ps` on platforms without `/proc` instead of treating every process as a master, so a recycled PID on macOS can no longer be signalled by mistake.

## [0.13.0] - 2026-07-22

### Added
- **Dev command registration for `php artisan dev` (Laravel 13.18+).** `Torque::registerDevCommands()` calls `Illuminate\Foundation\DevCommands::artisan('torque:start', 'torque')` from `TorqueServiceProvider::register()`, so `torque:start` shows up alongside `serve`, `queue:listen`, and `vite` in the `dev` command's multiplexed output on frameworks new enough to have `DevCommands`. Guarded with `class_exists`, so older frameworks (or the split `illuminate/*` packages without `illuminate/foundation`) simply skip registration. Parity with Horizon v5.48.0 (upstream PRs [#1786](https://github.com/laravel/horizon/pull/1786) and [#1789](https://github.com/laravel/horizon/pull/1789)).
- **CSP nonce support for the dashboard.** `Torque::cspNonce($nonce)` sets an explicit nonce; `Torque::cspNonceValue()` resolves it, falling back to `Vite::cspNonce()` when unset (so apps that call `Vite::useCspNonce()` are covered automatically, the same convention Livewire follows); `Torque::cspNonceAttribute()` renders the escaped ` nonce="..."` HTML attribute or an empty string. `Torque::css()` stamps the attribute onto its inline `<style>` tag, the dashboard layout's inline Alpine-store `<script>` tag gets it too, and `@livewireStyles`/`@livewireScripts` in the layout are passed `Torque::cspNonceValue()` so an explicitly set Torque nonce reaches Livewire's own assets while an unset one still lets Livewire fall back to `Vite::cspNonce()` itself. Parity with Horizon v5.48.0 (upstream PR [#1792](https://github.com/laravel/horizon/pull/1792)), adapted for Torque's Livewire 4 dashboard and self-contained `Torque::css()` stylesheet.

### Fixed
- **A drain no longer leaves the queue paused forever.** `torque:reload --drain` wrote the `{prefix}paused` Redis key without an expiry; the draining master exits, the supervisor respawns a replacement, and nothing ever deletes the key, so every reload left all workers refusing pickup until a manual `torque:pause continue`. The drain now sets the key with a TTL of `drain_grace_seconds + 60`, long enough to cover the drain window and self-healing after it. A deliberate `torque:pause` still sets the key without a TTL and keeps its stop-until-resumed semantics. The master also logs a clear warning at boot when it starts into a paused queue, so a paused state is visible in the supervisor log instead of looking like a silent hang.
- Guard the `torque:start` and `torque:stop` pgrep orphan sweeps against shell-wrapper self-match. PHP's `exec()` runs pgrep through `sh -c`, whose argv contains the pattern; on Linux the sweep matched that transient PID and SIGKILLed whatever process had recycled it. All four patterns now bracket the first character (`[a]rtisan ...`). macOS execs the wrapper away before the scan and was unaffected.
- Fix reload/stop command tests on Linux: the fake-master helper spawned a bare `sleep`, which the `/proc/<pid>/cmdline` identity check in `readPid()` rejects. The helper now spawns a PHP process carrying the `torque:start` marker in its argv and title, as in `MasterProcessPidFileTest`.
- Add `phpunit.xml.dist`. Without one, Pest 4.7.5 writes its temporary config inside an `assert()` call, which never runs under `zend.assertions=-1`, failing CI with `Could not read XML from file "--cache-directory"`.
- Add a Redis 8 service container and a 15-minute timeout to the tests workflow; integration tests hung on runners without Redis.

### Changed
- Verify against Laravel v13.21.1, no code changes required beyond the two features above. Horizon v5.48.0's dashboard max-runtime/max-throughput ZRANGE fix does not apply: Torque's `MetricsPublisher` computes throughput directly from elapsed time and processed counts, it never reads a ZSET range for it. Dependencies refreshed to `laravel/framework v13.21.1` and `webpatser/fledge-fiber v13.21.1.0`; suite green.
- Verify against Laravel 13.20.0, no code changes required. The 13.20 queue changes miss Torque's surface: `WorkerStopping` (new optional `memoryUsage`) is never constructed or listened to, `Worker::currentMemoryUsage()` lives in the loop `WorkerProcess` replaces, the `SqsQueue` precedence fix is SQS-only, and `WithoutOverlapping` enum keys are backward compatible. Horizon has no releases since v5.47.2. Dependencies refreshed to `laravel/framework v13.20.0` and `webpatser/fledge-fiber v13.20.0.0`; suite green.
- Verify against Laravel 13.19.0, no code changes required. The 13.18/13.19 queue changes miss Torque's surface: the `SqsQueue::bulk()` rewrite is SQS-only, the after-commit rollback extraction is behavior-neutral, and the new `Release` middleware runs through the `CallQueuedHandler` pipeline Torque already uses. Horizon v5.45.6 through v5.47.2 contains only dashboard, CI, and dependency changes. Dependencies refreshed to `laravel/framework v13.19.0` and `webpatser/fledge-fiber v13.19.0.1`; suite green.

## [0.12.0] - 2026-06-24

### Changed
- **Dashboard rewritten from a React SPA to Livewire 4 + Blade.** The dashboard at `/torque` is now a set of full-page Livewire components (overview, workers, queues, feed, inspector, dead-letter) sharing one Blade layout, with `wire:poll` driving live refresh and a Tailwind 4 stylesheet compiled to a self-contained `dist/torque.css`. This drops React, Vite-for-JS, and the `/torque/api/*` JSON layer; Livewire (a new hard dependency, `livewire/livewire ^4`) provides the runtime and bundled Alpine, so applications still need no `npm` step. No Flux or any paid UI library is used. The per-controller JSON shaping moved into reusable `Dashboard\Data\*` read-models that the components consume.

## [0.11.1] - 2026-07-15

### Fixed
- **A `torque:reload --drain` can no longer leave the queue paused.** The drain wrote `{prefix}paused` without a TTL and nothing deleted it after the master handover, so every drained reload left all workers refusing pickup until a manual `torque:pause continue`. The drain now sets the key with a `drain_grace_seconds + 60` expiry; a deliberate `torque:pause` keeps its no-TTL semantics. The master also warns at boot when it starts into a paused queue.

## [0.11.0] - 2026-06-24

### Added
- **Honor the exception handler's `dontRetry()` / `dontRetryWhen()` directives (Laravel v13.17.0+).** `WorkerProcess::handleFailure()` now asks the application's exception handler `shouldStopRetries($exception)` before scheduling a retry; a positive verdict fails the job immediately through the existing dead-letter path, regardless of remaining attempts, matching `Illuminate\Queue\Worker`. The call is guarded by `method_exists`, so handlers from older framework versions keep the previous attempt-count behaviour unchanged.

## [0.10.2] - 2026-05-20

### Fixed
- **`MasterProcess::readPid()` now verifies process identity, not just liveness.** It accepted any live process at the recorded PID as the running master via `posix_kill($pid, 0)`. When `storage/torque.pid` survives a container restart on a bind mount or persistent volume, its PID number is routinely recycled to an unrelated process (php-fpm, the test runner, ...); `torque:start` then aborted with "Torque is already running", `torque:status` reported a phantom master, and `torque:reload` / `torque:flush` / `torque:monitor` were misled the same way. `readPid()` now also confirms the process is a Torque master by checking `/proc/<pid>/cmdline` for `torque:start` before trusting the PID file. A recycled or dead PID is treated as stale, unlinked, and startup proceeds (the existing `pgrep`-based orphan sweep in `torque:start` still handles genuine orphans). On platforms without `/proc` (e.g. macOS) the command line cannot be read, so the check is inconclusive and the liveness test stands alone, matching the previous behaviour.

### Test infrastructure
- `tests/Feature/Process/MasterProcessPidFileTest.php`: the live-PID happy path now forks a child titled `torque:start` so the `/proc` command-line check recognises it; new case `readPid treats a recycled PID running an unrelated process as stale` pins the regression (Linux-only: skips where `/proc` is absent)

## [0.10.1] - 2026-05-20

### Fixed
- **`StreamQueue::later()` now records the delay in the job payload.** It called `createPayload()` without the `$delay` argument, so every delayed job was dispatched with `delay => null` in its payload (the actual scheduling still worked via the `:delayed` ZSET score, but anything reading `$payload['delay']` saw `null`). Mirrors the fix Laravel Horizon shipped in [#1759](https://github.com/laravel/horizon/pull/1759).

## [0.10.0] - 2026-05-17

### Added
- **`torque:reload` command for zero-downtime CI/CD deploys.** Default mode spawns a replacement master via `proc_open`, waits for it to take over `storage/torque.pid`, then signals the old master via SIGUSR2 to drain (pause pickup, wait for in-flight jobs to settle, SIGTERM workers, exit). `--drain` mode skips the spawn step and only signals; use it from systemd `ExecReload=`, a Kubernetes `preStop` hook, or a Supervisor recipe that owns spawning the replacement. Unlike a Reverb-style websocket reload, there is no socket to share: two masters can run briefly during the swap because the Redis queue claims jobs atomically. Static `$spawner` and `$readinessChecker` callables on `TorqueReloadCommand` are swappable in tests so the orchestrator can be exercised without booting real workers
- **SIGUSR2 drain handler on the master.** Subscribed alongside the existing SIGTERM/SIGINT handlers; wired into both the sync (`pcntl_sigtimedwait`) and async signal paths. On delivery the master sets a `drainRequested` flag; the next monitor tick promotes it to an active drain, writes the same `{prefix}paused` Redis key that `torque:pause` uses (workers see it on their existing 2s poll), and starts the `drain_grace_seconds` timer. When the timer elapses, the master sends SIGTERM to workers and the existing shutdown path takes over. Reuses `drain_grace_seconds` (default 10s, `TORQUE_DRAIN_GRACE`); no new config key

### Changed
- `MasterProcess::removePidFile()` now only unlinks `storage/torque.pid` when the file still points at our own PID. After a `torque:reload` swap, the replacement master has already rewritten the file; the draining old master must not clobber that. Symmetric with the fix applied to `webpatser/resonate` in its 0.2.0 release
- **Verified against Laravel 13.9.0** with no code changes required. The only new queue contract, `Illuminate\Contracts\Queue\PreparesForDispatch`, is a dispatch-time hook resolved by `PendingDispatch`, so it works transparently through Torque's standard `Dispatchable` job dispatch. The other 13.9 queue/worker changes target framework subsystems Torque does not use: `Worker::$timedOutExitCode` and the `queue:pause` / `Worker::$pausable` guard belong to the process-per-job `Illuminate\Queue\Worker` (Torque has its own Fiber worker lifecycle), SQS overflow storage is SQS-only (Torque is a Redis Streams driver), and the `Foundation\Cloud` managed-queue wrapper only activates under `LARAVEL_CLOUD_MANAGED_QUEUES=1`. The `illuminate/* ^13.8` constraint already resolves to 13.9.x, so no version bump. Test suite green on `laravel/framework v13.9.0` + `webpatser/fledge-fiber v13.9.0.0`

### Test infrastructure
- New `tests/Feature/Commands/TorqueReloadCommandTest.php` (5 cases): no PID file, `--drain` signals SIGUSR2 to the live PID, spawner failure, readiness timeout escalation, full reload completes when readiness reports OK and the old PID drains
- New `tests/Feature/Process/MasterProcessPidFileTest.php` (10 cases) backfilling the PID-file contract: `readPid` missing / stale-with-auto-unlink / live / symlink-guard, `writePidFile` atomic + symlink-refusal, `removePidFile` own-PID-only unlink plus regression test for the reload swap rule
- New `tests/Feature/Process/MasterProcessDrainTest.php` (5 cases) pinning the drain state machine: drainRequested promotion, grace-still-running, grace-elapsed-triggers-SIGTERM, idle no-op, no re-promotion while already draining
- Suite grows from 290 to 310 tests

## [0.9.0] - 2026-05-06

### Added
- **Laravel 13.8 worker pause/resume events.** `WorkerProcess` now dispatches `Illuminate\Queue\Events\WorkerPausing` and `Illuminate\Queue\Events\WorkerResuming` whenever the Redis-backed pause flag flips. Listeners written for stock Laravel queue workers fire transparently when running on Torque. One dispatch per flip across the 2-second pause poller, not one per tick. Mirrors the `WorkerPausing`/`WorkerResuming` events upstream added in `laravel/framework` 13.8.0 (PR #59895)
- **Laravel 13.8 queue inspection methods.** `StreamQueue::allPendingJobs()`, `StreamQueue::allReservedJobs()`, and `StreamQueue::allDelayedJobs()` returning `Collection<int, Illuminate\Queue\Jobs\InspectedJob>` aggregated across every queue name. Mirrors the `all*` inspection contract upstream added in `laravel/framework` 13.8.0 (PR #59997). Stream-to-Laravel mapping: pending = stream entries not in the consumer group's PEL, reserved = entries in the PEL with the XPENDING delivery count exposed as `attempts`, delayed = entries in the per-queue `:delayed` ZSET. Reserved aggregation is capped at 1000 per queue to bound memory; per-queue `pendingSize()` remains authoritative for totals

### Changed
- `WorkerProcess::applyPauseTransition()` extracted as a public static helper so the transition logic can be unit-tested without standing up a live event loop
- Inline payload-field extraction in `StreamQueue::pop()` extracted to a private static `extractPayload()` helper, reused by the new inspection methods. No behavior change for `pop()`
- Bumped minimum framework support to `laravel/framework ^13.8` (the version that introduces `WorkerPausing`/`WorkerResuming` and `InspectedJob`)

### Test infrastructure
- 7 new unit tests in `tests/Unit/Worker/WorkerProcessTest.php` covering the pause/resume transition: false to true, true to false, no-change idempotency, stuck-paused idempotency, full pause-then-resume cycle, custom connection/queue forwarding, and exception swallowing
- 9 new integration tests in `tests/Integration/StreamQueueInspectionTest.php` covering empty cases, multi-queue aggregation, pending to reserved transition on pop, XPENDING delivery count to `attempts` mapping (using XCLAIM redelivery), delayed-only queues, and aux-key filtering for the `paused` flag and `:delayed` ZSETs

## [0.8.0] - 2026-05-02

### Added
- **Optional igbinary serializer.** Set `TORQUE_SERIALIZER=igbinary` to encode the queue payload envelope as binary instead of JSON. Roughly 2x faster encode/decode on large payloads (~67% throughput gain on the `payload-large` workload), no measurable difference on small ones. Opt-in by design; JSON stays the default so `redis-cli XRANGE` keeps working during debugging. `composer.json` now `suggest`s `ext-igbinary`. `torque:start` prints a one-line install hint when the extension is missing and a `Serializer: igbinary` confirmation when active. Decode path sniffs the first byte (`{`/`[` or `\x00\x00\x00\x02`) so flipping the env var is safe while workers are running and in-flight messages organically drain
- **`torque:bench` artisan command.** Reproducible end-to-end throughput and latency measurement against your own hardware and workload. Seven workload profiles (`cpu`, `io`, `async-io`, `fanout`, `mixed`, `payload-small`, `payload-large`) covering the dimensions where serializer choice, Fiber concurrency, and worker count actually matter. Console output mirrors `torque:status` formatting; `--json=path` (or `--json=-` for stdout) emits a machine-readable schema for CI / diff workflows. v1 requires `--use-running-master`; self-spawning workers from inside the bench command is tracked as v1.1
- **Live `BenchAggregator`, `BenchRunner`, `BenchJob`, `BenchProbe` classes** under `src/Console/Bench/` for the bench machinery. `BenchProbe` is wired but per-stage breakdown (serialize / xadd / xreadgroup / unserialize / handle / xack) is v1.1; current output reports throughput, end-to-end latency p50/p95/p99, and median handle duration
- **`bench/horizon-comparison/` reproduction kit.** `HorizonBenchJob.php` (the symmetric mirror of `BenchJob` for the redis-driver side), `run-horizon-bench.php` (standalone driver, auto-detects the host Laravel app from cwd), and a step-by-step README. Lets anyone reproduce the headline numbers from `BENCHMARKS.md` instead of taking them on faith
- **`BENCHMARKS.md`.** Full apples-to-apples comparison vs Laravel `queue:work` (the engine Horizon runs underneath): up to 15x throughput on async I/O fan-out, 95% lower memory at equivalent throughput on the `fanout` workload. Methodology, raw numbers, igbinary A/B, memory-at-equivalent-throughput framing, and a "what this benchmark does NOT measure" section
- **README rewrite.** Hero claim now sits on defensible measured numbers. New "When to use Torque" / "When to use Horizon instead" sections so users self-select before installing. New "Working with databases (avoid the Eloquent trap)" section explaining why blocking PDO calls in handlers destroy Fiber concurrency and how to use `MysqlPool` or pre-fetch in dispatch instead. Live job progress now positioned as a first-class differentiator with a hero callout and updated compatibility table

### Fixed
- **`StreamJob::payload()` now decodes via `StreamQueue::decodePayload`** instead of inheriting Laravel's JSON-only base implementation. Without this, `TORQUE_SERIALIZER=igbinary` workers crashed in `StreamJob::__construct` with a `TypeError` on the readonly array property when the raw body was igbinary-encoded; jobs piled up and the bench tail timed out. Caught by adding the redis-driver Horizon comparison: the JSON path was incidentally exercising the only code path that worked
- `WorkerProcess::processMessage` now validates incoming payloads via `StreamQueue::isValidPayload` (which sniffs both formats) instead of `json_validate`, so igbinary blobs are no longer dropped as "corrupt"

### Changed
- `StreamQueue` constructor takes a new `serializer` parameter (default `'json'`, backwards compatible). `StreamConnector::connect()` reads `'serializer'` from the queue connection config and forwards it. New private `encodePayload`/`transcodeIncomingPayload` and public static `decodePayload`/`isValidPayload` helpers replace inline `json_encode`/`json_decode` at the four call sites in `pushRaw`, `laterRaw`, `release`, and the telemetry decode in `pushRaw`
- `config/torque.php` adds a top-level `'serializer' => env('TORQUE_SERIALIZER', 'json')` key
- Compatibility table in the README now reflects what Torque actually does for Eloquent (works, but blocks Fibers; use `MysqlPool` for fan-out) and adds rows for "Per-job event timeline" and "Live job progress" to make those differentiators visible

## [0.7.2] - 2026-04-30

### Added
- **Interruptible job support.** When a worker receives `SIGTERM` or `SIGINT`, it now dispatches `Illuminate\Queue\Events\WorkerInterrupted` once and then forwards the signal to every in-flight user command implementing `Illuminate\Contracts\Queue\Interruptible::interrupted(int $signal)`. Mirrors the behaviour `Illuminate\Queue\Worker` introduced in `laravel/framework` 13.7.0 (PRs #59833, #59848), broadened to Torque's N concurrent fibers per worker so all running commands get the callback before shutdown. Jobs that don't implement `Interruptible` are unaffected; an exception thrown from one job's `interrupted()` does not block the rest

### Changed
- `WorkerProcess::processMessage()` and `WorkerProcess::handleFailure()` now accept a prepared `StreamJob` rather than constructing one internally. The fiber loop builds the job up front so each slot's job can be tracked for signal forwarding. No public API change for users

### Test infrastructure
- Test base case (`tests/TestCase.php`) now registers `Livewire\LivewireServiceProvider` and `Flux\FluxServiceProvider`, which the Torque dashboard provider already requires at runtime. Without this, `Feature` tests booting `TorqueServiceProvider` failed with `Target class [livewire.finder] does not exist`

## [0.7.1] - 2026-04-17

### Fixed
- **Workers go silent and never rotate after their lifetime expires.** When a worker reached `max_jobs_per_worker` or `max_worker_lifetime`, the metrics, migration, and pause-check timers self-cancelled and the Fibers tried to return at the top of their loop. Any Fiber suspended inside `processMessage()` or a half-open Redis socket kept the EventLoop alive forever, so the process never exited, the master never saw SIGCHLD, no replacement was spawned, and the dashboard went blank with `0 workers` while delayed jobs piled up. The worker now installs a hard-exit deadline timer: once limits are reached it gives Fibers `drain_grace_seconds` (default 10s) to finish, then calls `exit(0)` so the master can respawn unconditionally
- Per-Fiber reader Redis client now issues a `PING` every ~30 idle iterations and recreates the client on failure, eliminating the half-open socket class of stalls (NAT timeout, `client_output_buffer_limit` kill, server restart) on long-lived workers

### Added
- `drain_grace_seconds` (env `TORQUE_DRAIN_GRACE`, default 10) controls how long Fibers get to drain on worker rotation before the hard exit
- `stall_warn_seconds` (env `TORQUE_STALL_WARN`, default 300) plus a 30s watchdog timer that logs `WARN slot N processing same job for Xs` for any slot whose current job exceeds the threshold. Surfaces hung user jobs before they age out the worker
- Monitor command now shows yellow `● DEGRADED` when the master is alive but no workers are reporting metrics, instead of misleading green `● RUNNING`

### Changed
- Migration, metrics, and pause-check timers no longer self-cancel when limits are reached. They keep firing through the drain window so the dashboard shows live data and delayed jobs keep migrating until the worker actually exits

## [0.7.0] - 2026-04-17

### Added
- **Dashboard rewrite.** The monolithic `dashboard.wire.php` is replaced by a shell (`dashboard-shell.wire.php`) + dedicated page components under `resources/views/livewire/pages/` (overview, jobs, job-inspector, streams, workers, failed-jobs, settings). Pages share a consistent Flux UI Pro look and navigate client-side through the shell
- **Job inspector page.** Timeline view for a single job's lifecycle events with timestamps, duration, worker, memory, exception details, and payload
- `AuthorizesTorqueAccess` Livewire trait. Runs `Gate::authorize('viewTorque')` on every component lifecycle request, not just on the route, so `wire:click` / `wire:poll` endpoints cannot be reached by users who would fail the gate
- `JobStream::activeJobs()` and `JobStream::recentJobs(status)` for the dashboard overview and jobs pages
- `DeadLetterHandler::listBefore()` for cursor-based pagination on the failed-jobs page
- `DeadLetterHandler` now accepts an `allowedQueues` whitelist (auto-populated from `config('torque.streams')`) so retries cannot push jobs into arbitrary Redis streams
- `PayloadSanitizer` support class. Redacts passwords, API keys, tokens, bearer credentials, and URI-embedded credentials from both exception messages and payload arrays before they are displayed in the dashboard or emailed
- Default `viewTorque` gate falls back to `app()->environment('local')` when the host application hasn't defined one. Dashboard stays visible in development and locked in production
- README section documenting the `@source` Tailwind directive required for Flux-styled dashboard views and clarifying the gate / retry allowlist behavior
- Dependency on `livewire/flux` ^2.0 (dashboard UI)

### Changed
- Dashboard page components live under `src/Dashboard/resources/views/livewire/pages/`. Existing aliases (`torque.dashboard`, `torque.metric-cards`, `torque.streams-table`, `torque.failed-jobs`, `torque.poll-interval`) are gone; use the shell + page components instead
- Dashboard poll defaults tightened: available intervals are `[0, 1000, 2000, 5000, 10000, 30000]` ms with a `1000` ms default
- Job inspector UUID parameter now requires a strict RFC 4122 UUID shape before being used to look up a Redis stream key
- Master process signal loop uses `pcntl_sigtimedwait()` on platforms that support it (Linux), so SIGCHLD and stop signals wake the master instantly instead of after the next 100 ms `usleep` tick. Falls back to the original async signals + `usleep` path on macOS (which never implemented `sigtimedwait`)
- `TorqueSupervisorCommand` only accepts output paths under `storage_path()` and quotes `artisan` / log paths in the generated INI so app paths containing spaces produce valid Supervisor configs
- Dashboard error messages in overview / jobs / streams / failed-jobs pages no longer include raw `$e->getMessage()`. Exceptions are sent to `report()` and a generic message is rendered

### Fixed
- `writePidFile()` refuses to start when the PID path is already a symlink (previously it called `unlink()` then `rename()`, leaving a small TOCTOU window where a symlink could be recreated between the two operations)
- `JobFailedNotification` reuses the new shared `PayloadSanitizer` so its inline redaction regex is no longer duplicated and now also strips tokens, secrets, and Bearer credentials

### Removed
- Dead `WorkerProcess::processPendingMessages()` method. Crash-recovery drain has lived inline in the Fiber main loop since 0.4.0

## [0.6.2] - 2026-04-16

### Fixed
- **Duplicate jobs from concurrent delayed job migration.** `migrateDelayedJobs()` used non-atomic `ZRANGEBYSCORE` / `ZREM` / `XADD`, so several workers could migrate the same matured jobs at once, producing duplicates that snowballed to 60K+ after restarts. The migration is now a single atomic Lua script.

### Test infrastructure
- The remaining `Amp\*` references in the test suite moved to their `Fledge\Async` equivalents, and stale assertions for `TorqueStopCommand`, `StreamConnector` config precedence, the `DeadLetterHandler` constructor and `MetricsCollector` peak tracking were fixed.

## [0.6.1] - 2026-04-16

### Added
- `torque:flush` clears queued and delayed jobs with `XTRIM` (in-flight jobs are unaffected) and removes their payload keys. Requires `--force` in production.
- `torque:start` shows the package version in its startup banner.

### Fixed
- `torque:monitor` uses the alternate screen buffer, so the terminal is clean after Ctrl+C.

## [0.6.0] - 2026-04-16

### Fixed
- **Workers not picking up new jobs while running.** Both immediate and delayed jobs dispatched while Torque was already running were invisible until a restart. Root cause: 50 simultaneous XREADGROUP BLOCK connections overwhelmed the async Redis client's notification chain, preventing Fibers from waking up on new messages or timeouts. Replaced BLOCK-based reads with non-blocking `XREADGROUP` + explicit `delay()` yield. Each Fiber now polls and yields cleanly, ensuring the event loop can always service timers (delayed job migration, metrics, pause checks)

### Added
- **Redis Cluster support.** Set `TORQUE_CLUSTER=true` to wrap all queue keys in hash tags (`{queue-name}`). Stream, delayed set, and notification keys for the same queue land on the same cluster slot. Existing hash tags in queue names are preserved (no double-wrapping). Matches the approach Laravel v13.5.0 introduced for its built-in RedisQueue
- **Staggered Fiber startup.** Fibers now start with a small delay between each one (spread across the poll interval) to distribute polling evenly and prevent thundering-herd effects
- **Shared pause flag.** A single `EventLoop::repeat` timer checks the pause key every 2 seconds and updates a shared flag. Fibers read the flag instead of each calling `EXISTS` on every iteration, reducing Redis overhead from 50 calls/cycle to 1
- **Periodic pending re-check.** Fibers re-check their pending entry list every ~50 iterations (~25 seconds) instead of only once at startup. Catches any orphaned messages that were delivered but never acknowledged
- **Delayed job migration logging.** `migrateDelayedJobs` now logs to STDERR when it moves matured jobs from the sorted set to the stream, making it easier to verify the migration timer fires correctly

### Changed
- `readNextMessage()` no longer uses `BLOCK` argument. Returns immediately with a message or null. Callers yield via `\Fledge\Async\delay()` when idle
- `block_for` config now controls the poll interval (converted from ms to seconds) rather than the XREADGROUP BLOCK timeout
- `readPendingMessage()`, `stealMessage()`, and `migrateDelayedJobs()` accept a `$buildStreamKey` closure for cluster-safe key construction
- Updated dependencies from amphp to webpatser/fledge-fiber

## [0.5.2] - 2026-04-12

### Fixed
- Workers stuck after reaching `max_jobs`: event loop timers are now cancelled when limits are reached, allowing the loop to exit cleanly

## [0.5.1] - 2026-04-10

### Fixed
- Stop/start for Deployer: kill orphan worker processes instead of refusing to start

## [0.5.0] - 2026-04-08

### Changed
- Migrated from amphp to webpatser/fledge-fiber for all async primitives (Redis, async/await, sync)
- Fixed `#[\NoDiscard]` warning on async queue operations

## [0.4.0] - 2026-04-06

### Added
- Per-job event streams: every job automatically records lifecycle events to `torque:job:{uuid}` Redis Streams (queued, started, completed, failed, exception)
- `Streamable` trait: jobs can emit custom progress events via `$this->emit('message', progress: 0.5)`
- `JobStreamRecorder`: event listener that writes to per-job streams with configurable TTL and MAXLEN
- `JobStream`: reader class with `events()`, `tail()`, and `isFinished()` for consuming job streams
- `torque:tail` command: live CLI monitoring of individual jobs (`--job={uuid}` or `--latest`)
- `job_streams` config section (enabled, ttl, max_events)

### Fixed
- `parseXreadgroupResponse()` now iterates all streams instead of only checking index 0, which made non-default queues invisible to workers
- Monitor now aggregates metrics from per-worker Redis hashes (the master `publishAggregatedMetrics()` was never called)
- Peak active slots tracking in `MetricsCollector`: snapshot captures high-water mark between publishes for accurate reporting with async fibers

### Changed
- Replaced bulk `XAUTOCLAIM` at startup with per-fiber work-stealing using `retry_after` as min-idle-time per queue
- Reordered fiber loop: read new messages first (`>`), then pending recovery (`0-0`), then steal. Eliminates wasted XAUTOCLAIM calls when fresh messages are available
- Flicker-free monitor: single buffered write with cursor-home instead of screen-clear
- Rolling 60-second throughput average in monitor instead of per-tick delta

## [0.3.0] - 2026-04-06

### Changed
- Replaced `pcntl_fork` with `pcntl_exec` for worker spawning: fixes Fiber conflicts in forked processes

## [0.2.4] - 2026-04-06

### Fixed
- Errors in a forked worker child are caught and logged to stderr instead of disappearing.

## [0.2.3] - 2026-04-06

### Fixed
- `bootstrap/app.php` is resolved before `pcntl_fork()`, since the child may have a different working directory. Forked workers crashed with "file not found" and respawned in a loop.

## [0.2.2] - 2026-04-06

### Fixed
- Laravel 13 `Queue` contract compatibility: removed the `?string` type hints that clashed with the contract's signatures.

## [0.2.1] - 2026-04-06

### Added
- Laravel 13 support (`illuminate/*` `^12.0|^13.0`).

## [0.2.0] - 2026-04-06

### Fixed
- Error catching and stderr logging in worker child processes
- Bootstrap path resolution in forked workers
- Laravel 13 Queue contract compatibility

## [0.1.0] - 2026-04-06

Initial release.

### Added

#### Core
- `StreamQueue`: Laravel Queue contract implementation on Redis Streams (XADD/XREADGROUP/XACK)
- `StreamJob`: Job wrapper with stream message ID, delete/release/attempts tracking
- `StreamConnector`: Queue connector factory for Laravel's QueueManager
- `WorkerProcess`: Revolt event loop with Fiber-based concurrent job execution
- `MasterProcess`: pcntl_fork supervisor with signal handling and auto-respawn
- `TorqueServiceProvider`: Laravel auto-discovery, queue connector and command registration

#### Connection Pools
- `ConnectionPool`: Generic async-safe pool using `Amp\Sync\LocalSemaphore`
- `PooledConnection`: Auto-releasing connection wrapper with `WeakMap`-safe cleanup
- `RedisPool`: Pre-configured pool for amphp/redis clients
- `MysqlPool`: Async MySQL pool wrapping amphp/mysql's `MysqlConnectionPool`
- `HttpPool`: HTTP concurrency limiter for amphp/http-client

#### Job System
- `TorqueJob`: Base job class with `$connection = 'torque'` and pool injection via container
- `CoroutineContext`: Per-Fiber isolated state storage using `WeakMap<Fiber, array>`
- `DeadLetterHandler`: Failed job routing to dead-letter Redis Stream with retry/purge/trim/list

#### Process Management
- `AutoScaler`: Slot-pressure-based worker scaling with configurable thresholds and cooldown
- `ScaleDecision`: Backed enum (ScaleUp/ScaleDown/NoChange)
- Autoscaler wired into MasterProcess monitor loop with least-busy-worker selection for scale-down

#### Metrics
- `MetricsCollector`: Per-worker stats with circular latency buffer (SplFixedArray)
- `MetricsPublisher`: Publishes worker snapshots to Redis hashes with heartbeat TTL
- `WorkerSnapshot`: Readonly value object for point-in-time worker state
- Metrics collection and publishing wired into WorkerProcess event loop

#### Dashboard
- Livewire 4 + Flux UI Pro dashboard at configurable route (default: `/torque`)
- `dashboard.wire.php`: Main layout with tabbed navigation and dynamic `wire:poll`
- `metric-cards.wire.php`: 6-card grid (throughput, concurrent, latency, pending, failed, memory)
- `workers-table.wire.php`: Worker table with color-coded slot usage bars
- `streams-table.wire.php`: Queue/stream overview with pending and delayed counts
- `failed-jobs.wire.php`: Failed jobs list with retry/delete actions and Gate authorization
- `poll-interval.wire.php`: Kibana-style refresh dropdown with localStorage persistence
- `TorqueDashboardController`: Route registration with `viewTorque` Gate (deny by default)

#### CLI Commands
- `torque:start`: Start master + worker processes with `--workers`, `--concurrency`, `--queues`
- `torque:stop`: Graceful shutdown via PID file, `--force` for SIGKILL
- `torque:status`: Display worker metrics and queue depths from Redis
- `torque:pause`: Pause/continue job processing via Redis flag
- `torque:supervisor`: Generate Supervisor config file with path validation

#### Events & Notifications
- `JobPermanentlyFailed`: Event dispatched when a job exhausts all retries
- `JobFailedNotification`: Ready-made mail/array notification with credential redaction

#### Worker Features
- Pause support: Workers check `{prefix}paused` Redis key before reading new jobs
- Delayed job migration: Timer coroutine moves matured jobs from sorted set to stream
- Stale message reclamation: `XAUTOCLAIM` on startup reclaims jobs from crashed workers
- Graceful shutdown: SIGTERM/SIGINT drain in-flight jobs before exiting
- Max jobs/lifetime limits: Workers restart after configurable thresholds

### Security
- Path traversal protection on `torque:supervisor --path` (must be within app directory)
- Redis URI credential masking in console output
- Dashboard gate defaults to deny (applications must explicitly grant access)
- Queue name validation (`^[a-zA-Z0-9_\-.:]+$`) on CLI input and dead-letter retry
- Exception message truncation (1000 chars) in dead-letter stream
- Credential pattern redaction in email notifications
- PID file hardening: symlink detection, atomic write (tmp + rename)
- Gate authorization on all destructive dashboard actions (retry, purge, retryAll)

[Unreleased]: https://github.com/webpatser/torque/compare/v2.7.1...HEAD
[2.7.1]: https://github.com/webpatser/torque/compare/v2.7.0...v2.7.1
[2.7.0]: https://github.com/webpatser/torque/compare/v2.6.2...v2.7.0
[2.5.1]: https://github.com/webpatser/torque/compare/v2.5.0...v2.5.1
[2.5.0]: https://github.com/webpatser/torque/compare/v2.4.0...v2.5.0
[2.4.0]: https://github.com/webpatser/torque/compare/v2.3.2...v2.4.0
[2.3.2]: https://github.com/webpatser/torque/compare/v2.3.1...v2.3.2
[2.3.1]: https://github.com/webpatser/torque/compare/v2.3.0...v2.3.1
[2.2.1]: https://github.com/webpatser/torque/compare/v2.2.0...v2.2.1
[2.2.0]: https://github.com/webpatser/torque/compare/v2.1.0...v2.2.0
[2.1.0]: https://github.com/webpatser/torque/compare/v2.0.0...v2.1.0
[2.0.0]: https://github.com/webpatser/torque/compare/v1.4.1...v2.0.0
[1.4.1]: https://github.com/webpatser/torque/compare/v1.4.0...v1.4.1
[1.4.0]: https://github.com/webpatser/torque/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/webpatser/torque/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/webpatser/torque/compare/v1.1.2...v1.2.0
[1.1.2]: https://github.com/webpatser/torque/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/webpatser/torque/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/webpatser/torque/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/webpatser/torque/compare/v0.18.4...v1.0.0
[0.18.4]: https://github.com/webpatser/torque/compare/v0.18.3...v0.18.4
[0.18.3]: https://github.com/webpatser/torque/compare/v0.18.2...v0.18.3
[0.18.2]: https://github.com/webpatser/torque/compare/v0.18.1...v0.18.2
[0.18.1]: https://github.com/webpatser/torque/compare/v0.18.0...v0.18.1
[0.18.0]: https://github.com/webpatser/torque/compare/v0.17.3...v0.18.0
[0.17.3]: https://github.com/webpatser/torque/compare/v0.17.2...v0.17.3
[0.17.2]: https://github.com/webpatser/torque/compare/v0.17.1...v0.17.2
[0.17.1]: https://github.com/webpatser/torque/compare/v0.17.0...v0.17.1
[0.17.0]: https://github.com/webpatser/torque/compare/v0.16.7...v0.17.0
[0.16.7]: https://github.com/webpatser/torque/compare/v0.16.6...v0.16.7
[0.16.6]: https://github.com/webpatser/torque/compare/v0.16.5...v0.16.6
[0.16.5]: https://github.com/webpatser/torque/compare/v0.16.4...v0.16.5
[0.16.4]: https://github.com/webpatser/torque/compare/v0.16.3...v0.16.4
[0.16.3]: https://github.com/webpatser/torque/compare/v0.16.2...v0.16.3
[0.16.2]: https://github.com/webpatser/torque/compare/v0.16.1...v0.16.2
[0.16.1]: https://github.com/webpatser/torque/compare/v0.16.0...v0.16.1
[0.16.0]: https://github.com/webpatser/torque/compare/v0.15.0...v0.16.0
[0.15.0]: https://github.com/webpatser/torque/compare/v0.14.5...v0.15.0
[0.14.5]: https://github.com/webpatser/torque/compare/v0.14.4...v0.14.5
[0.14.4]: https://github.com/webpatser/torque/compare/v0.14.3...v0.14.4
[0.14.3]: https://github.com/webpatser/torque/compare/v0.14.2...v0.14.3
[0.14.2]: https://github.com/webpatser/torque/compare/v0.14.1...v0.14.2
[0.14.1]: https://github.com/webpatser/torque/compare/v0.14.0...v0.14.1
[0.14.0]: https://github.com/webpatser/torque/compare/v0.13.0...v0.14.0
[0.13.0]: https://github.com/webpatser/torque/compare/v0.12.0...v0.13.0
[0.12.0]: https://github.com/webpatser/torque/compare/v0.11.1...v0.12.0
[0.11.1]: https://github.com/webpatser/torque/compare/v0.11.0...v0.11.1
[0.11.0]: https://github.com/webpatser/torque/compare/v0.10.2...v0.11.0
[0.10.2]: https://github.com/webpatser/torque/compare/v0.10.1...v0.10.2
[0.10.1]: https://github.com/webpatser/torque/compare/v0.10.0...v0.10.1
[0.10.0]: https://github.com/webpatser/torque/compare/v0.9.0...v0.10.0
[0.9.0]: https://github.com/webpatser/torque/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/webpatser/torque/compare/v0.7.2...v0.8.0
[0.7.2]: https://github.com/webpatser/torque/compare/v0.7.1...v0.7.2
[0.7.1]: https://github.com/webpatser/torque/compare/v0.7.0...v0.7.1
[0.7.0]: https://github.com/webpatser/torque/compare/v0.6.2...v0.7.0
[0.6.2]: https://github.com/webpatser/torque/compare/v0.6.1...v0.6.2
[0.6.1]: https://github.com/webpatser/torque/compare/v0.6.0...v0.6.1
[0.6.0]: https://github.com/webpatser/torque/compare/v0.5.2...v0.6.0
[0.5.2]: https://github.com/webpatser/torque/compare/v0.5.1...v0.5.2
[0.5.1]: https://github.com/webpatser/torque/compare/v0.5.0...v0.5.1
[0.5.0]: https://github.com/webpatser/torque/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/webpatser/torque/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/webpatser/torque/compare/v0.2.4...v0.3.0
[0.2.4]: https://github.com/webpatser/torque/compare/v0.2.3...v0.2.4
[0.2.3]: https://github.com/webpatser/torque/compare/v0.2.2...v0.2.3
[0.2.2]: https://github.com/webpatser/torque/compare/v0.2.1...v0.2.2
[0.2.1]: https://github.com/webpatser/torque/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/webpatser/torque/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/webpatser/torque/releases/tag/v0.1.0
