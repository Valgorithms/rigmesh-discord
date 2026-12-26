<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord;

use Discord\Discord;
use Discord\Parts\Interactions\Interaction;
use Discord\WebSockets\Intents;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Live DiscordPHP bridge sharing the host ReactPHP EventLoop.
 * Not invoked during offline tests; requires an authorized local bot token at runtime.
 */
final class DiscordPhpAdapter implements MessagePublisherInterface
{
    private ?Discord $discord = null;

    public function __construct(
        private readonly DiscordConfig $config,
        private readonly CommandRouter $router,
        private readonly LoopInterface $loop,
    ) {
    }

    public function start(): Discord
    {
        $discord = new Discord([
            'token' => $this->config->botToken,
            'loop' => $this->loop,
            'intents' => Intents::getDefaultIntents(),
        ]);

        $handler = function (Interaction $interaction): void {
            $userId = (string) ($interaction->member?->user?->id ?? $interaction->user?->id ?? '');
            $extracted = self::extractSubcommandAndParams($interaction->data->options ?? []);
            $subcommand = $extracted['subcommand'];
            $params = $extracted['params'];

            $this->router->dispatch($userId, $subcommand, $params)->then(
                static function (array $response) use ($interaction): void {
                    $json = json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';
                    if (strlen($json) > 1900) {
                        $json = substr($json, 0, 1897) . '...';
                    }
                    $interaction->respondWithMessage("```json\n{$json}\n```", ephemeral: true);
                }
            );
        };

        $discord->listenCommand(CommandCatalog::ROOT_COMMAND, $handler);
        $discord->listenCommand(CommandCatalog::AVATAR_ROOT_COMMAND, $handler);
        $discord->listenCommand(CommandCatalog::FAH_ROOT_COMMAND, $handler);

        $this->discord = $discord;

        return $discord;
    }

    public function publish(string $channelId, string $content): PromiseInterface
    {
        if ($this->discord === null) {
            return resolve(null);
        }

        $channel = $this->discord->getChannel($channelId);
        if ($channel === null) {
            return resolve(null);
        }

        return $channel->sendMessage($content)->then(static fn (): null => null);
    }

    public function stop(): void
    {
        if ($this->discord !== null) {
            $this->discord->close(false);
            $this->discord = null;
        }
    }

    /**
     * Extract the active subcommand name and typed option params from either array-shaped
     * Discord API payloads or DiscordPHP Option object iterables.
     *
     * @param iterable<mixed> $options
     * @return array{subcommand: string, params: array<string, mixed>}
     */
    public static function extractSubcommandAndParams(iterable $options): array
    {
        $subcommand = 'status';
        $params = [];

        foreach ($options as $option) {
            $name = is_array($option)
                ? (string) ($option['name'] ?? '')
                : (is_object($option) ? (string) ($option->name ?? '') : '');
            if ($name === '') {
                continue;
            }
            $subcommand = $name;
            $nested = is_array($option)
                ? ($option['options'] ?? [])
                : (is_object($option) ? ($option->options ?? []) : []);

            if (is_iterable($nested)) {
                foreach ($nested as $child) {
                    $paramName = is_array($child)
                        ? (string) ($child['name'] ?? '')
                        : (is_object($child) ? (string) ($child->name ?? '') : '');
                    if ($paramName === '') {
                        continue;
                    }
                    $value = is_array($child)
                        ? ($child['value'] ?? null)
                        : (is_object($child) ? ($child->value ?? null) : null);
                    if ($value !== null) {
                        $params[$paramName] = $value;
                    }
                }
            }
            break;
        }

        return [
            'subcommand' => $subcommand,
            'params' => $params,
        ];
    }
}
