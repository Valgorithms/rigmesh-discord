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
        self::assertSame(['status', 'inventory', 'doctor', 'stop', 'pool', 'vgpu-switch', 'update-check', 'update-apply'], $names);
        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('pool'));
        self::assertSame(CapabilityScope::Control, CommandCatalog::scopeForSubcommand('vgpu-switch'));
        self::assertSame(CapabilityScope::Observe, CommandCatalog::scopeForSubcommand('update-check'));
        self::assertSame(CapabilityScope::EnvManage, CommandCatalog::scopeForSubcommand('update-apply'));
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
}
