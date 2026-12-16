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

namespace jonasarts\Bundle\RegistryBundle\Tests\Unit;

use Closure;
use jonasarts\Bundle\RegistryBundle\Engine\RedisRegistryEngine;
use jonasarts\Bundle\RegistryBundle\Registry\RedisRegistry;
use jonasarts\Bundle\RegistryBundle\Registry\ResolvingRegistryInterface;
use jonasarts\Bundle\RegistryBundle\Tests\Support\InMemoryRedisClient;
use jonasarts\Bundle\RegistryBundle\Tests\Support\PlainEngine;
use jonasarts\Bundle\RegistryBundle\Tests\Support\PlainEngineRegistry;
use jonasarts\Bundle\RegistryBundle\Tests\Support\ResolvingRegistryTestCase;

/**
 * Resolution and clean-up on the Redis registry (in-memory client) and on an
 * engine without the atomic methods. The Doctrine sweep is part of the
 * integration suite (it boots an EntityManager).
 */
final class ResolvingRegistryTest extends ResolvingRegistryTestCase
{
    /**
     * @return array<string, array{Closure(?string): ResolvingRegistryInterface}>
     */
    public static function registryProvider(): array
    {
        return [
            'redis' => [static fn (?string $defaults): ResolvingRegistryInterface => new RedisRegistry(new InMemoryRedisClient(), 'test', ':', $defaults)],
            'plain engine (redis)' => [static fn (?string $defaults): ResolvingRegistryInterface => new PlainEngineRegistry(new PlainEngine(new RedisRegistryEngine(new InMemoryRedisClient(), 'test', ':')), $defaults)],
        ];
    }
}
