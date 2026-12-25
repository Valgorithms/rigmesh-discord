<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord\Sharding;

use Closure;
use InvalidArgumentException;
use React\Promise\PromiseInterface;
use Throwable;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

use function React\Promise\resolve;

/**
 * Opt-in multi-host DiscordPHP shard coordinator backed by injectable RM01/mesh transport.
 *
 * Keeps DiscordPHP core untouched and coordinates shard ownership, health, aggregate stats,
 * and deterministic rolling-restart plans without exposing a Redis port on the network.
 */
final class RigmeshShardCoordinator
{
    public const string PEER_ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';
    public const string STATUS_PATTERN = '/^[A-Za-z0-9._-]{1,32}$/D';
    public const int DEFAULT_MAX_AGE_SECONDS = 90;
    public const int DEFAULT_RESTART_STEP_SECONDS = 15;
    public const int DEFAULT_DRAIN_TIMEOUT_SECONDS = 30;
    public const int MAX_RESTART_REASON_LENGTH = 128;

    public const string OP_REGISTER = 'discord.shard.register';
    public const string OP_HEARTBEAT = 'discord.shard.heartbeat';
    public const string OP_STATUS = 'discord.shard.status';
    public const string OP_RESTART_PLAN = 'discord.shard.restart_plan';

    /** @var list<string> */
    public const array SUPPORTED_OPS = [
        self::OP_REGISTER,
        self::OP_HEARTBEAT,
        self::OP_STATUS,
        self::OP_RESTART_PLAN,
    ];

    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @var (Closure(string, array<string, mixed>): mixed)|null */
    private readonly ?Closure $transport;

    /** @var array<int, array{shard_id: int, shard_count: int, peer_id: string, guild_count: int, latency_ms: ?float, status: string, registered_at: int, last_heartbeat_at: int, meta: array<array-key, mixed>}> */
    private array $shards = [];

    /**
     * @param (callable(): int)|null $clock
     * @param (callable(string, array<string, mixed>): mixed)|null $transport
     */
    public function __construct(
        ?callable $clock = null,
        ?callable $transport = null,
        private readonly Provenance $provenance = Provenance::Untested,
    ) {
        $this->clock = $clock !== null ? $clock(...) : static fn (): int => time();
        $this->transport = $transport !== null ? $transport(...) : null;
    }

    /**
     * Register (or re-register) a shard owned by a validated peer ID.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function registerShard(
        int $shardId,
        int $shardCount,
        string $peerId,
        int $guildCount = 0,
        int|float|null $latencyMs = null,
        string $status = 'ready',
        array $meta = [],
    ): array {
        self::validateShardBounds($shardId, $shardCount);
        $validPeerId = self::validatePeerId($peerId);
        $validGuildCount = self::validateGuildCount($guildCount);
        $validLatencyMs = self::validateLatencyMs($latencyMs);
        $validStatus = self::validateStatus($status);
        $sanitizedMeta = self::sanitizeMeta($meta);

        $now = ($this->clock)();
        $existing = $this->shards[$shardId] ?? null;
        $registeredAt = ($existing !== null && $existing['peer_id'] === $validPeerId)
            ? $existing['registered_at']
            : $now;

        $entry = [
            'shard_id' => $shardId,
            'shard_count' => $shardCount,
            'peer_id' => $validPeerId,
            'guild_count' => $validGuildCount,
            'latency_ms' => $validLatencyMs,
            'status' => $validStatus,
            'registered_at' => $registeredAt,
            'last_heartbeat_at' => $now,
            'meta' => $sanitizedMeta,
        ];

        $this->shards[$shardId] = $entry;
        ksort($this->shards);

        return $entry;
    }

    /**
     * Record a heartbeat for an already registered shard.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function heartbeat(
        int $shardId,
        string $peerId,
        int $guildCount,
        int|float|null $latencyMs = null,
        ?string $status = null,
        array $meta = [],
    ): array {
        if (!isset($this->shards[$shardId])) {
            throw new InvalidArgumentException("Shard {$shardId} is not registered.");
        }

        $validPeerId = self::validatePeerId($peerId);
        if ($this->shards[$shardId]['peer_id'] !== $validPeerId) {
            throw new InvalidArgumentException("Peer mismatch for shard {$shardId}.");
        }

        $validGuildCount = self::validateGuildCount($guildCount);
        $validLatencyMs = self::validateLatencyMs($latencyMs);
        $validStatus = $status !== null ? self::validateStatus($status) : $this->shards[$shardId]['status'];
        $sanitizedMeta = $meta !== [] ? self::sanitizeMeta($meta) : $this->shards[$shardId]['meta'];

        $entry = $this->shards[$shardId];
        $entry['guild_count'] = $validGuildCount;
        $entry['latency_ms'] = $validLatencyMs;
        $entry['status'] = $validStatus;
        $entry['last_heartbeat_at'] = ($this->clock)();
        $entry['meta'] = $sanitizedMeta;

        $this->shards[$shardId] = $entry;

        return $entry;
    }

    /**
     * Remove a registered shard, optionally enforcing owning peer_id match.
     */
    public function unregisterShard(int $shardId, ?string $peerId = null): bool
    {
        if (!isset($this->shards[$shardId])) {
            return false;
        }

        if ($peerId !== null) {
            $validPeerId = self::validatePeerId($peerId);
            if ($this->shards[$shardId]['peer_id'] !== $validPeerId) {
                throw new InvalidArgumentException("Peer mismatch for shard {$shardId}.");
            }
        }

        unset($this->shards[$shardId]);

        return true;
    }

    /**
     * Return all registered shards ordered deterministically by shard_id.
     *
     * @return list<array<string, mixed>>
     */
    public function shards(): array
    {
        ksort($this->shards);

        return array_values($this->shards);
    }

    /**
     * Return shards whose last heartbeat is strictly older than $maxAgeSeconds.
     *
     * @return list<array<string, mixed>>
     */
    public function staleShards(int $maxAgeSeconds = self::DEFAULT_MAX_AGE_SECONDS): array
    {
        self::validateMaxAge($maxAgeSeconds);
        $now = ($this->clock)();
        $stale = [];

        foreach ($this->shards() as $shard) {
            $age = max(0, $now - (int) $shard['last_heartbeat_at']);
            if ($age > $maxAgeSeconds) {
                $shard['age_seconds'] = $age;
                $stale[] = $shard;
            }
        }

        return $stale;
    }

    /**
     * Compute sanitized aggregate statistics across registered shards with honest provenance.
     *
     * @return array<string, mixed>
     */
    public function aggregateStats(int $maxAgeSeconds = self::DEFAULT_MAX_AGE_SECONDS): array
    {
        self::validateMaxAge($maxAgeSeconds);
        $now = ($this->clock)();

        $totalShards = 0;
        $activeShards = 0;
        $staleShardIds = [];
        $totalGuilds = 0;
        $activeGuilds = 0;
        $latencySum = 0.0;
        $latencyCount = 0;
        $maxLatency = null;

        foreach ($this->shards() as $shard) {
            $totalShards++;
            $guildCount = (int) $shard['guild_count'];
            $totalGuilds += $guildCount;

            $age = max(0, $now - (int) $shard['last_heartbeat_at']);
            if ($age > $maxAgeSeconds) {
                $staleShardIds[] = (int) $shard['shard_id'];
                continue;
            }

            $activeShards++;
            $activeGuilds += $guildCount;

            if ($shard['latency_ms'] !== null) {
                $latency = (float) $shard['latency_ms'];
                $latencySum += $latency;
                $latencyCount++;
                if ($maxLatency === null || $latency > $maxLatency) {
                    $maxLatency = $latency;
                }
            }
        }

        return [
            'total_shards' => $totalShards,
            'active_shards' => $activeShards,
            'stale_shards' => count($staleShardIds),
            'stale_shard_ids' => $staleShardIds,
            'total_guilds' => $totalGuilds,
            'active_guilds' => $activeGuilds,
            'mean_latency_ms' => $latencyCount > 0 ? round($latencySum / $latencyCount, 3) : null,
            'max_latency_ms' => $maxLatency !== null ? round($maxLatency, 3) : null,
            'max_age_seconds' => $maxAgeSeconds,
            'generated_at' => $now,
            'provenance' => $this->provenance->value,
        ];
    }

    /**
     * Build an ordered, deterministic shard-by-shard drain/restart plan without killing all shards at once.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function requestRollingRestart(array $options = []): array
    {
        $allowedKeys = [
            'shard_ids',
            'max_concurrent',
            'step_delay_seconds',
            'drain_timeout_seconds',
            'reason',
            'require_healthy_before_next',
        ];
        self::rejectUnexpectedKeys($options, $allowedKeys, 'requestRollingRestart');

        $targetIds = $this->resolveRestartTargets($options['shard_ids'] ?? null);
        $requestedMaxConcurrent = $options['max_concurrent'] ?? 1;
        if (!is_int($requestedMaxConcurrent) || $requestedMaxConcurrent < 1) {
            throw new InvalidArgumentException('max_concurrent must be an integer >= 1.');
        }

        $stepDelay = $options['step_delay_seconds'] ?? self::DEFAULT_RESTART_STEP_SECONDS;
        if (!is_int($stepDelay) || $stepDelay < 0 || $stepDelay > 3600) {
            throw new InvalidArgumentException('step_delay_seconds must be an integer between 0 and 3600.');
        }

        $drainTimeout = $options['drain_timeout_seconds'] ?? self::DEFAULT_DRAIN_TIMEOUT_SECONDS;
        if (!is_int($drainTimeout) || $drainTimeout < 1 || $drainTimeout > 600) {
            throw new InvalidArgumentException('drain_timeout_seconds must be an integer between 1 and 600.');
        }

        $requireHealthy = $options['require_healthy_before_next'] ?? true;
        if (!is_bool($requireHealthy)) {
            throw new InvalidArgumentException('require_healthy_before_next must be a boolean.');
        }

        $reasonRaw = $options['reason'] ?? 'operator_requested';
        if (!is_string($reasonRaw)) {
            throw new InvalidArgumentException('reason must be a string.');
        }
        $reason = PrivacySanitizer::sanitizeString(trim($reasonRaw));
        if ($reason === '') {
            $reason = 'operator_requested';
        }
        if (strlen($reason) > self::MAX_RESTART_REASON_LENGTH) {
            $reason = substr($reason, 0, self::MAX_RESTART_REASON_LENGTH);
        }

        $now = ($this->clock)();
        $totalTargets = count($targetIds);
        $effectiveMaxConcurrent = $totalTargets > 1
            ? min($requestedMaxConcurrent, $totalTargets - 1)
            : 1;

        $steps = [];
        if ($totalTargets > 0) {
            $batches = array_chunk($targetIds, $effectiveMaxConcurrent);
            $lastIndex = count($batches) - 1;
            foreach ($batches as $index => $batch) {
                $actions = [];
                foreach ($batch as $shardId) {
                    $actions[] = [
                        'shard_id' => $shardId,
                        'peer_id' => $this->shards[$shardId]['peer_id'],
                        'phase' => 'drain_then_restart',
                        'drain_timeout_seconds' => $drainTimeout,
                    ];
                }

                $steps[] = [
                    'step' => $index + 1,
                    'shard_ids' => $batch,
                    'actions' => $actions,
                    'scheduled_at' => $now + ($index * $stepDelay),
                    'wait_after_seconds' => $index < $lastIndex ? $stepDelay : 0,
                    'require_healthy_before_next' => $requireHealthy,
                ];
            }
        }

        $seed = json_encode([
            'targets' => $targetIds,
            'peers' => array_map(fn (int $id): string => $this->shards[$id]['peer_id'], $targetIds),
            'created_at' => $now,
            'max_concurrent' => $effectiveMaxConcurrent,
            'step_delay_seconds' => $stepDelay,
            'drain_timeout_seconds' => $drainTimeout,
            'require_healthy_before_next' => $requireHealthy,
            'reason' => $reason,
        ], JSON_UNESCAPED_SLASHES) ?: '';

        return [
            'plan_id' => 'rst-' . substr(hash('sha256', $seed), 0, 12),
            'created_at' => $now,
            'reason' => $reason,
            'ordered_shard_ids' => $targetIds,
            'requested_max_concurrent' => $requestedMaxConcurrent,
            'max_concurrent' => $effectiveMaxConcurrent,
            'all_shards_at_once' => $totalTargets > 1 && $effectiveMaxConcurrent >= $totalTargets,
            'step_delay_seconds' => $stepDelay,
            'drain_timeout_seconds' => $drainTimeout,
            'require_healthy_before_next' => $requireHealthy,
            'step_count' => count($steps),
            'steps' => $steps,
            'advisory_only' => true,
            'provenance' => $this->provenance->value,
        ];
    }

    /**
     * Dispatch an incoming RM01 coordinator op against local coordinator state.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function handleMeshOp(string $op, array $params = []): array
    {
        try {
            $data = match ($op) {
                self::OP_REGISTER => $this->handleRegisterOp($params),
                self::OP_HEARTBEAT => $this->handleHeartbeatOp($params),
                self::OP_STATUS => $this->handleStatusOp($params),
                self::OP_RESTART_PLAN => $this->requestRollingRestart($params),
                default => throw new InvalidArgumentException("Unsupported coordinator op: {$op}"),
            };

            return [
                'ok' => true,
                'op' => $op,
                'data' => PrivacySanitizer::sanitizeArray($data),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'op' => PrivacySanitizer::sanitizeString($op),
                'error' => PrivacySanitizer::sanitizeString($e->getMessage()),
            ];
        }
    }

    /**
     * Forward an allowlisted RM01 shard op over the injected encrypted LAN/WAN mesh transport.
     *
     * @param array<string, mixed> $params
     * @return PromiseInterface<array<string, mixed>>
     */
    public function sendMeshOp(string $op, array $params = []): PromiseInterface
    {
        if (!in_array($op, self::SUPPORTED_OPS, true)) {
            return resolve([
                'ok' => false,
                'op' => PrivacySanitizer::sanitizeString($op),
                'error' => 'Unsupported coordinator op.',
            ]);
        }

        if ($this->transport === null) {
            return resolve([
                'ok' => false,
                'op' => $op,
                'error' => 'No mesh transport configured.',
            ]);
        }

        $sanitizedParams = self::sanitizeMeta($params);

        try {
            $result = ($this->transport)($op, $sanitizedParams);
        } catch (Throwable $e) {
            return resolve([
                'ok' => false,
                'op' => $op,
                'error' => PrivacySanitizer::sanitizeString($e->getMessage()),
            ]);
        }

        if ($result instanceof PromiseInterface) {
            return $result->then(
                static fn (mixed $value): array => is_array($value)
                    ? PrivacySanitizer::sanitizeArray($value)
                    : ['ok' => false, 'op' => $op, 'error' => 'Invalid mesh transport response.'],
                static fn (Throwable $e): array => [
                    'ok' => false,
                    'op' => $op,
                    'error' => PrivacySanitizer::sanitizeString($e->getMessage()),
                ],
            );
        }

        if (is_array($result)) {
            return resolve(PrivacySanitizer::sanitizeArray($result));
        }

        return resolve([
            'ok' => false,
            'op' => $op,
            'error' => 'Invalid mesh transport response.',
        ]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleRegisterOp(array $params): array
    {
        self::rejectUnexpectedKeys(
            $params,
            ['shard_id', 'shard_count', 'peer_id', 'guild_count', 'latency_ms', 'status', 'meta'],
            self::OP_REGISTER,
        );

        $shardId = self::requireIntParam($params, 'shard_id');
        $shardCount = self::requireIntParam($params, 'shard_count');
        $peerId = self::requireStringParam($params, 'peer_id');
        $guildCount = self::optionalIntParam($params, 'guild_count', 0);
        $latencyMs = self::optionalLatencyParam($params, 'latency_ms');
        $status = self::optionalStringParam($params, 'status', 'ready');
        $meta = self::optionalArrayParam($params, 'meta');

        return $this->registerShard($shardId, $shardCount, $peerId, $guildCount, $latencyMs, $status, $meta);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleHeartbeatOp(array $params): array
    {
        self::rejectUnexpectedKeys(
            $params,
            ['shard_id', 'peer_id', 'guild_count', 'latency_ms', 'status', 'meta'],
            self::OP_HEARTBEAT,
        );

        $shardId = self::requireIntParam($params, 'shard_id');
        $peerId = self::requireStringParam($params, 'peer_id');
        $guildCount = self::requireIntParam($params, 'guild_count');
        $latencyMs = self::optionalLatencyParam($params, 'latency_ms');
        $status = array_key_exists('status', $params) && $params['status'] !== null
            ? self::requireStringParam($params, 'status')
            : null;
        $meta = self::optionalArrayParam($params, 'meta');

        return $this->heartbeat($shardId, $peerId, $guildCount, $latencyMs, $status, $meta);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleStatusOp(array $params): array
    {
        self::rejectUnexpectedKeys($params, ['max_age_seconds'], self::OP_STATUS);
        $maxAgeSeconds = self::optionalIntParam($params, 'max_age_seconds', self::DEFAULT_MAX_AGE_SECONDS);

        return [
            'shards' => $this->shards(),
            'stale_shards' => $this->staleShards($maxAgeSeconds),
            'stats' => $this->aggregateStats($maxAgeSeconds),
        ];
    }

    /**
     * @return list<int>
     */
    private function resolveRestartTargets(mixed $requested): array
    {
        if ($requested === null) {
            $ids = array_keys($this->shards);
            sort($ids);

            return $ids;
        }

        if (!is_array($requested) || !array_is_list($requested)) {
            throw new InvalidArgumentException('shard_ids must be a list of integers.');
        }

        $targets = [];
        foreach ($requested as $id) {
            if (!is_int($id) || $id < 0) {
                throw new InvalidArgumentException('Each shard_id must be an integer >= 0.');
            }
            if (!isset($this->shards[$id])) {
                throw new InvalidArgumentException("Shard {$id} is not registered.");
            }
            $targets[$id] = $id;
        }

        ksort($targets);

        return array_values($targets);
    }

    private static function validateShardBounds(int $shardId, int $shardCount): void
    {
        if ($shardCount < 1) {
            throw new InvalidArgumentException('shard_count must be >= 1.');
        }

        if ($shardId < 0 || $shardId >= $shardCount) {
            throw new InvalidArgumentException("shard_id must satisfy 0 <= shard_id < shard_count ({$shardCount}).");
        }
    }

    private static function validatePeerId(string $peerId): string
    {
        if (
            preg_match(self::PEER_ID_PATTERN, $peerId) !== 1
            || $peerId === '.'
            || str_contains($peerId, '..')
        ) {
            throw new InvalidArgumentException('Invalid peer_id: must match ^[A-Za-z0-9._-]{1,64}$ without traversal segments.');
        }

        if (filter_var($peerId, FILTER_VALIDATE_IP) !== false) {
            throw new InvalidArgumentException('Invalid peer_id: raw IP addresses are not permitted.');
        }

        return $peerId;
    }

    private static function validateGuildCount(int $guildCount): int
    {
        if ($guildCount < 0) {
            throw new InvalidArgumentException('guild_count must be >= 0.');
        }

        return $guildCount;
    }

    private static function validateLatencyMs(int|float|null $latencyMs): ?float
    {
        if ($latencyMs === null) {
            return null;
        }

        $value = (float) $latencyMs;
        if (!is_finite($value) || $value < 0.0) {
            throw new InvalidArgumentException('latency_ms must be a finite number >= 0 or null.');
        }

        return round($value, 3);
    }

    private static function validateStatus(string $status): string
    {
        if (preg_match(self::STATUS_PATTERN, $status) !== 1) {
            throw new InvalidArgumentException('Invalid status: must match ^[A-Za-z0-9._-]{1,32}$.');
        }

        return $status;
    }

    private static function validateMaxAge(int $maxAgeSeconds): void
    {
        if ($maxAgeSeconds < 0) {
            throw new InvalidArgumentException('max_age_seconds must be >= 0.');
        }
    }

    /**
     * @param array<array-key, mixed> $meta
     * @return array<array-key, mixed>
     */
    private static function sanitizeMeta(array $meta): array
    {
        $filtered = [];
        foreach ($meta as $key => $value) {
            if (is_string($key) && PrivacySanitizer::isSensitiveKey($key)) {
                $filtered[$key] = PrivacySanitizer::REDACTED;
                continue;
            }
            if (is_array($value)) {
                $filtered[$key] = self::sanitizeMeta($value);
            } elseif (is_string($value)) {
                $filtered[$key] = PrivacySanitizer::sanitizeString($value);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $filtered[$key] = $value;
            }
        }

        return PrivacySanitizer::sanitizeArray($filtered);
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string> $allowedKeys
     */
    private static function rejectUnexpectedKeys(array $params, array $allowedKeys, string $context): void
    {
        foreach (array_keys($params) as $key) {
            if (!is_string($key) || !in_array($key, $allowedKeys, true)) {
                $safeKey = is_string($key) ? PrivacySanitizer::sanitizeString($key) : (string) $key;
                throw new InvalidArgumentException("Unexpected parameter '{$safeKey}' for '{$context}'.");
            }
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function requireIntParam(array $params, string $key): int
    {
        if (!array_key_exists($key, $params) || !is_int($params[$key])) {
            throw new InvalidArgumentException("Parameter '{$key}' must be an integer.");
        }

        return $params[$key];
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function optionalIntParam(array $params, string $key, int $default): int
    {
        if (!array_key_exists($key, $params)) {
            return $default;
        }
        if (!is_int($params[$key])) {
            throw new InvalidArgumentException("Parameter '{$key}' must be an integer.");
        }

        return $params[$key];
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function requireStringParam(array $params, string $key): string
    {
        if (!array_key_exists($key, $params) || !is_string($params[$key])) {
            throw new InvalidArgumentException("Parameter '{$key}' must be a string.");
        }

        return $params[$key];
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function optionalStringParam(array $params, string $key, string $default): string
    {
        if (!array_key_exists($key, $params)) {
            return $default;
        }
        if (!is_string($params[$key])) {
            throw new InvalidArgumentException("Parameter '{$key}' must be a string.");
        }

        return $params[$key];
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function optionalLatencyParam(array $params, string $key): int|float|null
    {
        if (!array_key_exists($key, $params) || $params[$key] === null) {
            return null;
        }
        if (!is_int($params[$key]) && !is_float($params[$key])) {
            throw new InvalidArgumentException("Parameter '{$key}' must be a number or null.");
        }

        return $params[$key];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function optionalArrayParam(array $params, string $key): array
    {
        if (!array_key_exists($key, $params)) {
            return [];
        }
        if (!is_array($params[$key])) {
            throw new InvalidArgumentException("Parameter '{$key}' must be an array.");
        }

        return $params[$key];
    }
}
