<?php

declare(strict_types=1);

/*
 * This file is part of the jonasarts/registry2-bundle package.
 *
 * (c) Jonas Hauser <symfony@jonasarts.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace jonasarts\Bundle\RegistryBundle\Tests\Support;

/**
 * Minimal in-memory hash store implementing the redis methods the engine uses.
 */
final class InMemoryRedisClient implements TestRedisClient
{
    /** @var array<string, array<string, string>> */
    public array $hashes = [];

    public function hExists(string $key, string $field): int
    {
        return isset($this->hashes[$key][$field]) ? 1 : 0;
    }

    public function hDel(string $key, string ...$fields): int
    {
        $deleted = 0;
        foreach ($fields as $field) {
            if (isset($this->hashes[$key][$field])) {
                unset($this->hashes[$key][$field]);
                ++$deleted;
            }
        }

        if ([] === ($this->hashes[$key] ?? null)) {
            unset($this->hashes[$key]);
        }

        return $deleted;
    }

    public function hGet(string $key, string $field): string|false
    {
        return $this->hashes[$key][$field] ?? false;
    }

    public function hSet(string $key, string $field, string $value): int
    {
        $new = isset($this->hashes[$key][$field]) ? 0 : 1;
        $this->hashes[$key][$field] = $value;

        return $new;
    }

    /**
     * @return array<string, string>
     */
    public function hGetAll(string $key): array
    {
        return $this->hashes[$key] ?? [];
    }

    /**
     * @return list<string>
     */
    public function hKeys(string $key): array
    {
        return array_keys($this->hashes[$key] ?? []);
    }

    /**
     * @return list<string>
     */
    public function keys(string $pattern): array
    {
        return array_values(array_filter(array_keys($this->hashes), static fn (string $k): bool => fnmatch($pattern, $k)));
    }
}
