<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord;

final readonly class DiscordConfig
{
    /**
     * @param list<string> $ownerUserIds
     */
    public function __construct(
        public string $botToken,
        public string $applicationId,
        public array $ownerUserIds = [],
        public ?string $logChannelId = null,
        public ?string $guildId = null,
    ) {
    }

    /**
     * Load explicitly from an injected environment array (never reads .env implicitly during tests).
     *
     * @param array<string, mixed> $env
     */
    public static function fromEnv(array $env): self
    {
        $ownersRaw = trim((string) ($env['RIGMESH_DISCORD_OWNER_IDS'] ?? ''));
        $owners = $ownersRaw === ''
            ? []
            : array_values(array_filter(array_map('trim', explode(',', $ownersRaw)), static fn (string $v): bool => $v !== ''));

        $logChannel = trim((string) ($env['RIGMESH_DISCORD_LOG_CHANNEL_ID'] ?? ''));
        $guild = trim((string) ($env['RIGMESH_DISCORD_GUILD_ID'] ?? ''));

        return new self(
            botToken: trim((string) ($env['RIGMESH_DISCORD_TOKEN'] ?? '')),
            applicationId: trim((string) ($env['RIGMESH_DISCORD_APP_ID'] ?? '')),
            ownerUserIds: $owners,
            logChannelId: $logChannel !== '' ? $logChannel : null,
            guildId: $guild !== '' ? $guild : null,
        );
    }
}
