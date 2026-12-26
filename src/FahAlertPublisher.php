<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord;

use InvalidArgumentException;
use React\Promise\PromiseInterface;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * Publishes cooldown-deduplicated, privacy-sanitized, length-bounded Folding@home
 * thermal and work-unit stall alerts via MessagePublisherInterface.
 */
final class FahAlertPublisher
{
    public const float DEFAULT_COOLDOWN_SECONDS = 300.0;
    public const int MAX_CONTENT_LENGTH = DiscordLogSink::MAX_CONTENT_LENGTH;
    public const string TYPE_THERMAL = 'fah.alert.thermal';
    public const string TYPE_STALL = 'fah.alert.stall';
    private const int MAX_COOLDOWN_ENTRIES = 1024;

    /** @var callable(): float */
    private readonly mixed $clock;

    /** @var array<string, float> */
    private array $lastPublishedAt = [];

    /**
     * @param (callable(): float)|null $clock
     */
    public function __construct(
        private readonly MessagePublisherInterface $publisher,
        private readonly string $channelId,
        private readonly float $cooldownSeconds = self::DEFAULT_COOLDOWN_SECONDS,
        ?callable $clock = null,
    ) {
        if ($cooldownSeconds < 0.0) {
            throw new InvalidArgumentException('cooldownSeconds must be non-negative.');
        }

        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * Publish a single sanitized FAH alert if outside the per-key cooldown window.
     *
     * @param array<string, mixed> $alert
     * @return PromiseInterface<bool> True if published, false if skipped/deduplicated.
     */
    public function publishAlert(array $alert, ?float $nowSeconds = null): PromiseInterface
    {
        if ($this->channelId === '') {
            return resolve(false);
        }

        $sanitized = PrivacySanitizer::sanitizeArray($alert);
        $type = self::resolveString($sanitized, ['type', 'kind'], 'fah.alert');
        $peerId = self::resolveString($sanitized, ['peer_id', 'node_id'], 'local');
        $unitId = self::resolveString($sanitized, ['unit_id', 'wu_id'], '');

        $explicitKey = self::resolveString($sanitized, ['dedup_key', 'key'], '');
        $dedupKey = $explicitKey !== ''
            ? PrivacySanitizer::sanitizeString($explicitKey)
            : self::buildDedupKey($type, $peerId, $unitId !== '' ? $unitId : null);

        $now = $nowSeconds ?? ($this->clock)();
        if (
            $this->cooldownSeconds > 0.0
            && isset($this->lastPublishedAt[$dedupKey])
            && ($now - $this->lastPublishedAt[$dedupKey]) < $this->cooldownSeconds
        ) {
            return resolve(false);
        }

        $this->pruneCooldownMap($now);
        unset($this->lastPublishedAt[$dedupKey]);
        $this->lastPublishedAt[$dedupKey] = $now;

        $content = self::formatAlertMessage($sanitized, $type, $peerId, $unitId);

        return $this->publisher->publish($this->channelId, $content)->then(
            static fn (): bool => true,
        );
    }

    /**
     * Publish a batch of alerts, returning the number of alerts actually emitted after deduplication.
     *
     * @param list<array<string, mixed>> $alerts
     * @return PromiseInterface<int>
     */
    public function publishAlerts(array $alerts, ?float $nowSeconds = null): PromiseInterface
    {
        if ($alerts === []) {
            return resolve(0);
        }

        $promises = [];
        foreach ($alerts as $alert) {
            $promises[] = $this->publishAlert($alert, $nowSeconds);
        }

        return all($promises)->then(
            static fn (array $results): int => count(array_filter($results)),
        );
    }

    /**
     * Convenience helper for publishing a thermal threshold alert.
     *
     * @param array<string, mixed> $context
     * @return PromiseInterface<bool>
     */
    public function publishThermalAlert(
        float $thermalCelsius,
        float $thresholdCelsius,
        string $peerId = 'local',
        array $context = [],
        ?float $nowSeconds = null,
    ): PromiseInterface {
        $payload = array_merge($context, [
            'type' => self::TYPE_THERMAL,
            'severity' => is_string($context['severity'] ?? null) ? $context['severity'] : 'warning',
            'peer_id' => $peerId,
            'thermal_celsius' => $thermalCelsius,
            'threshold_celsius' => $thresholdCelsius,
        ]);

        return $this->publishAlert($payload, $nowSeconds);
    }

    /**
     * Convenience helper for publishing a work-unit stall alert.
     *
     * @param array<string, mixed> $context
     * @return PromiseInterface<bool>
     */
    public function publishStallAlert(
        string $unitId,
        float $stalledSeconds,
        string $peerId = 'local',
        array $context = [],
        ?float $nowSeconds = null,
    ): PromiseInterface {
        $payload = array_merge($context, [
            'type' => self::TYPE_STALL,
            'severity' => is_string($context['severity'] ?? null) ? $context['severity'] : 'warning',
            'peer_id' => $peerId,
            'unit_id' => $unitId,
            'stalled_seconds' => $stalledSeconds,
        ]);

        return $this->publishAlert($payload, $nowSeconds);
    }

    public function resetCooldown(?string $dedupKey = null): void
    {
        if ($dedupKey === null) {
            $this->lastPublishedAt = [];

            return;
        }

        unset($this->lastPublishedAt[$dedupKey]);
    }

    public function clearAlert(string $type, string $peerId = 'local', ?string $unitId = null): void
    {
        $sanitizedPeer = PrivacySanitizer::sanitizeString($peerId);
        $sanitizedUnit = $unitId !== null && $unitId !== '' ? PrivacySanitizer::sanitizeString($unitId) : null;
        unset($this->lastPublishedAt[self::buildDedupKey($type, $sanitizedPeer, $sanitizedUnit)]);
    }

    private static function buildDedupKey(string $type, string $peerId, ?string $unitId): string
    {
        return $type . ':' . $peerId . ($unitId !== null && $unitId !== '' ? ':' . $unitId : '');
    }

    /**
     * @param array<array-key, mixed> $sanitized
     */
    private static function formatAlertMessage(array $sanitized, string $type, string $peerId, string $unitId): string
    {
        $severity = strtoupper(self::resolveString($sanitized, ['severity'], 'warning'));
        $summary = self::resolveString($sanitized, ['message', 'summary'], '');

        if ($summary === '') {
            if (str_contains($type, 'thermal')) {
                $temp = isset($sanitized['thermal_celsius']) && is_numeric($sanitized['thermal_celsius'])
                    ? sprintf('%.1fC', (float) $sanitized['thermal_celsius'])
                    : 'unknown';
                if (isset($sanitized['threshold_celsius']) && is_numeric($sanitized['threshold_celsius'])) {
                    $summary = sprintf(
                        'GPU thermal alert on %s: %s (limit %.1fC)',
                        $peerId,
                        $temp,
                        (float) $sanitized['threshold_celsius'],
                    );
                } else {
                    $summary = sprintf('GPU thermal alert on %s: %s', $peerId, $temp);
                }
            } elseif (str_contains($type, 'stall')) {
                $stalled = $sanitized['stalled_seconds'] ?? $sanitized['stall_seconds'] ?? null;
                $duration = is_numeric($stalled) ? sprintf('%.0fs', (float) $stalled) : 'unknown';
                $summary = sprintf(
                    'Work unit stall on %s (%s): stalled for %s',
                    $peerId,
                    $unitId !== '' ? $unitId : 'unknown',
                    $duration,
                );
            } else {
                $summary = sprintf('Folding@home alert on %s', $peerId);
            }
        }

        $line = sprintf('[%s][%s] %s', $severity, $type, $summary);
        $encoded = json_encode($sanitized, JSON_UNESCAPED_SLASHES);
        if (is_string($encoded)) {
            $line .= ' ' . $encoded;
        }

        $line = PrivacySanitizer::sanitizeString($line);
        if (!mb_check_encoding($line, 'UTF-8')) {
            $line = mb_scrub($line, 'UTF-8');
        }
        if (strlen($line) > self::MAX_CONTENT_LENGTH) {
            $line = mb_strcut($line, 0, self::MAX_CONTENT_LENGTH - 3, 'UTF-8') . '...';
        }

        return $line;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $keys
     */
    private static function resolveString(array $data, array $keys, string $default): string
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && trim($data[$key]) !== '') {
                return $data[$key];
            }
        }

        return $default;
    }

    private function pruneCooldownMap(float $now): void
    {
        if (count($this->lastPublishedAt) < self::MAX_COOLDOWN_ENTRIES) {
            return;
        }

        foreach ($this->lastPublishedAt as $key => $timestamp) {
            if (($now - $timestamp) >= $this->cooldownSeconds) {
                unset($this->lastPublishedAt[$key]);
            }
        }

        while (count($this->lastPublishedAt) >= self::MAX_COOLDOWN_ENTRIES) {
            $oldestKey = array_key_first($this->lastPublishedAt);
            if ($oldestKey === null) {
                break;
            }
            unset($this->lastPublishedAt[$oldestKey]);
        }
    }
}
