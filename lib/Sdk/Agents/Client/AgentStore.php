<?php

namespace Kinde\KindeSDK\Sdk\Agents\Client;

/**
 * Durable storage for an agent's client registration, pending authorization and tokens. Values
 * are JSON strings holding secrets: back it with something private to the agent.
 */
interface AgentStore
{
    /** Returns null only for absent records; read failures must throw. */
    public function get(string $key): ?string;

    public function set(string $key, string $value): void;

    public function remove(string $key): void;

    /**
     * Runs the callback while holding an exclusive lock shared by all processes using this store.
     * The lock must cover the callback's reads and writes to keep token refresh and disconnect atomic.
     *
     * @param callable(): mixed $callback
     * @return mixed
     */
    public function withLock(string $key, callable $callback);
}
