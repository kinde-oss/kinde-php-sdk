<?php

namespace Kinde\KindeSDK\Sdk\Agents\Client;

/**
 * Stores each key in its own file, readable only by the current user. Suits CLI agents and
 * single-server deployments; a custom shared store must also provide a cross-process lock.
 */
final class FileAgentStore implements AgentStore
{
    private string $directory;

    public function __construct(string $directory)
    {
        $this->directory = rtrim($directory, DIRECTORY_SEPARATOR);
    }

    public function get(string $key): ?string
    {
        $path = $this->path($key);
        if (!file_exists($path) && !is_link($path)) {
            $directory = $this->directory;
            while (!file_exists($directory) && !is_link($directory)) {
                $parent = dirname($directory);
                if ($parent === $directory) {
                    throw new \RuntimeException("Could not inspect {$path}.");
                }
                $directory = $parent;
            }
            if (!is_dir($directory) || !is_executable($directory)) {
                throw new \RuntimeException("Could not inspect {$path}.");
            }
            return null;
        }
        $value = is_file($path) ? @file_get_contents($path) : false;
        if ($value === false) {
            throw new \RuntimeException("Could not read {$path}.");
        }
        return $value;
    }

    public function set(string $key, string $value): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException("Could not create the agent store directory {$this->directory}.");
        }
        $path = $this->path($key);
        // Written to a private temporary file and renamed, so a reader never sees half a record
        // and the secret is never briefly world-readable.
        $temporary = tempnam($this->directory, 'kinde');
        if ($temporary === false) {
            throw new \RuntimeException("Could not write to the agent store directory {$this->directory}.");
        }
        chmod($temporary, 0600);
        if (file_put_contents($temporary, $value) !== strlen($value) || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException("Could not write {$path}.");
        }
    }

    public function remove(string $key): void
    {
        $path = $this->path($key);
        if (is_file($path) && !unlink($path) && is_file($path)) {
            throw new \RuntimeException("Could not remove {$path}.");
        }
    }

    /**
     * @param callable(): mixed $callback
     * @return mixed
     */
    public function withLock(string $key, callable $callback)
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException("Could not create the agent store directory {$this->directory}.");
        }

        $path = $this->path($key) . '.lock';
        $handle = fopen($path, 'c');
        if ($handle === false) {
            throw new \RuntimeException("Could not open the agent store lock {$path}.");
        }
        chmod($path, 0600);
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new \RuntimeException("Could not lock the agent store key {$key}.");
        }

        try {
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function path(string $key): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
    }
}
