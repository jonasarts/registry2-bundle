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
 * A redis client double with phpredis' rawCommand(): records every raw command
 * and answers it with the configured reply. The hash commands work on an
 * in-memory store.
 */
final class ScriptingRedisClient implements TestRedisClient
{
    /** @var list<list<mixed>> */
    public array $commands = [];

    public mixed $reply = null;

    private readonly InMemoryRedisClient $store;

    public function __construct()
    {
        $this->store = new InMemoryRedisClient();
    }

    public function rawCommand(mixed ...$command): mixed
    {
        $this->commands[] = array_values($command);

        return $this->reply;
    }

    public function hExists(string $key, string $field): int
    {
        return $this->store->hExists($key, $field);
    }

    public function hDel(string $key, string ...$fields): int
    {
        return $this->store->hDel($key, ...$fields);
    }

    public function hGet(string $key, string $field): string|false
    {
        return $this->store->hGet($key, $field);
    }

    public function hSet(string $key, string $field, string $value): int
    {
        return $this->store->hSet($key, $field, $value);
    }

    public function hGetAll(string $key): array
    {
        return $this->store->hGetAll($key);
    }

    public function hKeys(string $key): array
    {
        return $this->store->hKeys($key);
    }

    public function keys(string $pattern): array
    {
        return $this->store->keys($pattern);
    }
}
