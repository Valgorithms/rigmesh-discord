<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord\Voice;

use Closure;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use Throwable;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Opt-in ReactPHP async audio/TTS/transcode offload bridge over injectable RM01/mesh transport.
 *
 * Enforces bounded payloads, strict target format allowlists, first-chunk timeouts clamped <= 1.5s,
 * zero logging of speech/text content or tokens, and structured local-fallback signaling so callers
 * degrade cleanly without jittering the DiscordPHP event loop.
 */
final class MeshVoiceOffloadBridge
{
    public const string OP_TTS_SYNTHESIZE = 'audio.tts_synthesize';
    public const string OP_TRANSCODE = 'audio.transcode';

    public const int MAX_TTS_TEXT_LENGTH = 2048;
    public const int MAX_TTS_TEXT_BYTES = 8192;
    public const int MAX_AUDIO_INPUT_BYTES = 4_194_304;
    public const int MAX_AUDIO_OUTPUT_BYTES = 8_388_608;
    public const float MAX_FIRST_CHUNK_TIMEOUT_SECONDS = 1.5;
    public const float DEFAULT_TIMEOUT_SECONDS = 1.5;

    /** @var list<string> */
    public const array ALLOWED_FORMATS = ['pcm_s16le', 'opus', 'ogg', 'wav'];

    public const string VOICE_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

    /** @var (Closure(string, array<string, mixed>): mixed)|null */
    private readonly ?Closure $transport;

    private readonly LoopInterface $loop;
    private readonly float $defaultTimeoutSeconds;

    /**
     * @param (callable(string, array<string, mixed>): mixed)|null $transport
     */
    public function __construct(
        ?callable $transport = null,
        ?LoopInterface $loop = null,
        private readonly ?LoggerInterface $logger = null,
        float $defaultTimeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private readonly Provenance $provenance = Provenance::Untested,
    ) {
        $this->transport = $transport !== null ? $transport(...) : null;
        $this->loop = $loop ?? Loop::get();
        $this->defaultTimeoutSeconds = self::clampTimeout($defaultTimeoutSeconds);
    }

    /**
     * Offload TTS synthesis over RM01/mesh with strict text caps and <= 1.5s first-chunk timeout.
     *
     * @param array<string, mixed> $options
     * @return PromiseInterface<array<string, mixed>>
     */
    public function synthesizeTts(string $text, array $options = []): PromiseInterface
    {
        try {
            $textChars = self::validateTtsText($text);
            $effectiveTimeout = $this->resolveTimeout($options);
            $format = self::validateOptionalFormat($options['format'] ?? null, 'opus');
            $safeOptions = self::filterTtsOptions($options);
        } catch (InvalidArgumentException $e) {
            return reject($e);
        }

        $payload = array_merge($safeOptions, [
            'text' => $text,
            'format' => $format,
            'timeout_seconds' => $effectiveTimeout,
        ]);

        return $this->dispatchOffload(
            op: self::OP_TTS_SYNTHESIZE,
            payload: $payload,
            expectedFormat: $format,
            timeoutSeconds: $effectiveTimeout,
            logMeta: [
                'text_chars' => $textChars,
                'format' => $format,
            ],
        );
    }

    /**
     * Offload audio transcoding over RM01/mesh with strict byte caps, format allowlist, and <= 1.5s timeout.
     *
     * @param array<string, mixed> $options
     * @return PromiseInterface<array<string, mixed>>
     */
    public function transcode(string $inputBytes, string $targetFormat, array $options = []): PromiseInterface
    {
        try {
            $byteLength = strlen($inputBytes);
            if ($byteLength === 0) {
                throw new InvalidArgumentException('Audio input must be non-empty.');
            }
            if ($byteLength > self::MAX_AUDIO_INPUT_BYTES) {
                throw new InvalidArgumentException('Audio input exceeds maximum size of 4194304 bytes.');
            }
            self::validateFormat($targetFormat, 'targetFormat');
            $effectiveTimeout = $this->resolveTimeout($options);
            $safeOptions = self::filterTranscodeOptions($options);
        } catch (InvalidArgumentException $e) {
            return reject($e);
        }

        $payload = array_merge($safeOptions, [
            'input_bytes' => $inputBytes,
            'target_format' => $targetFormat,
            'timeout_seconds' => $effectiveTimeout,
        ]);

        return $this->dispatchOffload(
            op: self::OP_TRANSCODE,
            payload: $payload,
            expectedFormat: $targetFormat,
            timeoutSeconds: $effectiveTimeout,
            logMeta: [
                'input_bytes' => $byteLength,
                'target_format' => $targetFormat,
            ],
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, scalar> $logMeta
     * @return PromiseInterface<array<string, mixed>>
     */
    private function dispatchOffload(
        string $op,
        array $payload,
        string $expectedFormat,
        float $timeoutSeconds,
        array $logMeta,
    ): PromiseInterface {
        if ($this->transport === null) {
            $this->logFallback($op, 'mesh_offline', $timeoutSeconds, $logMeta);

            return resolve($this->fallbackResult($op, 'mesh_offline', $timeoutSeconds));
        }

        /** @var Deferred<array<string, mixed>> $deferred */
        $deferred = new Deferred();
        $settled = false;
        /** @var TimerInterface|null $timer */
        $timer = null;
        /** @var PromiseInterface<mixed>|null $transportPromise */
        $transportPromise = null;

        $settle = function (array $outcome) use (&$settled, &$timer, $deferred): void {
            if ($settled) {
                return;
            }
            $settled = true;
            if ($timer !== null) {
                $this->loop->cancelTimer($timer);
                $timer = null;
            }
            $deferred->resolve($outcome);
        };

        try {
            $raw = ($this->transport)($op, $payload);
        } catch (Throwable $e) {
            $reason = self::classifyThrowable($e);
            $this->logFallback($op, $reason, $timeoutSeconds, $logMeta, $e::class);

            return resolve($this->fallbackResult($op, $reason, $timeoutSeconds));
        }

        if (!$raw instanceof PromiseInterface) {
            $outcome = $this->normalizeResponse($op, $raw, $expectedFormat, $timeoutSeconds, $logMeta);
            $settle($outcome);

            return $deferred->promise();
        }

        $transportPromise = $raw;
        $transportPromise->then(
            function (mixed $value) use ($settle, $op, $expectedFormat, $timeoutSeconds, $logMeta): void {
                $outcome = $this->normalizeResponse($op, $value, $expectedFormat, $timeoutSeconds, $logMeta);
                $settle($outcome);
            },
            function (Throwable $e) use ($settle, $op, $timeoutSeconds, $logMeta): void {
                $reason = self::classifyThrowable($e);
                $this->logFallback($op, $reason, $timeoutSeconds, $logMeta, $e::class);
                $settle($this->fallbackResult($op, $reason, $timeoutSeconds));
            },
        );

        if (!$settled) {
            $timer = $this->loop->addTimer(
                $timeoutSeconds,
                function () use (&$settled, &$transportPromise, $settle, $op, $timeoutSeconds, $logMeta): void {
                    if ($settled) {
                        return;
                    }
                    if ($transportPromise !== null && method_exists($transportPromise, 'cancel')) {
                        $transportPromise->cancel();
                    }
                    $this->logFallback($op, 'mesh_timeout', $timeoutSeconds, $logMeta);
                    $settle($this->fallbackResult($op, 'mesh_timeout', $timeoutSeconds));
                },
            );
        }

        return $deferred->promise();
    }

    /**
     * @param array<string, scalar> $logMeta
     * @return array<string, mixed>
     */
    private function normalizeResponse(
        string $op,
        mixed $response,
        string $expectedFormat,
        float $timeoutSeconds,
        array $logMeta,
    ): array {
        if (!is_array($response)) {
            $this->logFallback($op, 'mesh_error', $timeoutSeconds, $logMeta);

            return $this->fallbackResult($op, 'mesh_error', $timeoutSeconds);
        }

        if (($response['ok'] ?? false) !== true) {
            $reason = self::normalizeReason($response['reason'] ?? null);
            $this->logFallback($op, $reason, $timeoutSeconds, $logMeta);

            return $this->fallbackResult($op, $reason, $timeoutSeconds);
        }

        $audioBytes = $response['audio_bytes'] ?? null;
        if (!is_string($audioBytes) || $audioBytes === '' || strlen($audioBytes) > self::MAX_AUDIO_OUTPUT_BYTES) {
            $this->logFallback($op, 'mesh_error', $timeoutSeconds, $logMeta);

            return $this->fallbackResult($op, 'mesh_error', $timeoutSeconds);
        }

        $format = $response['format'] ?? $expectedFormat;
        if (
            !is_string($format)
            || !in_array($format, self::ALLOWED_FORMATS, true)
            || ($op === self::OP_TRANSCODE && $format !== $expectedFormat)
        ) {
            $this->logFallback($op, 'mesh_error', $timeoutSeconds, $logMeta);

            return $this->fallbackResult($op, 'mesh_error', $timeoutSeconds);
        }

        $out = [
            'ok' => true,
            'fallback' => false,
            'op' => $op,
            'audio_bytes' => $audioBytes,
            'output_bytes' => strlen($audioBytes),
            'format' => $format,
            'timeout_seconds' => $timeoutSeconds,
            'provenance' => self::resolveProvenance($response['provenance'] ?? null, $this->provenance),
        ];

        if (isset($response['sample_rate']) && is_int($response['sample_rate']) && $response['sample_rate'] >= 8000 && $response['sample_rate'] <= 192000) {
            $out['sample_rate'] = $response['sample_rate'];
        }
        if (isset($response['duration_ms']) && (is_int($response['duration_ms']) || is_float($response['duration_ms'])) && is_finite((float) $response['duration_ms']) && $response['duration_ms'] >= 0) {
            $out['duration_ms'] = round((float) $response['duration_ms'], 3);
        }
        if (isset($response['peer_id']) && is_string($response['peer_id']) && preg_match(self::VOICE_PATTERN, $response['peer_id']) === 1 && filter_var($response['peer_id'], FILTER_VALIDATE_IP) === false) {
            $out['peer_id'] = $response['peer_id'];
        }

        $this->logger?->info('Mesh voice offload completed', array_merge($logMeta, [
            'op' => $op,
            'output_bytes' => $out['output_bytes'],
            'format' => $format,
            'timeout_seconds' => $timeoutSeconds,
            'provenance' => $out['provenance'],
        ]));

        return $out;
    }

    /**
     * @return array{ok: false, fallback: true, reason: string, op: string, timeout_seconds: float, provenance: string}
     */
    private function fallbackResult(string $op, string $reason, float $timeoutSeconds): array
    {
        return [
            'ok' => false,
            'fallback' => true,
            'reason' => $reason,
            'op' => $op,
            'timeout_seconds' => $timeoutSeconds,
            'provenance' => $this->provenance->value,
        ];
    }

    /**
     * Logs strictly bounded operational metadata — never speech text, audio bytes, tokens, or raw exception messages.
     *
     * @param array<string, scalar> $logMeta
     */
    private function logFallback(
        string $op,
        string $reason,
        float $timeoutSeconds,
        array $logMeta,
        ?string $errorClass = null,
    ): void {
        if ($this->logger === null) {
            return;
        }

        $context = array_merge($logMeta, [
            'op' => $op,
            'fallback' => true,
            'reason' => $reason,
            'timeout_seconds' => $timeoutSeconds,
            'provenance' => $this->provenance->value,
        ]);
        if ($errorClass !== null) {
            $context['error_class'] = PrivacySanitizer::sanitizeString($errorClass);
        }

        $this->logger->warning('Mesh voice offload fell back to local audio', $context);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveTimeout(array $options): float
    {
        if (!array_key_exists('timeout_seconds', $options) || $options['timeout_seconds'] === null) {
            return $this->defaultTimeoutSeconds;
        }

        $raw = $options['timeout_seconds'];
        if (!is_int($raw) && !is_float($raw)) {
            throw new InvalidArgumentException('timeout_seconds must be a positive finite number.');
        }

        return self::clampTimeout((float) $raw);
    }

    private static function clampTimeout(float $timeoutSeconds): float
    {
        if (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0) {
            throw new InvalidArgumentException('timeout_seconds must be a positive finite number.');
        }

        return min($timeoutSeconds, self::MAX_FIRST_CHUNK_TIMEOUT_SECONDS);
    }

    private static function validateTtsText(string $text): int
    {
        if (trim($text) === '') {
            throw new InvalidArgumentException('TTS text must be non-empty.');
        }

        $charLength = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($charLength > self::MAX_TTS_TEXT_LENGTH || strlen($text) > self::MAX_TTS_TEXT_BYTES) {
            throw new InvalidArgumentException('TTS text exceeds maximum length of 2048 characters.');
        }

        return $charLength;
    }

    private static function validateFormat(string $format, string $label): void
    {
        if (!in_array($format, self::ALLOWED_FORMATS, true)) {
            throw new InvalidArgumentException("Unsupported {$label}: must be one of pcm_s16le, opus, ogg, wav.");
        }
    }

    private static function validateOptionalFormat(mixed $format, string $default): string
    {
        if ($format === null) {
            return $default;
        }
        if (!is_string($format)) {
            throw new InvalidArgumentException('Unsupported format: must be one of pcm_s16le, opus, ogg, wav.');
        }
        self::validateFormat($format, 'format');

        return $format;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function filterTtsOptions(array $options): array
    {
        $filtered = [];

        if (isset($options['voice'])) {
            if (
                !is_string($options['voice'])
                || preg_match(self::VOICE_PATTERN, $options['voice']) !== 1
                || filter_var($options['voice'], FILTER_VALIDATE_IP) !== false
            ) {
                throw new InvalidArgumentException('Invalid voice identifier.');
            }
            $filtered['voice'] = $options['voice'];
        }

        if (isset($options['sample_rate'])) {
            if (!is_int($options['sample_rate']) || $options['sample_rate'] < 8000 || $options['sample_rate'] > 48000) {
                throw new InvalidArgumentException('sample_rate must be an integer between 8000 and 48000.');
            }
            $filtered['sample_rate'] = $options['sample_rate'];
        }

        if (isset($options['speed'])) {
            if ((!is_int($options['speed']) && !is_float($options['speed'])) || !is_finite((float) $options['speed']) || $options['speed'] < 0.5 || $options['speed'] > 2.0) {
                throw new InvalidArgumentException('speed must be a finite number between 0.5 and 2.0.');
            }
            $filtered['speed'] = (float) $options['speed'];
        }

        return $filtered;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function filterTranscodeOptions(array $options): array
    {
        $filtered = [];

        if (isset($options['source_format'])) {
            if (!is_string($options['source_format'])) {
                throw new InvalidArgumentException('Unsupported source_format: must be one of pcm_s16le, opus, ogg, wav.');
            }
            self::validateFormat($options['source_format'], 'source_format');
            $filtered['source_format'] = $options['source_format'];
        }

        if (isset($options['sample_rate'])) {
            if (!is_int($options['sample_rate']) || $options['sample_rate'] < 8000 || $options['sample_rate'] > 48000) {
                throw new InvalidArgumentException('sample_rate must be an integer between 8000 and 48000.');
            }
            $filtered['sample_rate'] = $options['sample_rate'];
        }

        if (isset($options['channels'])) {
            if (!is_int($options['channels']) || ($options['channels'] !== 1 && $options['channels'] !== 2)) {
                throw new InvalidArgumentException('channels must be 1 or 2.');
            }
            $filtered['channels'] = $options['channels'];
        }

        if (isset($options['bitrate_kbps'])) {
            if (!is_int($options['bitrate_kbps']) || $options['bitrate_kbps'] < 16 || $options['bitrate_kbps'] > 512) {
                throw new InvalidArgumentException('bitrate_kbps must be an integer between 16 and 512.');
            }
            $filtered['bitrate_kbps'] = $options['bitrate_kbps'];
        }

        return $filtered;
    }

    private static function classifyThrowable(Throwable $e): string
    {
        $msg = strtolower($e->getMessage());
        $cls = strtolower($e::class);

        if (str_contains($cls, 'timeout') || str_contains($msg, 'timeout') || str_contains($msg, 'timed out')) {
            return 'mesh_timeout';
        }
        if (
            str_contains($msg, 'busy')
            || str_contains($msg, 'overload')
            || str_contains($msg, 'queue_full')
            || str_contains($msg, 'backpressure')
            || str_contains($msg, 'rate_limit')
        ) {
            return 'mesh_busy';
        }
        if (
            str_contains($msg, 'offline')
            || str_contains($msg, 'disconnect')
            || str_contains($msg, 'unreachable')
            || str_contains($msg, 'connection refused')
            || str_contains($msg, 'no peer')
            || str_contains($msg, 'closed')
        ) {
            return 'mesh_offline';
        }

        return 'mesh_error';
    }

    private static function normalizeReason(mixed $reason): string
    {
        if (!is_string($reason)) {
            return 'mesh_error';
        }

        return match (strtolower(trim($reason))) {
            'mesh_offline', 'offline', 'disconnected' => 'mesh_offline',
            'mesh_timeout', 'timeout', 'timed_out' => 'mesh_timeout',
            'mesh_busy', 'busy', 'overloaded', 'queue_full' => 'mesh_busy',
            default => 'mesh_error',
        };
    }

    private static function resolveProvenance(mixed $candidate, Provenance $fallback): string
    {
        if (is_string($candidate)) {
            $parsed = Provenance::tryFrom($candidate);
            if ($parsed !== null) {
                return $parsed->value;
            }
        }

        return $fallback->value;
    }
}
