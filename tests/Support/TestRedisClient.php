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
 * Interface matching the Redis methods required by RedisRegistryEngine.
 * Used solely for mocking in tests.
 */
interface TestRedisClient
{
    public function hExists(string $key, string $field): int|bool;

    public function hDel(string $key, string ...$fields): int|false;

    public function hGet(string $key, string $field): string|false;

    public function hSet(string $key, string $field, string $value): int|false;

    /**
     * @return array<string, string>
     */
    public function hGetAll(string $key): array;

    /**
     * @return list<string>|false
     */
    public function hKeys(string $key): array|false;

    /**
     * @return list<string>
     */
    public function keys(string $pattern): array;
}
