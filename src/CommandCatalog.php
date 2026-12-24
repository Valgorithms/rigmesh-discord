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
        'pool' => CapabilityScope::Observe,
        'vgpu-switch' => CapabilityScope::Control,
        'update-check' => CapabilityScope::Observe,
        'update-apply' => CapabilityScope::EnvManage,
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
                    [
                        'type' => 1,
                        'name' => 'pool',
                        'description' => 'Show unified virtual GPU pool descriptor, active backend, and members.',
                    ],
                    [
                        'type' => 1,
                        'name' => 'vgpu-switch',
                        'description' => 'Switch active virtual GPU backend at frame boundary without restarting app.',
                    ],
                    [
                        'type' => 1,
                        'name' => 'update-check',
                        'description' => 'Check GitHub Releases for newer rigmesh component versions.',
                    ],
                    [
                        'type' => 1,
                        'name' => 'update-apply',
                        'description' => 'Download, verify SHA-256, and apply GitHub Release updates.',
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
