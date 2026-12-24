<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Discord;

use React\Promise\PromiseInterface;

interface MessagePublisherInterface
{
    /**
     * @return PromiseInterface<void>
     */
    public function publish(string $channelId, string $content): PromiseInterface;
}
