<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord;

use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;

/**
 * Pure declarative schema for rigmesh's Discord application commands.
 */
final class CommandCatalog
{
    public const string ROOT_COMMAND = 'rigmesh';

    /** @var array<string, CapabilityScope> */
    public const array SUBCOMMAND_SCOPES = [
        'status' => CapabilityScope::Observe,
        'inventory' => CapabilityScope::Observe,
        'doctor' => CapabilityScope::Observe,
        'stop' => CapabilityScope::Lifecycle,
    ];

    /**
     * Export desired Discord application command payload (chat input type = 1, subcommand option type = 1).
     *
     * @return list<array<string, mixed>>
     */
    public static function desiredSchema(): array
    {
        return [
            [
                'name' => self::ROOT_COMMAND,
                'type' => 1,
                'description' => 'Inspect and manage rigmesh nodes.',
                'default_member_permissions' => '0',
                'integration_types' => [0],
                'contexts' => [0, 1],
                'options' => [
                    [
                        'type' => 1,
                        'name' => 'status',
                        'description' => 'Show sanitized node status and active workloads.',
                    ],
                    [
                        'type' => 1,
                        'name' => 'inventory',
                        'description' => 'Show detected CPU, GPU, and NPU hardware with provenance.',
                    ],
                    [
                        'type' => 1,
                        'name' => 'doctor',
                        'description' => 'Run OS-agnostic PHP and toolchain health checks.',
                    ],
                    [
                        'type' => 1,
                        'name' => 'stop',
                        'description' => 'Trigger graceful shutdown / emergency kill switch on this node.',
                    ],
                ],
            ],
        ];
    }

    public static function scopeForSubcommand(string $subcommand): ?CapabilityScope
    {
        return self::SUBCOMMAND_SCOPES[$subcommand] ?? null;
    }
}
