<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use RuntimeException;
use Stringable;
use Throwable;
use Valgorithms\Rigmesh\Discord\Voice\MeshVoiceOffloadBridge;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

use function React\Promise\reject;
use function React\Promise\resolve;

final class MeshVoiceOffloadBridgeTest extends TestCase
{
    public function testSynthesizeTtsAndTranscodeHappyPaths(): void
    {
        $calls = [];
        $logger = $this->createSpyLogger();
        $pcmBytes = "\x00\x01\xfe\xff\x10\x20\x30\x40";
        $opusBytes = "\x4f\x70\x75\x73\x00\xff\xaa\x55";

        $bridge = new MeshVoiceOffloadBridge(
            transport: static function (string $op, array $params) use (&$calls, $opusBytes): PromiseInterface {
                $calls[] = ['op' => $op, 'params' => $params];

                return resolve([
                    'ok' => true,
                    'audio_bytes' => $opusBytes,
                    'format' => 'opus',
                    'sample_rate' => 48000,
                    'duration_ms' => 320.5,
                    'peer_id' => 'gpu-peer-1',
                    'provenance' => 'simulated',
                ]);
            },
            loop: new StreamSelectLoop(),
            logger: $logger,
            defaultTimeoutSeconds: 1.2,
            provenance: Provenance::Simulated,
        );

        $tts = $this->awaitResolved($bridge->synthesizeTts('Ready for kickoff.', [
            'format' => 'opus',
            'voice' => 'en_neutral',
            'sample_rate' => 48000,
            'speed' => 1.1,
            'bot_token' => 'secret-tts-token',
        ]));

        self::assertTrue($tts['ok']);
        self::assertFalse($tts['fallback']);
        self::assertSame('audio.tts_synthesize', $tts['op']);
        self::assertSame($opusBytes, $tts['audio_bytes']);
        self::assertSame(strlen($opusBytes), $tts['output_bytes']);
        self::assertSame('opus', $tts['format']);
        self::assertSame(48000, $tts['sample_rate']);
        self::assertSame(320.5, $tts['duration_ms']);
        self::assertSame('gpu-peer-1', $tts['peer_id']);
        self::assertSame('simulated', $tts['provenance']);
        self::assertSame(1.2, $tts['timeout_seconds']);
        self::assertArrayNotHasKey('bot_token', $calls[0]['params']);
        self::assertSame('audio.tts_synthesize', $calls[0]['op']);

        $transcoded = $this->awaitResolved($bridge->transcode($pcmBytes, 'opus', [
            'source_format' => 'pcm_s16le',
            'sample_rate' => 48000,
            'channels' => 2,
            'bitrate_kbps' => 96,
            'api_key' => 'secret-api-key',
        ]));

        self::assertTrue($transcoded['ok']);
        self::assertFalse($transcoded['fallback']);
        self::assertSame('audio.transcode', $transcoded['op']);
        self::assertSame($opusBytes, $transcoded['audio_bytes']);
        self::assertSame('opus', $transcoded['format']);
        self::assertSame('audio.transcode', $calls[1]['op']);
        self::assertSame($pcmBytes, $calls[1]['params']['input_bytes']);
        self::assertSame('opus', $calls[1]['params']['target_format']);
        self::assertArrayNotHasKey('api_key', $calls[1]['params']);

        // Ensure logs contain zero speech text, audio bytes, or secret tokens.
        $logDump = json_encode($logger->records, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('Ready for kickoff.', $logDump);
        self::assertStringNotContainsString('secret-tts-token', $logDump);
        self::assertStringNotContainsString('secret-api-key', $logDump);
        self::assertStringNotContainsString(base64_encode($opusBytes), $logDump);
    }

    public function testPayloadBoundsAndFormatAllowlistAreStrictlyEnforced(): void
    {
        $invoked = 0;
        $bridge = new MeshVoiceOffloadBridge(
            transport: static function () use (&$invoked): PromiseInterface {
                $invoked++;

                return resolve(['ok' => true, 'audio_bytes' => 'ok', 'format' => 'opus']);
            },
            loop: new StreamSelectLoop(),
        );

        $secretSpeech = 'TOP SECRET SPOKEN PHRASE ' . str_repeat('a', MeshVoiceOffloadBridge::MAX_TTS_TEXT_LENGTH);
        $invalidTtsCases = [
            ['', []],
            ['   ', []],
            [$secretSpeech, []],
            [str_repeat('é', 2049), []],
            ['hello', ['format' => 'mp3']],
            ['hello', ['format' => 'OPUS']],
            ['hello', ['format' => 123]],
            ['hello', ['voice' => 'bad voice!']],
            ['hello', ['sample_rate' => 4000]],
            ['hello', ['speed' => 3.5]],
            ['hello', ['timeout_seconds' => 0.0]],
            ['hello', ['timeout_seconds' => -1.0]],
            ['hello', ['timeout_seconds' => NAN]],
            ['hello', ['timeout_seconds' => '1.0']],
        ];

        foreach ($invalidTtsCases as [$text, $options]) {
            $err = $this->awaitRejected($bridge->synthesizeTts($text, $options));
            self::assertInstanceOf(InvalidArgumentException::class, $err);
            self::assertStringNotContainsString('TOP SECRET SPOKEN PHRASE', $err->getMessage());
        }

        $oversizedAudio = str_repeat('A', MeshVoiceOffloadBridge::MAX_AUDIO_INPUT_BYTES + 1);
        $invalidTranscodeCases = [
            ['', 'opus', []],
            [$oversizedAudio, 'opus', []],
            ['pcm!', 'mp3', []],
            ['pcm!', 'flac', []],
            ['pcm!', 'WAV', []],
            ['pcm!', '', []],
            ['pcm!', 'opus', ['source_format' => 'aac']],
            ['pcm!', 'opus', ['channels' => 6]],
            ['pcm!', 'opus', ['bitrate_kbps' => 1024]],
            ['pcm!', 'opus', ['sample_rate' => 96000]],
        ];

        foreach ($invalidTranscodeCases as [$bytes, $targetFormat, $options]) {
            $err = $this->awaitRejected($bridge->transcode($bytes, $targetFormat, $options));
            self::assertInstanceOf(InvalidArgumentException::class, $err);
        }

        self::assertSame(0, $invoked);
    }

    public function testTimeoutIsClampedToMaxOnePointFiveSecondsAndCancelsHungTransport(): void
    {
        $seenTimeouts = [];
        $loop = new StreamSelectLoop();
        $logger = $this->createSpyLogger();

        $clampBridge = new MeshVoiceOffloadBridge(
            transport: static function (string $op, array $params) use (&$seenTimeouts): PromiseInterface {
                $seenTimeouts[] = $params['timeout_seconds'];

                return resolve(['ok' => true, 'audio_bytes' => 'data', 'format' => 'opus']);
            },
            loop: $loop,
            defaultTimeoutSeconds: 10.0,
        );

        $r1 = $this->awaitResolved($clampBridge->synthesizeTts('Ping one'));
        self::assertSame(1.5, $r1['timeout_seconds']);
        $r2 = $this->awaitResolved($clampBridge->transcode('pcm', 'wav', ['timeout_seconds' => 99.0]));
        self::assertSame(1.5, $r2['timeout_seconds']);
        self::assertSame([1.5, 1.5], $seenTimeouts);

        // Verify live ReactPHP timer triggers structured mesh_timeout fallback and cancels pending transport.
        $cancelled = false;
        $hungBridge = new MeshVoiceOffloadBridge(
            transport: static function () use (&$cancelled): PromiseInterface {
                $deferred = new Deferred(static function () use (&$cancelled): void {
                    $cancelled = true;
                });

                return $deferred->promise();
            },
            loop: $loop,
            logger: $logger,
        );

        $outcome = null;
        $hungBridge->synthesizeTts('Private spoken message for timeout test', ['timeout_seconds' => 0.05])
            ->then(static function (array $res) use (&$outcome): void {
                $outcome = $res;
            });

        $loop->run();

        self::assertIsArray($outcome);
        self::assertFalse($outcome['ok']);
        self::assertTrue($outcome['fallback']);
        self::assertSame('mesh_timeout', $outcome['reason']);
        self::assertSame(0.05, $outcome['timeout_seconds']);
        self::assertTrue($cancelled);

        $logDump = json_encode($logger->records, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('Private spoken message', $logDump);
    }

    public function testStructuredLocalFallbackSignalingAndZeroLeakageOnFailures(): void
    {
        $loop = new StreamSelectLoop();
        $logger = $this->createSpyLogger();
        $secretPhrase = 'NEVER_LOG_THIS_SPOKEN_SECRET';
        $fakeIp = implode('.', ['198', '51', '100', '12']);

        // 1. Offline (null transport).
        $offlineBridge = new MeshVoiceOffloadBridge(transport: null, loop: $loop, logger: $logger);
        $offlineRes = $this->awaitResolved($offlineBridge->synthesizeTts($secretPhrase));
        self::assertSame('mesh_offline', $offlineRes['reason']);
        self::assertFalse($offlineRes['ok']);
        self::assertTrue($offlineRes['fallback']);

        // 2. Rejected transport errors mapped cleanly without echoing exception text or speech.
        $errorMap = [
            ['mesh_busy', new RuntimeException("Worker busy processing {$secretPhrase}")],
            ['mesh_offline', new RuntimeException("Peer unreachable at {$fakeIp}")],
            ['mesh_timeout', new RuntimeException("Request timed out for {$secretPhrase}")],
            ['mesh_error', new RuntimeException("Decoder panic {$secretPhrase} token=abc123")],
        ];

        foreach ($errorMap as [$expectedReason, $throwable]) {
            $bridge = new MeshVoiceOffloadBridge(
                transport: static fn (): PromiseInterface => reject($throwable),
                loop: $loop,
                logger: $logger,
            );
            $res = $this->awaitResolved($bridge->transcode('pcm', 'ogg'));
            self::assertFalse($res['ok']);
            self::assertTrue($res['fallback']);
            self::assertSame($expectedReason, $res['reason']);
        }

        // 3. Synchronous exception thrown by transport.
        $throwingBridge = new MeshVoiceOffloadBridge(
            transport: static function () use ($secretPhrase): never {
                throw new RuntimeException("queue_full while handling {$secretPhrase}");
            },
            loop: $loop,
            logger: $logger,
        );
        $thrownRes = $this->awaitResolved($throwingBridge->synthesizeTts($secretPhrase));
        self::assertSame('mesh_busy', $thrownRes['reason']);
        self::assertTrue($thrownRes['fallback']);

        // 4. Structured non-ok response, non-array response, invalid format, and oversized output.
        $responses = [
            ['mesh_busy', ['ok' => false, 'reason' => 'overloaded']],
            ['mesh_offline', ['ok' => false, 'reason' => 'disconnected']],
            ['mesh_timeout', ['ok' => false, 'reason' => 'timed_out']],
            ['mesh_error', 'not-an-array'],
            ['mesh_error', ['ok' => true, 'audio_bytes' => 'ok', 'format' => 'mp3']],
            ['mesh_error', ['ok' => true, 'audio_bytes' => '', 'format' => 'opus']],
            ['mesh_error', ['ok' => true, 'audio_bytes' => str_repeat('x', MeshVoiceOffloadBridge::MAX_AUDIO_OUTPUT_BYTES + 1), 'format' => 'opus']],
        ];

        foreach ($responses as [$expectedReason, $response]) {
            $bridge = new MeshVoiceOffloadBridge(
                transport: static fn (): mixed => $response,
                loop: $loop,
                logger: $logger,
            );
            $res = $this->awaitResolved($bridge->synthesizeTts($secretPhrase));
            self::assertFalse($res['ok']);
            self::assertTrue($res['fallback']);
            self::assertSame($expectedReason, $res['reason']);
        }

        // 5. Transcode output format mismatch yields mesh_error fallback.
        $mismatchBridge = new MeshVoiceOffloadBridge(
            transport: static fn (): array => ['ok' => true, 'audio_bytes' => 'wav-bytes', 'format' => 'wav'],
            loop: $loop,
            logger: $logger,
        );
        $mismatchRes = $this->awaitResolved($mismatchBridge->transcode('pcm', 'opus'));
        self::assertFalse($mismatchRes['ok']);
        self::assertTrue($mismatchRes['fallback']);
        self::assertSame('mesh_error', $mismatchRes['reason']);

        $logDump = json_encode($logger->records, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($secretPhrase, $logDump);
        self::assertStringNotContainsString($fakeIp, $logDump);
        self::assertStringNotContainsString('abc123', $logDump);
    }

    /**
     * @param PromiseInterface<array<string, mixed>> $promise
     * @return array<string, mixed>
     */
    private function awaitResolved(PromiseInterface $promise): array
    {
        $resolved = null;
        $rejected = null;
        $promise->then(
            static function (array $value) use (&$resolved): void {
                $resolved = $value;
            },
            static function (Throwable $e) use (&$rejected): void {
                $rejected = $e;
            },
        );
        self::assertNull($rejected, $rejected?->getMessage() ?? '');
        self::assertIsArray($resolved);

        return $resolved;
    }

    /**
     * @param PromiseInterface<array<string, mixed>> $promise
     */
    private function awaitRejected(PromiseInterface $promise): Throwable
    {
        $resolved = null;
        $rejected = null;
        $promise->then(
            static function (array $value) use (&$resolved): void {
                $resolved = $value;
            },
            static function (Throwable $e) use (&$rejected): void {
                $rejected = $e;
            },
        );
        self::assertNull($resolved, 'Expected rejected promise, got resolved array.');
        self::assertInstanceOf(Throwable::class, $rejected);

        return $rejected;
    }

    private function createSpyLogger(): AbstractLogger
    {
        return new class () extends AbstractLogger {
            /** @var list<array{level: string, message: string, context: array<mixed>}> */
            public array $records = [];

            /** @param array<mixed> $context */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => (string) $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };
    }
}
