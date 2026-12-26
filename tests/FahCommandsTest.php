<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use RuntimeException;
use Valgorithms\Rigmesh\Discord\AuthorizationGate;
use Valgorithms\Rigmesh\Discord\CommandCatalog;
use Valgorithms\Rigmesh\Discord\CommandRouter;
use Valgorithms\Rigmesh\Discord\DiscordLogSink;
use Valgorithms\Rigmesh\Discord\DiscordPhpAdapter;
use Valgorithms\Rigmesh\Discord\FahAlertPublisher;
use Valgorithms\Rigmesh\Discord\MessagePublisherInterface;
use Valgorithms\Rigmesh\Protocol\Dto\ControlAction;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;

use function React\Promise\reject;
use function React\Promise\resolve;

final class FahCommandsTest extends TestCase
{
    public function testCatalogPreservesRootCommandsAndExportsOptInFahSchema(): void
    {
        self::assertSame('rigmesh-fah', CommandCatalog::FAH_ROOT_COMMAND);

        // Default schema remains single root command with 21 subcommands
        $defaultSchema = CommandCatalog::desiredSchema();
        self::assertCount(1, $defaultSchema);
        self::assertSame(CommandCatalog::ROOT_COMMAND, $defaultSchema[0]['name']);
        self::assertCount(21, $defaultSchema[0]['options']);
        $defaultNames = array_column($defaultSchema[0]['options'], 'name');
        foreach (array_keys(CommandCatalog::FAH_SUBCOMMAND_SCOPES) as $fahSub) {
            self::assertNotContains($fahSub, $defaultNames);
        }

        // Opt-in FAH schema adds rigmesh-fah without touching rigmesh or rigmesh-avatar
        $fahSchema = CommandCatalog::desiredSchema(false, false, true);
        self::assertCount(2, $fahSchema);
        self::assertSame(CommandCatalog::ROOT_COMMAND, $fahSchema[0]['name']);
        self::assertCount(21, $fahSchema[0]['options']);
        self::assertSame(CommandCatalog::FAH_ROOT_COMMAND, $fahSchema[1]['name']);
        self::assertSame([0], $fahSchema[1]['integration_types']);
        self::assertSame([0, 1], $fahSchema[1]['contexts']);
        self::assertSame(
            ['fah-status', 'fah-pause', 'fah-resume', 'fah-alerts'],
            array_column($fahSchema[1]['options'], 'name'),
        );

        // Full schema (BSM + Avatar + FAH) preserves Discord 25-subcommand cap per root command
        $fullSchema = CommandCatalog::desiredSchema(true, true, true);
        self::assertCount(3, $fullSchema);
        self::assertSame(CommandCatalog::ROOT_COMMAND, $fullSchema[0]['name']);
        self::assertCount(25, $fullSchema[0]['options']);
        self::assertSame(CommandCatalog::AVATAR_ROOT_COMMAND, $fullSchema[1]['name']);
        self::assertSame(CommandCatalog::FAH_ROOT_COMMAND, $fullSchema[2]['name']);
        self::assertCount(4, $fullSchema[2]['options']);

        // Exact scopes
        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('fah-status'));
        self::assertSame(CapabilityScope::Control, CommandCatalog::scopeForSubcommand('fah-pause'));
        self::assertSame(CapabilityScope::Control, CommandCatalog::scopeForSubcommand('fah-resume'));
        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('fah-alerts'));

        // Exact option definitions
        $fahOpts = [];
        foreach (CommandCatalog::fahOperatorOptions() as $opt) {
            $fahOpts[$opt['name']] = $opt;
        }
        self::assertSame(['peer_id'], array_column($fahOpts['fah-status']['options'], 'name'));
        self::assertFalse($fahOpts['fah-status']['options'][0]['required']);
        self::assertSame(['peer_id', 'group'], array_column($fahOpts['fah-pause']['options'], 'name'));
        self::assertFalse($fahOpts['fah-pause']['options'][0]['required']);
        self::assertFalse($fahOpts['fah-pause']['options'][1]['required']);
        self::assertSame(['peer_id', 'group'], array_column($fahOpts['fah-resume']['options'], 'name'));
        self::assertSame(['peer_id'], array_column($fahOpts['fah-alerts']['options'], 'name'));
    }

    public function testFahCommandsDisabledByDefaultAndScopesAreEnforced(): void
    {
        $fullGate = new AuthorizationGate(
            ownerUserIds: ['owner-1'],
            enabledScopes: [CapabilityScope::Observe, CapabilityScope::Control],
        );
        $unregisteredRouter = new CommandRouter($fullGate);
        foreach (['fah-status', 'fah-pause', 'fah-resume', 'fah-alerts'] as $cmd) {
            $res = $this->dispatchSync($unregisteredRouter, 'owner-1', $cmd);
            self::assertFalse($res['ok']);
            self::assertSame("No handler registered for 'node.{$cmd}'.", $res['error']);
        }

        // Observe-only owner can query fah-status & fah-alerts, but cannot pause/resume
        $observeGate = new AuthorizationGate(
            ownerUserIds: ['owner-1'],
            enabledScopes: [CapabilityScope::Observe],
        );
        $router = new CommandRouter($observeGate);
        $invoked = [];
        $router->registerFahBridge(
            statusHandler: static function (ControlAction $a) use (&$invoked): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['total_ppd' => 1250000, 'active_units' => 1]);
            },
            pauseHandler: static function (ControlAction $a) use (&$invoked): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['paused' => true]);
            },
            resumeHandler: static function (ControlAction $a) use (&$invoked): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['folding' => true]);
            },
            alertsHandler: static function (ControlAction $a) use (&$invoked): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['alerts' => []]);
            },
        );

        foreach (['fah-status', 'fah-pause', 'fah-resume', 'fah-alerts'] as $cmd) {
            $stranger = $this->dispatchSync($router, 'stranger', $cmd);
            self::assertFalse($stranger['ok']);
            self::assertStringContainsString('Unauthorized', $stranger['error']);
        }

        $pauseDenied = $this->dispatchSync($router, 'owner-1', 'fah-pause');
        self::assertFalse($pauseDenied['ok']);
        self::assertStringContainsString('control', $pauseDenied['error']);

        $resumeDenied = $this->dispatchSync($router, 'owner-1', 'fah-resume');
        self::assertFalse($resumeDenied['ok']);
        self::assertStringContainsString('control', $resumeDenied['error']);

        self::assertTrue($this->dispatchSync($router, 'owner-1', 'fah-status')['ok']);
        self::assertTrue($this->dispatchSync($router, 'owner-1', 'fah-alerts')['ok']);
        self::assertSame(['node.fah-status', 'node.fah-alerts'], $invoked);
    }

    public function testStrictValidationRejectsUnexpectedKeysTraversalAndIpLiterals(): void
    {
        $gate = new AuthorizationGate(
            ownerUserIds: ['owner-1'],
            enabledScopes: [CapabilityScope::Observe, CapabilityScope::Control],
        );
        $router = new CommandRouter($gate);
        $calls = 0;
        $router->registerFahBridge(
            statusHandler: static function (ControlAction $a) use (&$calls): PromiseInterface {
                $calls++;

                return resolve(['ok' => true]);
            },
            pauseHandler: static function (ControlAction $a) use (&$calls): PromiseInterface {
                $calls++;

                return resolve(['ok' => true]);
            },
            resumeHandler: static function (ControlAction $a) use (&$calls): PromiseInterface {
                $calls++;

                return resolve(['ok' => true]);
            },
            alertsHandler: static function (ControlAction $a) use (&$calls): PromiseInterface {
                $calls++;

                return resolve(['ok' => true]);
            },
        );

        // Unexpected option keys per subcommand
        self::assertFalse($this->dispatchSync($router, 'owner-1', 'fah-status', ['group' => 'default'])['ok']);
        self::assertFalse($this->dispatchSync($router, 'owner-1', 'fah-status', ['extra' => '1'])['ok']);
        self::assertFalse($this->dispatchSync($router, 'owner-1', 'fah-alerts', ['group' => 'default'])['ok']);
        self::assertFalse($this->dispatchSync($router, 'owner-1', 'fah-alerts', ['limit' => 5])['ok']);
        self::assertFalse($this->dispatchSync($router, 'owner-1', 'fah-pause', ['force' => true])['ok']);
        self::assertFalse($this->dispatchSync($router, 'owner-1', 'fah-resume', ['peer_id' => 'rig-1', 'extra' => 1])['ok']);

        // Invalid peer_id inputs (including '.', '..', traversal, IP literals, non-strings, >64 bytes)
        $fakeIpv4 = implode('.', ['203', '0', '113', '42']);
        $loopbackV4 = implode('.', ['127', '0', '0', '1']);
        $invalidPeerIds = [
            '',
            '.',
            '..',
            'peer..id',
            $fakeIpv4,
            $loopbackV4,
            '192.168.1.50',
            '10.0.0.1',
            'bad peer',
            'peer/slash',
            'peer\\back',
            "peer\n1",
            'peer;rm',
            str_repeat('p', 65),
            123,
            null,
            ['rig-1'],
        ];
        foreach ($invalidPeerIds as $badPeerId) {
            foreach (['fah-status', 'fah-alerts', 'fah-pause', 'fah-resume'] as $cmd) {
                $res = $this->dispatchSync($router, 'owner-1', $cmd, ['peer_id' => $badPeerId]);
                self::assertFalse($res['ok'], "Expected {$cmd} to reject peer_id=" . json_encode($badPeerId));
            }
        }

        // Invalid group inputs
        $invalidGroups = [
            '',
            '   ',
            '.',
            '..',
            'grp..1',
            'grp/sub',
            'grp\\sub',
            "grp\n1",
            "grp\0",
            str_repeat('g', 65),
            42,
            null,
        ];
        foreach ($invalidGroups as $badGroup) {
            foreach (['fah-pause', 'fah-resume'] as $cmd) {
                $res = $this->dispatchSync($router, 'owner-1', $cmd, ['group' => $badGroup]);
                self::assertFalse($res['ok'], "Expected {$cmd} to reject group=" . json_encode($badGroup));
            }
        }

        self::assertSame(0, $calls);

        // Valid parameters pass through cleanly
        self::assertTrue($this->dispatchSync($router, 'owner-1', 'fah-status', ['peer_id' => 'rig_alpha-01.lan'])['ok']);
        self::assertTrue($this->dispatchSync($router, 'owner-1', 'fah-pause', ['peer_id' => str_repeat('a', 64), 'group' => 'gpu-slot-0'])['ok']);
        self::assertTrue($this->dispatchSync($router, 'owner-1', 'fah-resume', ['group' => str_repeat('g', 64)])['ok']);
        self::assertTrue($this->dispatchSync($router, 'owner-1', 'fah-alerts')['ok']);
        self::assertSame(4, $calls);
    }

    public function testFleetPauseResumeStatusAndSanitizationWithOptionExtraction(): void
    {
        $fakeIp = implode('.', ['203', '0', '113', '99']);
        $gate = new AuthorizationGate(
            ownerUserIds: ['owner-1'],
            enabledScopes: [CapabilityScope::Observe, CapabilityScope::Control],
        );
        $router = new CommandRouter($gate);
        $seen = [];

        $router->registerFahBridge(
            statusHandler: static function (ControlAction $a) use (&$seen, $fakeIp): PromiseInterface {
                $seen['fah-status'] = $a->params;

                return resolve([
                    'schema' => 'rigmesh.fah.status.v1',
                    'peer_id' => $a->params['peer_id'] ?? 'local',
                    'connected' => true,
                    'paused' => false,
                    'folding' => true,
                    'total_ppd' => 2450000.5,
                    'active_units' => 1,
                    'completed_wus' => 14,
                    'stalled_units' => 0,
                    'units' => [
                        [
                            'unit_id' => 'wu-9001',
                            'project' => 18201,
                            'state' => 'RUN',
                            'ppd' => 2450000.5,
                            'progress_pct' => 62.4,
                        ],
                    ],
                    'ip' => $fakeIp,
                    'hostname' => 'private-folding-box',
                    'token' => 'secret-passkey-123',
                    'note' => "Connected from {$fakeIp} at /home/alice/fah",
                ]);
            },
            pauseHandler: static function (ControlAction $a) use (&$seen): PromiseInterface {
                $seen['fah-pause'] = $a->params;

                return resolve([
                    'ok' => true,
                    'peer_id' => $a->params['peer_id'] ?? 'local',
                    'group' => $a->params['group'] ?? 'default',
                    'paused' => true,
                ]);
            },
            resumeHandler: static function (ControlAction $a) use (&$seen): PromiseInterface {
                $seen['fah-resume'] = $a->params;

                return resolve([
                    'ok' => true,
                    'peer_id' => $a->params['peer_id'] ?? 'local',
                    'group' => $a->params['group'] ?? 'default',
                    'folding' => true,
                ]);
            },
            alertsHandler: static function (ControlAction $a) use (&$seen, $fakeIp): PromiseInterface {
                $seen['fah-alerts'] = $a->params;

                return resolve([
                    'alerts' => [
                        [
                            'type' => FahAlertPublisher::TYPE_THERMAL,
                            'thermal_celsius' => 89.5,
                            'host_ip' => $fakeIp,
                        ],
                    ],
                ]);
            },
        );

        $extractedPause = DiscordPhpAdapter::extractSubcommandAndParams([
            [
                'name' => 'fah-pause',
                'options' => [
                    ['name' => 'peer_id', 'value' => 'rig-gpu-2'],
                    ['name' => 'group', 'value' => 'gpu-0'],
                ],
            ],
        ]);
        self::assertSame('fah-pause', $extractedPause['subcommand']);
        self::assertSame(['peer_id' => 'rig-gpu-2', 'group' => 'gpu-0'], $extractedPause['params']);

        $statusRes = $this->dispatchSync($router, 'owner-1', 'fah-status', ['peer_id' => 'rig-gpu-2']);
        self::assertTrue($statusRes['ok']);
        self::assertSame(2450000.5, $statusRes['data']['total_ppd']);
        self::assertSame(14, $statusRes['data']['completed_wus']);
        self::assertSame('[REDACTED]', $statusRes['data']['ip']);
        self::assertSame('[REDACTED]', $statusRes['data']['hostname']);
        self::assertSame('[REDACTED]', $statusRes['data']['token']);
        $statusJson = json_encode($statusRes['data'], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($fakeIp, $statusJson);
        self::assertStringNotContainsString('/home/alice/', $statusJson);
        self::assertSame(['peer_id' => 'rig-gpu-2'], $seen['fah-status']);

        $pauseRes = $this->dispatchSync($router, 'owner-1', $extractedPause['subcommand'], $extractedPause['params']);
        self::assertTrue($pauseRes['ok']);
        self::assertTrue($pauseRes['data']['paused']);
        self::assertSame(['peer_id' => 'rig-gpu-2', 'group' => 'gpu-0'], $seen['fah-pause']);

        $resumeRes = $this->dispatchSync($router, 'owner-1', 'fah-resume', ['peer_id' => 'rig-gpu-2', 'group' => 'gpu-0']);
        self::assertTrue($resumeRes['ok']);
        self::assertTrue($resumeRes['data']['folding']);
        self::assertSame(['peer_id' => 'rig-gpu-2', 'group' => 'gpu-0'], $seen['fah-resume']);

        $alertsRes = $this->dispatchSync($router, 'owner-1', 'fah-alerts');
        self::assertTrue($alertsRes['ok']);
        self::assertSame('[REDACTED_IP]', $alertsRes['data']['alerts'][0]['host_ip']);
        self::assertStringNotContainsString($fakeIp, (string) json_encode($alertsRes['data']));
        self::assertSame([], $seen['fah-alerts']);

        // Handler rejection error is scrubbed
        $router->registerFahBridge(
            pauseHandler: static fn (ControlAction $a): PromiseInterface => reject(
                new RuntimeException("Tunnel dial failed for {$fakeIp} with token=secret123"),
            ),
        );
        $failedPause = $this->dispatchSync($router, 'owner-1', 'fah-pause');
        self::assertFalse($failedPause['ok']);
        self::assertStringNotContainsString($fakeIp, $failedPause['error']);
    }

    public function testFahAlertPublisherDeduplicatesSanitizesAndBoundsAlerts(): void
    {
        $published = [];
        $publisher = new class ($published) implements MessagePublisherInterface {
            /** @param list<array{channel: string, content: string}> $published */
            public function __construct(private array &$published)
            {
            }

            public function publish(string $channelId, string $content): PromiseInterface
            {
                $this->published[] = ['channel' => $channelId, 'content' => $content];

                return resolve(null);
            }
        };

        $now = 1000.0;
        $alertPublisher = new FahAlertPublisher(
            publisher: $publisher,
            channelId: 'fah-alerts-chan',
            cooldownSeconds: 300.0,
            clock: static function () use (&$now): float {
                return $now;
            },
        );

        $fakeIp = implode('.', ['198', '51', '100', '24']);

        // 1. Thermal alert publishes and scrubs sensitive fields
        $emitted1 = $this->awaitBool($alertPublisher->publishThermalAlert(
            thermalCelsius: 90.2,
            thresholdCelsius: 88.0,
            peerId: 'rig-01',
            context: [
                'ip' => $fakeIp,
                'mac' => 'AA:BB:CC:DD:EE:FF',
                'hostname' => 'secret-host',
                'bot_token' => 'secret-bot-token',
                'note' => "Overheating on {$fakeIp} under C:\\Users\\alice\\fah",
            ],
        ));
        self::assertTrue($emitted1);
        self::assertCount(1, $published);
        self::assertSame('fah-alerts-chan', $published[0]['channel']);
        self::assertStringContainsString('fah.alert.thermal', $published[0]['content']);
        self::assertStringContainsString('90.2C', $published[0]['content']);
        self::assertStringNotContainsString($fakeIp, $published[0]['content']);
        self::assertStringNotContainsString('AA:BB:CC:DD:EE:FF', $published[0]['content']);
        self::assertStringNotContainsString('secret-host', $published[0]['content']);
        self::assertStringNotContainsString('secret-bot-token', $published[0]['content']);
        self::assertStringNotContainsString('alice', $published[0]['content']);

        // 2. Same thermal key within cooldown is deduplicated
        $now = 1150.0;
        $emittedDuplicate = $this->awaitBool($alertPublisher->publishThermalAlert(
            thermalCelsius: 91.0,
            thresholdCelsius: 88.0,
            peerId: 'rig-01',
        ));
        self::assertFalse($emittedDuplicate);
        self::assertCount(1, $published);

        // 3. Different peer or different alert type (stall) is NOT blocked by rig-01 thermal cooldown
        $emittedStall = $this->awaitBool($alertPublisher->publishStallAlert(
            unitId: 'wu-42',
            stalledSeconds: 720.0,
            peerId: 'rig-01',
            context: ['project' => 18205],
        ));
        self::assertTrue($emittedStall);
        self::assertCount(2, $published);
        self::assertStringContainsString('fah.alert.stall', $published[1]['content']);
        self::assertStringContainsString('wu-42', $published[1]['content']);

        // 4. After cooldown expires, thermal alert can emit again
        $now = 1300.0;
        $emittedAfterCooldown = $this->awaitBool($alertPublisher->publishThermalAlert(
            thermalCelsius: 89.0,
            thresholdCelsius: 88.0,
            peerId: 'rig-01',
        ));
        self::assertTrue($emittedAfterCooldown);
        self::assertCount(3, $published);

        // 5. clearAlert resets a single key even inside cooldown
        $now = 1310.0;
        $alertPublisher->clearAlert(FahAlertPublisher::TYPE_THERMAL, 'rig-01');
        $emittedAfterClear = $this->awaitBool($alertPublisher->publishThermalAlert(
            thermalCelsius: 92.0,
            thresholdCelsius: 88.0,
            peerId: 'rig-01',
        ));
        self::assertTrue($emittedAfterClear);
        self::assertCount(4, $published);

        // 6. Batch publishAlerts deduplicates within the same batch and bounds length <= 1900
        $batchCount = $this->awaitInt($alertPublisher->publishAlerts([
            [
                'type' => FahAlertPublisher::TYPE_STALL,
                'peer_id' => 'rig-02',
                'unit_id' => 'wu-99',
                'stalled_seconds' => 900,
                'message' => str_repeat('S', 3000),
            ],
            [
                'type' => FahAlertPublisher::TYPE_STALL,
                'peer_id' => 'rig-02',
                'unit_id' => 'wu-99',
                'stalled_seconds' => 905,
            ],
        ], 2000.0));
        self::assertSame(1, $batchCount);
        self::assertCount(5, $published);
        self::assertLessThanOrEqual(DiscordLogSink::MAX_CONTENT_LENGTH, strlen($published[4]['content']));
        self::assertStringEndsWith('...', $published[4]['content']);

        // 7. Multibyte UTF-8 truncation preserves valid UTF-8 and JSON-encodability
        // Use a 4-byte emoji ('🔥') repeated past 1900 bytes with an offset prefix so byte 1897 falls mid-codepoint.
        foreach ([0, 1, 2, 3] as $pad) {
            $emittedUtf8 = $this->awaitBool($alertPublisher->publishAlert([
                'type' => FahAlertPublisher::TYPE_THERMAL,
                'peer_id' => 'rig-utf8-' . $pad,
                'message' => str_repeat('x', $pad) . str_repeat('🔥', 600),
            ], 3000.0 + $pad));
            self::assertTrue($emittedUtf8);
            $utf8Content = $published[array_key_last($published)]['content'];
            self::assertLessThanOrEqual(DiscordLogSink::MAX_CONTENT_LENGTH, strlen($utf8Content));
            self::assertStringEndsWith('...', $utf8Content);
            self::assertTrue(mb_check_encoding($utf8Content, 'UTF-8'));
            self::assertNotFalse(json_encode(['content' => $utf8Content]));
        }
    }

    public function testFahAlertPublisherRejectsNegativeCooldown(): void
    {
        $publisher = new class () implements MessagePublisherInterface {
            public function publish(string $channelId, string $content): PromiseInterface
            {
                return resolve(null);
            }
        };

        $this->expectException(InvalidArgumentException::class);
        new FahAlertPublisher($publisher, 'chan-1', -1.0);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function dispatchSync(CommandRouter $router, string $userId, string $subcommand, array $params = []): array
    {
        $result = null;
        $router->dispatch($userId, $subcommand, $params)->then(static function (array $r) use (&$result): void {
            $result = $r;
        });
        self::assertIsArray($result);

        return $result;
    }

    private function awaitBool(PromiseInterface $promise): bool
    {
        $out = null;
        $promise->then(static function (bool $v) use (&$out): void {
            $out = $v;
        });
        self::assertIsBool($out);

        return $out;
    }

    private function awaitInt(PromiseInterface $promise): int
    {
        $out = null;
        $promise->then(static function (int $v) use (&$out): void {
            $out = $v;
        });
        self::assertIsInt($out);

        return $out;
    }
}
