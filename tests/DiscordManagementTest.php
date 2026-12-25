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
}
