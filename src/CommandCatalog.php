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
    public const string AVATAR_ROOT_COMMAND = 'rigmesh-avatar';
    public const string FAH_ROOT_COMMAND = 'rigmesh-fah';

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
        'audio-status' => CapabilityScope::AudioObserve,
        'audio-mute' => CapabilityScope::AudioControl,
        'audio-scene' => CapabilityScope::AudioControl,
        'audio-panic-mute' => CapabilityScope::AudioControl,
        'net-status' => CapabilityScope::NetObserve,
    ];

    /** @var array<string, CapabilityScope> */
    public const array BSM_SUBCOMMAND_SCOPES = [
        'bsm-status' => CapabilityScope::Observe,
        'bsm-wake' => CapabilityScope::Lifecycle,
        'bsm-placement' => CapabilityScope::Observe,
        'storage-sync' => CapabilityScope::Control,
    ];

    /** @var array<string, CapabilityScope> */
    public const array AVATAR_SUBCOMMAND_SCOPES = [
        'avatar-status' => CapabilityScope::Observe,
        'avatar-diagnose' => CapabilityScope::Observe,
        'avatar-chip' => CapabilityScope::Observe,
        'avatar-move' => CapabilityScope::Control,
        'avatar-preset' => CapabilityScope::Control,
        'avatar-stop' => CapabilityScope::Control,
    ];

    /** @var array<string, CapabilityScope> */
    public const array FAH_SUBCOMMAND_SCOPES = [
        'fah-status' => CapabilityScope::Observe,
        'fah-pause' => CapabilityScope::Control,
        'fah-resume' => CapabilityScope::Control,
        'fah-alerts' => CapabilityScope::Observe,
    ];

    /** @var list<string> */
    public const array AVATAR_MOVE_MODES = [
        'once',
        'toggle',
        'hold',
    ];

    /** @var list<string> */
    public const array STORAGE_SYNC_TARGETS = [
        'records',
        'front_door',
        'savestream',
        'builds',
    ];

    /** @var list<string> */
    public const array STORAGE_SYNC_MODES = [
        'plan',
        'push',
        'pull',
    ];

    /** @var list<string> */
    public const array EPHEMERAL_SENSITIVE_SUBCOMMANDS = [
        'invite-create',
    ];

    /**
     * Export desired Discord application command payload (chat input type = 1, subcommand option type = 1).
     *
     * When $includeAvatarOperatorCommands is enabled, Stream Avatar operator subcommands are exported
     * under a separate top-level `rigmesh-avatar` command to stay within Discord's 25-subcommand limit
     * per command.
     *
     * When $includeFahOperatorCommands is enabled, Folding@home fleet operator subcommands are exported
     * under a separate top-level `rigmesh-fah` command to stay within Discord's 25-subcommand limit.
     *
     * @return list<array<string, mixed>>
     */
    public static function desiredSchema(
        bool $includeBsmOperatorCommands = false,
        bool $includeAvatarOperatorCommands = false,
        bool $includeFahOperatorCommands = false,
    ): array {
        $options = [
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
                    [
                        'type' => 1,
                        'name' => 'audio-status',
                        'description' => 'Show Rigmesh audio mixer state, active scene, devices, and master mute status.',
                    ],
                    [
                        'type' => 1,
                        'name' => 'audio-mute',
                        'description' => 'Mute or unmute a Rigmesh audio input strip or output bus.',
                        'options' => [
                            [
                                'type' => 3,
                                'name' => 'channel_id',
                                'description' => 'Target audio input strip or output bus ID.',
                                'required' => true,
                            ],
                            [
                                'type' => 5,
                                'name' => 'muted',
                                'description' => 'Whether the channel should be muted.',
                                'required' => true,
                            ],
                        ],
                    ],
                    [
                        'type' => 1,
                        'name' => 'audio-scene',
                        'description' => 'Apply a saved Rigmesh audio mixer scene preset.',
                        'options' => [
                            [
                                'type' => 3,
                                'name' => 'scene',
                                'description' => 'Saved audio mixer scene preset name.',
                                'required' => true,
                            ],
                        ],
                    ],
                    [
                        'type' => 1,
                        'name' => 'audio-panic-mute',
                        'description' => 'Immediately mute all Rigmesh audio strips, buses, and master output.',
                    ],
                    [
                        'type' => 1,
                        'name' => 'net-status',
                        'description' => 'Show sanitized Rigmesh network tunnels, exit-proxy capabilities, and failover state.',
                    ],
        ];

        if ($includeBsmOperatorCommands) {
            $options = array_merge($options, self::bsmOperatorOptions());
        }

        $commands = [
            [
                'name' => self::ROOT_COMMAND,
                'type' => 1,
                'description' => 'Inspect and manage rigmesh nodes.',
                'default_member_permissions' => '0',
                'integration_types' => [0],
                'contexts' => [0, 1],
                'options' => $options,
            ],
        ];

        if ($includeAvatarOperatorCommands) {
            $commands[] = [
                'name' => self::AVATAR_ROOT_COMMAND,
                'type' => 1,
                'description' => 'Inspect and control local Stream Avatar instances via rigmesh.',
                'default_member_permissions' => '0',
                'integration_types' => [0],
                'contexts' => [0, 1],
                'options' => self::avatarOperatorOptions(),
            ];
        }

        if ($includeFahOperatorCommands) {
            $commands[] = [
                'name' => self::FAH_ROOT_COMMAND,
                'type' => 1,
                'description' => 'Inspect and control Folding@home (fah-client-bastet) across the rigmesh fleet.',
                'default_member_permissions' => '0',
                'integration_types' => [0],
                'contexts' => [0, 1],
                'options' => self::fahOperatorOptions(),
            ];
        }

        return $commands;
    }

    /**
     * Opt-in Discord application subcommands for game-mesh (BSM) operator control.
     *
     * @return list<array<string, mixed>>
     */
    public static function bsmOperatorOptions(): array
    {
        return [
            [
                'type' => 1,
                'name' => 'bsm-status',
                'description' => 'Show sanitized game-mesh region list and host headroom.',
            ],
            [
                'type' => 1,
                'name' => 'bsm-wake',
                'description' => 'Wake a sleeping game-mesh region by validated region_id.',
                'options' => [
                    [
                        'type' => 3,
                        'name' => 'region_id',
                        'description' => 'Region ID matching [A-Za-z0-9._-]{1,64}.',
                        'required' => true,
                    ],
                ],
            ],
            [
                'type' => 1,
                'name' => 'bsm-placement',
                'description' => 'Show advisory placement proposals (operator approval required).',
            ],
            [
                'type' => 1,
                'name' => 'storage-sync',
                'description' => 'Run an allowlisted storage sync action for a game-mesh dataset.',
                'options' => [
                    [
                        'type' => 3,
                        'name' => 'dataset',
                        'description' => 'Allowlisted dataset to sync.',
                        'required' => true,
                        'choices' => array_map(
                            static fn (string $target): array => ['name' => $target, 'value' => $target],
                            self::STORAGE_SYNC_TARGETS,
                        ),
                    ],
                    [
                        'type' => 3,
                        'name' => 'mode',
                        'description' => 'Allowlisted sync mode.',
                        'required' => true,
                        'choices' => array_map(
                            static fn (string $mode): array => ['name' => $mode, 'value' => $mode],
                            self::STORAGE_SYNC_MODES,
                        ),
                    ],
                ],
            ],
        ];
    }

    /**
     * Opt-in Discord application subcommands for Stream Avatar operator control.
     *
     * @return list<array<string, mixed>>
     */
    public static function avatarOperatorOptions(): array
    {
        return [
            [
                'type' => 1,
                'name' => 'avatar-status',
                'description' => 'Show sanitized Stream Avatar tracking, outputs, CPU, and memory status.',
            ],
            [
                'type' => 1,
                'name' => 'avatar-diagnose',
                'description' => 'Show Stream Avatar diagnostics and recommended fixes.',
            ],
            [
                'type' => 1,
                'name' => 'avatar-chip',
                'description' => 'Show Stream Avatar compact hardware/tracking chip summary.',
            ],
            [
                'type' => 1,
                'name' => 'avatar-move',
                'description' => 'Run a Stream Avatar movement command matching api.do.',
                'options' => [
                    [
                        'type' => 3,
                        'name' => 'command',
                        'description' => 'Movement command text (e.g., "pose t_pose for 3").',
                        'required' => true,
                    ],
                    [
                        'type' => 3,
                        'name' => 'mode',
                        'description' => 'Execution mode (once, toggle, or hold).',
                        'required' => false,
                        'choices' => array_map(
                            static fn (string $mode): array => ['name' => $mode, 'value' => $mode],
                            self::AVATAR_MOVE_MODES,
                        ),
                    ],
                ],
            ],
            [
                'type' => 1,
                'name' => 'avatar-preset',
                'description' => 'Apply a Stream Avatar preset name.',
                'options' => [
                    [
                        'type' => 3,
                        'name' => 'preset',
                        'description' => 'Preset name to apply.',
                        'required' => true,
                    ],
                ],
            ],
            [
                'type' => 1,
                'name' => 'avatar-stop',
                'description' => 'Immediately stop all active Stream Avatar commands.',
            ],
        ];
    }

    /**
     * Opt-in Discord application subcommands for Folding@home fleet operator control.
     *
     * @return list<array<string, mixed>>
     */
    public static function fahOperatorOptions(): array
    {
        return [
            [
                'type' => 1,
                'name' => 'fah-status',
                'description' => 'Show sanitized Folding@home PPD, work units, and folding state.',
                'options' => [
                    [
                        'type' => 3,
                        'name' => 'peer_id',
                        'description' => 'Optional validated mesh peer ID (defaults to local node).',
                        'required' => false,
                    ],
                ],
            ],
            [
                'type' => 1,
                'name' => 'fah-pause',
                'description' => 'Pause Folding@home on the local node or a validated mesh peer.',
                'options' => [
                    [
                        'type' => 3,
                        'name' => 'peer_id',
                        'description' => 'Optional validated mesh peer ID (defaults to local node).',
                        'required' => false,
                    ],
                    [
                        'type' => 3,
                        'name' => 'group',
                        'description' => 'Optional Folding@home resource group name.',
                        'required' => false,
                    ],
                ],
            ],
            [
                'type' => 1,
                'name' => 'fah-resume',
                'description' => 'Resume Folding@home on the local node or a validated mesh peer.',
                'options' => [
                    [
                        'type' => 3,
                        'name' => 'peer_id',
                        'description' => 'Optional validated mesh peer ID (defaults to local node).',
                        'required' => false,
                    ],
                    [
                        'type' => 3,
                        'name' => 'group',
                        'description' => 'Optional Folding@home resource group name.',
                        'required' => false,
                    ],
                ],
            ],
            [
                'type' => 1,
                'name' => 'fah-alerts',
                'description' => 'Show recent sanitized Folding@home thermal and stall alerts.',
                'options' => [
                    [
                        'type' => 3,
                        'name' => 'peer_id',
                        'description' => 'Optional validated mesh peer ID (defaults to local node).',
                        'required' => false,
                    ],
                ],
            ],
        ];
    }

    public static function scopeForSubcommand(string $subcommand): ?CapabilityScope
    {
        return self::SUBCOMMAND_SCOPES[$subcommand]
            ?? self::BSM_SUBCOMMAND_SCOPES[$subcommand]
            ?? self::AVATAR_SUBCOMMAND_SCOPES[$subcommand]
            ?? self::FAH_SUBCOMMAND_SCOPES[$subcommand]
            ?? null;
    }

    public static function isSensitiveSubcommand(string $subcommand): bool
    {
        return in_array($subcommand, self::EPHEMERAL_SENSITIVE_SUBCOMMANDS, true);
    }
}
