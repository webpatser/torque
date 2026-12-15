<?php

declare(strict_types=1);

namespace Webpatser\Torque\Process;

use Closure;
use Fledge\Async\Redis\Connection\ReconnectingRedisLink;
use Fledge\Async\Redis\Connection\RedisTimeoutException;
use Fledge\Async\Redis\RedisClient;
use Fledge\Async\Redis\RedisException;
use Illuminate\Queue\Worker;
use Illuminate\Support\ConfigurationUrlParser;
use Webpatser\Torque\Console\TorqueWorkerCommand;
use Webpatser\Torque\Control\ControlChannel;
use Webpatser\Torque\Control\LeaderLease;
use Webpatser\Torque\Control\MasterRegistry;
use Webpatser\Torque\Control\PauseScopes;
use Webpatser\Torque\Job\CircuitBreaker;
use Webpatser\Torque\Manager\ScaleDecision;
use Webpatser\Torque\Metrics\MetricsPublisher;
use Webpatser\Torque\Queue\StreamQueue;
use Webpatser\Torque\Redis\StreamHousekeeper;
use Webpatser\Torque\Redis\UpgradeRunner;
use Webpatser\Torque\Support\DrainSettings;
use Webpatser\Torque\Support\EventLoopDriver;
use Webpatser\Torque\Support\LegacyConfig;
use Webpatser\Torque\Support\LongWaitGate;
use Webpatser\Torque\Support\Narrow;
use Webpatser\Torque\Support\NodeConfig;
use Webpatser\Torque\Support\NodeName;
use Webpatser\Torque\Support\ProcessInspector;
use Webpatser\Torque\Support\StreamQueueResolver;
use Webpatser\Torque\Support\WorkerId;
use Webpatser\Torque\Telemetry\OtelBridge;
use Webpatser\Torque\Worker\WorkerProcess;

use function Fledge\Async\Redis\createRedisClient;
use function Fledge\Async\Redis\createRedisConnector;

/**
 * Forks N worker processes and monitors them.
 *
 * The master process installs SIGTERM/SIGINT handlers to gracefully shut down
 * all children, and a SIGCHLD handler to reap zombies. If a worker exits
 * unexpectedly (and no stop was requested), the master respawns a replacement.
 */
final class MasterProcess
{
    /** `Memcached::OPT_CONNECT_TIMEOUT`, in ms. By value: the extension is optional. */
    private const int MEMCACHED_OPT_CONNECT_TIMEOUT = 14;

    /** `Memcached::OPT_POLL_TIMEOUT`, in ms. */
    private const int MEMCACHED_OPT_POLL_TIMEOUT = 8;

    /**
     * Compare-and-delete: remove the key only while it still holds the exact
     * value the caller judged. Used by {@see clearStaleDrainPause()} so a
     * drain (or a deliberate `torque:pause`) written between the read and the
     * delete is never swallowed.
     */
    private const LUA_DELETE_IF_EQUAL = <<<'LUA'
if redis.call('GET', KEYS[1]) == ARGV[1] then
    return redis.call('DEL', KEYS[1])
end
return 0
LUA;

    /** @var array<int, true> Map of child PIDs to `true`. */
    public private(set) array $workerPids = [];

    /** @var array<int, true> PIDs being scaled down, should not be respawned on exit. */
    private array $scalingDownPids = [];

    private bool $shouldStop = false;

    /**
     * Drain coordination, written by the SIGUSR2 handler and read by the
     * monitor loop. The signal handler stays minimal; the monitor tick
     * promotes the request into the {@see $draining} timer.
     */
    private bool $drainRequested = false;

    private bool $draining = false;

    private ?float $drainStartedAt = null;

    /** Whether {@see beginDrain()} wrote this master's drain key, which {@see endDrain()} removes. */
    private bool $drainKeyWritten = false;

    /** This master's node name, resolved once, see {@see node()}. */
    private ?string $node = null;

    /** This master's id, generated once, see {@see masterId()}. */
    private ?string $masterId = null;

    /** Seconds a host stays in `{prefix}metrics:live`, as {@see MetricsPublisher} writes it. */
    private const int LIVE_HOST_WINDOW_SECONDS = 30;

    /** Registry `state` values, see {@see registryState()}. */
    public const string STATE_STARTING = 'starting';

    public const string STATE_RUNNING = 'running';

    public const string STATE_DRAINING = 'draining';

    public const string STATE_STOPPING = 'stopping';

    /** Environment variable a supervisor sets to mark this master as supervised, see {@see supervisedFromEnvironment()}. */
    public const string SUPERVISED_ENV = 'TORQUE_SUPERVISED';

    /** Seconds between two registry heartbeats while the state does not change; the record lives {@see MasterRegistry::RECORD_TTL_SECONDS}. */
    private const int REGISTRY_PUBLISH_INTERVAL = 5;

    /** Unix time this master started, for the registry record. */
    private ?int $startedAt = null;

    /** Whether the monitor loop has been entered: before that the record reads `starting`. */
    private bool $monitoring = false;

    /** Unix time of the next registry heartbeat, null before the first. */
    private ?int $registryDueAt = null;

    /** The state written by the last registry publish. */
    private ?string $publishedState = null;

    /** Whether a supervisor owns this master's respawn, resolved once. */
    private ?bool $supervised = null;

    /** The installed Torque version, resolved once. */
    private ?string $version = null;

    /**
     * Whether this master held the fleet-wide leader lease at its last
     * maintenance tick. Only the leader runs the cluster duties
     * ({@see handleClusterDuties()}); a Redis error reads as not leader.
     */
    public private(set) bool $isLeader = false;

    /** @var array<string, true> Cluster duties whose last Redis call failed, logged once per outage. */
    private array $failingClusterDuties = [];

    /**
     * This master's worker groups by name, built once from the config, see
     * {@see groups()}. Each carries its queues, target, slots, autoscaler and
     * its own respawn, backoff and fast-death state.
     *
     * @var non-empty-array<string, WorkerGroup>|null
     */
    private ?array $groups = null;

    /**
     * Child PID => name of its group. The master decides a worker's group
     * from this map, never from Redis. A PID missing here (none in production)
     * counts toward the first group.
     *
     * @var array<int, string>
     */
    public private(set) array $workerGroup = [];

    private ?MetricsPublisher $metricsPublisher = null;

    /**
     * The exclusive master lock (flock on storage/torque.lock), held for the
     * process lifetime. Mutual exclusion between masters lives here, not in
     * pgrep sweeps: the kernel releases the lock on any exit, including
     * SIGKILL. During a takeover the old master still holds it, so the
     * replacement acquires it lazily from the monitor loop once the old
     * master exits.
     *
     * A flock belongs to the open file, which a fork shares, so the handle is
     * close-on-exec: a worker or alert child outliving the master must not
     * keep the lock from the next one.
     *
     * @var resource|null
     */
    private $lockHandle = null;

    /** Whether this master has written (and thus owns) the PID file. */
    private bool $ownsPidFile = false;

    /**
     * Unix timestamp of the next Redis housekeeping run, or null when
     * housekeeping has not run yet (which makes the first monitor tick after
     * start run it immediately, so a restart after an incident cleans up
     * without waiting out a full interval).
     */
    private ?int $housekeepingDueAt = null;

    /** Seconds between long-wait checks. */
    private const int LONG_WAIT_CHECK_INTERVAL = 30;

    /** Clock time of the next long-wait check, null before the first. */
    private ?float $longWaitDueAt = null;

    private ?LongWaitGate $longWaitGate = null;

    /** Seconds an alert child may take, unless `long_wait_alert_seconds` says otherwise. */
    private const int LONG_WAIT_ALERT_SECONDS = 60;

    /** Seconds past that limit before the master kills a child that did not end itself. */
    private const int LONG_WAIT_ALERT_KILL_SLACK = 5;

    /** Alert children at once; a queue over the cap gets its turn at a later check. */
    private const int LONG_WAIT_ALERT_MAX_CHILDREN = 4;

    /** Seconds after a failed alert before the next one, instead of the cooldown. */
    private const int LONG_WAIT_ALERT_RETRY_SECONDS = 300;

    /**
     * Running alert children, which are no workers: never counted, never respawned.
     *
     * @var array<int, array{queue: string, killAt: int, killed: bool}>
     */
    public private(set) array $longWaitAlerts = [];

    /** @var array<string, string> Where the housekeeper's capped sweep continues at the next run. */
    private array $redeliveryCursors = [];

    /** Rolling throughput state for the aggregate metrics publisher. */
    private ?int $lastAggregateJobsTotal = null;

    /** Failure counter at the previous publish, for the failed-jobs delta. */
    private ?int $lastAggregateJobsFailed = null;

    /**
     * Per-stream cumulative counters at the previous publish.
     *
     * @var array<string, array{0: int, 1: int}>|null
     */
    private ?array $lastAggregatePerQueue = null;

    /**
     * Per-job-class cumulative counters at the previous publish.
     *
     * @var array<string, array{0: int, 1: int, 2: float, 3: float}>|null
     */
    private ?array $lastAggregatePerJob = null;

    /**
     * Per-worker cumulative counters at the previous publish, keyed by worker id.
     *
     * Per-host deltas are folded from per-worker deltas rather than diffed from
     * a host total. A host runs many workers, and one of them rotating resets
     * its counters, which drops the host sum; clamping that at zero would
     * silently drop this host's jobs for as long as the sum took to climb back.
     * With `max_worker_lifetime` at a day that happens daily.
     *
     * A worker id seen for the first time records a baseline and contributes
     * nothing, so a master taking over a running fleet does not dump every
     * worker's lifetime counter into a single bucket.
     *
     * @var array<string, array{0: int, 1: int}>|null
     */
    private ?array $lastWorkerCounters = null;

    /** Stream depth probe for the pending gauge, opened once and reused. */
    private ?StreamQueue $depthProbe = null;

    private ?float $lastAggregateAt = null;

    /** @var array<int, int> Child PID => unix time it was spawned, for the stall watchdog. */
    private array $workerSpawnedAt = [];

    /** @var array<int, true> PIDs the watchdog has already sent SIGKILL, awaiting their reap. */
    private array $stallKilledPids = [];

    /** Start of the previous monitor tick, for spotting time the master itself lost. */
    private ?float $watchdogLastTickAt = null;

    /** No heartbeat counts as older than this: the last moment the master itself lost time. */
    private int $watchdogBaseline = 0;

    /** Unix time of the next heartbeat check; ticks run ten times more often. */
    private float $watchdogNextCheckAt = 0.0;

    /** Current number of running worker processes. */
    public int $workerCount {
        get => count($this->workerPids);
    }

    /**
     * A worker that ends within this many seconds of its spawn, other than by an
     * orderly stop, died young: the exec failed, the app threw while booting, or
     * a setting it cannot start on. Respawning it at once would only repeat that.
     * Counted per group, see {@see WorkerGroup::recordExit()}.
     */
    public const int FAST_DEATH_SECONDS = WorkerGroup::FAST_DEATH_SECONDS;

    /** Consecutive fast deaths, within one group, after which the master logs an error. */
    public const int FAST_DEATHS_BEFORE_ERROR = WorkerGroup::FAST_DEATHS_BEFORE_ERROR;

    /** Field in this host's `metrics:live:{host}` hash that `torque:status` reads. */
    public const string PENDING_RESPAWNS_FIELD = 'pending_respawns';

    /** The owed-respawn count last written to Redis. */
    private int $publishedPendingRespawns = 0;

    /** Clock time an ongoing autoscale failure was last logged, null while autoscaling works. */
    private ?float $autoscaleFailureLoggedAt = null;

    /** Seconds between two log lines for the same ongoing autoscale failure. */
    private const int AUTOSCALE_FAILURE_LOG_INTERVAL = 300;

    /** Master-side client for the pause read and the owed-respawn field. */
    private ?RedisClient $masterRedis = null;

    /** The OpenTelemetry bridge, null while `metrics.otel` is off or fledge-apm binds no MeterProvider. */
    private ?OtelBridge $otel = null;

    private bool $otelResolved = false;

    /** Clock time of the next breaker read for the circuit gauge, null before the first. */
    private ?float $otelCircuitsDueAt = null;

    /** Seconds between two breaker reads for the circuit gauge. */
    private const int OTEL_CIRCUIT_CHECK_INTERVAL = 5;

    /**
     * Forks the process: `pcntl_fork()` in production, replaced by a test to play the kernel.
     *
     * @var Closure(): int
     */
    private Closure $fork;

    private readonly string $artisanPath;

    /** The binary a worker is exec'd with: `PHP_BINARY`, replaced by a test to make the exec fail. */
    private string $phpBinary = PHP_BINARY;

    /**
     * @param  array<string, mixed>  $config  Merged Torque config.
     * @param  Closure(string): void  $logger  Callback for outputting status messages.
     * @param  (Closure(string): void)|null  $errorLogger  Callback for a refusal to start, `$logger` when null.
     */
    public function __construct(
        private readonly array $config,
        private readonly Closure $logger,
        private readonly ?int $takeoverPid = null,
        private readonly ?Closure $errorLogger = null,
    ) {
        $this->artisanPath = base_path('artisan');
        $this->fork = pcntl_fork(...);
    }

    /**
     * A section of the Torque config (`redis`, `metrics`, ...), empty when unset.
     *
     * @return array<string, mixed>
     */
    private function configSection(string $key): array
    {
        return Narrow::map($this->config[$key] ?? null);
    }

    /**
     * The node this master runs as: the `node` key of the resolved config
     * `torque:start` hands in, else the process-wide {@see NodeName::current()}.
     * Read once, so the name cannot change under a running master.
     */
    public function node(): string
    {
        if ($this->node !== null) {
            return $this->node;
        }

        $configured = trim(Narrow::string($this->config['node'] ?? null));

        return $this->node = $configured !== '' && NodeName::isValid($configured)
            ? $configured
            : NodeName::current();
    }

    /**
     * This master's id, `{node}-{pid}-{hex8}`, generated on first use and
     * fixed for the process lifetime. Its workers carry it in the `master`
     * field of their hash, which is how this master tells its own fleet from
     * another host's whose PIDs happen to collide.
     */
    public function masterId(): string
    {
        if ($this->masterId !== null) {
            return $this->masterId;
        }

        $id = $this->node().'-'.(int) getmypid().'-'.bin2hex(random_bytes(4));
        assert(MasterRegistry::isValidMasterId($id));

        return $this->masterId = $id;
    }

    private function redisUri(): string
    {
        return Narrow::string($this->configSection('redis')['uri'] ?? null, 'redis://127.0.0.1:6379');
    }

    private function redisPrefix(): string
    {
        return Narrow::string($this->configSection('redis')['prefix'] ?? null, 'torque:');
    }

    /**
     * This master's worker groups by name, in declaration order, built once.
     *
     * From the `groups` key `torque:start` hands in (the `NodeConfig::groups()`
     * list). Without it, one implicit group named `default` over the flat
     * `queues`, `workers`, `slots_per_worker` and `autoscale`, so a master
     * configured the way it was before groups existed runs exactly as before.
     *
     * @return non-empty-array<string, WorkerGroup>
     */
    private function groups(): array
    {
        if ($this->groups !== null) {
            return $this->groups;
        }

        $groups = [];

        foreach ($this->groupConfigs() as $group) {
            $groups[$group['name']] = WorkerGroup::fromConfig($group, $this->redisUri());
        }

        return $this->groups = $groups;
    }

    /**
     * @return non-empty-list<array{name: string, queues: list<string>, workers: int, slots_per_worker: int, autoscale: array<string, mixed>}>
     */
    private function groupConfigs(): array
    {
        $configured = $this->config['groups'] ?? null;

        if (is_array($configured) && $configured !== [] && ! array_is_list($configured)) {
            // The validated map of NodeConfig::resolve() rather than the list.
            $configured = NodeConfig::groups($this->config);
        }

        if (! is_array($configured) || $configured === []) {
            return [[
                'name' => NodeConfig::DEFAULT_GROUP,
                'queues' => self::queueList($this->config['queues'] ?? null),
                'workers' => Narrow::int($this->config['workers'] ?? null, 4),
                'slots_per_worker' => Narrow::int($this->config['slots_per_worker'] ?? null, 50),
                'autoscale' => $this->configSection('autoscale'),
            ]];
        }

        $groups = [];

        foreach ($configured as $entry) {
            $entry = Narrow::map($entry);
            $name = Narrow::string($entry['name'] ?? null);

            if (preg_match(NodeConfig::GROUP_NAME_PATTERN, $name) !== 1 || isset($groups[$name])) {
                throw new \InvalidArgumentException("Invalid or duplicate worker group name [{$name}].");
            }

            $groups[$name] = [
                'name' => $name,
                'queues' => self::queueList($entry['queues'] ?? null),
                'workers' => max(0, Narrow::int($entry['workers'] ?? null, 4)),
                'slots_per_worker' => Narrow::int($entry['slots_per_worker'] ?? null, 50),
                'autoscale' => Narrow::map($entry['autoscale'] ?? null),
            ];
        }

        return array_values($groups);
    }

    /**
     * A `queues` setting as a list of names: entries may hold several names
     * separated by commas, as `--queues` passes them. Nothing reads as `default`.
     *
     * @return non-empty-list<string>
     */
    private static function queueList(mixed $value): array
    {
        $queues = [];

        foreach ((array) ($value ?? ['default']) as $entry) {
            foreach (explode(',', Narrow::string($entry)) as $queue) {
                $queue = trim($queue);

                if ($queue !== '') {
                    $queues[] = $queue;
                }
            }
        }

        $queues = array_values(array_unique($queues));

        return $queues === [] ? ['default'] : $queues;
    }

    /** The group a PID was spawned into; a PID missing from the map counts toward the first. */
    private function groupOf(int $pid): WorkerGroup
    {
        return $this->groups()[$this->workerGroup[$pid] ?? ''] ?? $this->firstGroup();
    }

    /** The first group, which a caller that names none means: the only one on a master without groups. */
    private function firstGroup(): WorkerGroup
    {
        $groups = $this->groups();

        return $groups[array_key_first($groups)];
    }

    /**
     * The live children of one group.
     *
     * @return array<int, true>
     */
    private function groupPids(WorkerGroup $group): array
    {
        return array_filter(
            $this->workerPids,
            fn (int $pid): bool => $this->groupOf($pid) === $group,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /** Respawns owed across all groups. */
    private function pendingRespawns(): int
    {
        return array_sum(array_map(static fn (WorkerGroup $group): int => $group->pendingRespawns, $this->groups()));
    }

    /** Whether any group autoscales. */
    private function autoscaleEnabled(): bool
    {
        return array_any($this->groups(), static fn (WorkerGroup $group): bool => $group->autoScaler !== null);
    }

    /**
     * A log line about one group: tagged with the group's name once the master
     * has more than one group or one not named `default`, so a master without
     * groups logs exactly what it did before. A `WARN ` prefix stays first.
     */
    private function groupMessage(WorkerGroup $group, string $message): string
    {
        if (! $this->labelsGroups()) {
            return $message;
        }

        $tag = "[group {$group->name}]";

        return str_starts_with($message, 'WARN ')
            ? 'WARN '.$tag.' '.substr($message, 5)
            : $tag.' '.$message;
    }

    /** Whether this master has more than one group or one not named `default`. */
    private function labelsGroups(): bool
    {
        $groups = $this->groups();

        return count($groups) > 1 || array_key_first($groups) !== NodeConfig::DEFAULT_GROUP;
    }

    private function logGroup(WorkerGroup $group, string $message): void
    {
        ($this->logger)($this->groupMessage($group, $message));
    }

    /** Seconds a master-side Redis read waits when `redis.read_timeout_seconds` is not set, as in a worker. */
    private const float DEFAULT_READ_TIMEOUT = 30.0;

    /**
     * `redis.read_timeout_seconds` for the master's long-lived clients, null
     * when zero or less (wait forever).
     *
     * Without one, a reply lost to a half-open socket blocks this synchronous
     * loop, and with it reaping, respawns and the watchdog, until TCP gives up.
     */
    private function readTimeout(): ?float
    {
        $seconds = Narrow::float($this->configSection('redis')['read_timeout_seconds'] ?? null, self::DEFAULT_READ_TIMEOUT);

        return $seconds > 0 ? $seconds : null;
    }

    private function makeMetricsPublisher(): MetricsPublisher
    {
        return new MetricsPublisher(
            redisUri: $this->redisUri(),
            prefix: $this->redisPrefix(),
            settings: $this->configSection('metrics'),
            readTimeout: $this->readTimeout(),
        );
    }

    /**
     * The master's own client, with the read timeout; dropped after a failure
     * so the next tick connects afresh.
     */
    private function masterRedis(): RedisClient
    {
        $timeout = $this->readTimeout();

        return $this->masterRedis ??= $timeout !== null
            ? new RedisClient(new ReconnectingRedisLink(createRedisConnector($this->redisUri()), readTimeout: $timeout))
            : createRedisClient($this->redisUri());
    }

    /**
     * The stream depth probe, built from the same settings as
     * {@see StreamQueueResolver::make()} plus the read timeout.
     */
    private function makeDepthProbe(): StreamQueue
    {
        return new StreamQueue(
            redisUri: $this->redisUri(),
            default: 'default',
            prefix: $this->redisPrefix(),
            consumerGroup: Narrow::string($this->config['consumer_group'] ?? null, 'torque'),
            cluster: Narrow::bool($this->configSection('redis')['cluster'] ?? null),
            serializer: Narrow::string($this->config['serializer'] ?? null, 'json'),
            readTimeout: $this->readTimeout(),
        );
    }

    /**
     * Fork worker processes and enter the monitoring loop.
     *
     * Returns the process exit code (0 for clean shutdown).
     */
    public function start(): int
    {
        // Fixed before anything forks or writes to Redis; an invalid group
        // config throws here, before a lock or a PID file exists.
        $this->masterId();
        $this->groups();

        $this->warnIfLegacyConfig();

        // First of all: the check only reads, so a refusal leaves no lock, PID
        // file or worker behind, and a refused reload leaves the old master be.
        if (! $this->upgradePathAllowed()) {
            return 1;
        }

        pcntl_async_signals(true);

        if ($this->takeoverPid === null) {
            // Normal start: mutual exclusion up front. The lock, not a pgrep
            // sweep, decides whether another master is running.
            if (! $this->tryAcquireMasterLock()) {
                // Either a live master holds the flock, or the lock file is
                // unopenable (tryAcquireMasterLock logged the specifics).
                ($this->logger)('Could not acquire the master lock (is another master running?); refusing to start.');

                return 1;
            }

            // Write PID file so torque:stop/status can find us.
            $this->writePidFile();
            $this->ownsPidFile = true;
        }
        // Takeover: the old master still holds the lock and the PID file.
        // Both are claimed later: the lock lazily once the old master exits,
        // the PID file only after this master's own fleet proves healthy
        // (see the takeover block below), so a broken deploy aborts the
        // reload instead of draining a healthy fleet into an outage.

        // Graceful shutdown: forward signal to all children.
        pcntl_signal(SIGTERM, function () {
            $this->requestStop();
        });

        pcntl_signal(SIGINT, function () {
            $this->requestStop();
        });

        // Graceful drain: stop pickup, wait reload_pause_seconds for in-flight
        // jobs to finish, then SIGTERM workers. Used by `torque:reload`. The
        // handler stays trivial because the sync-signal path (Linux) reads
        // the flag from `pcntl_sigtimedwait` and the async path (macOS)
        // delivers into this same closure.
        pcntl_signal(SIGUSR2, function () {
            $this->drainRequested = true;
        });

        // From here on this master is listed in the registry; every way out
        // of start() removes the record and gives up the leader lease.
        $this->startedAt = time();
        $this->handleRegistryTick();

        try {
            return $this->startFleet();
        } finally {
            $this->leaveCluster();
        }
    }

    /**
     * The part of {@see start()} after the lock, the PID file and the signal
     * handlers: spawn the fleet, run the takeover handshake and supervise.
     */
    private function startFleet(): int
    {
        $this->warnIfPaused();
        $this->runDataUpgrade();

        $this->prepareHeartbeatDirectory();
        $this->warnIfCacheCanStall();

        $groups = $this->groups();
        $numWorkers = array_sum(array_map(static fn (WorkerGroup $group): int => $group->target, $groups));

        ($this->logger)("Starting {$numWorkers} worker processes...");

        foreach ($groups as $group) {
            if ($this->labelsGroups()) {
                $this->logGroup($group, "{$group->target} worker(s) on ".implode(',', $group->queues)." with {$group->slots} slots each.");
            }

            for ($i = 0; $i < $group->target; $i++) {
                $this->spawnWorker($group);
            }
        }

        if ($this->takeoverPid !== null) {
            // Takeover handshake: only a demonstrably live fleet may take the
            // PID file. The flip is the readiness signal torque:reload polls,
            // so it must mean "the new fleet is processing", not "forks ran".
            if (! $this->waitForOwnFleetReady()) {
                ($this->logger)('Takeover aborted: no worker heartbeat within the readiness window. Old master left untouched.');
                $this->shouldStop = true;
                $this->signalChildren(SIGTERM);
                $this->monitor();

                return 1;
            }

            $this->writePidFile();
            $this->ownsPidFile = true;
            $this->signalOldMaster();
        }

        // The aggregate metrics publisher runs for every master when metrics
        // are enabled; autoscale additionally builds its scaler on top of it.
        if ($this->configSection('metrics')['enabled'] ?? true) {
            $this->metricsPublisher = $this->makeMetricsPublisher();
        }

        // Each group that autoscales carries its own scaler, built with the
        // group (see WorkerGroup::fromConfig()), with its own bounds and cooldown.
        if ($this->autoscaleEnabled()) {
            // Autoscale reads worker metrics, so it needs the publisher even
            // when the aggregate publishing itself was disabled.
            $this->metricsPublisher ??= $this->makeMetricsPublisher();

            foreach ($this->groups() as $group) {
                if ($group->autoScaler !== null) {
                    $this->logGroup($group, "Autoscaling enabled ({$group->minWorkers}-{$group->maxWorkers} workers)");
                }
            }
        }

        // No global worker-metrics wipe after the loop: workers delete their own
        // key on graceful exit and every hash carries a heartbeat TTL, so crash
        // ghosts self-expire within a minute. A wipe would also delete the
        // replacement fleet's metrics when a drained-away master exits after
        // a takeover.
        return $this->runMonitor();
    }

    /**
     * {@see monitor()}, with the PID file and this master's drain key removed
     * however the loop ends.
     *
     * The master lock needs no cleanup: the kernel releases it on exit.
     */
    private function runMonitor(): int
    {
        try {
            return $this->monitor();
        } finally {
            $this->removePidFile();
            $this->endDrain();
        }
    }

    /**
     * Spawn a single worker as a clean PHP process.
     *
     * Uses pcntl_fork() + pcntl_exec() to replace the process image entirely,
     * so the worker inherits no event loop, fiber or connection state and
     * installs its own loop driver ({@see EventLoopDriver}). Called from
     * {main} only (start() and the monitor loop, never a loop callback or a
     * fiber), and the child touches nothing but signal dispositions and its
     * mask before exec, so `Loop::afterFork()` is not needed here.
     *
     * When the exec fails (a PHP binary that is gone after an upgrade, a
     * permission change), the child is still a copy of the master: exit()
     * would run the master's shutdown functions and destructors a second
     * time, on connections it shares with the master, and the warning turned
     * into an exception would unwind it through the master's own code. It
     * writes one line to stderr, which the master shares, and kills itself
     * with SIGKILL instead ({@see execOrDie()}).
     * The master reads that as a worker that died young and respawns it on
     * the fast-death backoff ({@see handleWorkerExit()}).
     */
    private function spawnWorker(?WorkerGroup $group = null): void
    {
        $group ??= $this->firstGroup();

        // Built in the parent, so the child never generates an id of its own.
        $arguments = $this->workerArguments($group);

        $pid = ($this->fork)();

        if ($pid === -1) {
            throw new \RuntimeException('Failed to fork worker process');
        }

        if ($pid === 0) {
            // The signal mask and ignored dispositions survive fork and exec. The master
            // blocks SIGTERM/SIGINT/SIGUSR2/SIGCHLD for sigtimedwait, so clear them or the
            // worker never sees a stop signal. Reset the handlers first: a signal pending
            // while the mask is cleared would otherwise reach the master's PHP handler and
            // be lost at exec.
            foreach ([SIGTERM, SIGINT, SIGUSR2, SIGCHLD] as $signal) {
                pcntl_signal($signal, SIG_DFL);
            }
            pcntl_sigprocmask(SIG_SETMASK, []);

            // Child: immediately replace process image with a fresh PHP process.
            // This avoids inheriting any fiber, event loop or Redis state from the parent.
            self::execOrDie($this->phpBinary, $arguments, 'Worker');
        }

        // Parent process: record the child PID.
        $this->workerPids[$pid] = true;
        $this->workerGroup[$pid] = $group->name;
        $this->workerSpawnedAt[$pid] = time();
        $this->logGroup($group, "Worker spawned with PID {$pid}");
    }

    /**
     * The `artisan torque:worker` command line of one worker of a group.
     *
     * `--node` and `--master-id` give the worker this master's identity, so
     * its consumer id carries the node and its hash names the master it
     * belongs to (see {@see isOwnWorker()}). `--group` only labels its hash;
     * the master knows the group from its own PID map.
     *
     * @return list<string>
     */
    private function workerArguments(?WorkerGroup $group = null): array
    {
        $group ??= $this->firstGroup();

        return [
            $this->artisanPath,
            'torque:worker',
            '--queues='.implode(',', $group->queues),
            "--concurrency={$group->slots}",
            '--node='.$this->node(),
            '--master-id='.$this->masterId(),
            '--group='.$group->name,
        ];
    }

    /**
     * Exec in a forked child; when that fails, end the child at once with SIGKILL.
     *
     * The child is a copy of the master, so neither exit() nor an exception may
     * end it. exit() runs the master's shutdown functions and destructors again.
     * An exception is what the application's error handler makes of the warning
     * a failed pcntl_exec() raises (Laravel's turns every warning into an
     * ErrorException): it would unwind the copy through the master's own stack,
     * its `finally` blocks (removing the master's PID file), the console's error
     * rendering and an exit with status 0, which reads as an orderly stop. So the
     * warning is muted here and the reason goes to stderr, which the master shares.
     *
     * @param  list<string>  $arguments
     */
    private static function execOrDie(string $binary, array $arguments, string $what): never
    {
        set_error_handler(static fn (): bool => true);

        try {
            pcntl_exec($binary, $arguments);
        } catch (\Throwable) {
            // Only a handler set before ours could throw; the outcome is the same.
        }

        @fwrite(STDERR, "[Torque] {$what} exec of {$binary} failed: ".pcntl_strerror(pcntl_get_last_error())."\n");
        posix_kill((int) getmypid(), SIGKILL);

        exit(1); // Not reached: SIGKILL cannot be handled.
    }

    /**
     * {@see spawnWorker()} for a running master: a failed fork is logged, not thrown.
     *
     * Only the initial spawn in {@see start()} lets the failure end the process.
     */
    private function trySpawnWorker(WorkerGroup $group): bool
    {
        try {
            $this->spawnWorker($group);
        } catch (\RuntimeException) {
            $errno = pcntl_get_last_error();
            $this->logGroup($group, 'WARN Worker fork failed ('.($errno === 0 ? 'no error code' : pcntl_strerror($errno)).'); the master keeps supervising.');

            return false;
        }

        return true;
    }

    /**
     * Add a worker to a group (a replacement or a scale-up), or owe it when
     * the fork fails. Without a group, the first (on a master without groups,
     * the only one).
     *
     * While the group already owes respawns the new one joins its queue, so
     * the backoff that is running is kept.
     */
    private function respawnWorker(?WorkerGroup $group = null): void
    {
        $group ??= $this->firstGroup();

        if ($group->hasPendingRespawns()) {
            $group->oweRespawn();

            return;
        }

        if (! $this->trySpawnWorker($group)) {
            $group->oweRespawn();
            $this->deferRespawn($group, microtime(true));
        }
    }

    /**
     * Retry owed respawns once their backoff has passed, at most one fork per
     * group per tick, so a group in a crash loop never delays another.
     *
     * The clock is injectable so it can be exercised without the monitor loop.
     */
    private function retryPendingRespawns(?float $now = null): void
    {
        if ($this->pendingRespawns() === 0) {
            return;
        }

        if ($this->shouldStop) {
            foreach ($this->groups() as $group) {
                $group->dropPendingRespawns();
            }

            return;
        }

        // A draining fleet is paused and about to be stopped: a worker forked
        // now would only be terminated. Kept owed; the stop drops them.
        if ($this->draining || $this->drainRequested) {
            return;
        }

        $now ??= microtime(true);

        foreach ($this->groups() as $group) {
            if (! $group->respawnDue($now)) {
                continue;
            }

            if (! $this->trySpawnWorker($group)) {
                $this->deferRespawn($group, $now);

                continue;
            }

            $group->recordRespawn();
        }
    }

    private function deferRespawn(WorkerGroup $group, float $now): void
    {
        $backoff = $group->deferRespawn($now);
        $this->logGroup($group, "{$group->pendingRespawns} worker respawn(s) owed; retrying in {$backoff}s.");
    }

    /**
     * Drop everything kept per child once it has been reaped.
     *
     * Its heartbeat file goes too: nothing else removes it after a SIGKILL, and
     * the kernel may hand the PID to a later worker.
     */
    private function forgetWorker(int $pid): void
    {
        unset($this->workerPids[$pid], $this->workerGroup[$pid], $this->workerSpawnedAt[$pid], $this->stallKilledPids[$pid]);

        if (self::loopStallKillSeconds($this->config) > 0) {
            @unlink(self::heartbeatPath($pid));
        }
    }

    /**
     * Monitor child processes, reaping exits and respawning as needed.
     *
     * Runs until all children have exited (either from a stop signal or
     * because they hit their max_jobs / max_lifetime limits).
     */
    private function monitor(): int
    {
        // Prefer synchronous signal delivery so SIGCHLD and stop signals wake
        // the master instantly, instead of waiting up to 100ms for the next
        // usleep() tick. pcntl_sigtimedwait is POSIX but unavailable on macOS
        // (sigtimedwait was never implemented there), so fall back to async
        // signals + usleep on platforms that don't have it.
        $syncSignals = function_exists('pcntl_sigtimedwait');
        $this->monitoring = true;

        if ($syncSignals) {
            pcntl_async_signals(false);
            pcntl_sigprocmask(SIG_BLOCK, [SIGTERM, SIGINT, SIGCHLD, SIGUSR2]);
        }

        // Run maintenance (lease self-heal, aggregate metrics, autoscale)
        // every ~10 iterations (~1 second at 100ms wait).
        $maintenanceTick = 0;

        // Owed respawns keep the loop alive: a fork failure on the last worker
        // must not end supervision.
        while (! empty($this->workerPids) || ($this->pendingRespawns() > 0 && ! $this->shouldStop)) {
            if ($syncSignals) {
                $info = [];
                $sig = \pcntl_sigtimedwait([SIGTERM, SIGINT, SIGCHLD, SIGUSR2], $info, 0, 100_000_000);

                if ($sig === SIGTERM || $sig === SIGINT) {
                    $this->requestStop();
                } elseif ($sig === SIGUSR2) {
                    $this->drainRequested = true;
                }
            } else {
                // Async signal handlers registered in start() handle SIGTERM
                // and SIGINT; usleep is interruptible by signals so it wakes
                // early when one arrives.
                usleep(100_000);
            }

            // Reap every exited child (SIGCHLD coalesces, one delivery may
            // cover multiple exits).
            while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
                $status = Narrow::int($status);

                if (isset($this->longWaitAlerts[$pid])) {
                    $this->forgetLongWaitAlert($pid, $status);

                    continue;
                }

                $this->handleWorkerExit($pid, $status);
            }

            $this->resetFastDeathsOnSurvivor();
            $this->retryPendingRespawns();

            $this->superviseLongWaitAlerts();

            // Promote a SIGUSR2 drain request into an active drain timer
            // and fire its watchdog if the grace period has elapsed.
            $this->handleDrainTick();

            // Also while draining or stopping: a stalled worker cannot act on the
            // SIGTERM, and would hold this master open until a supervisor gave up.
            $this->handleWatchdogTick();

            if (++$maintenanceTick >= 10) {
                $maintenanceTick = 0;
                $maintenanceWall = microtime(true);
                $maintenanceMonotonic = hrtime(true);

                $this->maintainLease();

                // Leader lease first, then remote commands, so a stop or drain
                // received now already shows in the record published next.
                // Cluster duties right after the lease decision: the control,
                // registry and aggregate ticks can each block up to the Redis
                // read timeout, longer than the lease lives.
                $this->maintainLeadership();
                $this->handleClusterDuties();
                $this->handleControlTick();
                $this->handleRegistryTick();

                $this->publishAggregateMetrics();
                $this->publishOtelMetrics();

                if ($this->autoscaleEnabled()) {
                    $this->evaluateAutoscale();
                }

                $this->discountMaintenanceTime($maintenanceWall, $maintenanceMonotonic);
            }
        }

        ($this->logger)('All workers exited. Master shutting down.');

        return 0;
    }

    /**
     * Log a reaped worker's end and replace it, on the fast-death backoff when it died young.
     *
     * A worker that ends within {@see FAST_DEATH_SECONDS} of its spawn, other than
     * by an orderly stop (status 0, or 12 for the memory limit) or a kill of this
     * master's watchdog, is owed instead of respawned at once: the wait starts at
     * 1 second and doubles per fast death up to {@see WorkerGroup::RESPAWN_BACKOFF_MAX}, logged
     * once per step. A fleet whose workers cannot start (a stale PHP binary after
     * an upgrade, a boot exception, an unusable FLEDGE_EVENT_LOOP in .env) thus
     * forks a few times a minute instead of ten times a second. After
     * {@see FAST_DEATHS_BEFORE_ERROR} in a row the master logs an error naming the
     * last status; it keeps supervising, as it does after failed forks. A job that
     * times out within the first seconds of a worker also ends it with status 1
     * and counts as a fast death: the backoff then only slows the replacement.
     *
     * All of this is per group: the replacement joins the group of the worker
     * that ended, and a crash loop in one group leaves the others' respawns alone.
     *
     * The clock is injectable so it can be exercised without the monitor loop.
     */
    private function handleWorkerExit(int $pid, int $status, ?float $now = null): void
    {
        $now ??= microtime(true);
        $spawnedAt = $this->workerSpawnedAt[$pid] ?? null;
        $killedByWatchdog = isset($this->stallKilledPids[$pid]);

        // Read before the worker is forgotten: the replacement joins the same group.
        $group = $this->groupOf($pid);

        $this->forgetWorker($pid);

        $ending = self::describeExit($status);
        $this->logGroup($group, "Worker PID {$pid} {$ending}");

        // Workers being scaled down should not be respawned.
        if (isset($this->scalingDownPids[$pid])) {
            unset($this->scalingDownPids[$pid]);
            $this->logGroup($group, "Scaled-down worker PID {$pid} drained and exited.");

            return;
        }

        if ($this->shouldStop) {
            return;
        }

        $exit = $group->recordExit($spawnedAt, $killedByWatchdog || self::isOrderlyStop($status), $now);

        if (! $exit['fastDeath']) {
            if ($exit['resetRun']) {
                $this->logRecovery($group, $pid);
            }

            $this->logGroup($group, 'Respawning replacement worker...');
            $this->respawnWorker($group);

            return;
        }

        if ($exit['backoffChanged']) {
            $this->logGroup($group, sprintf(
                'WARN Worker PID %d %s %.1fs after its spawn; respawning in %ss (doubling per worker that dies within %ds, up to %ss).',
                $pid, $ending, (float) $exit['age'], $exit['backoff'], WorkerGroup::FAST_DEATH_SECONDS, WorkerGroup::RESPAWN_BACKOFF_MAX,
            ));
        }

        if ($exit['reachedErrorThreshold']) {
            ($this->errorLogger ?? $this->logger)($this->groupMessage($group, sprintf(
                '%d workers in a row died within %ds of their spawn; the last, PID %d, %s (%s). Workers are respawned on a backoff of up to %ss until one runs longer.',
                $group->fastDeaths, WorkerGroup::FAST_DEATH_SECONDS, $pid, $ending, self::fastDeathHint($status), WorkerGroup::RESPAWN_BACKOFF_MAX,
            )));
        }
    }

    /**
     * End a group's run of fast deaths once a worker of that group spawned
     * during it has run {@see FAST_DEATH_SECONDS}.
     *
     * Only such a worker shows the cause is gone: a worker spawned before the run
     * started proves nothing about the ones that keep dying.
     */
    private function resetFastDeathsOnSurvivor(?float $now = null): void
    {
        foreach ($this->groups() as $group) {
            if ($group->fastDeaths === 0) {
                continue;
            }

            $spawnedAt = [];

            foreach (array_keys($this->groupPids($group)) as $pid) {
                $spawnedAt[$pid] = $this->workerSpawnedAt[$pid] ?? null;
            }

            $survivor = $group->resetFastDeathsOnSurvivor($spawnedAt, $now);

            if ($survivor !== null) {
                $this->logRecovery($group, $survivor);
            }
        }
    }

    private function logRecovery(WorkerGroup $group, int $survivor): void
    {
        $this->logGroup($group, "Worker PID {$survivor} ran ".WorkerGroup::FAST_DEATH_SECONDS.'s: workers start again, respawns are immediate.');
    }

    /** An end the worker chose: 0 for an orderly stop, 12 for the memory limit. */
    private static function isOrderlyStop(int $status): bool
    {
        return pcntl_wifexited($status)
            && in_array(pcntl_wexitstatus($status), [Worker::EXIT_SUCCESS, Worker::EXIT_MEMORY_LIMIT], true);
    }

    /** What the master can tell about a worker that died young, from its status alone. */
    private static function fastDeathHint(int $status): string
    {
        return match (true) {
            pcntl_wifexited($status) && pcntl_wexitstatus($status) === TorqueWorkerCommand::EXIT_CONFIG => 'the worker refused a setting at boot, for example FLEDGE_EVENT_LOOP; its "[torque:worker] FATAL" line on stderr names it',
            pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL => 'a SIGKILL this master did not send: the exec of the PHP binary failed (a "[Torque] Worker exec" line on stderr says why, for example a PHP_BINARY gone after an upgrade) or the system killed it',
            default => 'see the worker output on stderr, for example an exception while the app boots',
        };
    }

    /** "exited (code N)", "killed by signal N (SIGNAME)" or "exited (unknown status)". */
    private static function describeExit(int $status): string
    {
        if (pcntl_wifexited($status)) {
            return 'exited (code '.pcntl_wexitstatus($status).')';
        }

        if (pcntl_wifsignaled($status)) {
            $signal = pcntl_wtermsig($status);

            return "killed by signal {$signal} (".match ($signal) {
                1 => 'SIGHUP', 2 => 'SIGINT', 6 => 'SIGABRT', 9 => 'SIGKILL',
                11 => 'SIGSEGV', 13 => 'SIGPIPE', 15 => 'SIGTERM',
                default => 'SIG'.$signal,
            }.')';
        }

        return 'exited (unknown status)';
    }

    /**
     * Kill this master's own workers whose event loop stopped.
     *
     * Only {@see $workerPids} are judged: during a takeover the old and the new
     * fleet share the heartbeat directory, and each master answers for its own.
     * A kill goes through the reaper like any other crash, which respawns unless
     * the master is stopping or the worker was being scaled down.
     */
    private function handleWatchdogTick(): void
    {
        $limit = self::loopStallKillSeconds($this->config);

        if ($limit === 0) {
            return;
        }

        $now = microtime(true);
        $firstTick = $this->watchdogLastTickAt === null;
        $gap = $firstTick ? 0.0 : $now - $this->watchdogLastTickAt;
        $this->watchdogLastTickAt = $now;

        if ($firstTick || self::watchdogShouldSkipPass($gap, $limit)) {
            [
                'baseline' => $this->watchdogBaseline,
                'nextCheckAt' => $this->watchdogNextCheckAt,
                'spawnedAt' => $this->workerSpawnedAt,
            ] = self::watchdogRebase($this->workerSpawnedAt, $now);

            if (abs($gap) >= $limit) {
                ($this->logger)(sprintf('Loop stall check skipped: the master lost %ds (sleep, a frozen VM or a clock change); heartbeats get a new %ds.', abs($gap), $limit));
            }

            return;
        }

        if ($now < $this->watchdogNextCheckAt) {
            return;
        }

        $this->watchdogNextCheckAt = $now + 1.0;

        foreach (array_keys($this->workerPids) as $pid) {
            if (isset($this->stallKilledPids[$pid])) {
                continue;
            }

            $path = self::heartbeatPath($pid);

            clearstatcache(true, $path);

            $mtime = @filemtime($path);

            $age = self::stalledHeartbeatAge(
                $mtime === false ? null : $mtime,
                $this->workerSpawnedAt[$pid] ?? (int) $now,
                $this->watchdogBaseline,
                (int) $now,
                $limit,
            );

            if ($age !== null) {
                $this->stallKilledPids[$pid] = true;
                ($this->logger)("WARN Loop stall watchdog: worker PID {$pid} heartbeat is {$age}s old (limit {$limit}s), sending SIGKILL. Its jobs are redelivered after retry_after.");
                posix_kill($pid, SIGKILL);
            }
        }
    }

    /**
     * Keep time spent waiting on Redis out of the watchdog's tick gap.
     *
     * With Redis down, a maintenance call loses seconds to its connect attempts.
     * Counted as lost time, every pass would be skipped, and the watchdog would
     * depend on Redis after all. The master really was awake for that time if both
     * clocks agree; sleep, a frozen VM or a clock step make them differ, and then
     * the gap stands.
     */
    private function discountMaintenanceTime(float $wallStartedAt, int $monotonicStartedAt): void
    {
        if ($this->watchdogLastTickAt === null) {
            return;
        }

        $this->watchdogLastTickAt = self::lastTickAfterMaintenance(
            $this->watchdogLastTickAt,
            microtime(true) - $wallStartedAt,
            (hrtime(true) - $monotonicStartedAt) / 1e9,
        );
    }

    /**
     * The previous tick's time once a maintenance call of this duration is left out.
     *
     * @see discountMaintenanceTime()
     */
    public static function lastTickAfterMaintenance(float $lastTickAt, float $wallSeconds, float $monotonicSeconds): float
    {
        return abs($wallSeconds - $monotonicSeconds) < 1.0 ? $lastTickAt + $wallSeconds : $lastTickAt;
    }

    /**
     * The watchdog state after a skipped pass, whichever way the clock moved.
     *
     * After a backward step the next check lies in the future, and a heartbeat
     * written on the new clock reads older than a spawn time from the old one, which
     * {@see stalledHeartbeatAge()} takes for a leftover. Both would turn the watchdog
     * off for the size of the step, so the check is due at once and no spawn time
     * lies ahead of the clock.
     *
     * @param  array<int, int>  $spawnedAt  Child PID => unix time it was spawned.
     * @return array{baseline: int, nextCheckAt: float, spawnedAt: array<int, int>}
     */
    public static function watchdogRebase(array $spawnedAt, float $now): array
    {
        $baseline = (int) $now;

        return [
            'baseline' => $baseline,
            'nextCheckAt' => 0.0,
            'spawnedAt' => array_map(static fn (int $at): int => min($at, $baseline), $spawnedAt),
        ];
    }

    /**
     * The WARN for a default cache store that can stall a worker into a kill, or null.
     *
     * The worker's timers read the cache synchronously (the framework's paused
     * queues, `queue:restart`, a cache-backed down state), so a blackholed cache
     * server stops the event loop for as long as the client waits. If that reaches
     * the limit the whole fleet gets killed, and again after every respawn, which
     * is the mass kill the local heartbeat files exist to prevent.
     *
     * Stores that are local or suspend say nothing, and neither does a custom or
     * composite driver, which may well be either.
     *
     * @param  array<string, mixed>  $cache  The app's `cache` config.
     * @param  array<string, mixed>  $database  The app's `database` config.
     * @param  int  $socketTimeout  The `default_socket_timeout` ini value.
     */
    public static function cacheStallWarning(array $cache, array $database, int $limit, int $socketTimeout): ?string
    {
        $name = Narrow::string($cache['default'] ?? null);
        $store = Narrow::map(Narrow::map($cache['stores'] ?? null)[$name] ?? null);
        $driver = Narrow::string($store['driver'] ?? null);

        if ($driver === 'database') {
            $connection = Narrow::string($store['connection'] ?? $database['default'] ?? null);
            $connections = Narrow::map($database['connections'] ?? null);
            $connectionDriver = Narrow::string(Narrow::map($connections[$connection] ?? null)['driver'] ?? null);

            if ($connectionDriver === 'sqlite' || str_starts_with($connectionDriver, 'fledge-')) {
                return null;
            }
        } elseif (! in_array($driver, ['redis', 'memcached', 'dynamodb'], true)) {
            return null;
        }

        $seconds = match ($driver) {
            'redis' => self::redisStoreTimeout($store, Narrow::map($database['redis'] ?? null), $socketTimeout),
            'memcached' => self::memcachedStoreTimeout($store),
            default => null,
        };

        if ($seconds !== null && $seconds < $limit) {
            return null;
        }

        return sprintf(
            "WARN Loop stall watchdog: worker timers read the default cache store '%s' (%s) synchronously, so a network hang can block the event loop %s. At or past loop_stall_kill_seconds (%ds) that kills every worker, and again after each respawn. Set lower timeouts on the store's connection or raise the limit. Predis on an app with php-fiberio enabled suspends instead.",
            $name,
            $driver,
            $seconds === null ? 'for a time Torque cannot determine' : sprintf('for up to %gs per attempt (connecting plus reading; retries repeat it)', $seconds),
            $limit,
        );
    }

    /**
     * How long one attempt at a Redis call can wait on a hang, or null when that is
     * unknown or unbounded.
     *
     * A cold connection waits to connect and then to read: the first reply that
     * stays away ends the attempt, be it to HELLO, AUTH, SELECT or the command. Over
     * TLS the handshake gets the connect timeout once more.
     *
     * Retries are not counted. Which failures are retried, and how often, depends on
     * the client and framework versions, not only on the config.
     *
     * phpredis takes 0 as `default_socket_timeout` for both and less than 0 as never.
     * Predis drops null and '' as unset. Its `read_write_timeout` then is
     * `default_socket_timeout`, and 0 or less means never; its `timeout` then is 5s,
     * and less than 0 means `default_socket_timeout`.
     *
     * @param  array<string, mixed>  $store
     * @param  array<string, mixed>  $redis  The `database.redis` config.
     */
    private static function redisStoreTimeout(array $store, array $redis, int $socketTimeout): ?float
    {
        $connection = $redis[Narrow::string($store['connection'] ?? null, 'default')] ?? null;

        if (! is_array($connection)) {
            return null;
        }

        try {
            $connection = (new ConfigurationUrlParser)->parseConfiguration(Narrow::map($connection));
        } catch (\InvalidArgumentException) {
            return null;
        }

        $fallback = $socketTimeout > 0 ? (float) $socketTimeout : null;

        if (($redis['client'] ?? 'phpredis') === 'predis') {
            $connection = array_filter($connection, static fn (mixed $value): bool => $value !== null && $value !== '');

            $read = Narrow::float($connection['read_write_timeout'] ?? null);
            $read = isset($connection['read_write_timeout']) ? ($read > 0 ? $read : null) : $fallback;
            $connect = Narrow::float($connection['timeout'] ?? null, 5.0);
            $connect = $connect < 0 ? $fallback : $connect;
        } else {
            $read = Narrow::float($connection['read_timeout'] ?? null);
            $read = $read < 0 ? null : ($read > 0 ? $read : $fallback);
            $connect = Narrow::float($connection['timeout'] ?? null);
            $connect = $connect < 0 ? null : ($connect > 0 ? $connect : $fallback);
        }

        if ($read === null || $connect === null) {
            return null;
        }

        return $connect * (self::redisUsesTls($connection) ? 2 : 1) + $read;
    }

    /**
     * Whether a parsed Redis connection uses TLS: by URL, which the parser reports as
     * `driver`, by `scheme`, or by a scheme in the host.
     *
     * @param  array<array-key, mixed>  $connection
     */
    private static function redisUsesTls(array $connection): bool
    {
        $schemes = [
            Narrow::string($connection['driver'] ?? null),
            Narrow::string($connection['scheme'] ?? null),
            (string) parse_url(Narrow::string($connection['host'] ?? null), PHP_URL_SCHEME),
        ];

        return array_any($schemes, static fn (string $scheme): bool => preg_match('/^(tls|ssl|rediss)/i', $scheme) === 1);
    }

    /**
     * How long one attempt at a Memcached call can wait, connecting and then polling
     * for the reply, in seconds. Null when the options do not state it: the defaults
     * live in the C library and differ per build.
     *
     * @param  array<string, mixed>  $store
     */
    private static function memcachedStoreTimeout(array $store): ?float
    {
        $options = (array) ($store['options'] ?? []);
        $connect = $options[self::MEMCACHED_OPT_CONNECT_TIMEOUT] ?? null;
        $poll = $options[self::MEMCACHED_OPT_POLL_TIMEOUT] ?? null;

        return $connect === null || $poll === null ? null : (Narrow::float($connect) + Narrow::float($poll)) / 1000;
    }

    /**
     * The effective `loop_stall_kill_seconds`, 0 when off.
     *
     * Heartbeats come once a second and an mtime only has whole seconds, so a
     * limit of 1 would kill healthy workers on ordinary timer jitter.
     *
     * @param  array<string, mixed>  $config
     */
    public static function loopStallKillSeconds(array $config): int
    {
        $setting = $config['loop_stall_kill_seconds'] ?? null;
        $seconds = is_numeric($setting) ? (int) $setting : self::derivedLoopStallKillSeconds($config);

        return $seconds > 0 ? max(2, $seconds) : 0;
    }

    /**
     * The limit used when `loop_stall_kill_seconds` is null: the longest stream
     * `retry_after` (60 for a stream that sets none), at least 300. A killed job
     * returns after its `retry_after`, so the limit never drops below it.
     *
     * @param  array<string, mixed>  $config
     */
    public static function derivedLoopStallKillSeconds(array $config): int
    {
        $streams = is_array($config['streams'] ?? null) ? $config['streams'] : [];

        $retryAfter = array_map(
            static fn (mixed $stream): int => (is_array($stream) ? max(0, Narrow::int($stream['retry_after'] ?? null)) : 0) ?: 60,
            $streams,
        );

        return max(300, $retryAfter === [] ? 0 : max($retryAfter));
    }

    /**
     * Whether the gap since the master's previous tick means it lost time itself.
     *
     * After laptop sleep, a frozen VM or a clock step every heartbeat looks old at
     * once though no worker stalled, and a pass would kill the whole fleet. A tick
     * is normally 100 ms plus a maintenance call. The threshold scales down with
     * short limits, where a smaller loss is already enough to pass the limit, and
     * caps out because any longer loss may as well be skipped: the only cost of a
     * skip is that a real stall is caught one limit later.
     */
    public static function watchdogShouldSkipPass(float $gapSeconds, int $limit): bool
    {
        return abs($gapSeconds) > clamp($limit / 2, 1.0, 5.0);
    }

    /**
     * The age to report if this heartbeat means a stalled worker, otherwise null.
     *
     * No file means no heartbeat yet, and so does a file older than the spawn,
     * which an earlier process with this PID left behind. Neither is ever a stall,
     * however long ago the spawn was: a slow boot must not die, and a heartbeat
     * directory that became unwritable must not put the fleet in a kill loop. The
     * price is that a worker hanging before its first heartbeat is not covered.
     *
     * Whole seconds on both sides, because an mtime has no more.
     */
    public static function stalledHeartbeatAge(?int $mtime, int $spawnedAt, int $baseline, int $now, int $limit): ?int
    {
        if ($mtime === null || $mtime < $spawnedAt) {
            return null;
        }

        $age = $now - max($mtime, $baseline);

        return $age > $limit ? $age : null;
    }

    /**
     * Directory of the per-PID heartbeat files.
     *
     * Next to the PID file on purpose: storage is already where a master must be
     * able to write, is per app so several Torque apps on one host cannot collide,
     * and the master lock in the same place means one fleet per directory, bar a
     * takeover on one host, where PIDs are distinct.
     */
    public static function heartbeatDirectory(): string
    {
        return storage_path('framework/torque-heartbeats');
    }

    public static function heartbeatPath(int $pid): string
    {
        return self::heartbeatDirectory().'/'.$pid;
    }

    /**
     * Create the heartbeat directory and clear what dead workers left behind.
     *
     * A file whose PID is alive stays: during a takeover it belongs to the old
     * fleet, which is still running and still being watched. If it is an
     * unrelated process instead, {@see stalledHeartbeatAge()} ignores the file.
     */
    private function prepareHeartbeatDirectory(): void
    {
        if (self::loopStallKillSeconds($this->config) === 0) {
            return;
        }

        $directory = self::heartbeatDirectory();
        $previousUmask = umask(0002);

        try {
            if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
                ($this->logger)("WARN Loop stall watchdog: cannot create {$directory}; workers will report no heartbeat and none will be killed.");

                return;
            }
        } finally {
            umask($previousUmask);
        }

        foreach (glob($directory.'/*') ?: [] as $file) {
            $pid = (int) basename($file);

            if ($pid > 0 && (string) $pid === basename($file) && ! posix_kill($pid, 0)) {
                @unlink($file);
            }
        }
    }

    private function warnIfLegacyConfig(): void
    {
        $warning = LegacyConfig::warning($this->config);

        if ($warning !== null) {
            ($this->logger)($warning);
        }
    }

    private function warnIfCacheCanStall(): void
    {
        $limit = self::loopStallKillSeconds($this->config);

        if ($limit === 0) {
            return;
        }

        $warning = self::cacheStallWarning(
            Narrow::map(config('cache')),
            Narrow::map(config('database')),
            $limit,
            (int) ini_get('default_socket_timeout'),
        );

        if ($warning !== null) {
            ($this->logger)($warning);
        }
    }

    /**
     * Read worker metrics from Redis and apply autoscaling decisions.
     */
    private function evaluateAutoscale(?float $now = null): void
    {
        // Never scale during a drain: the fleet is shutting down or handing
        // over, and scaling up mid-drain would fork workers just to kill them.
        if ($this->draining || $this->drainRequested) {
            return;
        }

        // The publisher is built in startFleet() when a group autoscales; the
        // monitor loop only calls in here once that happened.
        if ($this->metricsPublisher === null || ! $this->autoscaleEnabled()) {
            return;
        }

        // Best-effort like the aggregate publish: a failure skips this pass and
        // never ends supervision. After a Redis error both clients are rebuilt,
        // so the next tick does not wait out another read timeout on a silent
        // socket; any other error keeps them, as reconnecting cannot fix it.
        try {
            $this->autoscale($this->metricsPublisher);
        } catch (\Throwable $e) {
            if ($e instanceof RedisException) {
                $this->metricsPublisher = $this->makeMetricsPublisher();
                $this->masterRedis = null;
            }

            // Logged again every few minutes while it lasts, so a persistent
            // bug does not leave autoscaling off without a trace.
            $now ??= microtime(true);

            if ($this->autoscaleFailureLoggedAt === null || $now - $this->autoscaleFailureLoggedAt >= self::AUTOSCALE_FAILURE_LOG_INTERVAL) {
                ($this->logger)('Autoscale skipped ('.$e::class.": {$e->getMessage()}); retrying every tick.");
                $this->autoscaleFailureLoggedAt = $now;
            }

            return;
        }

        $this->autoscaleFailureLoggedAt = null;
    }

    /**
     * One autoscale pass: one read of the worker metrics, split by group
     * through the PID map, then each autoscaling group decides on its own,
     * with its own bounds and cooldown. There is no cap across groups.
     */
    private function autoscale(MetricsPublisher $metricsPublisher): void
    {
        $rawMetrics = $this->ownWorkerMetrics($metricsPublisher->getAllWorkerMetrics());

        // Build the format AutoScaler expects, keyed by the worker's PID so
        // scale-down can match against our child PID set.
        $metricsByGroup = [];
        foreach ($rawMetrics as $workerId => $data) {
            $pid = (int) ($data['pid'] ?? (WorkerId::parse($workerId)->pid ?? 0));

            // A draining worker is leaving the pool: its slots say nothing
            // about the capacity that stays.
            if ($pid > 0 && ! isset($this->scalingDownPids[$pid])) {
                $metricsByGroup[$this->groupOf($pid)->name][$pid] = [
                    'active' => (int) ($data['active_slots'] ?? 0),
                    'total' => (int) ($data['total_slots'] ?? 0),
                ];
            }
        }

        // Read at most once per pass, and only when a group wants to grow.
        $pause = null;

        foreach ($this->groups() as $name => $group) {
            if ($group->autoScaler === null) {
                continue;
            }

            $workerMetrics = $metricsByGroup[$name] ?? [];
            $decision = $group->autoScaler->evaluate($this->fleetSize($group), $workerMetrics);

            // Like Horizon, no growth into a paused fleet; scale-down stays.
            if ($decision === ScaleDecision::ScaleUp && self::groupIsPaused($group, $pause ??= $this->pauseView())) {
                continue;
            }

            match ($decision) {
                ScaleDecision::ScaleUp => $this->scaleUp($group),
                ScaleDecision::ScaleDown => $this->scaleDown($workerMetrics, $group),
                ScaleDecision::NoChange => null,
            };
        }
    }

    /**
     * Filter a worker-metrics map down to this master's own children.
     *
     * During a takeover two fleets publish side by side, and on a multi-host
     * cluster every host's workers share one `worker:*` set; autoscaling and
     * the aggregate metrics must only ever describe our own.
     *
     * @param  array<string, array<string, string>>  $workers
     * @return array<string, array<string, string>>
     */
    private function ownWorkerMetrics(array $workers): array
    {
        return array_filter(
            $workers,
            fn (array $data, string $workerId): bool => $this->isOwnWorker($workerId, $data),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Whether a worker hash belongs to one of this master's children.
     *
     * The PID must be one of our children, which also drops a crashed child's
     * hash that lives out its TTL. PIDs repeat across hosts (every container
     * starts near 1), so the PID alone is not enough: a hash naming its master
     * must name us, and a hash without that field (a worker of older code)
     * must have been written on this node. A hash that carries no host at all
     * is judged on the PID, as before.
     *
     * @param  array<string, mixed>  $data
     */
    private function isOwnWorker(string $workerId, array $data): bool
    {
        $pid = self::metricsPid($workerId, $data);

        if (! isset($this->workerPids[$pid])) {
            return false;
        }

        $master = trim(Narrow::string($data['master'] ?? null));

        if ($master !== '') {
            return $master === $this->masterId();
        }

        $host = trim(Narrow::string($data['host'] ?? null));
        $parsed = WorkerId::parse($workerId);

        if ($host === '' && $parsed->pid !== null) {
            $host = $parsed->host;
        }

        return $host === '' || $host === $this->node();
    }

    /**
     * The PID a worker hash names: its `pid` field, else the one in its id.
     *
     * @param  array<string, mixed>  $data
     */
    private static function metricsPid(string $workerId, array $data): int
    {
        return Narrow::int($data['pid'] ?? null, WorkerId::parse($workerId)->pid ?? 0);
    }

    /**
     * Workers that count toward a group's pool, as Horizon counts its
     * processes: its children not being scaled down, plus respawns it owes
     * after a failed fork. Without a group, the sum over all groups.
     */
    private function fleetSize(?WorkerGroup $group = null): int
    {
        if ($group === null) {
            return array_sum(array_map($this->fleetSize(...), array_values($this->groups())));
        }

        return $group->fleetSize($this->groupPids($group), $this->scalingDownPids);
    }

    /**
     * What a pause stops for this master, read for a pass where a group
     * decided to scale up: `fleet` for a deliberate global `torque:pause` or
     * a pause of this node, `queues` for the queue pauses among this
     * master's queues. A legacy `drain:<pid>` of another master does not
     * count, its workers ignore that; our own drain never reaches here.
     * Like {@see PauseScopes::decide()}, a global value counts only without
     * a TTL; workers ignore one that expires.
     *
     * One GET, one TTL when a non-drain value is set, and one HMGET unless
     * the fleet is paused already.
     *
     * @return array{fleet: bool, queues: list<string>}
     */
    private function pauseView(): array
    {
        $redis = $this->masterRedis();
        $key = $this->redisPrefix().'paused';
        $value = $redis->execute('GET', $key);

        if ($value !== null && DrainPause::ownerPid(Narrow::string($value)) === null
            && Narrow::int($redis->execute('TTL', $key)) === -1) {
            return ['fleet' => true, 'queues' => []];
        }

        $view = (new PauseScopes($redis, $this->redisPrefix()))->workerView($this->node(), $this->registryQueues());

        return ['fleet' => $view['nodePaused'], 'queues' => $view['pausedQueues']];
    }

    /**
     * Whether a group may not grow: the fleet is paused, or every one of its
     * queues is.
     *
     * @param  array{fleet: bool, queues: list<string>}  $pause
     */
    private static function groupIsPaused(WorkerGroup $group, array $pause): bool
    {
        return $pause['fleet'] || ($group->queues !== [] && array_diff($group->queues, $pause['queues']) === []);
    }

    /**
     * Scale a group up by one worker. Without a group, the first.
     *
     * A failed fork becomes an owed respawn: it counts toward the group, so its
     * scaler does not ask again, and it is retried on the group's backoff.
     */
    private function scaleUp(?WorkerGroup $group = null): void
    {
        $group ??= $this->firstGroup();
        $fleet = $this->fleetSize($group);
        $this->logGroup($group, "Autoscaler: scaling up (workers: {$fleet} -> ".($fleet + 1).')');

        $this->respawnWorker($group);
        $group->autoScaler?->recordAction();
    }

    /**
     * Scale a group down by one: cancel a respawn it owes, or else send
     * SIGTERM to its least busy worker. Without a group, the first.
     *
     * Owed respawns count toward {@see fleetSize()}, so terminating a live
     * worker while one is owed would shrink the workers that actually run below
     * the floor the scaler believes it keeps.
     *
     * Victims come only from the group's own children. The targeted worker is
     * added to {@see $scalingDownPids} so the monitor loop does not respawn it
     * after it drains and exits.
     *
     * @param  array<int, array{active: int, total: int}>  $workerMetrics  Keyed by worker PID.
     */
    private function scaleDown(array $workerMetrics, ?WorkerGroup $group = null): void
    {
        $group ??= $this->firstGroup();

        if ($group->hasPendingRespawns()) {
            $fleet = $this->fleetSize($group);
            $group->cancelPendingRespawn();

            $this->logGroup($group, "Autoscaler: scaling down (workers: {$fleet} -> ".($fleet - 1).'), cancelling an owed respawn');
            $group->autoScaler?->recordAction();

            return;
        }

        // Build a PID-to-active-slots map for the group's workers; the metrics
        // map is keyed by PID (see autoscale()). A child with no metrics row
        // yet sorts last so a just-forked worker is never the scale-down victim.
        $pidActivity = [];

        foreach (array_keys(array_diff_key($this->groupPids($group), $this->scalingDownPids)) as $pid) {
            $pidActivity[$pid] = (int) ($workerMetrics[$pid]['active'] ?? PHP_INT_MAX);
        }

        if ($pidActivity === []) {
            return;
        }

        // Pick the worker with the lowest active slot count.
        asort($pidActivity);
        $targetPid = array_key_first($pidActivity);
        $fleet = $this->fleetSize($group);

        $this->logGroup($group, "Autoscaler: scaling down (workers: {$fleet} -> "
            .($fleet - 1)."), sending SIGTERM to PID {$targetPid}");

        $this->scalingDownPids[$targetPid] = true;
        posix_kill($targetPid, SIGTERM);
        $group->autoScaler?->recordAction();
    }

    /**
     * Graceful shutdown, as on SIGTERM or SIGINT: stop respawning and forward
     * SIGTERM to every worker. A remote `stop` command does exactly the same.
     */
    private function requestStop(): void
    {
        $this->shouldStop = true;
        $this->signalChildren(SIGTERM);
    }

    /**
     * Send a signal to all child worker processes.
     */
    private function signalChildren(int $signal): void
    {
        foreach (array_keys($this->workerPids) as $pid) {
            posix_kill($pid, $signal);
        }
    }

    /**
     * Drive the drain state machine on each monitor tick.
     *
     * On the first tick after a SIGUSR2, write this master's drain key so
     * its workers stop picking up new jobs (they observe the key on their own
     * 2s poll) and start the pause timer. Escalation to the same SIGTERM path
     * `torque:stop` uses happens as soon as the fleet reports nothing in
     * flight, or when `reload_pause_seconds` runs out, whichever comes first;
     * the workers' own `drain_grace_seconds` then caps how long they wait for
     * their current job before hard-exiting.
     *
     * The pause is a ceiling, not a wait. Sleeping it out unconditionally kept
     * pickup paused across an idle fleet for the whole window.
     */
    public function handleDrainTick(): void
    {
        if ($this->drainRequested && ! $this->draining) {
            $this->draining = true;
            $this->drainStartedAt = microtime(true);
            $this->beginDrain();
        }

        if ($this->draining && ! $this->shouldStop) {
            $idle = $this->fleetIsIdle();

            if ($idle || (microtime(true) - $this->drainStartedAt) >= DrainSettings::reloadPauseSeconds($this->config)) {
                ($this->logger)($idle
                    ? 'Fleet reports no jobs in flight, signaling workers to stop.'
                    : 'Drain pause elapsed, signaling workers to stop.');
                $this->shouldStop = true;
                $this->signalChildren(SIGTERM);
                $this->draining = false;
            }
        }
    }

    /**
     * Ask Redis whether any of our own workers still has a slot busy.
     *
     * Best-effort by design: without a metrics publisher, or with Redis
     * unreachable, this reports "not idle" so the drain falls back to the
     * pause timer. Cutting a drain short on a Redis blip would kill in-flight
     * jobs; waiting one window too long only costs time.
     */
    private function fleetIsIdle(): bool
    {
        if ($this->metricsPublisher === null) {
            return false;
        }

        try {
            $workers = $this->ownWorkerMetrics($this->metricsPublisher->getAllWorkerMetrics());
        } catch (RedisTimeoutException) {
            // Every drain tick asks; the next one starts on a fresh client.
            $this->metricsPublisher = $this->makeMetricsPublisher();

            return false;
        } catch (\Throwable) {
            return false;
        }

        return self::fleetDrainComplete($workers);
    }

    /**
     * True when every worker in the snapshot reports zero active slots.
     *
     * An empty snapshot is deliberately *not* drain-complete: it means the
     * heartbeats could not be read (Redis down, metrics disabled, keys expired
     * mid-drain), not that the fleet is idle. A fleet that genuinely has no
     * children left is handled by the monitor loop's reaper instead.
     *
     * `active_slots` is the publish-interval peak rather than the instant
     * value, so it lags towards "still busy" for up to one tick. That is the
     * safe direction to be wrong in.
     *
     * @param  array<string, array<string, string>>  $workers  Worker id => Redis heartbeat hash.
     */
    public static function fleetDrainComplete(array $workers): bool
    {
        if ($workers === []) {
            return false;
        }

        foreach ($workers as $data) {
            if ((int) ($data['active_slots'] ?? 0) > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Run Redis housekeeping on the first monitor tick and every
     * `dead_letter.prune_interval` seconds after that.
     *
     * Trims the dead-letter stream (TTL plus hard cap) and sweeps consumer
     * names left behind by exited workers, so neither can grow without bound
     * on installations that never scheduled `torque:prune`. Set the interval
     * to 0 to disable and keep pruning purely scheduler-driven.
     *
     * Entirely best-effort: a Redis outage logs one line and re-arms the
     * timer. The master must keep supervising workers regardless, the same
     * way {@see warnIfPaused()} tolerates Redis being down at boot.
     *
     * Public so the cadence can be exercised without entering the monitor loop.
     */
    public function handleHousekeepingTick(): void
    {
        $interval = Narrow::int($this->configSection('dead_letter')['prune_interval'] ?? null, 300);

        if ($interval <= 0) {
            return;
        }

        $now = time();

        if ($this->housekeepingDueAt !== null && $now < $this->housekeepingDueAt) {
            return;
        }

        $this->housekeepingDueAt = $now + $interval;

        try {
            // New each run, with its own connections: its client has no read timeout,
            // so a socket silently dropped in the wait between runs would stall this
            // synchronous loop, and with it reaping and the watchdog, until TCP gives
            // up. Only the scan position of a capped sweep is kept.
            $housekeeper = StreamHousekeeper::fromConfig($this->config)
                ->resumeRedeliverySweep($this->redeliveryCursors);

            $deadLetter = $housekeeper->pruneDeadLetter();

            if ($deadLetter['before'] !== $deadLetter['after']) {
                ($this->logger)("Housekeeping: dead-letter trimmed from {$deadLetter['before']} to {$deadLetter['after']} entries.");
            }

            // A live worker touches its consumer on every poll, so anything
            // idle for longer than a full worker lifetime belongs to a
            // process that is gone.
            $idleSeconds = max(3600, Narrow::int($this->config['max_worker_lifetime'] ?? null, 3600));
            $removed = array_sum($housekeeper->pruneConsumers(
                $idleSeconds,
                redeliveryFieldLimit: StreamHousekeeper::REDELIVERY_FIELDS_PER_SWEEP,
            ));

            $this->redeliveryCursors = $housekeeper->redeliveryCursors();

            if ($removed > 0) {
                ($this->logger)("Housekeeping: removed {$removed} stale stream consumers.");
            }
        } catch (\Throwable $e) {
            ($this->logger)("Housekeeping failed ({$e->getMessage()}); retrying in {$interval}s.");
        }
    }

    /**
     * Keep or take the fleet-wide leader lease ({@see LeaderLease}), once per
     * maintenance tick.
     *
     * A master that is draining or stopping gives the lease up instead, so a
     * replacement (a takeover master on this node, or one on another node)
     * takes the cluster duties over within a tick rather than after the
     * lease expires. A Redis error is logged once per outage and reads as not
     * leader for the tick: two masters running housekeeping at once is safe,
     * the monitor loop dying is not.
     *
     * Public so leadership can be exercised without the monitor loop.
     */
    public function maintainLeadership(): bool
    {
        $wasLeader = $this->isLeader;

        try {
            $lease = new LeaderLease($this->masterRedis(), $this->redisPrefix());

            if ($this->shouldStop || $this->draining || $this->drainRequested) {
                $released = $lease->release($this->masterId());
                $this->isLeader = false;

                if ($released) {
                    ($this->logger)('Leader lease released: this master is '.($this->shouldStop ? 'stopping' : 'draining').'.');
                }
            } else {
                $this->isLeader = $lease->maintain($this->masterId());

                if ($this->isLeader && ! $wasLeader) {
                    ($this->logger)('Leader lease acquired: this master runs housekeeping and long-wait alerts for the cluster.');
                } elseif (! $this->isLeader && $wasLeader) {
                    ($this->logger)('Leader lease lost: another master runs housekeeping and long-wait alerts now.');
                }
            }

            $this->clusterDutyRecovered('Leader lease');
        } catch (\Throwable $e) {
            $this->isLeader = false;
            $this->clusterDutyFailed('Leader lease', $e, 'treating this master as not leader');
        }

        return $this->isLeader;
    }

    /**
     * The duties that run once per cluster, on the leader only: Redis
     * housekeeping (dead-letter trim, consumer sweep, redelivery prune) and
     * the long-wait alerts, which would otherwise fire once per host.
     *
     * Reads the leadership {@see maintainLeadership()} decided this tick.
     * Housekeeping has no read timeout and can outlast the lease, so the
     * lease is renewed once more before the long-wait check: a master that
     * lost it meanwhile skips the alerts and demotes itself. Alert children
     * a former leader started stay supervised by its monitor loop regardless.
     */
    public function handleClusterDuties(?float $now = null): void
    {
        if (! $this->isLeader) {
            return;
        }

        $this->handleHousekeepingTick();

        if (! $this->confirmLeadership()) {
            return;
        }

        $this->handleLongWaitTick($now);
    }

    /**
     * Extend the lease only while this master still holds it, in one
     * check-and-extend step. A lost lease, or a Redis error, sets
     * {@see $isLeader} false so the rest of the tick and the next one run
     * as a follower until {@see maintainLeadership()} takes the lease again.
     */
    private function confirmLeadership(): bool
    {
        try {
            $this->isLeader = new LeaderLease($this->masterRedis(), $this->redisPrefix())->renew($this->masterId());

            if (! $this->isLeader) {
                ($this->logger)('Leader lease lost: another master runs housekeeping and long-wait alerts now.');
            }

            $this->clusterDutyRecovered('Leader lease');
        } catch (\Throwable $e) {
            $this->isLeader = false;
            $this->clusterDutyFailed('Leader lease', $e, 'treating this master as not leader');
        }

        return $this->isLeader;
    }

    /**
     * Act on the remote commands queued for this master
     * ({@see ControlChannel}), once per maintenance tick after the lease.
     *
     * `stop` does what SIGTERM does; `drain` sets the same flag SIGUSR2 sets,
     * which {@see handleDrainTick()} promotes on the next tick. Every command
     * is logged and acked. A rejected one (malformed, unknown, expired) is
     * logged with its reason, acked as not accepted when it carries a valid
     * id, and dropped. The action is applied before the ack, so a failed ack
     * never loses a command that was read.
     *
     * With `torque.control.enabled` off nothing is read, so commands stay in
     * their list until it expires. A value that is no recognisable boolean
     * counts as off. A Redis error is logged once per outage.
     *
     * Public, with an injectable clock (epoch seconds), so it runs without the
     * monitor loop.
     */
    public function handleControlTick(?int $now = null): void
    {
        $control = $this->configSection('control');

        if (! self::controlEnabled($control)) {
            return;
        }

        $ttl = min(
            ControlChannel::MAX_COMMAND_LIFETIME_SECONDS,
            max(1, Narrow::int($control['command_ttl_seconds'] ?? null, 60)),
        );

        try {
            $channel = new ControlChannel(
                $this->masterRedis(),
                $this->redisPrefix(),
                $ttl,
                $now === null ? null : static fn (): int => $now,
            );

            $received = $channel->receive($this->masterId());

            $this->clusterDutyRecovered('Control channel');
        } catch (\Throwable $e) {
            $this->clusterDutyFailed('Control channel', $e, 'commands wait in Redis until it recovers');

            return;
        }

        foreach ($received as $entry) {
            $this->applyControlCommand($channel, $entry);
        }
    }

    /**
     * @param  array{accepted: bool, reason: ?string, id: ?string, command: ?array{id: string, action: 'stop'|'drain', issued_at: int, expires_at: int, issuer: string}}  $entry
     */
    private function applyControlCommand(ControlChannel $channel, array $entry): void
    {
        $id = $entry['id'];
        $command = $entry['command'];

        if (! $entry['accepted'] || $command === null) {
            $about = $command === null ? '' : " {$command['action']} from {$command['issuer']}";

            ($this->logger)('Control: rejected command '.($id ?? '(no valid id)').$about.' ('.($entry['reason'] ?? 'invalid').'); dropped.');

            if ($id !== null) {
                $this->ackControlCommand($channel, $id, $command['action'] ?? null, false);
            }

            return;
        }

        if ($command['action'] === ControlChannel::ACTION_STOP) {
            $this->requestStop();
        } else {
            $this->drainRequested = true;
        }

        ($this->logger)("Control: {$command['action']} command {$command['id']} from {$command['issuer']} accepted.");

        $this->ackControlCommand($channel, $command['id'], $command['action'], true);
    }

    private function ackControlCommand(ControlChannel $channel, string $id, ?string $action, bool $accepted): void
    {
        try {
            $channel->ack($id, $this->masterId(), $action, $accepted);
        } catch (\Throwable $e) {
            ($this->logger)("Control: ack for command {$id} failed ({$e->getMessage()}).");

            if ($e instanceof RedisTimeoutException) {
                $this->masterRedis = null;
            }
        }
    }

    /**
     * `torque.control.enabled`: on when unset, off for anything that is no
     * recognisable boolean.
     *
     * @param  array<string, mixed>  $control
     */
    private static function controlEnabled(array $control): bool
    {
        if (! array_key_exists('enabled', $control) || $control['enabled'] === null) {
            return true;
        }

        return filter_var($control['enabled'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
    }

    /**
     * Publish this master's registry record ({@see MasterRegistry}): at start,
     * then every {@see REGISTRY_PUBLISH_INTERVAL} seconds and at once when its
     * state changes. A Redis error is logged once per outage and retried on
     * the next tick.
     *
     * Public, with an injectable clock (epoch seconds), so it runs without the
     * monitor loop.
     */
    public function handleRegistryTick(?int $now = null): void
    {
        $now ??= time();
        $state = $this->registryState();

        if ($this->registryDueAt !== null && $now < $this->registryDueAt && $state === $this->publishedState) {
            return;
        }

        $this->registryDueAt = $now + self::REGISTRY_PUBLISH_INTERVAL;

        try {
            (new MasterRegistry($this->masterRedis(), $this->redisPrefix(), static fn (): int => $now))->publish($this->masterId(), [
                'node' => $this->node(),
                'pid' => (int) getmypid(),
                'started_at' => $this->startedAt ??= $now,
                'version' => $this->version ??= UpgradeRunner::installedVersion(),
                'supervised' => $this->supervised(),
                'queues' => $this->registryQueues(),
                'workers' => $this->workerCount,
                'slots' => max(0, ...array_map(static fn (WorkerGroup $group): int => $group->slots, array_values($this->groups()))),
                'state' => $state,
                'groups' => $this->registryGroups(),
            ]);

            $this->publishedState = $state;
            $this->clusterDutyRecovered('Master registry');
        } catch (\Throwable $e) {
            // Retried next tick rather than after the interval.
            $this->registryDueAt = null;
            $this->clusterDutyFailed('Master registry', $e, 'this master may be missing from torque:status');
        }
    }

    /**
     * The registry `state`: `starting` until the monitor loop runs, then
     * `running`, `draining` once a drain was requested, `stopping` once a stop was.
     */
    private function registryState(): string
    {
        return match (true) {
            $this->shouldStop => self::STATE_STOPPING,
            $this->draining || $this->drainRequested => self::STATE_DRAINING,
            ! $this->monitoring => self::STATE_STARTING,
            default => self::STATE_RUNNING,
        };
    }

    /**
     * The queues this master's workers consume, over all groups, as
     * {@see workerArguments()} passes them.
     *
     * @return list<string>
     */
    private function registryQueues(): array
    {
        return array_values(array_unique(array_merge(...array_map(
            static fn (WorkerGroup $group): array => $group->queues,
            array_values($this->groups()),
        ))));
    }

    /**
     * The registry `groups` field: per group its queues, its live workers,
     * its configured target, its bounds (the autoscale floor and ceiling,
     * else the target) and its slots per worker.
     *
     * @return array<string, array{queues: list<string>, workers: int, target: int, min: int, max: int, slots: int}>
     */
    private function registryGroups(): array
    {
        $groups = [];

        foreach ($this->groups() as $name => $group) {
            $groups[$name] = [
                'queues' => $group->queues,
                'workers' => count($this->groupPids($group)),
                'target' => max(0, $group->target),
                'min' => max(0, $group->minWorkers),
                'max' => max(0, $group->maxWorkers),
                'slots' => max(0, $group->slots),
            ];
        }

        return $groups;
    }

    /**
     * Whether a supervisor owns this master's respawn, read once from
     * {@see SUPERVISED_ENV}. `torque:reload --node` refuses an unsupervised
     * master, since a drained master nobody respawns leaves its node empty.
     */
    private function supervised(): bool
    {
        if ($this->supervised !== null) {
            return $this->supervised;
        }

        $value = getenv(self::SUPERVISED_ENV);

        return $this->supervised = self::supervisedFromEnvironment($value === false ? null : $value);
    }

    /**
     * Whether a `TORQUE_SUPERVISED` value marks the master as supervised.
     *
     * Explicit only: the generated supervisor config sets it, a systemd unit
     * or a container entrypoint can set it as well. Unset, empty or anything
     * that is no recognisable boolean reads as unsupervised, the safe side:
     * a false "unsupervised" refuses a remote reload, a false "supervised"
     * drains a master that nothing restarts. Guessing from the parent PID, as
     * the local `torque:reload` does for its own refusal, would read every
     * shell as a supervisor.
     */
    public static function supervisedFromEnvironment(?string $value): bool
    {
        $value = trim($value ?? '');

        if ($value === '') {
            return false;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
    }

    /**
     * Drop this master's registry record and give up the leader lease, on
     * every way out of {@see start()}. Best-effort: the record expires after
     * {@see MasterRegistry::RECORD_TTL_SECONDS} and the lease after
     * {@see LeaderLease::TTL_SECONDS} on their own.
     */
    private function leaveCluster(): void
    {
        try {
            $redis = $this->masterRedis();

            (new MasterRegistry($redis, $this->redisPrefix()))->remove($this->masterId());

            if ((new LeaderLease($redis, $this->redisPrefix()))->release($this->masterId())) {
                ($this->logger)('Leader lease released.');
            }
        } catch (\Throwable) {
            // Both expire on their own.
        }

        $this->isLeader = false;
    }

    /**
     * Log a failing cluster duty once per outage; a read timeout drops the
     * master's client so the next tick connects afresh.
     */
    private function clusterDutyFailed(string $duty, \Throwable $e, string $consequence): void
    {
        if ($e instanceof RedisTimeoutException) {
            $this->masterRedis = null;
        }

        if (isset($this->failingClusterDuties[$duty])) {
            return;
        }

        $this->failingClusterDuties[$duty] = true;
        ($this->logger)("WARN {$duty} failed ({$e->getMessage()}); {$consequence}, retrying every tick.");
    }

    private function clusterDutyRecovered(string $duty): void
    {
        if (! isset($this->failingClusterDuties[$duty])) {
            return;
        }

        unset($this->failingClusterDuties[$duty]);
        ($this->logger)("{$duty} recovered.");
    }

    /**
     * Alert when a configured queue's oldest waiting job passes its `waits`
     * threshold. Only queues with a threshold are read, one call each, at most
     * every {@see LONG_WAIT_CHECK_INTERVAL} seconds. Best-effort like
     * {@see handleHousekeepingTick()}: a Redis error logs one line and the
     * timer is re-armed.
     *
     * Public, with an injectable clock, so it runs without the monitor loop.
     */
    public function handleLongWaitTick(?float $now = null): void
    {
        $thresholds = LongWaitGate::thresholds((array) ($this->config['waits'] ?? []));

        if ($thresholds === []) {
            return;
        }

        $now ??= microtime(true);

        $this->superviseLongWaitAlerts();

        // A drain pauses pickup, so age keeps rising without anything being wrong.
        if ($this->shouldStop || $this->draining || $this->drainRequested) {
            return;
        }

        if ($this->longWaitDueAt !== null && $now < $this->longWaitDueAt) {
            return;
        }

        $this->longWaitDueAt = $now + self::LONG_WAIT_CHECK_INTERVAL;
        $gate = $this->longWaitGate ??= new LongWaitGate;

        try {
            $queue = new StreamQueue(
                redisUri: $this->redisUri(),
                default: 'default',
                prefix: $this->redisPrefix(),
                consumerGroup: Narrow::string($this->config['consumer_group'] ?? null, 'torque'),
                cluster: (bool) ($this->configSection('redis')['cluster'] ?? false),
                serializer: Narrow::string($this->config['serializer'] ?? null, 'json'),
                readTimeout: $this->readTimeout(),
            );

            foreach ($thresholds as $name => $threshold) {
                // PHP turns a numeric queue name into an int key.
                $name = (string) $name;
                $createdAt = $queue->creationTimeOfOldestPendingJob($name);
                $age = $createdAt === null ? null : max(0.0, $now - $createdAt);

                if (! $gate->shouldAlert($name, $age, $threshold, $now)) {
                    continue;
                }

                if ($this->alertLongWait($name, (int) floor($age ?? 0), $threshold)) {
                    $this->otel()?->recordLongWait($name);
                } else {
                    $gate->rearm($name);
                }
            }
        } catch (\Throwable $e) {
            ($this->logger)("Long-wait check failed ({$e->getMessage()}); retrying in ".self::LONG_WAIT_CHECK_INTERVAL.'s.');
        }
    }

    /**
     * Log the alert and leave the event and the notifications to a child process.
     *
     * A listener or a mail server can take as long as it likes, and in this loop
     * that would stop reaping, respawning, drain and the watchdog. The child is
     * fork + exec like a worker, not proc_open: its handle would block in waitpid
     * when destroyed, so a master exiting would wait for a hanging alert.
     *
     * The child gets its own session, so that a kill reaches whatever it started,
     * and an empty signal mask, since exec keeps the mask {@see monitor()} blocks
     * SIGTERM with. If the master dies first, the child's own limit still applies,
     * and an alarm set here covers a boot that hangs before the command can start
     * counting: it survives exec, and SIGALRM's default action ends the process, so
     * nothing has to handle it. Set to default first, as an ignored signal stays
     * ignored through exec. PHP on Apple Silicon runs its own time limit on SIGALRM:
     * there it is a fatal error at PHP's next instruction, so a hang inside a C call
     * lasts until the master's kill.
     *
     * @return bool False if no child was started, so the gate can be re-armed.
     */
    private function alertLongWait(string $queue, int $seconds, int $threshold): bool
    {
        ($this->logger)("WARN Long wait on queue {$queue}: oldest job has waited {$seconds}s (threshold {$threshold}s).");

        if (count($this->longWaitAlerts) >= self::LONG_WAIT_ALERT_MAX_CHILDREN) {
            ($this->logger)("Long-wait alert for queue {$queue} not started: ".self::LONG_WAIT_ALERT_MAX_CHILDREN.' alerts are still running; trying again at the next check.');

            return false;
        }

        $limit = max(1, Narrow::int($this->config['long_wait_alert_seconds'] ?? null, self::LONG_WAIT_ALERT_SECONDS));
        $pid = pcntl_fork();

        if ($pid === -1) {
            ($this->logger)("Long-wait alert for queue {$queue} not started: fork failed; trying again at the next check.");

            return false;
        }

        if ($pid === 0) {
            @posix_setsid();
            pcntl_sigprocmask(SIG_SETMASK, []);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_alarm($limit + self::LONG_WAIT_ALERT_KILL_SLACK);

            // The master reads a SIGKILL it did not send as a child that never ran.
            self::execOrDie($this->phpBinary, [
                $this->artisanPath,
                'torque:long-wait-alert',
                $queue,
                (string) $seconds,
                (string) $threshold,
                "--limit={$limit}",
            ], 'Long-wait alert');
        }

        $this->longWaitAlerts[$pid] = [
            'queue' => $queue,
            'killAt' => (int) hrtime(true) + ($limit + self::LONG_WAIT_ALERT_KILL_SLACK) * 1_000_000_000,
            'killed' => false,
        ];

        return true;
    }

    /**
     * Reap alert children that exited and kill those past their deadline.
     *
     * Each is waited for by its own PID, so a worker's exit is never taken here.
     * A killed child stays listed until it is reaped, which keeps its PID its own.
     */
    public function superviseLongWaitAlerts(): void
    {
        foreach ($this->longWaitAlerts as $pid => $alert) {
            $reaped = pcntl_waitpid($pid, $status, WNOHANG);

            if ($reaped === $pid) {
                $this->forgetLongWaitAlert($pid, Narrow::int($status));
            } elseif ($reaped === -1) {
                unset($this->longWaitAlerts[$pid]);
            } elseif (! $alert['killed'] && hrtime(true) >= $alert['killAt']) {
                ($this->logger)("Long-wait alert for queue {$alert['queue']} ran past its limit, killing alert child PID {$pid}.");
                $this->longWaitAlerts[$pid]['killed'] = true;
                posix_kill(-$pid, SIGKILL);
                posix_kill($pid, SIGKILL);
            }
        }
    }

    /**
     * Act on a reaped alert child's exit status, the one result the master sees.
     *
     * A failure brings the next alert forward rather than waiting out the cooldown.
     * Not to the next check: a channel that delivered would then send again every 30s.
     * A SIGKILL the master did not send means exec failed or the system killed the
     * child, so most likely nothing ran, and the gate is re-armed outright.
     */
    private function forgetLongWaitAlert(int $pid, int $status): void
    {
        $alert = $this->longWaitAlerts[$pid];

        unset($this->longWaitAlerts[$pid]);

        $reason = match (true) {
            pcntl_wifexited($status) => pcntl_wexitstatus($status) === 0 ? null : 'exit code '.pcntl_wexitstatus($status),
            pcntl_wifsignaled($status) => 'killed by signal '.pcntl_wtermsig($status),
            default => 'unknown status',
        };

        if ($reason === null) {
            return;
        }

        if (pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL && ! $alert['killed']) {
            $this->longWaitGate?->rearm($alert['queue']);
            ($this->logger)("Long-wait alert for queue {$alert['queue']} failed ({$reason}); trying again at the next check.");

            return;
        }

        $this->longWaitGate?->retryAfter($alert['queue'], self::LONG_WAIT_ALERT_RETRY_SECONDS);
        ($this->logger)("Long-wait alert for queue {$alert['queue']} failed ({$reason}); the next one may come after ".self::LONG_WAIT_ALERT_RETRY_SECONDS.'s.');
    }

    /**
     * Surface a pre-existing pause at boot: a master starting into a paused
     * queue (deliberate `torque:pause`, or a not-yet-expired drain flag)
     * spawns workers that pick up nothing, which otherwise looks like a
     * silent hang in the supervisor log.
     *
     * A legacy drain pause whose master is gone is cleared first, so the
     * warning is only ever about a pause that may still have an owner. A
     * pause of this node is reported as well.
     */
    private function warnIfPaused(): void
    {
        $cleared = $this->clearStaleDrainPause();

        try {
            $redisUri = $this->redisUri();
            $prefix = $this->redisPrefix();
            $redis = createRedisClient($redisUri);

            $value = $cleared ? null : $redis->execute('GET', $prefix.'paused');

            if ($value !== null) {
                $ownerPid = DrainPause::ownerPid(Narrow::string($value));

                $reason = $ownerPid === null
                    ? 'deliberate `torque:pause`'
                    : "legacy drain from master PID {$ownerPid}, still running here or on another host";

                ($this->logger)('Queue is PAUSED ('.$reason.', Redis '.$prefix.'paused is set); workers will not pick up jobs. Run `torque:pause continue` to resume.');
            }

            $node = $this->node();

            if ((new PauseScopes($redis, $prefix))->workerView($node, [])['nodePaused']) {
                ($this->logger)("Node {$node} is PAUSED (Redis ".PauseScopes::key($prefix)." field node:{$node} is set); workers on this node will not pick up jobs. Run `torque:pause continue --node={$node}` to resume.");
            }
        } catch (\Throwable) {
            // Boot must not depend on Redis being up; workers retry on their own.
        }
    }

    /**
     * Delete a legacy `drain:<pid>` pause key whose master is no longer running.
     *
     * Masters since 2.5.0 drain through their own `{prefix}drain:{masterId}`
     * and never write this value; it comes from a master of older code during
     * a rolling deploy. Its PID can only be checked on this machine, so it is
     * left alone while `{prefix}metrics:live` lists any host other than this
     * one: the PID may belong to a draining master over there.
     *
     * A drain pause belongs to exactly one master: it stops that master's own
     * fleet while in-flight jobs finish. When that master is gone (clean exit,
     * killed by the supervisor, OOM) the key still lives out its TTL of
     * pause + grace + 60, and installations that raised the grace to survive
     * long jobs (7200s on one production instance) then start into a queue
     * that reads as PAUSED for two hours after a killed reload. The
     * replacement master clears it at boot instead of honouring it.
     *
     * Only drain values are touched. A deliberate `torque:pause` writes a
     * TTL-less generic value and is never cleared automatically: an operator
     * paused it, an operator resumes it.
     *
     * The delete is a compare-and-delete on the exact value we judged, so a
     * fresh drain or a `torque:pause` landing between the read and the write
     * survives. Best-effort like the rest of the boot path: a Redis outage
     * leaves the key alone and logs nothing.
     *
     * Public (and with an injectable liveness probe) so the sweep can be
     * exercised without a live master. Called at start only.
     *
     * @param  (callable(int): bool)|null  $isMasterAlive  Defaults to the real
     *                                                     process probe.
     * @return bool Whether a stale key was cleared.
     */
    public function clearStaleDrainPause(?callable $isMasterAlive = null): bool
    {
        $isMasterAlive ??= ProcessInspector::isTorqueMaster(...);

        try {
            $redisUri = $this->redisUri();
            $prefix = $this->redisPrefix();

            $redis = createRedisClient($redisUri);
            $value = $redis->execute('GET', $prefix.'paused');
            $value = $value === null ? null : Narrow::string($value);

            $selfPid = getmypid();

            // Nothing to judge: skip the host read.
            if ($selfPid === false || DrainPause::ownerPid($value) === null) {
                return false;
            }

            if (! DrainPause::isStale($value, $selfPid, $isMasterAlive, $this->liveHosts($redis, $prefix), $this->ownHosts())) {
                return false;
            }

            $deleted = Narrow::int($redis->execute(
                'EVAL',
                self::LUA_DELETE_IF_EQUAL,
                '1',
                $prefix.'paused',
                (string) $value,
            ));

            if ($deleted === 0) {
                return false;
            }

            ($this->logger)('Cleared stale drain pause left by master PID '.DrainPause::ownerPid($value).' (not running).');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The hosts `{prefix}metrics:live` lists within its window: every host
     * whose master published an aggregate in the last
     * {@see LIVE_HOST_WINDOW_SECONDS}.
     *
     * @return list<string>
     */
    private function liveHosts(RedisClient $redis, string $prefix): array
    {
        $hosts = $redis->execute(
            'ZRANGEBYSCORE',
            $prefix.'metrics:live',
            (string) (time() - self::LIVE_HOST_WINDOW_SECONDS),
            '+inf',
        );

        return array_map(Narrow::string(...), Narrow::list($hosts));
    }

    /**
     * The names this master's aggregate may be listed under in
     * `{prefix}metrics:live`: its node, and the machine name a master of
     * older code on this machine publishes under.
     *
     * @return list<string>
     */
    private function ownHosts(): array
    {
        return array_values(array_unique([
            MetricsPublisher::normaliseHost($this->node()),
            MetricsPublisher::normaliseHost(MetricsPublisher::localHost()),
        ]));
    }

    /**
     * Run the one-off data upgrade for the installed Torque version.
     *
     * Deploying over an older release leaves keys behind that the new code no
     * longer writes or expires, so the first master start after an upgrade
     * cleans them up and records the version in `{prefix}version`. Subsequent
     * starts on the same version do nothing.
     *
     * Best-effort like {@see warnIfPaused()}: startup must never depend on
     * Redis being reachable, and a failed attempt simply runs again next time.
     *
     * The runner is injectable so the once-per-version contract can be
     * exercised against a pinned version instead of whatever this checkout
     * happens to report.
     */
    private function runDataUpgrade(?UpgradeRunner $runner = null): void
    {
        try {
            ($runner ?? UpgradeRunner::fromConfig($this->config, $this->logger))->run();
        } catch (\Throwable $e) {
            ($this->logger)("Data upgrade skipped ({$e->getMessage()}); it runs again on the next start.");
        }
    }

    /**
     * Whether the stored data version is one this release can upgrade from.
     *
     * Deliberately not part of the best-effort {@see runDataUpgrade()}: a
     * refusal has to stop the start. A Redis outage is not a refusal, the
     * runner passes on that itself.
     */
    private function upgradePathAllowed(): bool
    {
        try {
            UpgradeRunner::fromConfig($this->config, $this->logger)->assertUpgradePath();
        } catch (\DomainException $e) {
            ($this->errorLogger ?? $this->logger)($e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Mark this master's workers paused via Redis so they stop picking new jobs.
     *
     * Best-effort: if Redis is unreachable we still proceed to the timed
     * SIGTERM in {@see handleDrainTick}; workers may not see the pause flag
     * but their own SIGTERM grace lets them finish their current job.
     *
     * The pause is this master's own key, `{prefix}drain:{masterId}`, which
     * only its workers read (see {@see PauseScopes::drainKey()}). It never
     * touches the global `{prefix}paused`: a drain cannot overwrite or expire
     * a deliberate `torque:pause`, two masters draining at once do not share
     * a key, and a master on another host with the same PID is never paused.
     *
     * The key carries an expiry (grace + 60s), so a master killed mid-drain
     * leaves nothing behind for long; on an orderly exit {@see endDrain()}
     * deletes it.
     */
    private function beginDrain(): void
    {
        try {
            createRedisClient($this->redisUri())->execute(
                'SET',
                PauseScopes::drainKey($this->redisPrefix(), $this->masterId()),
                (string) time(),
                'EX',
                (string) DrainSettings::drainPauseTtlSeconds($this->config),
            );

            $this->drainKeyWritten = true;
        } catch (\Throwable $e) {
            ($this->logger)("Drain: failed to set Redis drain key ({$e->getMessage()}); proceeding with timed SIGTERM.");
        }

        ($this->logger)('Draining: pickup paused, waiting up to '.DrainSettings::reloadPauseSeconds($this->config).'s for in-flight jobs.');
    }

    /**
     * Delete this master's own drain key once its fleet is gone. Only that
     * key: the global pause and every other master's drain stay as they are.
     * Best-effort, the key's TTL is the backstop.
     */
    private function endDrain(): void
    {
        if (! $this->drainKeyWritten) {
            return;
        }

        try {
            createRedisClient($this->redisUri())->execute('DEL', PauseScopes::drainKey($this->redisPrefix(), $this->masterId()));
            $this->drainKeyWritten = false;
        } catch (\Throwable) {
            // The key expires on its own.
        }
    }

    /**
     * Get the path to the PID file.
     */
    public static function pidFilePath(): string
    {
        return storage_path('torque.pid');
    }

    /**
     * Get the path to the master lock file.
     */
    public static function lockFilePath(): string
    {
        return storage_path('torque.lock');
    }

    /**
     * Try to take the exclusive master lock without blocking.
     *
     * The lock is held for the process lifetime; the kernel releases it on
     * any exit (including SIGKILL), which makes it the reliable mutual
     * exclusion between masters where pgrep sweeps and PID files are racy.
     * That holds because of the `e` mode: every child of this process execs,
     * which closes its copy of the handle, and nothing relies on a child
     * holding the lock.
     */
    private function tryAcquireMasterLock(): bool
    {
        $path = self::lockFilePath();

        if (is_link($path)) {
            ($this->logger)("Refusing to use master lock file {$path}: it is a symlink.");

            return false;
        }

        $existed = file_exists($path);
        $handle = @fopen($path, 'ce');

        if ($handle === false) {
            // Not "lock held": the file cannot even be opened. Seen in the
            // wild when deploy tooling chowns storage to the web user and the
            // supervised master (a different user) loses write access; saying
            // "another master holds the lock" sent the operator hunting a
            // ghost process. Report the real failure.
            ($this->logger)(sprintf(
                'Cannot open master lock file %s (%s); fix ownership/permissions of the storage directory.',
                $path,
                error_get_last()['message'] ?? 'unknown error',
            ));

            return false;
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        if (! $existed) {
            // Group-writable from birth: survives a deploy-time chown to the
            // web user (see writePidFile).
            @chmod($path, 0664);
        }

        $this->lockHandle = $handle;

        return true;
    }

    /**
     * Per-second lease maintenance from the monitor loop.
     *
     * - A takeover master acquires the master lock lazily, the moment the
     *   drained old master exits and the kernel releases it.
     * - The PID file self-heals: rewritten when missing, reclaimed when it
     *   holds a dead or foreign PID, and (the losing side of a clobber
     *   race) this master self-demotes into a drain when another LIVE
     *   torque master owns the file.
     */
    private function maintainLease(): void
    {
        if ($this->lockHandle === null && $this->tryAcquireMasterLock()) {
            ($this->logger)('Master lock acquired.');
        }

        if (! $this->ownsPidFile || $this->shouldStop) {
            return;
        }

        $path = self::pidFilePath();

        if (is_link($path)) {
            return;
        }

        $raw = @file_get_contents($path);
        $pidInFile = $raw === false ? null : (int) $raw;

        if ($pidInFile === getmypid()) {
            return;
        }

        if ($pidInFile !== null && $pidInFile > 0 && ProcessInspector::isTorqueMaster($pidInFile)) {
            ($this->logger)("PID file is owned by live master {$pidInFile}; self-demoting into a drain.");
            $this->ownsPidFile = false;
            $this->drainRequested = true;

            return;
        }

        if (! $this->draining && ! $this->drainRequested) {
            ($this->logger)($raw === false
                ? 'PID file missing; rewriting.'
                : "PID file held stale PID {$pidInFile}; reclaiming.");

            try {
                $this->writePidFile();
            } catch (\Throwable $e) {
                ($this->logger)("PID file rewrite failed: {$e->getMessage()}");
            }
        }
    }

    /**
     * Wait until every group with a target above 0 has at least one of this
     * master's own workers publishing a metrics heartbeat, proving the new
     * fleet actually boots and runs in each of them.
     *
     * Children are reaped (not respawned) while waiting; a fleet whose every
     * worker died, or a group whose every worker died, is reported failed
     * immediately.
     */
    private function waitForOwnFleetReady(): bool
    {
        $timeout = Narrow::float($this->config['takeover_ready_timeout_seconds'] ?? null, 30.0);
        $deadline = microtime(true) + $timeout;

        $publisher = $this->makeMetricsPublisher();
        $required = array_filter($this->groups(), static fn (WorkerGroup $group): bool => $group->target > 0);

        while (microtime(true) < $deadline && ! $this->shouldStop) {
            while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
                $this->forgetWorker($pid);
                ($this->logger)("Worker PID {$pid} exited during takeover readiness.");
            }

            if ($this->workerPids === []) {
                return false;
            }

            foreach ($required as $group) {
                if ($this->groupPids($group) === []) {
                    return false;
                }
            }

            try {
                $ready = [];

                foreach ($publisher->getAllWorkerMetrics() as $workerId => $data) {
                    if ($this->isOwnWorker((string) $workerId, $data)) {
                        $ready[$this->groupOf(self::metricsPid((string) $workerId, $data))->name] = true;
                    }
                }

                if ($ready !== [] && array_diff_key($required, $ready) === []) {
                    return true;
                }
            } catch (\Throwable) {
                // Redis hiccup: keep polling until the deadline.
            }

            usleep(250_000);
        }

        return false;
    }

    /**
     * Ask the old master to drain, master-to-master.
     *
     * Idempotent with torque:reload's own signal; this copy covers a reload
     * process that died between spawning us and signalling. Only a process
     * positively identified as a torque master is ever signalled: SIGUSR2's
     * default disposition terminates, so a recycled PID must never receive it.
     */
    private function signalOldMaster(): void
    {
        $oldPid = $this->takeoverPid;

        if ($oldPid === null || $oldPid === getmypid()) {
            return;
        }

        if (! posix_kill($oldPid, 0)) {
            ($this->logger)("Old master (PID {$oldPid}) already exited.");

            return;
        }

        $cmdline = ProcessInspector::commandLine($oldPid);

        if ($cmdline === null || ! str_contains($cmdline, 'torque:start')) {
            ($this->logger)("PID {$oldPid} is not identifiably a torque master; not signalling it.");

            return;
        }

        posix_kill($oldPid, SIGUSR2);
        ($this->logger)("Signalled old master (PID {$oldPid}) to drain.");
    }

    /**
     * The OpenTelemetry bridge, resolved once: null while `metrics.otel` is off or
     * fledge-apm binds no MeterProvider, which leaves the tick one null check.
     */
    private function otel(): ?OtelBridge
    {
        if (! $this->otelResolved) {
            $this->otelResolved = true;
            $this->otel = OtelBridge::make($this->config);
        }

        return $this->otel;
    }

    /**
     * Hand the fleet numbers to the OpenTelemetry bridge and export when due.
     *
     * Fleet-wide numbers come from the master only: every worker reporting them
     * would multiply them by the fleet size when summed. The breaker is read from
     * Redis, not followed through its events: those fire in whichever worker or
     * command tripped or closed it, and an open breaker ends by expiry with none.
     *
     * Runs on the maintenance tick, whose time the watchdog discounts: the export
     * is synchronous, at most once per interval and bounded by the OTLP timeouts
     * ({@see OtelBridge::collectMaster()}). Nothing it does reaches the loop as
     * an exception.
     *
     * The clock is injectable so it can be exercised without the monitor loop.
     */
    private function publishOtelMetrics(?float $now = null): void
    {
        try {
            $otel = $this->otel();

            if ($otel === null) {
                return;
            }

            $now ??= microtime(true);
            $circuits = null;

            if ($this->otelCircuitsDueAt === null || $now >= $this->otelCircuitsDueAt) {
                $this->otelCircuitsDueAt = $now + self::OTEL_CIRCUIT_CHECK_INTERVAL;
                $circuits = $this->circuitStates();
            }

            $otel->recordMaster(count($this->workerPids), $circuits);
            $otel->collectMaster();
        } catch (\Throwable) {
            // Telemetry never costs the master its supervision loop.
        }
    }

    /**
     * Breaker state of every configured queue that has a breaker, as the workers
     * read it: queue => open. Half-open counts as closed, since pickup resumed.
     * Null when Redis could not be read for every one of them, so the gauge
     * keeps its last values.
     *
     * @return array<string, bool>|null
     */
    private function circuitStates(): ?array
    {
        $cluster = Narrow::bool($this->configSection('redis')['cluster'] ?? null);

        try {
            $guarded = self::breakerGuardedQueues($this->config);

            if ($guarded === []) {
                return [];
            }

            $breaker = new CircuitBreaker(
                redisUri: $this->redisUri(),
                prefix: $this->redisPrefix(),
                config: $this->configSection('circuit_breaker'),
                streams: WorkerProcess::bareStreamConfigs(array_map(Narrow::map(...), $this->configSection('streams')), $cluster),
                cluster: $cluster,
                client: $this->masterRedis(),
            );

            $states = self::readCircuitStates($guarded, $breaker->isOpen(...));
        } catch (\Throwable) {
            $states = null;
        }

        if ($states === null) {
            $this->masterRedis = null;
        }

        return $states;
    }

    /**
     * Queue => open for every guarded queue, or null as soon as one read fails:
     * a queue that was never read is unknown, not closed. Pure, no Redis.
     *
     * @param  list<string>  $guarded
     * @param  Closure(string): bool  $isOpen  Throws when the state cannot be read.
     * @return array<string, bool>|null
     */
    public static function readCircuitStates(array $guarded, Closure $isOpen): ?array
    {
        $states = [];

        try {
            foreach ($guarded as $queue) {
                $states[$queue] = $isOpen($queue);
            }
        } catch (\Throwable) {
            return null;
        }

        return $states;
    }

    /**
     * The configured queues whose circuit breaker is on, as bare names: the ones
     * the OpenTelemetry breaker gauge polls. Static and pure, no Redis.
     *
     * @param  array<array-key, mixed>  $config  The merged Torque config.
     * @return list<string>
     */
    public static function breakerGuardedQueues(array $config): array
    {
        $cluster = Narrow::bool(Narrow::map($config['redis'] ?? null)['cluster'] ?? null);
        $configured = $config['queues'] ?? ['default'];
        $configured = is_array($configured) ? $configured : [$configured];

        // With worker groups, the queues of every group.
        if (is_array($config['groups'] ?? null) && $config['groups'] !== []) {
            $configured = [];

            foreach ($config['groups'] as $group) {
                $groupQueues = Narrow::map($group)['queues'] ?? [];
                array_push($configured, ...(is_array($groupQueues) ? array_values($groupQueues) : [$groupQueues]));
            }
        }

        $queues = array_values(array_unique(array_map(
            static fn (mixed $queue): string => WorkerProcess::bareQueueName(Narrow::string($queue), $cluster),
            $configured,
        )));

        // Settings only: the breaker opens no connection until it is asked for state.
        $breaker = new CircuitBreaker(
            redisUri: '',
            config: Narrow::map($config['circuit_breaker'] ?? null),
            streams: WorkerProcess::bareStreamConfigs(array_map(Narrow::map(...), Narrow::map($config['streams'] ?? null)), $cluster),
            cluster: $cluster,
        );

        return array_values(array_filter($queues, static fn (string $queue): bool => $breaker->settingsFor($queue) !== null));
    }

    /**
     * Publish the aggregated fleet metrics from the monitor loop.
     *
     * Throughput is a real jobs-per-second computed from the delta of
     * processed+failed counters between publishes; worker restarts reset
     * their counters, so negative deltas clamp to zero rather than
     * publishing nonsense.
     */
    private function publishAggregateMetrics(): void
    {
        if ($this->metricsPublisher === null || ! ($this->configSection('metrics')['enabled'] ?? true)) {
            return;
        }

        $interval = max(1, Narrow::int($this->configSection('metrics')['publish_interval'] ?? null, 1));
        $now = microtime(true);

        if ($this->lastAggregateAt !== null && ($now - $this->lastAggregateAt) < $interval) {
            return;
        }

        try {
            $workers = $this->ownWorkerMetrics($this->metricsPublisher->getAllWorkerMetrics());
            $aggregate = $this->metricsPublisher->aggregateFromWorkers($workers);

            $jobsFailed = Narrow::int($aggregate['jobs_failed'] ?? null);
            $jobsTotal = Narrow::int($aggregate['jobs_processed'] ?? null) + $jobsFailed;
            $perQueue = self::queueCounters($aggregate['per_queue'] ?? null);
            $perJob = self::jobCounters($aggregate['per_job'] ?? null);

            if ($this->lastAggregateJobsTotal !== null && $this->lastAggregateAt !== null && $now > $this->lastAggregateAt) {
                $delta = $jobsTotal - $this->lastAggregateJobsTotal;
                $aggregate['throughput'] = $delta > 0
                    ? round($delta / ($now - $this->lastAggregateAt), 2)
                    : 0.0;

                // Persist the same deltas into the metric rollups. The dashboard
                // reads those for a damped rate, exact daily counts and a
                // history that outlives any single page load. A worker that
                // restarted resets its counters, so every delta is clamped the
                // same way the throughput above is.
                $failedDelta = max(0, $jobsFailed - (int) $this->lastAggregateJobsFailed);

                $this->metricsPublisher->recordOutcomes(
                    max(0, $delta - $failedDelta),
                    $failedDelta,
                    $this->perQueueDeltas($perQueue),
                );

                $this->metricsPublisher->recordJobOutcomes($this->perJobDeltas($perJob));

                ['deltas' => $hostDeltas, 'counters' => $workerCounters] = self::hostDeltas(
                    $workers,
                    $this->lastWorkerCounters ?? [],
                );

                $this->metricsPublisher->recordHostOutcomes($hostDeltas);
                $this->lastWorkerCounters = $workerCounters;
            }

            // Gauges are point-in-time, so unlike the counters they are sampled
            // on every tick including the first.
            // Keyed by this master's node, the name its workers publish under:
            // every master writes only its own share, and readers add the
            // hosts up instead of averaging them.
            $this->metricsPublisher->recordGauges($this->gaugeSamples($aggregate), host: $this->node());
            $this->metricsPublisher->recordHostGauges($this->hostGaugeSamples($workers));

            $this->lastAggregateJobsTotal = $jobsTotal;
            $this->lastAggregateJobsFailed = $jobsFailed;
            $this->lastAggregatePerQueue = $perQueue;
            $this->lastAggregatePerJob = $perJob;
            $this->lastAggregateAt = $now;

            $this->metricsPublisher->publishAggregate($aggregate, $this->node());
            $this->publishPendingRespawns();
        } catch (RedisTimeoutException) {
            // The next tick starts on a fresh client rather than one whose
            // connection just went silent.
            $this->metricsPublisher = $this->makeMetricsPublisher();
            $this->masterRedis = null;
        } catch (\Throwable) {
            // Metrics must never take the master down.
        }
    }

    /**
     * Put the owed-respawn count in this host's live aggregate hash, next to
     * the fields {@see MetricsPublisher::publishAggregate()} writes, for
     * `torque:status`. A master whose forks keep failing has no workers left
     * to show anything else.
     *
     * One HSET per publish while respawns are owed, one more to write the 0,
     * and no round trip at all otherwise. The hash keeps the field through
     * later publishes, which only set their own fields, and loses it when it
     * expires, which reads as nothing owed.
     */
    private function publishPendingRespawns(): void
    {
        $pending = $this->pendingRespawns();

        if ($pending === 0 && $this->publishedPendingRespawns === 0) {
            return;
        }

        $this->masterRedis()->execute(
            'HSET',
            $this->redisPrefix().'metrics:live:'.MetricsPublisher::normaliseHost($this->node()),
            self::PENDING_RESPAWNS_FIELD,
            (string) $pending,
        );

        $this->publishedPendingRespawns = $pending;
    }

    /**
     * The aggregate's `per_queue` counters. A row that is no array reads as zeros,
     * as destructuring it did.
     *
     * @return array<string, array{0: int, 1: int}>
     */
    private static function queueCounters(mixed $value): array
    {
        $counters = [];

        foreach (Narrow::map($value) as $queue => $row) {
            $row = is_array($row) ? $row : [];
            $counters[$queue] = [Narrow::int($row[0] ?? null), Narrow::int($row[1] ?? null)];
        }

        return $counters;
    }

    /**
     * The aggregate's `per_job` counters, read like {@see queueCounters()}.
     *
     * @return array<string, array{0: int, 1: int, 2: float, 3: float}>
     */
    private static function jobCounters(mixed $value): array
    {
        $counters = [];

        foreach (Narrow::map($value) as $class => $row) {
            $row = is_array($row) ? $row : [];
            $counters[$class] = [
                Narrow::int($row[0] ?? null),
                Narrow::int($row[1] ?? null),
                Narrow::float($row[2] ?? null),
                Narrow::float($row[3] ?? null),
            ];
        }

        return $counters;
    }

    /**
     * Per-stream deltas since the previous publish, clamped at zero.
     *
     * @param  array<string, array{0: int, 1: int}>  $perQueue  Cumulative counters.
     * @return array<string, array{0: int, 1: int}>
     */
    private function perQueueDeltas(array $perQueue): array
    {
        $deltas = [];

        foreach ($perQueue as $queue => [$processed, $failed]) {
            [$lastProcessed, $lastFailed] = $this->lastAggregatePerQueue[$queue] ?? [0, 0];

            $processedDelta = max(0, (int) $processed - (int) $lastProcessed);
            $failedDelta = max(0, (int) $failed - (int) $lastFailed);

            if ($processedDelta > 0 || $failedDelta > 0) {
                $deltas[(string) $queue] = [$processedDelta, $failedDelta];
            }
        }

        return $deltas;
    }

    /**
     * Per-job-class deltas since the previous publish.
     *
     * Counters and the runtime sum are cumulative and clamp at zero the way the
     * stream deltas do. The runtime high-water mark is not cumulative: it is
     * whatever the largest run reported this tick was, so it passes through.
     *
     * @param  array<string, array{0: int, 1: int, 2: float, 3: float}>  $perJob  Cumulative counters.
     * @return array<string, array{0: int, 1: int, 2: float, 3: float}>
     */
    private function perJobDeltas(array $perJob): array
    {
        $deltas = [];

        foreach ($perJob as $class => [$processed, $failed, $runtimeSum, $runtimeMax]) {
            [$lastProcessed, $lastFailed, $lastRuntimeSum] = $this->lastAggregatePerJob[$class] ?? [0, 0, 0.0, 0.0];

            $processedDelta = max(0, (int) $processed - (int) $lastProcessed);
            $failedDelta = max(0, (int) $failed - (int) $lastFailed);

            if ($processedDelta > 0 || $failedDelta > 0) {
                $deltas[(string) $class] = [
                    $processedDelta,
                    $failedDelta,
                    max(0.0, (float) $runtimeSum - (float) $lastRuntimeSum),
                    (float) $runtimeMax,
                ];
            }
        }

        return $deltas;
    }

    /**
     * The host a worker runs on: the published field, or the host half of the
     * `{host}-{pid}-{hex}` id for rows written by older code.
     *
     * @param  array<string, mixed>  $worker
     */
    private static function hostOf(string $workerId, array $worker): string
    {
        $host = trim(Narrow::string($worker['host'] ?? null));

        return $host !== '' ? $host : WorkerId::parse($workerId)->host;
    }

    /**
     * Fold per-worker counter deltas into per-host outcome deltas.
     *
     * `ownWorkerMetrics()` has already narrowed the input to this master's own
     * children, so on a multi-host cluster every master writes only its own
     * host and no two ever contend for the same field.
     *
     * Pure and static so the fold can be tested without a fleet or a Redis,
     * the way {@see fleetDrainComplete()} is.
     *
     * @param  array<string, array<string, mixed>>  $workers  Raw worker hashes, this tick.
     * @param  array<string, array{0: int, 1: int}>  $previous  The same map, previous tick.
     * @return array{deltas: array<string, array{0: int, 1: int}>, counters: array<string, array{0: int, 1: int}>}
     */
    #[\NoDiscard]
    public static function hostDeltas(array $workers, array $previous): array
    {
        $deltas = [];
        $counters = [];

        foreach ($workers as $workerId => $worker) {
            $workerId = (string) $workerId;
            $processed = Narrow::int($worker['jobs_processed'] ?? null);
            $failed = Narrow::int($worker['jobs_failed'] ?? null);

            // Rebuilt from this tick's ids only, so a rotated worker's id falls
            // out and the map stays bounded by the live fleet.
            $counters[$workerId] = [$processed, $failed];

            // First sighting: record the baseline, contribute nothing.
            if (! isset($previous[$workerId])) {
                continue;
            }

            $host = self::hostOf($workerId, $worker);

            if ($host === '') {
                continue;
            }

            [$lastProcessed, $lastFailed] = $previous[$workerId];

            $processedDelta = max(0, $processed - (int) $lastProcessed);
            $failedDelta = max(0, $failed - (int) $lastFailed);

            if ($processedDelta === 0 && $failedDelta === 0) {
                continue;
            }

            [$hostProcessed, $hostFailed] = $deltas[$host] ?? [0, 0];
            $deltas[$host] = [$hostProcessed + $processedDelta, $hostFailed + $failedDelta];
        }

        return ['deltas' => $deltas, 'counters' => $counters];
    }

    /**
     * Per-host gauge samples for this tick.
     *
     * Slot pressure is what the workers screen exists to show, worker count is
     * the "that box lost half its fleet at 02:00" signal that slots alone
     * cannot give when workers have different slot counts, and memory is what
     * decides a recycle.
     *
     * Latency is deliberately absent: a worker's `avg_latency_ms` is an average
     * over its whole life, so bucketing it would draw a nearly flat line that
     * reads like a measurement and is not one. That needs a windowed latency in
     * the collector first.
     *
     * @param  array<string, array<string, mixed>>  $workers
     * @return array<string, array<string, float>>
     */
    private static function hostGaugeSamples(array $workers): array
    {
        $hosts = [];

        foreach ($workers as $workerId => $worker) {
            $host = self::hostOf((string) $workerId, $worker);

            if ($host === '') {
                continue;
            }

            $memoryMb = Narrow::float($worker['memory_bytes'] ?? null) / 1_048_576;

            $sample = $hosts[$host] ?? [
                MetricsPublisher::GAUGE_HOST_BUSY_SLOTS => 0.0,
                MetricsPublisher::GAUGE_HOST_TOTAL_SLOTS => 0.0,
                MetricsPublisher::GAUGE_HOST_MEMORY => 0.0,
                MetricsPublisher::GAUGE_HOST_WORKER_MEMORY_PEAK => 0.0,
                MetricsPublisher::GAUGE_HOST_WORKERS => 0.0,
            ];

            $sample[MetricsPublisher::GAUGE_HOST_BUSY_SLOTS] += Narrow::float($worker['active_slots'] ?? null);
            $sample[MetricsPublisher::GAUGE_HOST_TOTAL_SLOTS] += Narrow::float($worker['total_slots'] ?? null);
            $sample[MetricsPublisher::GAUGE_HOST_MEMORY] += $memoryMb;
            // Slots and memory sum across the box; the peak is the largest
            // single worker, which is the number a recycle threshold is set on.
            $sample[MetricsPublisher::GAUGE_HOST_WORKER_MEMORY_PEAK] = max(
                $sample[MetricsPublisher::GAUGE_HOST_WORKER_MEMORY_PEAK],
                $memoryMb,
            );
            $sample[MetricsPublisher::GAUGE_HOST_WORKERS]++;

            $hosts[$host] = $sample;
        }

        return $hosts;
    }

    /**
     * Gauge samples for this tick: the fleet numbers plus the queue depth.
     *
     * Depth is the one figure the aggregate cannot supply, so it is probed here
     * with one script call per stream. A stream whose consumer group
     * does not exist yet must not cost us the rest of the samples, hence the
     * per-stream rescue.
     *
     * @param  array<string, mixed>  $aggregate
     * @return array<string, float>
     */
    private function gaugeSamples(array $aggregate): array
    {
        $pending = 0;
        $delayed = 0;
        $probe = $this->depthProbe ??= rescue(fn (): StreamQueue => $this->makeDepthProbe(), null, false);

        if ($probe !== null) {
            foreach (array_keys((array) ($this->config['streams'] ?? [])) as $stream) {
                // One round trip per stream; pending is the waiting count. A
                // silent socket would time out once per stream, so the probe is
                // dropped at the first and rebuilt on the next tick.
                try {
                    $depths = $probe->depths((string) $stream);
                } catch (RedisTimeoutException) {
                    $this->depthProbe = null;

                    break;
                } catch (\Throwable) {
                    $depths = null;
                }

                $pending += (int) ($depths['waiting'] ?? 0);
                $delayed += (int) ($depths['delayed'] ?? 0);
            }
        }

        return [
            MetricsPublisher::GAUGE_LATENCY => Narrow::float($aggregate['avg_latency'] ?? null),
            MetricsPublisher::GAUGE_CONCURRENT => Narrow::float($aggregate['concurrent'] ?? null),
            MetricsPublisher::GAUGE_MEMORY => Narrow::float($aggregate['memory_mb'] ?? null),
            MetricsPublisher::GAUGE_WORKER_MEMORY_PEAK => Narrow::float($aggregate['memory_peak_mb'] ?? null),
            MetricsPublisher::GAUGE_PENDING => (float) $pending,
            MetricsPublisher::GAUGE_DELAYED => (float) $delayed,
        ];
    }

    /**
     * Write the master PID to the PID file atomically.
     *
     * Refuses to start if the PID path already exists as a symlink: unlinking
     * and recreating opens a small TOCTOU window where an attacker with write
     * access to the storage dir could redirect the rename.
     *
     * @throws \RuntimeException
     */
    private function writePidFile(): void
    {
        $path = self::pidFilePath();

        if (is_link($path)) {
            throw new \RuntimeException("Refusing to start: PID path {$path} is a symlink.");
        }

        $tmpPath = $path.'.'.getmypid().'.tmp';

        // The temp path is predictable, so a local user with write access to
        // storage/ could pre-plant a symlink there and have the write truncate
        // an arbitrary file. A stale leftover (or planted link) is removed
        // (unlink never follows a symlink), then the file is created with
        // fopen 'x' (O_CREAT|O_EXCL), which fails instead of following a link
        // that appears in the meantime.
        if (is_link($tmpPath) || file_exists($tmpPath)) {
            @unlink($tmpPath);
        }

        // Group-writable from birth: deploy tooling that chowns storage to the
        // web user (Deployer writable_mode=chown with a different http_user)
        // must not lock the supervised master's own runtime files away from
        // it. A umask-created mode avoids a follow-up chmod(), which would
        // follow a symlink swapped in after creation.
        $previousUmask = umask(0002);

        try {
            $handle = @fopen($tmpPath, 'x');
        } finally {
            umask($previousUmask);
        }

        if ($handle === false) {
            throw new \RuntimeException("Failed to create temporary PID file at {$tmpPath} exclusively.");
        }

        $written = flock($handle, LOCK_EX) && fwrite($handle, (string) getmypid()) !== false;
        fclose($handle);

        if (! $written) {
            @unlink($tmpPath);
            throw new \RuntimeException("Failed to write temporary PID file at {$tmpPath}.");
        }

        if (! rename($tmpPath, $path)) {
            @unlink($tmpPath);
            throw new \RuntimeException("Failed to move PID file to {$path}.");
        }
    }

    /**
     * Remove the PID file on shutdown.
     *
     * After a zero-downtime reload the replacement master has already
     * rewritten `storage/torque.pid` with its own PID; the draining old
     * master must not clobber that, so only unlink when the file still
     * points at our own PID.
     */
    private function removePidFile(): void
    {
        $path = self::pidFilePath();

        if (! file_exists($path) || is_link($path)) {
            return;
        }

        $pidInFile = (int) @file_get_contents($path);

        if ($pidInFile === getmypid()) {
            @unlink($path);
        }
    }

    /**
     * Read the master PID from the PID file, or null if not running.
     */
    public static function readPid(): ?int
    {
        $path = self::pidFilePath();

        if (! file_exists($path) || is_link($path)) {
            return null;
        }

        $pid = (int) file_get_contents($path);

        if ($pid <= 0) {
            return null;
        }

        // The PID must be alive AND actually be a Torque master. The
        // command-line check guards against a recycled PID: when a stale
        // PID file survives a container restart on a bind mount, its
        // number is often reassigned to an unrelated process (php-fpm,
        // the test runner, ...) which posix_kill alone cannot tell apart
        // from a real master.
        //
        // Readers never unlink a stale file: during a takeover the old
        // master's death races the new master's atomic rename, and a reader
        // that unlinks in that window deletes the NEW master's entry. A dead
        // PID simply reads as "not running"; the owning master's lease
        // maintenance rewrites or reclaims the file on its own.
        if (posix_kill($pid, 0) && ProcessInspector::isTorqueMaster($pid)) {
            return $pid;
        }

        return null;
    }
}
