<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use RuntimeException;
use Valgorithms\Rigmesh\Discord\Sharding\RigmeshShardCoordinator;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

use function React\Promise\reject;
use function React\Promise\resolve;

final class ShardCoordinatorTest extends TestCase
{
    public function testRegisterHeartbeatUnregisterAndDeterministicOrdering(): void
    {
        $now = 1_700_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };

        $coordinator = new RigmeshShardCoordinator(clock: $clock, provenance: Provenance::Measured);

        // Register out of order to verify ascending shard_id sorting.
        $s2 = $coordinator->registerShard(2, 4, 'node-gamma', 30, 62.3456, 'ready', ['region' => 'us-west']);
        $s0 = $coordinator->registerShard(0, 4, 'node-alpha', 50, 28, 'ready');

        self::assertSame(2, $s2['shard_id']);
        self::assertSame(4, $s2['shard_count']);
        self::assertSame(62.346, $s2['latency_ms']);
        self::assertSame(28.0, $s0['latency_ms']);
        self::assertSame([0, 2], array_column($coordinator->shards(), 'shard_id'));

        $now += 20;
        $hb = $coordinator->heartbeat(0, 'node-alpha', 55, 31.5, 'ready', ['zone' => 'a']);
        self::assertSame(1_700_000_000, $hb['registered_at']);
        self::assertSame(1_700_000_020, $hb['last_heartbeat_at']);
        self::assertSame(55, $hb['guild_count']);
        self::assertSame(31.5, $hb['latency_ms']);
        self::assertSame(['zone' => 'a'], $hb['meta']);

        // Re-registering by same peer preserves registered_at; different peer resets it.
        $now += 10;
        $reregSame = $coordinator->registerShard(0, 4, 'node-alpha', 60, 29.0);
        self::assertSame(1_700_000_000, $reregSame['registered_at']);
        self::assertSame(1_700_000_030, $reregSame['last_heartbeat_at']);

        $now += 5;
        $reregNewPeer = $coordinator->registerShard(0, 4, 'node-delta', 60, 25.0);
        self::assertSame(1_700_000_035, $reregNewPeer['registered_at']);
        self::assertSame('node-delta', $reregNewPeer['peer_id']);

        self::assertFalse($coordinator->unregisterShard(3));
        self::assertTrue($coordinator->unregisterShard(2, 'node-gamma'));
        self::assertSame([0], array_column($coordinator->shards(), 'shard_id'));
    }

    public function testValidationRejectsInvalidBoundsPeersMetricsAndOwnership(): void
    {
        $coordinator = new RigmeshShardCoordinator();
        $fakeIpv4 = implode('.', ['192', '0', '2', '44']);

        $invalidRegistrations = [
            'zero shard_count' => [0, 0, 'node-a', 0, null, 'ready'],
            'negative shard_count' => [0, -2, 'node-a', 0, null, 'ready'],
            'negative shard_id' => [-1, 2, 'node-a', 0, null, 'ready'],
            'shard_id equals count' => [2, 2, 'node-a', 0, null, 'ready'],
            'shard_id exceeds count' => [5, 2, 'node-a', 0, null, 'ready'],
            'empty peer_id' => [0, 2, '', 0, null, 'ready'],
            'peer_id too long' => [0, 2, str_repeat('p', 65), 0, null, 'ready'],
            'peer_id with space' => [0, 2, 'node alpha', 0, null, 'ready'],
            'peer_id with slash' => [0, 2, 'node/alpha', 0, null, 'ready'],
            'peer_id dot' => [0, 2, '.', 0, null, 'ready'],
            'peer_id traversal' => [0, 2, 'node..alpha', 0, null, 'ready'],
            'peer_id newline' => [0, 2, "node-a\n", 0, null, 'ready'],
            'peer_id raw ipv4' => [0, 2, $fakeIpv4, 0, null, 'ready'],
            'negative guild_count' => [0, 2, 'node-a', -1, null, 'ready'],
            'negative latency' => [0, 2, 'node-a', 0, -0.5, 'ready'],
            'nan latency' => [0, 2, 'node-a', 0, NAN, 'ready'],
            'inf latency' => [0, 2, 'node-a', 0, INF, 'ready'],
            'invalid status' => [0, 2, 'node-a', 0, null, 'bad status!'],
        ];

        foreach ($invalidRegistrations as $case => [$shardId, $shardCount, $peerId, $guildCount, $latencyMs, $status]) {
            try {
                $coordinator->registerShard($shardId, $shardCount, $peerId, $guildCount, $latencyMs, $status);
                self::fail("Expected InvalidArgumentException for case: {$case}");
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }

        // Heartbeat for unregistered shard fails.
        try {
            $coordinator->heartbeat(0, 'node-a', 10, 20.0);
            self::fail('Expected InvalidArgumentException for unregistered heartbeat.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $coordinator->registerShard(0, 2, 'node-alpha', 10, 20.0);

        // Wrong peer cannot heartbeat or unregister shard 0.
        try {
            $coordinator->heartbeat(0, 'node-intruder', 99, 10.0);
            self::fail('Expected peer mismatch on heartbeat.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            $coordinator->unregisterShard(0, 'node-intruder');
            self::fail('Expected peer mismatch on unregister.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        // Negative maxAgeSeconds rejected.
        try {
            $coordinator->staleShards(-1);
            self::fail('Expected InvalidArgumentException for negative maxAgeSeconds.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    public function testStaleShardDetectionAndAggregateStatsWithInjectedClock(): void
    {
        $now = 1_700_001_000;
        $clock = static function () use (&$now): int {
            return $now;
        };

        $empty = new RigmeshShardCoordinator(clock: $clock);
        $emptyStats = $empty->aggregateStats();
        self::assertSame(0, $emptyStats['total_shards']);
        self::assertSame(0, $emptyStats['active_shards']);
        self::assertSame(0, $emptyStats['stale_shards']);
        self::assertSame(0, $emptyStats['total_guilds']);
        self::assertNull($emptyStats['mean_latency_ms']);
        self::assertNull($emptyStats['max_latency_ms']);
        self::assertSame('untested', $emptyStats['provenance']);

        $coordinator = new RigmeshShardCoordinator(clock: $clock, provenance: Provenance::Simulated);
        $coordinator->registerShard(0, 3, 'node-a', 100, 40.0);
        $coordinator->registerShard(1, 3, 'node-b', 150, 60.0);
        $coordinator->registerShard(2, 3, 'node-c', 50, null);

        // At exact boundary (90s), nothing is stale.
        $now += 90;
        self::assertSame([], $coordinator->staleShards(90));
        $statsAtBoundary = $coordinator->aggregateStats(90);
        self::assertSame(3, $statsAtBoundary['active_shards']);
        self::assertSame(0, $statsAtBoundary['stale_shards']);
        self::assertSame(300, $statsAtBoundary['total_guilds']);
        self::assertSame(50.0, $statsAtBoundary['mean_latency_ms']);
        self::assertSame(60.0, $statsAtBoundary['max_latency_ms']);
        self::assertSame('simulated', $statsAtBoundary['provenance']);

        // Refresh shards 0 and 2, leaving shard 1 aged 91s.
        $now += 1;
        $coordinator->heartbeat(0, 'node-a', 110, 30.0);
        $coordinator->heartbeat(2, 'node-c', 55, null);

        $stale = $coordinator->staleShards(90);
        self::assertCount(1, $stale);
        self::assertSame(1, $stale[0]['shard_id']);
        self::assertSame(91, $stale[0]['age_seconds']);

        $statsAfter = $coordinator->aggregateStats(90);
        self::assertSame(3, $statsAfter['total_shards']);
        self::assertSame(2, $statsAfter['active_shards']);
        self::assertSame(1, $statsAfter['stale_shards']);
        self::assertSame([1], $statsAfter['stale_shard_ids']);
        self::assertSame(315, $statsAfter['total_guilds']);
        self::assertSame(165, $statsAfter['active_guilds']);
        self::assertSame(30.0, $statsAfter['mean_latency_ms']);
        self::assertSame(30.0, $statsAfter['max_latency_ms']);
    }

    public function testRollingRestartPlanIsDeterministicOrderedAndNeverKillsAllShardsAtOnce(): void
    {
        $now = 1_700_002_000;
        $clock = static fn (): int => $now;

        $coordinator = new RigmeshShardCoordinator(clock: $clock, provenance: Provenance::Simulated);
        $emptyPlan = $coordinator->requestRollingRestart();
        self::assertSame([], $emptyPlan['ordered_shard_ids']);
        self::assertSame(0, $emptyPlan['step_count']);
        self::assertSame([], $emptyPlan['steps']);
        self::assertFalse($emptyPlan['all_shards_at_once']);

        $coordinator->registerShard(3, 4, 'node-d', 10, 20.0);
        $coordinator->registerShard(1, 4, 'node-b', 10, 20.0);
        $coordinator->registerShard(0, 4, 'node-a', 10, 20.0);
        $coordinator->registerShard(2, 4, 'node-c', 10, 20.0);

        $planA = $coordinator->requestRollingRestart([
            'max_concurrent' => 1,
            'step_delay_seconds' => 20,
            'drain_timeout_seconds' => 45,
            'reason' => 'scheduled patch',
        ]);
        $planB = $coordinator->requestRollingRestart([
            'max_concurrent' => 1,
            'step_delay_seconds' => 20,
            'drain_timeout_seconds' => 45,
            'reason' => 'scheduled patch',
        ]);

        self::assertSame($planA, $planB);
        self::assertSame([0, 1, 2, 3], $planA['ordered_shard_ids']);
        self::assertSame(4, $planA['step_count']);
        self::assertFalse($planA['all_shards_at_once']);
        self::assertTrue($planA['advisory_only']);
        self::assertSame(1_700_002_000, $planA['steps'][0]['scheduled_at']);
        self::assertSame(1_700_002_020, $planA['steps'][1]['scheduled_at']);
        self::assertSame(20, $planA['steps'][0]['wait_after_seconds']);
        self::assertSame(0, $planA['steps'][3]['wait_after_seconds']);
        self::assertSame(45, $planA['steps'][0]['actions'][0]['drain_timeout_seconds']);

        // Requesting max_concurrent >= shard count is clamped strictly below target count.
        $clamped = $coordinator->requestRollingRestart([
            'shard_ids' => [2, 0],
            'max_concurrent' => 10,
        ]);
        self::assertSame([0, 2], $clamped['ordered_shard_ids']);
        self::assertSame(10, $clamped['requested_max_concurrent']);
        self::assertSame(1, $clamped['max_concurrent']);
        self::assertFalse($clamped['all_shards_at_once']);
        self::assertSame(2, $clamped['step_count']);

        // Requesting max_concurrent = 4 on 4 shards clamps to 3 so at least 1 remains online.
        $clampedFour = $coordinator->requestRollingRestart(['max_concurrent' => 4]);
        self::assertSame(3, $clampedFour['max_concurrent']);
        self::assertFalse($clampedFour['all_shards_at_once']);
        self::assertSame([0, 1, 2], $clampedFour['steps'][0]['shard_ids']);
        self::assertSame([3], $clampedFour['steps'][1]['shard_ids']);

        // Unknown shard_ids or bad options rejected.
        foreach ([
            ['shard_ids' => [9]],
            ['shard_ids' => ['0']],
            ['max_concurrent' => 0],
            ['step_delay_seconds' => -1],
            ['drain_timeout_seconds' => 0],
            ['require_healthy_before_next' => 'yes'],
            ['extra_flag' => true],
        ] as $invalid) {
            try {
                $coordinator->requestRollingRestart($invalid);
                self::fail('Expected InvalidArgumentException for ' . json_encode($invalid));
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testHandleMeshOpDispatchesAndRefusesBadOpsOrParams(): void
    {
        $now = 1_700_003_000;
        $coordinator = new RigmeshShardCoordinator(
            clock: static fn (): int => $now,
            provenance: Provenance::Simulated,
        );

        $reg = $coordinator->handleMeshOp('discord.shard.register', [
            'shard_id' => 0,
            'shard_count' => 2,
            'peer_id' => 'node-one',
            'guild_count' => 42,
            'latency_ms' => 19.25,
        ]);
        self::assertTrue($reg['ok']);
        self::assertSame('discord.shard.register', $reg['op']);
        self::assertSame(42, $reg['data']['guild_count']);

        $regTwo = $coordinator->handleMeshOp('discord.shard.register', [
            'shard_id' => 1,
            'shard_count' => 2,
            'peer_id' => 'node-two',
            'guild_count' => 58,
            'latency_ms' => 22.75,
        ]);
        self::assertTrue($regTwo['ok']);

        $hb = $coordinator->handleMeshOp('discord.shard.heartbeat', [
            'shard_id' => 0,
            'peer_id' => 'node-one',
            'guild_count' => 44,
            'latency_ms' => 18.5,
            'status' => 'ready',
        ]);
        self::assertTrue($hb['ok']);
        self::assertSame(44, $hb['data']['guild_count']);

        $status = $coordinator->handleMeshOp('discord.shard.status', ['max_age_seconds' => 60]);
        self::assertTrue($status['ok']);
        self::assertCount(2, $status['data']['shards']);
        self::assertSame(102, $status['data']['stats']['total_guilds']);

        $plan = $coordinator->handleMeshOp('discord.shard.restart_plan', ['max_concurrent' => 1]);
        self::assertTrue($plan['ok']);
        self::assertSame([0, 1], $plan['data']['ordered_shard_ids']);

        // Bad ops and malformed/unexpected params refused cleanly.
        $badCases = [
            ['discord.shard.wipe', []],
            ['discord.shard.register', ['shard_id' => '0', 'shard_count' => 2, 'peer_id' => 'node-x']],
            ['discord.shard.register', ['shard_id' => 0, 'shard_count' => 2, 'peer_id' => 'node-x', 'extra' => 1]],
            ['discord.shard.heartbeat', ['shard_id' => 0, 'peer_id' => 'node-one']],
            ['discord.shard.status', ['unknown' => true]],
            ['discord.shard.restart_plan', ['force' => true]],
        ];

        foreach ($badCases as [$op, $params]) {
            $res = $coordinator->handleMeshOp($op, $params);
            self::assertFalse($res['ok'], "Expected failure for op {$op} with " . json_encode($params));
            self::assertArrayHasKey('error', $res);
        }
    }

    public function testPrivacySanitizationAndSendMeshOpTransport(): void
    {
        $fakeIp = implode('.', ['203', '0', '113', '91']);
        $fakeMac = implode(':', ['AA', 'BB', 'CC', 'DD', 'EE', 'FF']);
        $captured = [];

        $coordinator = new RigmeshShardCoordinator(
            transport: static function (string $op, array $params) use (&$captured): PromiseInterface {
                $captured[] = ['op' => $op, 'params' => $params];

                return resolve(['ok' => true, 'op' => $op, 'hostname' => 'private-host']);
            },
            provenance: Provenance::Simulated,
        );

        $entry = $coordinator->registerShard(
            shardId: 0,
            shardCount: 2,
            peerId: 'node-safe',
            guildCount: 10,
            latencyMs: 12.0,
            meta: [
                'bot_token' => 'discord-secret-value',
                'hostname' => 'secret-box',
                'ip' => $fakeIp,
                'note' => "Peer {$fakeIp} mac {$fakeMac} path /home/alice/bot",
            ],
        );
        $entryJson = json_encode($entry, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('discord-secret-value', $entryJson);
        self::assertStringNotContainsString('secret-box', $entryJson);
        self::assertStringNotContainsString($fakeIp, $entryJson);
        self::assertStringNotContainsString($fakeMac, $entryJson);
        self::assertStringNotContainsString('/home/alice/', $entryJson);

        $plan = $coordinator->requestRollingRestart([
            'reason' => "Restarting peer {$fakeIp} from /home/alice/ops",
        ]);
        self::assertStringNotContainsString($fakeIp, $plan['reason']);
        self::assertStringNotContainsString('/home/alice/', $plan['reason']);

        $sent = $this->awaitSync($coordinator->sendMeshOp('discord.shard.register', [
            'shard_id' => 0,
            'shard_count' => 2,
            'peer_id' => 'node-safe',
            'bot_token' => 'must-not-leave',
        ]));
        self::assertTrue($sent['ok']);
        self::assertSame('[REDACTED]', $sent['hostname']);
        self::assertSame('[REDACTED]', $captured[0]['params']['bot_token']);

        // Reject unsupported op without invoking transport.
        $badOp = $this->awaitSync($coordinator->sendMeshOp('discord.shard.evil', []));
        self::assertFalse($badOp['ok']);
        self::assertCount(1, $captured);

        // Offline coordinator without transport.
        $offline = new RigmeshShardCoordinator();
        $offlineRes = $this->awaitSync($offline->sendMeshOp('discord.shard.status'));
        self::assertFalse($offlineRes['ok']);

        // Failing transport returns sanitized error.
        $failing = new RigmeshShardCoordinator(
            transport: static fn (): PromiseInterface => reject(new RuntimeException("Dial failed to {$fakeIp}")),
        );
        $failRes = $this->awaitSync($failing->sendMeshOp('discord.shard.status'));
        self::assertFalse($failRes['ok']);
        self::assertStringNotContainsString($fakeIp, $failRes['error']);
    }

    /**
     * @param PromiseInterface<array<string, mixed>> $promise
     * @return array<string, mixed>
     */
    private function awaitSync(PromiseInterface $promise): array
    {
        $out = null;
        $promise->then(static function (array $value) use (&$out): void {
            $out = $value;
        });
        self::assertIsArray($out);

        return $out;
    }
}
