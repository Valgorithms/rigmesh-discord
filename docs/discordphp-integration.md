# DiscordPHP Integration Guide (Zero Core Changes)

`valgorithms/rigmesh-discord` integrates Rigmesh's encrypted mesh capabilities with `team-reflex/discord-php` strictly through opt-in companion adapters. **Zero modifications are required in `team-reflex/discord-php` core**, keeping `php: ^8.1.2` consumers completely unaffected while PHP `^8.6` bots can opt into each adapter independently.

## Why `team-reflex/discord-php` Stays Untouched

- Existing `team-reflex/discord-php` bots declare `"php": "^8.1.2"` and must not inherit a `^8.6` requirement, Rigmesh crypto/framing dependencies, or extra background daemons.
- DiscordPHP already exposes the two extension points needed for cache and transport integration (`cache` accepting `Discord\Helpers\CacheConfig` and `socket_options` forwarded to ReactPHP socket connectors).
- Sharding coordination and voice/TTS offload sit cleanly alongside the bot's existing `React\EventLoop\LoopInterface` and degrade deterministically when the mesh is offline.

## 1. Shared RAM Cache (`valgorithms/rigmesh-ram`)

DiscordPHP's `cache` option accepts a `Discord\Helpers\CacheConfig` wrapping any `React\Cache\CacheInterface` or `Psr\SimpleCache\CacheInterface`. Bots running PHP `^8.6` can opt into `valgorithms/rigmesh-ram` adapters (`RigmeshRamCache` or `RigmeshPsr16Cache`) without changing DiscordPHP:

```php
<?php

use Discord\Discord;
use Discord\Helpers\CacheConfig;
// Import RigmeshRamCache (React\Cache) or RigmeshPsr16Cache (PSR-16) from valgorithms/rigmesh-ram:
$cache = new RigmeshRamCache(/* rigmesh-ram pool/transport configuration */);

$discord = new Discord([
    'token' => $botToken,
    'cache' => new CacheConfig(
        interface: $cache,
        compress: false,
        sweep: false,
        separator: ':',
        ttl: null,
    ),
]);
```

> **Note:** Keep DiscordPHP's OAuth2 `tokenStore` separate from any evictable repository cache; DiscordPHP explicitly separates `tokenStore` so cache eviction cannot sign users out.

## 2. Multi-Host Sharding (`RigmeshShardCoordinator`)

[`RigmeshShardCoordinator`](../src/Sharding/RigmeshShardCoordinator.php) coordinates DiscordPHP shards across hosts via injectable RM01/mesh transport (or offline in-memory state) with **no Redis port exposed**.

- Validates `shard_id` (`0 <= shard_id < shard_count`), `shard_count >= 1`, `peer_id` (`^[A-Za-z0-9._-]{1,64}$`, traversal and raw IPs rejected), `guild_count >= 0`, and `latency_ms >= 0|null`.
- Sanitizes metadata, reasons, and errors through `PrivacySanitizer` so tokens, secrets, hostnames, MACs, and raw IPs are never stored or emitted.
- Detects stale shards with an injectable clock (`callable(): int`).
- Reports aggregate guild/shard/latency stats labeled with honest `provenance` (`measured`, `simulated`, or `untested`).
- Produces deterministic, ordered shard-by-shard rolling-restart plans (`max_concurrent` clamped below shard count when multiple shards are targeted so all shards are never stopped at once).
- Dispatches four RM01 mesh ops via `handleMeshOp()` and `sendMeshOp()`:
  - `discord.shard.register`
  - `discord.shard.heartbeat`
  - `discord.shard.status`
  - `discord.shard.restart_plan`

```php
<?php

use Valgorithms\Rigmesh\Discord\Sharding\RigmeshShardCoordinator;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

$coordinator = new RigmeshShardCoordinator(
    transport: static fn (string $op, array $params) => $meshClient->request($op, $params),
    provenance: Provenance::Measured,
);

$coordinator->registerShard(shardId: 0, shardCount: 2, peerId: 'node-alpha', guildCount: 120, latencyMs: 42.5);
$coordinator->registerShard(shardId: 1, shardCount: 2, peerId: 'node-beta', guildCount: 95, latencyMs: 51.0);

$stats = $coordinator->aggregateStats(maxAgeSeconds: 90);
$plan = $coordinator->requestRollingRestart([
    'max_concurrent' => 1,
    'step_delay_seconds' => 15,
    'drain_timeout_seconds' => 30,
]);
```

## 3. Non-Blocking Voice / TTS Offload (`MeshVoiceOffloadBridge`)

[`MeshVoiceOffloadBridge`](../src/Voice/MeshVoiceOffloadBridge.php) offloads TTS synthesis (`audio.tts_synthesize`) and audio transcoding (`audio.transcode`) asynchronously via ReactPHP promises without blocking or jittering the DiscordPHP event loop.

- **Bounded payloads:** TTS text capped at `2048` characters (`8192` UTF-8 bytes), audio input capped at `4 MiB` (`4_194_304` bytes), audio output capped at `8 MiB`, target format allowlisted to `pcm_s16le`, `opus`, `ogg`, or `wav`.
- **Bounded latency:** First-chunk timeout is strictly clamped to `<= 1.5` seconds (`min($timeout, 1.5)`). Pending transports are cancelled on timeout.
- **Zero sensitive logging:** Speech text, raw audio bytes, tokens, and raw exception messages are never logged. Only bounded operational metadata (`op`, `text_chars` / `input_bytes`, `output_bytes`, `format`, `reason`, `timeout_seconds`, `provenance`) is passed to the optional PSR-3 logger.
- **Structured local fallback:** Unconfigured, offline, timed-out, busy, or errored offload calls resolve cleanly to:

```php
[
    'ok' => false,
    'fallback' => true,
    'reason' => 'mesh_offline', // or 'mesh_timeout' | 'mesh_busy' | 'mesh_error'
    'op' => 'audio.tts_synthesize',
    'timeout_seconds' => 1.5,
    'provenance' => 'untested',
]
```

```php
<?php

use React\EventLoop\Loop;
use Valgorithms\Rigmesh\Discord\Voice\MeshVoiceOffloadBridge;

$voiceBridge = new MeshVoiceOffloadBridge(
    transport: static fn (string $op, array $params) => $meshClient->request($op, $params),
    loop: Loop::get(),
    logger: $logger,
    defaultTimeoutSeconds: 1.5,
);

$voiceBridge->synthesizeTts('Welcome to the match.', ['format' => 'opus'])->then(
    static function (array $result) use ($localAudioPlayer): void {
        if (($result['ok'] ?? false) === true) {
            $localAudioPlayer->playBytes($result['audio_bytes'], $result['format']);
            return;
        }

        // Explicit fallback: play locally when mesh is offline, busy, timed out, or errored.
        $localAudioPlayer->playLocalFallback($result['reason']);
    },
);
```

## 4. Authenticated Loopback Tunneling (`socket_options` + Rigmesh R6 AEAD)

DiscordPHP passes its `socket_options` configuration directly to ReactPHP's `SocketConnector` / `React\Socket\Connector`. Bots that route auxiliary traffic or outbound connections across a Rigmesh peer can point `socket_options` at a local loopback endpoint terminated by a Rigmesh R6 AEAD tunnel (mutually authenticated Ed25519 + X25519 handshake with XChaCha20-Poly1305 AEAD and replay protection):

```php
<?php

use Discord\Discord;

$discord = new Discord([
    'token' => $botToken,
    'socket_options' => [
        // Local loopback DNS/connector settings terminated by Rigmesh's R6 AEAD tunnel.
        'dns' => '127.0.0.1',
        'timeout' => 5.0,
    ],
]);
```

This keeps all cross-host traffic mutually authenticated and encrypted end-to-end while exposing only loopback addresses inside the host process.

## Provenance and Testing Status

- Offline PHPUnit tests for `RigmeshShardCoordinator` and `MeshVoiceOffloadBridge` exercise validation, stale-shard detection, rolling restarts, timeout clamping, fallback signaling, and privacy sanitization using injected clocks, loggers, and stub transports (`simulated` / `untested` provenance).
- Live multi-host LAN/WAN shard failover and end-to-end Discord voice playback over Rigmesh R6 AEAD tunnels remain `untested` until measured on real hosts.
- All adapters avoid `pcntl`, POSIX-only signals, and `wmic` so they run identically on Linux and Windows PHP `^8.6`.
