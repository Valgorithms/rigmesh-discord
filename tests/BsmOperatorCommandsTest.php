<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord\Tests;

use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use RuntimeException;
use Valgorithms\Rigmesh\Discord\AuthorizationGate;
use Valgorithms\Rigmesh\Discord\CommandCatalog;
use Valgorithms\Rigmesh\Discord\CommandRouter;
use Valgorithms\Rigmesh\Protocol\Dto\ControlAction;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;

use function React\Promise\reject;
use function React\Promise\resolve;

final class BsmOperatorCommandsTest extends TestCase
{
    public function testCatalogKeepsDefaultSchemaUnchangedAndExportsOptInBsmCommands(): void
    {
        $defaultSchema = CommandCatalog::desiredSchema();
        $defaultNames = array_column($defaultSchema[0]['options'], 'name');
        self::assertCount(20, $defaultNames);
        self::assertNotContains('bsm-status', $defaultNames);
        self::assertNotContains('bsm-wake', $defaultNames);
        self::assertNotContains('bsm-placement', $defaultNames);
        self::assertNotContains('storage-sync', $defaultNames);

        $fullSchema = CommandCatalog::desiredSchema(true);
        $fullNames = array_column($fullSchema[0]['options'], 'name');
        self::assertCount(24, $fullNames);
        self::assertSame(
            ['bsm-status', 'bsm-wake', 'bsm-placement', 'storage-sync'],
            array_slice($fullNames, -4),
        );

        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('bsm-status'));
        self::assertSame(CapabilityScope::Lifecycle, CommandCatalog::scopeForSubcommand('bsm-wake'));
        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('bsm-placement'));
        self::assertSame(CapabilityScope::Control, CommandCatalog::scopeForSubcommand('storage-sync'));

        $bsmOptions = [];
        foreach (CommandCatalog::bsmOperatorOptions() as $opt) {
            $bsmOptions[$opt['name']] = $opt;
        }
        self::assertArrayNotHasKey('options', $bsmOptions['bsm-status']);
        self::assertSame(['region_id'], array_column($bsmOptions['bsm-wake']['options'], 'name'));
        self::assertArrayNotHasKey('options', $bsmOptions['bsm-placement']);
        self::assertSame(['dataset', 'mode'], array_column($bsmOptions['storage-sync']['options'], 'name'));
        self::assertSame(
            ['records', 'front_door', 'savestream', 'builds'],
            array_column($bsmOptions['storage-sync']['options'][0]['choices'], 'value'),
        );
        self::assertSame(
            ['plan', 'push', 'pull'],
            array_column($bsmOptions['storage-sync']['options'][1]['choices'], 'value'),
        );
    }

    public function testBsmCommandsAreDisabledByDefaultWhenHandlersAbsent(): void
    {
        $gate = new AuthorizationGate(
            ownerUserIds: ['owner-1'],
            enabledScopes: [CapabilityScope::Observe, CapabilityScope::Control, CapabilityScope::Lifecycle],
        );
        $router = new CommandRouter($gate);
        $router->registerHandler('node.status', static fn (ControlAction $a): PromiseInterface => resolve(['alive' => true]));

        $existing = $this->dispatchSync($router, 'owner-1', 'status');
        self::assertTrue($existing['ok']);
        self::assertTrue($existing['data']['alive']);

        foreach ([
            ['bsm-status', []],
            ['bsm-wake', ['region_id' => 'region-1']],
            ['bsm-placement', []],
            ['storage-sync', ['dataset' => 'records', 'mode' => 'plan']],
        ] as [$cmd, $params]) {
            $res = $this->dispatchSync($router, 'owner-1', $cmd, $params);
            self::assertFalse($res['ok']);
            self::assertSame("No handler registered for 'node.{$cmd}'.", $res['error']);
        }
    }

    public function testAuthorizationGateEnforcesScopesForBsmCommands(): void
    {
        $observeGate = new AuthorizationGate(
            ownerUserIds: ['owner-1'],
            enabledScopes: [CapabilityScope::Observe],
        );
        $router = new CommandRouter($observeGate);
        $invoked = [];
        $router->registerBsmBridge(
            statusHandler: static function (ControlAction $a) use (&$invoked): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['regions' => [], 'headroom' => ['cpu_free_pct' => 60]]);
            },
            wakeHandler: static function (ControlAction $a) use (&$invoked): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['waking' => true]);
            },
            placementHandler: static function (ControlAction $a) use (&$invoked): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['proposals' => []]);
            },
            storageSyncHandler: static function (ControlAction $a) use (&$invoked): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['queued' => true]);
            },
        );

        foreach (['bsm-status', 'bsm-wake', 'bsm-placement', 'storage-sync'] as $cmd) {
            $denied = $this->dispatchSync($router, 'stranger', $cmd);
            self::assertFalse($denied['ok']);
            self::assertStringContainsString('Unauthorized', $denied['error']);
        }

        $noLifecycle = $this->dispatchSync($router, 'owner-1', 'bsm-wake', ['region_id' => 'region-1']);
        self::assertFalse($noLifecycle['ok']);
        self::assertStringContainsString('lifecycle', $noLifecycle['error']);

        $noControl = $this->dispatchSync($router, 'owner-1', 'storage-sync', ['dataset' => 'records', 'mode' => 'plan']);
        self::assertFalse($noControl['ok']);
        self::assertStringContainsString('control', $noControl['error']);

        $status = $this->dispatchSync($router, 'owner-1', 'bsm-status');
        self::assertTrue($status['ok']);

        $placement = $this->dispatchSync($router, 'owner-1', 'bsm-placement');
        self::assertTrue($placement['ok']);
        self::assertSame(['node.bsm-status', 'node.bsm-placement'], $invoked);
    }

    public function testInputValidationRejectsMalformedParamsAndExtraFlags(): void
    {
        $gate = new AuthorizationGate(
            ownerUserIds: ['owner-1'],
            enabledScopes: [CapabilityScope::Observe, CapabilityScope::Control, CapabilityScope::Lifecycle],
        );
        $router = new CommandRouter($gate);
        $calls = 0;
        $router->registerBsmBridge(
            statusHandler: static function (ControlAction $a) use (&$calls): PromiseInterface {
                $calls++;

                return resolve(['regions' => [], 'headroom' => []]);
            },
            wakeHandler: static function (ControlAction $a) use (&$calls): PromiseInterface {
                $calls++;

                return resolve(['waking' => true]);
            },
            placementHandler: static function (ControlAction $a) use (&$calls): PromiseInterface {
                $calls++;

                return resolve(['proposals' => []]);
            },
            storageSyncHandler: static function (ControlAction $a) use (&$calls): PromiseInterface {
                $calls++;

                return resolve(['status' => 'ok']);
            },
        );

        self::assertFalse($this->dispatchSync($router, 'owner-1', 'bsm-status', ['extra' => true])['ok']);
        self::assertFalse($this->dispatchSync($router, 'owner-1', 'bsm-placement', ['apply' => true])['ok']);

        foreach ([
            [],
            ['region_id' => ''],
            ['region_id' => str_repeat('a', 65)],
            ['region_id' => 'bad region'],
            ['region_id' => 'bad;rm'],
            ['region_id' => 'bad/slash'],
            ['region_id' => "region-1\n"],
            ['region_id' => '.'],
            ['region_id' => '..'],
            ['region_id' => 'reg..ion'],
            ['region_id' => 123],
            ['region_id' => 'region-1', 'force' => true],
        ] as $invalidWake) {
            $res = $this->dispatchSync($router, 'owner-1', 'bsm-wake', $invalidWake);
            self::assertFalse($res['ok'], 'Expected bsm-wake validation failure for ' . json_encode($invalidWake));
        }

        foreach ([
            [],
            ['dataset' => 'records'],
            ['mode' => 'plan'],
            ['dataset' => 'secrets', 'mode' => 'plan'],
            ['dataset' => 'records', 'mode' => 'delete'],
            ['dataset' => 'records', 'mode' => 'plan', 'force' => true],
            ['dataset' => 1, 'mode' => 'plan'],
            ['dataset' => 'records', 'mode' => ['plan']],
        ] as $invalidSync) {
            $res = $this->dispatchSync($router, 'owner-1', 'storage-sync', $invalidSync);
            self::assertFalse($res['ok'], 'Expected storage-sync validation failure for ' . json_encode($invalidSync));
        }

        self::assertSame(0, $calls);

        $validWake = $this->dispatchSync($router, 'owner-1', 'bsm-wake', ['region_id' => 'us.east-1_alpha']);
        self::assertTrue($validWake['ok']);
        self::assertSame('us.east-1_alpha', $validWake['data']['region_id']);
        self::assertSame(1, $calls);
    }

    public function testSanitizedFormattingAdvisoryPlacementAndSavestreamMarkerNote(): void
    {
        $fakeIp = implode('.', ['203', '0', '113', '77']);
        $gate = new AuthorizationGate(
            ownerUserIds: ['owner-1'],
            enabledScopes: [CapabilityScope::Observe, CapabilityScope::Control, CapabilityScope::Lifecycle],
        );
        $router = new CommandRouter($gate);
        $seenSyncParams = [];

        $router->registerBsmBridge(
            statusHandler: static fn (ControlAction $a): PromiseInterface => resolve([
                'regions' => [
                    [
                        'region_id' => 'alpha-1',
                        'state' => 'awake',
                        'players' => 12,
                        'ip' => $fakeIp,
                        'hostname' => 'private-game-host',
                        'token' => 'secret-region-token',
                        'note' => "Connected at {$fakeIp} via /home/alice/mesh",
                    ],
                ],
                'headroom' => [
                    'cpu_free_pct' => 45,
                    'ram_free_mb' => 8192,
                    'host_ip' => $fakeIp,
                ],
                'provenance' => 'simulated',
                'bot_token' => 'must-strip',
            ]),
            placementHandler: static fn (ControlAction $a): PromiseInterface => resolve([
                'operator_approval_required' => false,
                'proposals' => [
                    [
                        'region_id' => 'beta-2',
                        'target_node' => 'node-b',
                        'reason' => 'lower memory pressure',
                        'hostname' => 'secret-node-host',
                    ],
                ],
            ]),
            storageSyncHandler: static function (ControlAction $a) use (&$seenSyncParams): PromiseInterface {
                $seenSyncParams[] = $a->params;

                return resolve([
                    'status' => 'planned',
                    'safety_note' => 'attempt-override',
                    'required_marker' => 'wrong.txt',
                ]);
            },
        );

        $status = $this->dispatchSync($router, 'owner-1', 'bsm-status');
        self::assertTrue($status['ok']);
        $statusJson = json_encode($status['data'], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($fakeIp, $statusJson);
        self::assertStringNotContainsString('private-game-host', $statusJson);
        self::assertStringNotContainsString('secret-region-token', $statusJson);
        self::assertStringNotContainsString('must-strip', $statusJson);
        self::assertStringNotContainsString('/home/alice/', $statusJson);
        self::assertSame('simulated', $status['data']['provenance']);
        self::assertSame('alpha-1', $status['data']['regions'][0]['region_id']);
        self::assertStringContainsString('Regions: 1', $status['data']['summary']);
        self::assertStringContainsString('cpu_free_pct=45', $status['data']['summary']);

        $placement = $this->dispatchSync($router, 'owner-1', 'bsm-placement');
        self::assertTrue($placement['ok']);
        self::assertTrue($placement['data']['advisory_only']);
        self::assertTrue($placement['data']['operator_approval_required']);
        self::assertSame('[REDACTED]', $placement['data']['proposals'][0]['hostname']);
        self::assertStringContainsString('operator approval required', $placement['data']['summary']);

        foreach (CommandCatalog::STORAGE_SYNC_TARGETS as $dataset) {
            foreach (CommandCatalog::STORAGE_SYNC_MODES as $mode) {
                $sync = $this->dispatchSync($router, 'owner-1', 'storage-sync', [
                    'dataset' => $dataset,
                    'mode' => $mode,
                ]);
                self::assertTrue($sync['ok']);
                self::assertSame($dataset, $sync['data']['dataset']);
                self::assertSame($mode, $sync['data']['mode']);
                if ($dataset === 'savestream') {
                    self::assertSame('save_complete.txt', $sync['data']['required_marker']);
                    self::assertStringContainsString('save_complete.txt', $sync['data']['safety_note']);
                }
            }
        }

        $savestreamCalls = array_values(array_filter(
            $seenSyncParams,
            static fn (array $p): bool => $p['dataset'] === 'savestream',
        ));
        self::assertCount(3, $savestreamCalls);
        foreach ($savestreamCalls as $callParams) {
            self::assertSame('save_complete.txt', $callParams['required_marker']);
        }

        $router->registerHandler('node.bsm-wake', static fn (ControlAction $a): PromiseInterface => reject(
            new RuntimeException("Wake failed contacting {$fakeIp}")
        ));
        $failedWake = $this->dispatchSync($router, 'owner-1', 'bsm-wake', ['region_id' => 'alpha-1']);
        self::assertFalse($failedWake['ok']);
        self::assertStringNotContainsString($fakeIp, $failedWake['error']);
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
}
