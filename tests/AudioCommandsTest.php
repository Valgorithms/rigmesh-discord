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

final class AudioCommandsTest extends TestCase
{
    private const int DISCORD_OPTION_SUB_COMMAND = 1;
    private const int DISCORD_OPTION_STRING = 3;
    private const int DISCORD_OPTION_BOOLEAN = 5;

    public function testAudioSubcommandsExistInScopeMapWithExactScopes(): void
    {
        $expectedScopes = [
            'audio-status' => CapabilityScope::AudioObserve,
            'audio-mute' => CapabilityScope::AudioControl,
            'audio-scene' => CapabilityScope::AudioControl,
            'audio-panic-mute' => CapabilityScope::AudioControl,
        ];

        foreach ($expectedScopes as $subcommand => $scope) {
            self::assertArrayHasKey($subcommand, CommandCatalog::SUBCOMMAND_SCOPES);
            self::assertSame($scope, CommandCatalog::SUBCOMMAND_SCOPES[$subcommand]);
            self::assertSame($scope, CommandCatalog::scopeForSubcommand($subcommand));
        }
    }

    public function testAudioSubcommandsExistInDesiredSchemaWithValidDiscordTypes(): void
    {
        $schema = CommandCatalog::desiredSchema();
        self::assertCount(1, $schema);
        self::assertLessThanOrEqual(25, count($schema[0]['options']));

        $byName = [];
        foreach ($schema[0]['options'] as $option) {
            $byName[$option['name']] = $option;
        }

        // audio-status
        self::assertArrayHasKey('audio-status', $byName);
        self::assertSame(self::DISCORD_OPTION_SUB_COMMAND, $byName['audio-status']['type']);
        self::assertSame(
            'Show Rigmesh audio mixer state, active scene, devices, and master mute status.',
            $byName['audio-status']['description'],
        );
        self::assertArrayNotHasKey('options', $byName['audio-status']);

        // audio-mute
        self::assertArrayHasKey('audio-mute', $byName);
        self::assertSame(self::DISCORD_OPTION_SUB_COMMAND, $byName['audio-mute']['type']);
        self::assertSame(
            'Mute or unmute a Rigmesh audio input strip or output bus.',
            $byName['audio-mute']['description'],
        );
        $muteOptions = $byName['audio-mute']['options'] ?? [];
        self::assertCount(2, $muteOptions);
        self::assertSame('channel_id', $muteOptions[0]['name']);
        self::assertSame(self::DISCORD_OPTION_STRING, $muteOptions[0]['type']);
        self::assertTrue($muteOptions[0]['required']);
        self::assertSame('muted', $muteOptions[1]['name']);
        self::assertSame(self::DISCORD_OPTION_BOOLEAN, $muteOptions[1]['type']);
        self::assertTrue($muteOptions[1]['required']);

        // audio-scene
        self::assertArrayHasKey('audio-scene', $byName);
        self::assertSame(self::DISCORD_OPTION_SUB_COMMAND, $byName['audio-scene']['type']);
        self::assertSame(
            'Apply a saved Rigmesh audio mixer scene preset.',
            $byName['audio-scene']['description'],
        );
        $sceneOptions = $byName['audio-scene']['options'] ?? [];
        self::assertCount(1, $sceneOptions);
        self::assertSame('scene', $sceneOptions[0]['name']);
        self::assertSame(self::DISCORD_OPTION_STRING, $sceneOptions[0]['type']);
        self::assertTrue($sceneOptions[0]['required']);

        // audio-panic-mute
        self::assertArrayHasKey('audio-panic-mute', $byName);
        self::assertSame(self::DISCORD_OPTION_SUB_COMMAND, $byName['audio-panic-mute']['type']);
        self::assertSame(
            'Immediately mute all Rigmesh audio strips, buses, and master output.',
            $byName['audio-panic-mute']['description'],
        );
        self::assertArrayNotHasKey('options', $byName['audio-panic-mute']);

        // Confirm BSM-enabled schema still respects Discord's 25-subcommand limit and includes audio commands.
        $fullSchema = CommandCatalog::desiredSchema(true);
        self::assertLessThanOrEqual(25, count($fullSchema[0]['options']));
        $fullNames = array_column($fullSchema[0]['options'], 'name');
        foreach (['audio-status', 'audio-mute', 'audio-scene', 'audio-panic-mute'] as $subcommand) {
            self::assertContains($subcommand, $fullNames);
        }
    }

    public function testAuthorizationGateEnforcesAudioScopes(): void
    {
        $observeOnlyGate = new AuthorizationGate(
            ownerUserIds: ['owner-1'],
            enabledScopes: [CapabilityScope::AudioObserve],
        );
        $router = new CommandRouter($observeOnlyGate);
        $invoked = [];

        foreach (['audio-status', 'audio-mute', 'audio-scene', 'audio-panic-mute'] as $cmd) {
            $router->registerHandler(
                'node.' . $cmd,
                static function (ControlAction $action) use (&$invoked): PromiseInterface {
                    $invoked[] = $action->action;

                    return resolve(['ok' => true]);
                },
            );
        }

        $statusResult = null;
        $router->dispatch('owner-1', 'audio-status')->then(static function (array $r) use (&$statusResult): void {
            $statusResult = $r;
        });
        self::assertIsArray($statusResult);
        self::assertTrue($statusResult['ok']);

        foreach ([
            ['audio-mute', ['channel_id' => 'mic-1', 'muted' => true]],
            ['audio-scene', ['scene' => 'stream']],
            ['audio-panic-mute', []],
        ] as [$cmd, $params]) {
            $denied = null;
            $router->dispatch('owner-1', $cmd, $params)->then(static function (array $r) use (&$denied): void {
                $denied = $r;
            });
            self::assertIsArray($denied);
            self::assertFalse($denied['ok']);
            self::assertStringContainsString('audio_control', $denied['error']);
        }

        self::assertSame(['node.audio-status'], $invoked);
    }
}
