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

        $discord->listenCommand(CommandCatalog::ROOT_COMMAND, function (Interaction $interaction): void {
            $userId = (string) ($interaction->member?->user?->id ?? $interaction->user?->id ?? '');
            $subcommand = (string) ($interaction->data->options->first()?->name ?? 'status');

            $this->router->dispatch($userId, $subcommand)->then(
                static function (array $response) use ($interaction): void {
                    $json = json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';
                    if (strlen($json) > 1900) {
                        $json = substr($json, 0, 1897) . '...';
                    }
                    $interaction->respondWithMessage("```json\n{$json}\n```", ephemeral: true);
                }
            );
        });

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
}
