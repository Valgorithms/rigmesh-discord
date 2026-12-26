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
    public const string REGION_ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';
    public const string PEER_ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';
    public const string SAVESTREAM_MARKER_FILE = 'save_complete.txt';
    public const string SAVESTREAM_SAFETY_NOTE = 'savestream sync requires save_complete.txt completion marker before push or pull.';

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
     * Opt-in registration helper for game-mesh (BSM) operator commands.
     * Any omitted/null handler leaves its subcommand disabled.
     *
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $statusHandler
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $wakeHandler
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $placementHandler
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $storageSyncHandler
     */
    public function registerBsmBridge(
        ?callable $statusHandler = null,
        ?callable $wakeHandler = null,
        ?callable $placementHandler = null,
        ?callable $storageSyncHandler = null,
    ): void {
        if ($statusHandler !== null) {
            $this->registerHandler('node.bsm-status', $statusHandler);
        }
        if ($wakeHandler !== null) {
            $this->registerHandler('node.bsm-wake', $wakeHandler);
        }
        if ($placementHandler !== null) {
            $this->registerHandler('node.bsm-placement', $placementHandler);
        }
        if ($storageSyncHandler !== null) {
            $this->registerHandler('node.storage-sync', $storageSyncHandler);
        }
    }

    /**
     * Opt-in registration helper for Stream Avatar operator commands.
     * Any omitted/null handler leaves its subcommand disabled.
     *
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $statusHandler
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $diagnoseHandler
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $chipHandler
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $moveHandler
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $presetHandler
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $stopHandler
     */
    public function registerAvatarBridge(
        ?callable $statusHandler = null,
        ?callable $diagnoseHandler = null,
        ?callable $chipHandler = null,
        ?callable $moveHandler = null,
        ?callable $presetHandler = null,
        ?callable $stopHandler = null,
    ): void {
        if ($statusHandler !== null) {
            $this->registerHandler('node.avatar-status', $statusHandler);
        }
        if ($diagnoseHandler !== null) {
            $this->registerHandler('node.avatar-diagnose', $diagnoseHandler);
        }
        if ($chipHandler !== null) {
            $this->registerHandler('node.avatar-chip', $chipHandler);
        }
        if ($moveHandler !== null) {
            $this->registerHandler('node.avatar-move', $moveHandler);
        }
        if ($presetHandler !== null) {
            $this->registerHandler('node.avatar-preset', $presetHandler);
        }
        if ($stopHandler !== null) {
            $this->registerHandler('node.avatar-stop', $stopHandler);
        }
    }

    /**
     * Opt-in registration helper for Folding@home fleet operator commands.
     * Any omitted/null handler leaves its subcommand disabled.
     *
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $statusHandler
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $pauseHandler
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $resumeHandler
     * @param (callable(ControlAction): PromiseInterface<array<string, mixed>>)|null $alertsHandler
     */
    public function registerFahBridge(
        ?callable $statusHandler = null,
        ?callable $pauseHandler = null,
        ?callable $resumeHandler = null,
        ?callable $alertsHandler = null,
    ): void {
        if ($statusHandler !== null) {
            $this->registerHandler('node.fah-status', $statusHandler);
        }
        if ($pauseHandler !== null) {
            $this->registerHandler('node.fah-pause', $pauseHandler);
        }
        if ($resumeHandler !== null) {
            $this->registerHandler('node.fah-resume', $resumeHandler);
        }
        if ($alertsHandler !== null) {
            $this->registerHandler('node.fah-alerts', $alertsHandler);
        }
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

        $isBsmCommand = array_key_exists($subcommand, CommandCatalog::BSM_SUBCOMMAND_SCOPES);
        $isAvatarCommand = array_key_exists($subcommand, CommandCatalog::AVATAR_SUBCOMMAND_SCOPES);
        $isFahCommand = array_key_exists($subcommand, CommandCatalog::FAH_SUBCOMMAND_SCOPES);
        $effectiveParams = $params;
        if ($isBsmCommand) {
            $validation = self::validateBsmParams($subcommand, $params);
            if ($validation['error'] !== null) {
                return resolve([
                    'ok' => false,
                    'action' => $actionName,
                    'error' => $validation['error'],
                ]);
            }
            $effectiveParams = $validation['params'];
        } elseif ($isAvatarCommand) {
            $validation = self::validateAvatarParams($subcommand, $params);
            if ($validation['error'] !== null) {
                return resolve([
                    'ok' => false,
                    'action' => $actionName,
                    'error' => $validation['error'],
                ]);
            }
            $effectiveParams = $validation['params'];
        } elseif ($isFahCommand) {
            $validation = self::validateFahParams($subcommand, $params);
            if ($validation['error'] !== null) {
                return resolve([
                    'ok' => false,
                    'action' => $actionName,
                    'error' => $validation['error'],
                ]);
            }
            $effectiveParams = $validation['params'];
        }

        $action = new ControlAction(
            requestId: $requestId ?? bin2hex(random_bytes(8)),
            action: $actionName,
            requiredScope: $scope,
            params: $effectiveParams,
        );

        try {
            return ($this->handlers[$actionName])($action)->then(
                static fn (array $result): array => [
                    'ok' => true,
                    'action' => $actionName,
                    'data' => $isBsmCommand
                        ? self::formatBsmResult($subcommand, $effectiveParams, $result)
                        : PrivacySanitizer::sanitizeArray($result),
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

    /**
     * Strictly validate and normalize params for opt-in Stream Avatar operator subcommands.
     *
     * @param array<string, mixed> $params
     * @return array{params: array<string, mixed>, error: ?string}
     */
    private static function validateAvatarParams(string $subcommand, array $params): array
    {
        return match ($subcommand) {
            'avatar-status', 'avatar-diagnose', 'avatar-chip', 'avatar-stop' => $params === []
                ? ['params' => [], 'error' => null]
                : ['params' => [], 'error' => "Unexpected parameters for '{$subcommand}'."],

            'avatar-move' => self::validateAvatarMoveParams($params),

            'avatar-preset' => self::validateAvatarPresetParams($params),

            default => ['params' => [], 'error' => "Unsupported avatar command: {$subcommand}"],
        };
    }

    /**
     * @param array<string, mixed> $params
     * @return array{params: array<string, mixed>, error: ?string}
     */
    private static function validateAvatarMoveParams(array $params): array
    {
        foreach (array_keys($params) as $key) {
            if ($key !== 'command' && $key !== 'mode') {
                return ['params' => [], 'error' => "avatar-move accepts only 'command' and optional 'mode' parameters."];
            }
        }

        $command = $params['command'] ?? null;
        if (!is_string($command) || trim($command) === '' || strlen($command) > 5000) {
            return ['params' => [], 'error' => "Invalid command: must be a non-empty string up to 5000 bytes."];
        }

        $validated = ['command' => $command];
        if (array_key_exists('mode', $params)) {
            $mode = $params['mode'];
            if (!is_string($mode) || !in_array($mode, CommandCatalog::AVATAR_MOVE_MODES, true)) {
                return ['params' => [], 'error' => 'Invalid mode: must be one of once, toggle, hold.'];
            }
            $validated['mode'] = $mode;
        }

        return ['params' => $validated, 'error' => null];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{params: array<string, mixed>, error: ?string}
     */
    private static function validateAvatarPresetParams(array $params): array
    {
        if (array_keys($params) !== ['preset']) {
            return ['params' => [], 'error' => "avatar-preset accepts only the required 'preset' parameter."];
        }

        $preset = $params['preset'];
        if (!is_string($preset) || trim($preset) === '' || strlen($preset) > 128) {
            return ['params' => [], 'error' => 'Invalid preset: must be a non-empty string up to 128 bytes.'];
        }

        return ['params' => ['preset' => $preset], 'error' => null];
    }

    /**
     * Strictly validate and normalize params for opt-in Folding@home operator subcommands.
     *
     * @param array<string, mixed> $params
     * @return array{params: array<string, mixed>, error: ?string}
     */
    private static function validateFahParams(string $subcommand, array $params): array
    {
        $allowedKeys = match ($subcommand) {
            'fah-status', 'fah-alerts' => ['peer_id'],
            'fah-pause', 'fah-resume' => ['peer_id', 'group'],
            default => null,
        };

        if ($allowedKeys === null) {
            return ['params' => [], 'error' => "Unsupported FAH command: {$subcommand}"];
        }

        foreach (array_keys($params) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                return [
                    'params' => [],
                    'error' => sprintf("Unexpected parameter '%s' for '%s'.", (string) $key, $subcommand),
                ];
            }
        }

        $validated = [];

        if (array_key_exists('peer_id', $params)) {
            $peerId = $params['peer_id'];
            if (
                !is_string($peerId)
                || preg_match(self::PEER_ID_PATTERN, $peerId) !== 1
                || $peerId === '.'
                || $peerId === '..'
                || str_contains($peerId, '..')
                || filter_var($peerId, FILTER_VALIDATE_IP) !== false
            ) {
                return [
                    'params' => [],
                    'error' => 'Invalid peer_id: must match ^[A-Za-z0-9._-]{1,64}$ without traversal or IP literals.',
                ];
            }
            $validated['peer_id'] = $peerId;
        }

        if (array_key_exists('group', $params)) {
            $group = $params['group'];
            if (
                !is_string($group)
                || trim($group) === ''
                || strlen($group) > 64
                || $group === '.'
                || str_contains($group, '..')
                || str_contains($group, '/')
                || str_contains($group, '\\')
                || preg_match('/[\x00-\x1F\x7F]/', $group) === 1
            ) {
                return [
                    'params' => [],
                    'error' => 'Invalid group: must be a non-empty string up to 64 bytes without traversal or control characters.',
                ];
            }
            $validated['group'] = $group;
        }

        return ['params' => $validated, 'error' => null];
    }

    /**
     * Strictly validate and normalize params for opt-in BSM operator subcommands.
     *
     * @param array<string, mixed> $params
     * @return array{params: array<string, mixed>, error: ?string}
     */
    private static function validateBsmParams(string $subcommand, array $params): array
    {
        return match ($subcommand) {
            'bsm-status', 'bsm-placement' => $params === []
                ? ['params' => [], 'error' => null]
                : ['params' => [], 'error' => "Unexpected parameters for '{$subcommand}'."],

            'bsm-wake' => self::validateBsmWakeParams($params),

            'storage-sync' => self::validateStorageSyncParams($params),

            default => ['params' => [], 'error' => "Unsupported BSM command: {$subcommand}"],
        };
    }

    /**
     * @param array<string, mixed> $params
     * @return array{params: array<string, mixed>, error: ?string}
     */
    private static function validateBsmWakeParams(array $params): array
    {
        if (array_keys($params) !== ['region_id']) {
            return ['params' => [], 'error' => "bsm-wake accepts only the required 'region_id' parameter."];
        }

        $regionId = $params['region_id'];
        if (!is_string($regionId) || preg_match(self::REGION_ID_PATTERN, $regionId) !== 1 || $regionId === '.' || str_contains($regionId, '..')) {
            return ['params' => [], 'error' => 'Invalid region_id: must match ^[A-Za-z0-9._-]{1,64}$ without traversal segments.'];
        }

        return ['params' => ['region_id' => $regionId], 'error' => null];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{params: array<string, mixed>, error: ?string}
     */
    private static function validateStorageSyncParams(array $params): array
    {
        $keys = array_keys($params);
        sort($keys);
        if ($keys !== ['dataset', 'mode']) {
            return ['params' => [], 'error' => "storage-sync accepts only the required 'dataset' and 'mode' parameters."];
        }

        $dataset = $params['dataset'];
        $mode = $params['mode'];

        if (!is_string($dataset) || !in_array($dataset, CommandCatalog::STORAGE_SYNC_TARGETS, true)) {
            return ['params' => [], 'error' => 'Invalid dataset: must be one of records, front_door, savestream, builds.'];
        }

        if (!is_string($mode) || !in_array($mode, CommandCatalog::STORAGE_SYNC_MODES, true)) {
            return ['params' => [], 'error' => 'Invalid mode: must be one of plan, push, pull.'];
        }

        $validated = [
            'dataset' => $dataset,
            'mode' => $mode,
        ];
        if ($dataset === 'savestream') {
            $validated['required_marker'] = self::SAVESTREAM_MARKER_FILE;
        }

        return ['params' => $validated, 'error' => null];
    }

    /**
     * Format sanitized output payloads for opt-in BSM operator subcommands.
     *
     * @param array<string, mixed> $validatedParams
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function formatBsmResult(string $subcommand, array $validatedParams, array $result): array
    {
        $sanitized = PrivacySanitizer::sanitizeArray($result);

        if ($subcommand === 'bsm-status') {
            $regions = [];
            if (is_array($sanitized['regions'] ?? null)) {
                foreach ($sanitized['regions'] as $region) {
                    if (is_array($region)) {
                        $regions[] = $region;
                    }
                }
            }
            $headroom = is_array($sanitized['headroom'] ?? null) ? $sanitized['headroom'] : [];

            $out = [
                'regions' => $regions,
                'headroom' => $headroom,
                'summary' => self::formatBsmStatusSummary($regions, $headroom),
            ];
            if (isset($sanitized['provenance']) && is_scalar($sanitized['provenance'])) {
                $out['provenance'] = $sanitized['provenance'];
            }

            return $out;
        }

        if ($subcommand === 'bsm-wake') {
            $sanitized['region_id'] = $validatedParams['region_id'];

            return $sanitized;
        }

        if ($subcommand === 'bsm-placement') {
            $proposals = [];
            if (is_array($sanitized['proposals'] ?? null)) {
                foreach ($sanitized['proposals'] as $proposal) {
                    if (is_array($proposal)) {
                        $proposals[] = $proposal;
                    }
                }
            }

            return [
                'advisory_only' => true,
                'operator_approval_required' => true,
                'proposals' => $proposals,
                'summary' => sprintf(
                    '%d placement proposal(s) (advisory only — operator approval required).',
                    count($proposals),
                ),
            ];
        }

        if ($subcommand === 'storage-sync') {
            $sanitized['dataset'] = $validatedParams['dataset'];
            $sanitized['mode'] = $validatedParams['mode'];
            if ($validatedParams['dataset'] === 'savestream') {
                $sanitized['required_marker'] = self::SAVESTREAM_MARKER_FILE;
                $sanitized['safety_note'] = self::SAVESTREAM_SAFETY_NOTE;
            }

            return $sanitized;
        }

        return $sanitized;
    }

    /**
     * @param list<array<array-key, mixed>> $regions
     * @param array<array-key, mixed> $headroom
     */
    private static function formatBsmStatusSummary(array $regions, array $headroom): string
    {
        $parts = [sprintf('Regions: %d', count($regions))];
        if ($headroom !== []) {
            $metrics = [];
            foreach ($headroom as $key => $value) {
                if (is_string($key) && is_scalar($value)) {
                    $metrics[] = $key . '=' . (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
                }
            }
            if ($metrics !== []) {
                $parts[] = 'Headroom: ' . implode(', ', $metrics);
            }
        }

        return PrivacySanitizer::sanitizeString(implode(' | ', $parts));
    }
}
