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
        'policy' => CapabilityScope::Observe,
        'stop' => CapabilityScope::Lifecycle,
        'pool' => CapabilityScope::Observe,
        'vgpu-switch' => CapabilityScope::Control,
        'update-check' => CapabilityScope::Observe,
        'update-apply' => CapabilityScope::EnvManage,
        'invite-create' => CapabilityScope::Control,
        'invite-list' => CapabilityScope::Observe,
        'guest-kick' => CapabilityScope::Lifecycle,
        'stream-status' => CapabilityScope::Observe,
        'stream-control' => CapabilityScope::Control,
        'input-lease' => CapabilityScope::Control,
        'panic-kill' => CapabilityScope::Lifecycle,
    ];

    /** @var list<string> */
    public const array EPHEMERAL_SENSITIVE_SUBCOMMANDS = [
        'invite-create',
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
                        'name' => 'policy',
                        'description' => 'Show sanitized host SharePolicy summary (LAN/WAN, guests, bitrate, stop).',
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
                    [
                        'type' => 1,
                        'name' => 'invite-create',
                        'description' => 'Issue a single-use time-boxed guest invite code (ephemeral reply only).',
                        'options' => [
                            [
                                'type' => 3,
                                'name' => 'scopes',
                                'description' => 'Comma-separated scopes (default: stream_view,input_gamepad).',
                                'required' => false,
                            ],
                            [
                                'type' => 3,
                                'name' => 'apps',
                                'description' => 'Comma-separated allowlisted application IDs.',
                                'required' => false,
                            ],
                            [
                                'type' => 4,
                                'name' => 'ttl_seconds',
                                'description' => 'Invite lifetime in seconds.',
                                'required' => false,
                            ],
                            [
                                'type' => 5,
                                'name' => 'wan',
                                'description' => 'Allow WAN/internet access for this guest invite.',
                                'required' => false,
                            ],
                            [
                                'type' => 4,
                                'name' => 'max_bitrate_kbps',
                                'description' => 'Maximum stream bitrate ceiling in kbps.',
                                'required' => false,
                            ],
                        ],
                    ],
                    [
                        'type' => 1,
                        'name' => 'invite-list',
                        'description' => 'List active sanitized guest sessions.',
                    ],
                    [
                        'type' => 1,
                        'name' => 'guest-kick',
                        'description' => 'Revoke one guest session or kick all active guests.',
                        'options' => [
                            [
                                'type' => 3,
                                'name' => 'session_id',
                                'description' => 'Guest session ID to revoke.',
                                'required' => false,
                            ],
                            [
                                'type' => 5,
                                'name' => 'all',
                                'description' => 'Revoke all active guest sessions.',
                                'required' => false,
                            ],
                        ],
                    ],
                    [
                        'type' => 1,
                        'name' => 'stream-status',
                        'description' => 'Show active streaming sessions, profiles, bitrate caps, and encoder status.',
                    ],
                    [
                        'type' => 1,
                        'name' => 'stream-control',
                        'description' => 'Manage host adaptive streaming sessions.',
                        'options' => [
                            [
                                'type' => 3,
                                'name' => 'action',
                                'description' => 'Stream control action.',
                                'required' => true,
                                'choices' => [
                                    ['name' => 'open', 'value' => 'open'],
                                    ['name' => 'close', 'value' => 'close'],
                                    ['name' => 'request_idr', 'value' => 'request_idr'],
                                ],
                            ],
                            [
                                'type' => 3,
                                'name' => 'session_id',
                                'description' => 'Target stream session ID.',
                                'required' => false,
                            ],
                            [
                                'type' => 3,
                                'name' => 'application_id',
                                'description' => 'Application ID when opening a session.',
                                'required' => false,
                            ],
                            [
                                'type' => 3,
                                'name' => 'profile',
                                'description' => 'Stream profile preset name.',
                                'required' => false,
                            ],
                            [
                                'type' => 3,
                                'name' => 'peer_id',
                                'description' => 'Target peer ID when opening a session.',
                                'required' => false,
                            ],
                        ],
                    ],
                    [
                        'type' => 1,
                        'name' => 'input-lease',
                        'description' => 'Inspect or manage remote HID focus and leases.',
                        'options' => [
                            [
                                'type' => 3,
                                'name' => 'action',
                                'description' => 'HID lease action.',
                                'required' => true,
                                'choices' => [
                                    ['name' => 'status', 'value' => 'status'],
                                    ['name' => 'release_all', 'value' => 'release_all'],
                                    ['name' => 'focus', 'value' => 'focus'],
                                ],
                            ],
                            [
                                'type' => 3,
                                'name' => 'target_peer_id',
                                'description' => 'Target peer ID for focus transfer.',
                                'required' => false,
                            ],
                        ],
                    ],
                    [
                        'type' => 1,
                        'name' => 'panic-kill',
                        'description' => 'Emergency stop: release all HID inputs, close streams, and kick all guests.',
                    ],
                ],
            ],
        ];
    }

    public static function scopeForSubcommand(string $subcommand): ?CapabilityScope
    {
        return self::SUBCOMMAND_SCOPES[$subcommand] ?? null;
    }

    public static function isSensitiveSubcommand(string $subcommand): bool
    {
        return in_array($subcommand, self::EPHEMERAL_SENSITIVE_SUBCOMMANDS, true);
    }
}
