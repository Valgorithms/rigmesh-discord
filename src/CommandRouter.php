<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord;

use React\Promise\PromiseInterface;
use Valgorithms\Rigmesh\Protocol\Dto\ControlAction;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

use function React\Promise\resolve;

/**
 * Authorizes incoming Discord management subcommands and dispatches them as typed ControlActions.
 */
final class CommandRouter
{
    /** @var array<string, callable(ControlAction): PromiseInterface<array<string, mixed>>> */
    private array $handlers = [];

    public function __construct(
        private readonly AuthorizationGate $gate,
    ) {
    }

    /**
     * @param callable(ControlAction): PromiseInterface<array<string, mixed>> $handler
     */
    public function registerHandler(string $actionName, callable $handler): void
    {
        $this->handlers[$actionName] = $handler;
    }

    /**
     * @param array<string, mixed> $params
     * @return PromiseInterface<array<string, mixed>>
     */
    public function dispatch(string $userId, string $subcommand, array $params = [], ?string $requestId = null): PromiseInterface
    {
        $scope = CommandCatalog::scopeForSubcommand($subcommand);
        if ($scope === null) {
            return resolve([
                'ok' => false,
                'error' => "Unknown command: {$subcommand}",
            ]);
        }

        if (!$this->gate->allows($userId, $scope)) {
            return resolve([
                'ok' => false,
                'error' => "Unauthorized for scope '{$scope->value}'.",
            ]);
        }

        $actionName = 'node.' . $subcommand;
        if (!isset($this->handlers[$actionName])) {
            return resolve([
                'ok' => false,
                'error' => "No handler registered for '{$actionName}'.",
            ]);
        }

        $action = new ControlAction(
            requestId: $requestId ?? bin2hex(random_bytes(8)),
            action: $actionName,
            requiredScope: $scope,
            params: $params,
        );

        try {
            return ($this->handlers[$actionName])($action)->then(
                static fn (array $result): array => [
                    'ok' => true,
                    'action' => $actionName,
                    'data' => PrivacySanitizer::sanitizeArray($result),
                ],
                static fn (\Throwable $e): array => [
                    'ok' => false,
                    'action' => $actionName,
                    'error' => PrivacySanitizer::sanitizeString($e->getMessage()),
                ]
            );
        } catch (\Throwable $e) {
            return resolve([
                'ok' => false,
                'action' => $actionName,
                'error' => PrivacySanitizer::sanitizeString($e->getMessage()),
            ]);
        }
    }
}
