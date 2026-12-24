<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord;

use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;

/**
 * Default-deny authorization gate for remote Discord management actions.
 */
final class AuthorizationGate
{
    /** @var array<string, true> */
    private array $owners = [];

    /** @var array<string, true> */
    private array $enabledScopes = [];

    /**
     * @param list<string> $ownerUserIds
     * @param list<CapabilityScope> $enabledScopes
     */
    public function __construct(array $ownerUserIds = [], array $enabledScopes = [])
    {
        foreach ($ownerUserIds as $id) {
            if ($id !== '') {
                $this->owners[$id] = true;
            }
        }
        foreach ($enabledScopes as $scope) {
            $this->enabledScopes[$scope->value] = true;
        }
    }

    public function allows(string $userId, CapabilityScope $scope): bool
    {
        if (!isset($this->owners[$userId])) {
            return false;
        }

        return isset($this->enabledScopes[$scope->value]);
    }
}
