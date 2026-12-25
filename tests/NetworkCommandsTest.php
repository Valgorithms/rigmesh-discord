<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord\Tests;

use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use Valgorithms\Rigmesh\Discord\AuthorizationGate;
use Valgorithms\Rigmesh\Discord\CommandCatalog;
use Valgorithms\Rigmesh\Discord\CommandRouter;
use Valgorithms\Rigmesh\Protocol\Dto\ControlAction;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;

use function React\Promise\resolve;

final class NetworkCommandsTest extends TestCase
{
    public function testNetStatusSubcommandRespectsDiscord25OptionLimitAndScope(): void
    {
        self::assertSame(CapabilityScope::NetObserve, CommandCatalog::scopeForSubcommand('net-status'));

        $baseSchema = CommandCatalog::desiredSchema(false);
        $fullSchema = CommandCatalog::desiredSchema(true);
        self::assertLessThanOrEqual(25, count($baseSchema[0]['options']));
        self::assertLessThanOrEqual(25, count($fullSchema[0]['options']));

        $names = array_column($fullSchema[0]['options'], 'name');
        self::assertContains('net-status', $names);
    }

    public function testAuthorizationGateEnforcesNetObserveScope(): void
    {
        $deniedGate = new AuthorizationGate(
            ownerUserIds: ['owner-1'],
            enabledScopes: [CapabilityScope::Observe],
        );
        $deniedRouter = new CommandRouter($deniedGate);
        $deniedRouter->registerHandler('node.net-status', static fn (ControlAction $a): PromiseInterface => resolve(['ok' => true]));

        $denied = null;
        $deniedRouter->dispatch('owner-1', 'net-status')->then(static function (array $r) use (&$denied): void {
            $denied = $r;
        });
        self::assertIsArray($denied);
        self::assertFalse($denied['ok']);
        self::assertStringContainsString('net_observe', $denied['error']);

        $allowedGate = new AuthorizationGate(
            ownerUserIds: ['owner-1'],
            enabledScopes: [CapabilityScope::NetObserve],
        );
        $allowedRouter = new CommandRouter($allowedGate);
        $allowedRouter->registerHandler('node.net-status', static fn (ControlAction $a): PromiseInterface => resolve(['ok' => true]));

        $allowed = null;
        $allowedRouter->dispatch('owner-1', 'net-status')->then(static function (array $r) use (&$allowed): void {
            $allowed = $r;
        });
        self::assertIsArray($allowed);
        self::assertTrue($allowed['ok']);
    }
}
