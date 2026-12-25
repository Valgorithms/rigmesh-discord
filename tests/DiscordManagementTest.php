<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord\Tests;

use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use RuntimeException;
use Valgorithms\Rigmesh\Discord\AuthorizationGate;
use Valgorithms\Rigmesh\Discord\CommandCatalog;
use Valgorithms\Rigmesh\Discord\CommandRouter;
use Valgorithms\Rigmesh\Discord\DiscordConfig;
use Valgorithms\Rigmesh\Discord\DiscordLogSink;
use Valgorithms\Rigmesh\Discord\MessagePublisherInterface;
use Valgorithms\Rigmesh\Protocol\Dto\ControlAction;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;

use function React\Promise\reject;
use function React\Promise\resolve;

final class DiscordManagementTest extends TestCase
{
    public function testConfigLoadsExplicitlyFromInjectedEnvironmentOnly(): void
    {
        $cfg = DiscordConfig::fromEnv([
            'RIGMESH_DISCORD_TOKEN' => 'fake-test-token',
            'RIGMESH_DISCORD_APP_ID' => '1585588283004428330',
            'RIGMESH_DISCORD_OWNER_IDS' => '111, 222',
            'RIGMESH_DISCORD_LOG_CHANNEL_ID' => '333',
        ]);

        self::assertSame('1585588283004428330', $cfg->applicationId);
        self::assertSame(['111', '222'], $cfg->ownerUserIds);
        self::assertSame('333', $cfg->logChannelId);
        self::assertNull($cfg->guildId);
    }

    public function testDiscordLogSinkSanitizesAndBoundsMessages(): void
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

        $logger = new Logger('rigmesh');
        $logger->pushHandler(new DiscordLogSink($publisher, 'chan-1', Level::Info));

        $logger->info('Peer joined from 192.168.1.99 with MAC AA:BB:CC:DD:EE:FF', [
            'bot_token' => 'top-secret',
            'ssid' => 'HomeWiFi',
            'device' => 'Intel AI Boost',
        ]);

        self::assertCount(1, $published);
        self::assertSame('chan-1', $published[0]['channel']);
        $msg = $published[0]['content'];
        self::assertStringNotContainsString('192.168.1.99', $msg);
        self::assertStringNotContainsString('AA:BB:CC:DD:EE:FF', $msg);
        self::assertStringNotContainsString('top-secret', $msg);
        self::assertStringNotContainsString('HomeWiFi', $msg);
        self::assertStringContainsString('Intel AI Boost', $msg);

        $logger->warning(str_repeat('X', 3000));
        self::assertLessThanOrEqual(DiscordLogSink::MAX_CONTENT_LENGTH, strlen($published[1]['content']));
    }

    public function testCommandCatalogDefinesExplicitScopesAndSchema(): void
    {
        $schema = CommandCatalog::desiredSchema();
        self::assertCount(1, $schema);
        self::assertSame('rigmesh', $schema[0]['name']);
        self::assertSame([0], $schema[0]['integration_types']);
        self::assertSame([0, 1], $schema[0]['contexts']);
        $names = array_column($schema[0]['options'], 'name');
        self::assertSame([
            'status',
            'inventory',
            'doctor',
            'policy',
            'stop',
            'pool',
            'vgpu-switch',
            'update-check',
            'update-apply',
            'invite-create',
            'invite-list',
            'guest-kick',
            'stream-status',
            'stream-control',
            'input-lease',
            'panic-kill',
            'audio-status',
            'audio-mute',
            'audio-scene',
            'audio-panic-mute',
            'net-status',
        ], $names);
        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('policy'));
        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('pool'));
        self::assertSame(CapabilityScope::Control, CommandCatalog::scopeForSubcommand('vgpu-switch'));
        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('update-check'));
        self::assertSame(CapabilityScope::EnvManage, CommandCatalog::scopeForSubcommand('update-apply'));
        self::assertSame(CapabilityScope::Control, CommandCatalog::scopeForSubcommand('invite-create'));
        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('invite-list'));
        self::assertSame(CapabilityScope::Lifecycle, CommandCatalog::scopeForSubcommand('guest-kick'));
        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('stream-status'));
        self::assertSame(CapabilityScope::Control, CommandCatalog::scopeForSubcommand('stream-control'));
        self::assertSame(CapabilityScope::Control, CommandCatalog::scopeForSubcommand('input-lease'));
        self::assertSame(CapabilityScope::Lifecycle, CommandCatalog::scopeForSubcommand('panic-kill'));
        self::assertTrue(CommandCatalog::isSensitiveSubcommand('invite-create'));
        self::assertFalse(CommandCatalog::isSensitiveSubcommand('status'));

        $byName = [];
        foreach ($schema[0]['options'] as $opt) {
            $byName[$opt['name']] = $opt;
        }
        self::assertSame(['scopes', 'apps', 'ttl_seconds', 'wan', 'max_bitrate_kbps'], array_column($byName['invite-create']['options'], 'name'));
        self::assertSame(['session_id', 'all'], array_column($byName['guest-kick']['options'], 'name'));
        self::assertSame(['action', 'session_id', 'application_id', 'profile', 'peer_id'], array_column($byName['stream-control']['options'], 'name'));
        self::assertSame(['action', 'target_peer_id'], array_column($byName['input-lease']['options'], 'name'));
        self::assertArrayNotHasKey('options', $byName['panic-kill']);
    }

    public function testCommandRouterEnforcesAuthorizationSanitizesOutputAndHandlesFailures(): void
    {
        $gate = new AuthorizationGate(
            ownerUserIds: ['owner-1'],
            enabledScopes: [CapabilityScope::Observe],
        );
        $router = new CommandRouter($gate);

        $router->registerHandler('node.inventory', static fn (ControlAction $a): PromiseInterface => resolve([
            'hostname' => 'PrivatePC',
            'devices' => [['id' => 'NPU.0', 'kind' => 'npu']],
        ]));
        $router->registerHandler('node.pool', static fn (ControlAction $a): PromiseInterface => resolve([
            'pool_id' => 'pool-main',
            'active_backend_key' => 'local:dgpu.0',
        ]));
        $router->registerHandler('node.update-check', static fn (ControlAction $a): PromiseInterface => resolve([
            'updates_available' => 0,
        ]));

        $router->registerHandler('node.status', static fn (ControlAction $a): PromiseInterface => reject(
            new RuntimeException('Failed connecting to 10.0.0.8')
        ));

        // 1. Unauthorized user rejected
        $unauth = null;
        $router->dispatch('stranger', 'inventory')->then(static function (array $r) use (&$unauth): void {
            $unauth = $r;
        });
        self::assertFalse($unauth['ok']);
        self::assertStringContainsString('Unauthorized', $unauth['error']);

        // 2. Owner lacking Lifecycle / Control / EnvManage scopes cannot call privileged commands
        $noScope = null;
        $router->dispatch('owner-1', 'stop')->then(static function (array $r) use (&$noScope): void {
            $noScope = $r;
        });
        self::assertFalse($noScope['ok']);
        self::assertStringContainsString('lifecycle', $noScope['error']);

        $noControl = null;
        $router->dispatch('owner-1', 'vgpu-switch')->then(static function (array $r) use (&$noControl): void {
            $noControl = $r;
        });
        self::assertFalse($noControl['ok']);
        self::assertStringContainsString('control', $noControl['error']);

        $noEnv = null;
        $router->dispatch('owner-1', 'update-apply')->then(static function (array $r) use (&$noEnv): void {
            $noEnv = $r;
        });
        self::assertFalse($noEnv['ok']);
        self::assertStringContainsString('env_manage', $noEnv['error']);

        // 3. Authorized observe calls succeed and sanitize output
        $ok = null;
        $router->dispatch('owner-1', 'inventory')->then(static function (array $r) use (&$ok): void {
            $ok = $r;
        });
        self::assertTrue($ok['ok']);
        self::assertSame('[REDACTED]', $ok['data']['hostname']);

        $poolRes = null;
        $router->dispatch('owner-1', 'pool')->then(static function (array $r) use (&$poolRes): void {
            $poolRes = $r;
        });
        self::assertTrue($poolRes['ok']);
        self::assertSame('pool-main', $poolRes['data']['pool_id']);

        $updRes = null;
        $router->dispatch('owner-1', 'update-check')->then(static function (array $r) use (&$updRes): void {
            $updRes = $r;
        });
        self::assertTrue($updRes['ok']);
        self::assertSame(0, $updRes['data']['updates_available']);

        // 4. Rejected handler returns sanitized error cleanly
        $failed = null;
        $router->dispatch('owner-1', 'status')->then(static function (array $r) use (&$failed): void {
            $failed = $r;
        });
        self::assertFalse($failed['ok']);
        self::assertStringNotContainsString('10.0.0.8', $failed['error']);
    }

    public function testPrivilegedSubcommandsDispatchWhenScopesEnabled(): void
    {
        $gate = new AuthorizationGate(
            ownerUserIds: ['owner-1'],
            enabledScopes: [CapabilityScope::Observe, CapabilityScope::Control, CapabilityScope::Lifecycle, CapabilityScope::EnvManage],
        );
        $router = new CommandRouter($gate);
        $router->registerHandler('node.vgpu-switch', static fn (ControlAction $a): PromiseInterface => resolve(['switched' => true]));
        $router->registerHandler('node.update-apply', static fn (ControlAction $a): PromiseInterface => resolve(['applied' => true]));

        $sw = null;
        $router->dispatch('owner-1', 'vgpu-switch')->then(static function (array $r) use (&$sw): void {
            $sw = $r;
        });
        self::assertTrue($sw['ok']);
        self::assertTrue($sw['data']['switched']);

        $ap = null;
        $router->dispatch('owner-1', 'update-apply')->then(static function (array $r) use (&$ap): void {
            $ap = $r;
        });
        self::assertTrue($ap['ok']);
        self::assertTrue($ap['data']['applied']);
    }

    public function testWanStreamHidAndPanicKillControlPlaneAuthorizationAndOptionExtraction(): void
    {
        $fromArray = \Valgorithms\Rigmesh\Discord\DiscordPhpAdapter::extractSubcommandAndParams([
            [
                'name' => 'invite-create',
                'options' => [
                    ['name' => 'ttl_seconds', 'value' => 1800],
                    ['name' => 'wan', 'value' => true],
                    ['name' => 'scopes', 'value' => 'stream_view,input_gamepad'],
                ],
            ],
        ]);
        self::assertSame('invite-create', $fromArray['subcommand']);
        self::assertSame(['ttl_seconds' => 1800, 'wan' => true, 'scopes' => 'stream_view,input_gamepad'], $fromArray['params']);

        $objSub = new \stdClass();
        $objSub->name = 'stream-control';
        $optAction = new \stdClass();
        $optAction->name = 'action';
        $optAction->value = 'request_idr';
        $optSession = new \stdClass();
        $optSession->name = 'session_id';
        $optSession->value = 'strm_1234';
        $objSub->options = [$optAction, $optSession];

        $fromObj = \Valgorithms\Rigmesh\Discord\DiscordPhpAdapter::extractSubcommandAndParams([$objSub]);
        self::assertSame('stream-control', $fromObj['subcommand']);
        self::assertSame(['action' => 'request_idr', 'session_id' => 'strm_1234'], $fromObj['params']);

        // Observe-only owner cannot invoke Control or Lifecycle commands
        $observeGate = new AuthorizationGate(['owner-1'], [CapabilityScope::Observe]);
        $observeRouter = new CommandRouter($observeGate);
        foreach (['invite-create', 'stream-control', 'input-lease', 'guest-kick', 'panic-kill'] as $restricted) {
            $res = null;
            $observeRouter->dispatch('owner-1', $restricted)->then(static function (array $r) use (&$res): void {
                $res = $r;
            });
            self::assertFalse($res['ok']);
            self::assertStringContainsString('Unauthorized', $res['error']);
        }

        // Stranger rejected even for Observe commands
        $strangerRes = null;
        $observeRouter->dispatch('stranger', 'policy')->then(static function (array $r) use (&$strangerRes): void {
            $strangerRes = $r;
        });
        self::assertFalse($strangerRes['ok']);

        // Full authorized owner dispatches all 8 new commands with params intact and privacy redacted
        $fullGate = new AuthorizationGate(
            ['owner-1'],
            [CapabilityScope::Observe, CapabilityScope::Control, CapabilityScope::Lifecycle],
        );
        $router = new CommandRouter($fullGate);
        $capturedParams = [];
        $router->registerHandler('node.policy', static fn (ControlAction $a): PromiseInterface => resolve(['wan_enabled' => true]));
        $router->registerHandler('node.invite-create', static function (ControlAction $a) use (&$capturedParams): PromiseInterface {
            $capturedParams['invite-create'] = $a->params;

            return resolve([
                'invite_code' => 'ABCD-1234-EF56-7890',
                'bot_token' => 'should-redact',
                'ip' => '203.0.113.42',
                'ephemeral_only' => true,
            ]);
        });
        $router->registerHandler('node.invite-list', static fn (ControlAction $a): PromiseInterface => resolve(['guests' => []]));
        $router->registerHandler('node.guest-kick', static function (ControlAction $a) use (&$capturedParams): PromiseInterface {
            $capturedParams['guest-kick'] = $a->params;

            return resolve(['kicked' => true]);
        });
        $router->registerHandler('node.stream-status', static fn (ControlAction $a): PromiseInterface => resolve(['active_sessions' => 1]));
        $router->registerHandler('node.stream-control', static function (ControlAction $a) use (&$capturedParams): PromiseInterface {
            $capturedParams['stream-control'] = $a->params;

            return resolve(['action' => $a->params['action'] ?? '']);
        });
        $router->registerHandler('node.input-lease', static function (ControlAction $a) use (&$capturedParams): PromiseInterface {
            $capturedParams['input-lease'] = $a->params;

            return resolve(['action' => $a->params['action'] ?? '']);
        });
        $router->registerHandler('node.panic-kill', static fn (ControlAction $a): PromiseInterface => resolve([
            'emergency_stopped' => true,
            'released_inputs' => 2,
            'closed_streams' => 1,
            'kicked_guests' => 1,
        ]));

        $inv = null;
        $router->dispatch('owner-1', 'invite-create', $fromArray['params'])->then(static function (array $r) use (&$inv): void {
            $inv = $r;
        });
        self::assertTrue($inv['ok']);
        self::assertSame('ABCD-1234-EF56-7890', $inv['data']['invite_code']);
        self::assertSame('[REDACTED]', $inv['data']['bot_token']);
        self::assertSame('[REDACTED]', $inv['data']['ip']);
        self::assertSame($fromArray['params'], $capturedParams['invite-create']);

        $calls = [
            ['policy', []],
            ['invite-list', []],
            ['guest-kick', ['session_id' => 'guest_1', 'all' => false]],
            ['stream-status', []],
            ['stream-control', $fromObj['params']],
            ['input-lease', ['action' => 'focus', 'target_peer_id' => 'peer_abc']],
            ['panic-kill', []],
        ];
        foreach ($calls as [$cmd, $params]) {
            $out = null;
            $router->dispatch('owner-1', $cmd, $params)->then(static function (array $r) use (&$out): void {
                $out = $r;
            });
            self::assertTrue($out['ok'], "Expected {$cmd} to succeed");
        }
        self::assertSame(['session_id' => 'guest_1', 'all' => false], $capturedParams['guest-kick']);
        self::assertSame($fromObj['params'], $capturedParams['stream-control']);
        self::assertSame(['action' => 'focus', 'target_peer_id' => 'peer_abc'], $capturedParams['input-lease']);
    }

    public function testAvatarOperatorCommandsSchemaScopesValidationSanitizationAndPublisher(): void
    {
        // 1. Default schema stays untouched (no avatar-* subcommands, single root command)
        $defaultSchema = CommandCatalog::desiredSchema();
        self::assertCount(1, $defaultSchema);
        $defaultNames = array_column($defaultSchema[0]['options'], 'name');
        foreach (array_keys(CommandCatalog::AVATAR_SUBCOMMAND_SCOPES) as $sub) {
            self::assertNotContains($sub, $defaultNames);
        }

        // 2. Opt-in schema exports avatar-* under rigmesh-avatar within Discord's 25-option cap
        $avatarSchema = CommandCatalog::desiredSchema(false, true);
        self::assertCount(2, $avatarSchema);
        self::assertSame(CommandCatalog::ROOT_COMMAND, $avatarSchema[0]['name']);
        self::assertCount(21, $avatarSchema[0]['options']);
        self::assertSame(CommandCatalog::AVATAR_ROOT_COMMAND, $avatarSchema[1]['name']);
        $avatarNames = array_column($avatarSchema[1]['options'], 'name');
        self::assertSame([
            'avatar-status',
            'avatar-diagnose',
            'avatar-chip',
            'avatar-move',
            'avatar-preset',
            'avatar-stop',
        ], $avatarNames);

        $fullSchema = CommandCatalog::desiredSchema(true, true);
        self::assertCount(2, $fullSchema);
        self::assertLessThanOrEqual(25, count($fullSchema[0]['options']));
        self::assertLessThanOrEqual(25, count($fullSchema[1]['options']));

        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('avatar-status'));
        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('avatar-diagnose'));
        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('avatar-chip'));
        self::assertSame(CapabilityScope::Control, CommandCatalog::scopeForSubcommand('avatar-move'));
        self::assertSame(CapabilityScope::Control, CommandCatalog::scopeForSubcommand('avatar-preset'));
        self::assertSame(CapabilityScope::Control, CommandCatalog::scopeForSubcommand('avatar-stop'));

        $avatarOpts = [];
        foreach ($avatarSchema[1]['options'] as $opt) {
            $avatarOpts[$opt['name']] = $opt;
        }
        self::assertSame(['command', 'mode'], array_column($avatarOpts['avatar-move']['options'], 'name'));
        self::assertTrue($avatarOpts['avatar-move']['options'][0]['required']);
        self::assertFalse($avatarOpts['avatar-move']['options'][1]['required']);
        self::assertSame(['once', 'toggle', 'hold'], array_column($avatarOpts['avatar-move']['options'][1]['choices'], 'value'));
        self::assertSame(['preset'], array_column($avatarOpts['avatar-preset']['options'], 'name'));
        self::assertTrue($avatarOpts['avatar-preset']['options'][0]['required']);
        self::assertArrayNotHasKey('options', $avatarOpts['avatar-status']);
        self::assertArrayNotHasKey('options', $avatarOpts['avatar-stop']);

        // 3. Observe-only owner can read but cannot move/preset/stop; stranger rejected for all
        $fakeIp = implode('.', ['203', '0', '113', '88']);
        $observeGate = new AuthorizationGate(['owner-1'], [CapabilityScope::Observe]);
        $observeRouter = new CommandRouter($observeGate);
        $invoked = [];
        $observeRouter->registerAvatarBridge(
            statusHandler: static function (ControlAction $a) use (&$invoked, $fakeIp): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['running' => true, 'ip' => $fakeIp, 'token' => 'secret-tok']);
            },
            diagnoseHandler: static function (ControlAction $a) use (&$invoked): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['issues' => []]);
            },
            chipHandler: static function (ControlAction $a) use (&$invoked): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['chip' => 'ok 60fps']);
            },
            moveHandler: static function (ControlAction $a) use (&$invoked): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['moved' => true]);
            },
            presetHandler: static function (ControlAction $a) use (&$invoked): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['preset' => $a->params['preset'] ?? '']);
            },
            stopHandler: static function (ControlAction $a) use (&$invoked): PromiseInterface {
                $invoked[] = $a->action;

                return resolve(['stopped' => true]);
            },
        );

        foreach (array_keys(CommandCatalog::AVATAR_SUBCOMMAND_SCOPES) as $cmd) {
            $denied = null;
            $observeRouter->dispatch('stranger', $cmd)->then(static function (array $r) use (&$denied): void {
                $denied = $r;
            });
            self::assertFalse($denied['ok']);
            self::assertStringContainsString('Unauthorized', $denied['error']);
        }

        foreach ([
            ['avatar-move', ['command' => 'wave']],
            ['avatar-preset', ['preset' => 'desk']],
            ['avatar-stop', []],
        ] as [$cmd, $params]) {
            $denied = null;
            $observeRouter->dispatch('owner-1', $cmd, $params)->then(static function (array $r) use (&$denied): void {
                $denied = $r;
            });
            self::assertFalse($denied['ok']);
            self::assertStringContainsString('control', $denied['error']);
        }

        $statusRes = null;
        $observeRouter->dispatch('owner-1', 'avatar-status')->then(static function (array $r) use (&$statusRes): void {
            $statusRes = $r;
        });
        self::assertTrue($statusRes['ok']);
        self::assertSame('[REDACTED]', $statusRes['data']['ip']);
        self::assertSame('[REDACTED]', $statusRes['data']['token']);

        $diagRes = null;
        $observeRouter->dispatch('owner-1', 'avatar-diagnose')->then(static function (array $r) use (&$diagRes): void {
            $diagRes = $r;
        });
        self::assertTrue($diagRes['ok']);

        $chipRes = null;
        $observeRouter->dispatch('owner-1', 'avatar-chip')->then(static function (array $r) use (&$chipRes): void {
            $chipRes = $r;
        });
        self::assertTrue($chipRes['ok']);
        self::assertSame(['node.avatar-status', 'node.avatar-diagnose', 'node.avatar-chip'], $invoked);

        // 4. Control-enabled owner validates params, dispatches all 6, scrubs errors, and logs via MessagePublisherInterface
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
        $sink = new DiscordLogSink($publisher, 'avatar-chan', Level::Info);
        $logger = new Logger('rigmesh-avatar');
        $logger->pushHandler($sink);

        $controlGate = new AuthorizationGate(['owner-1'], [CapabilityScope::Observe, CapabilityScope::Control]);
        $controlRouter = new CommandRouter($controlGate);
        $seen = [];
        $controlRouter->registerAvatarBridge(
            moveHandler: static function (ControlAction $a) use (&$seen, $fakeIp): PromiseInterface {
                $seen['move'] = $a->params;

                return resolve(['ok' => true, 'command' => $a->params['command'], 'ip' => $fakeIp]);
            },
            presetHandler: static function (ControlAction $a) use (&$seen): PromiseInterface {
                $seen['preset'] = $a->params;

                return resolve(['ok' => true, 'preset' => $a->params['preset']]);
            },
            stopHandler: static fn (ControlAction $a): PromiseInterface => resolve(['ok' => true, 'stopped' => true]),
        );

        foreach ([
            ['avatar-move', []],
            ['avatar-move', ['command' => '']],
            ['avatar-move', ['command' => 'wave', 'mode' => 'invalid']],
            ['avatar-move', ['command' => 'wave', 'extra' => 1]],
            ['avatar-preset', []],
            ['avatar-preset', ['preset' => '']],
            ['avatar-preset', ['preset' => 'desk', 'extra' => true]],
            ['avatar-stop', ['extra' => true]],
        ] as [$cmd, $badParams]) {
            $bad = null;
            $controlRouter->dispatch('owner-1', $cmd, $badParams)->then(static function (array $r) use (&$bad): void {
                $bad = $r;
            });
            self::assertFalse($bad['ok'], "Expected validation failure for {$cmd}");
        }

        $moveRes = null;
        $controlRouter->dispatch('owner-1', 'avatar-move', ['command' => 'pose t_pose for 3', 'mode' => 'once'])->then(static function (array $r) use (&$moveRes): void {
            $moveRes = $r;
        });
        self::assertTrue($moveRes['ok']);
        self::assertSame('[REDACTED]', $moveRes['data']['ip']);
        self::assertSame(['command' => 'pose t_pose for 3', 'mode' => 'once'], $seen['move']);

        $presetRes = null;
        $controlRouter->dispatch('owner-1', 'avatar-preset', ['preset' => 'desk'])->then(static function (array $r) use (&$presetRes): void {
            $presetRes = $r;
        });
        self::assertTrue($presetRes['ok']);
        self::assertSame(['preset' => 'desk'], $seen['preset']);

        $stopRes = null;
        $controlRouter->dispatch('owner-1', 'avatar-stop')->then(static function (array $r) use (&$stopRes): void {
            $stopRes = $r;
        });
        self::assertTrue($stopRes['ok']);
        self::assertTrue($stopRes['data']['stopped']);

        $logger->info('Dispatched avatar-move', $moveRes['data']);
        self::assertCount(1, $published);
        self::assertStringNotContainsString($fakeIp, $published[0]['content']);
    }
}
