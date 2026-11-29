<?php

declare(strict_types=1);

/*
 * This file is part of the Registry bundle package.
 *
 * (c) Jonas Hauser <symfony@jonasarts.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace jonasarts\Bundle\RegistryBundle\Tests;

use Doctrine\ORM\EntityManagerInterface;
use jonasarts\Bundle\RegistryBundle\Controller\RegistryController;
use jonasarts\Bundle\RegistryBundle\Controller\SystemController;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyEntity;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyInterface;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyEntity;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyInterface;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Registry\DoctrineRegistry;
use jonasarts\Bundle\RegistryBundle\Registry\RedisRegistry;
use jonasarts\Bundle\RegistryBundle\Registry\RegistryInterface;
use RuntimeException;

/**
 * Stage 1: the bundle in a real, compiled container (FrameworkBundle,
 * DoctrineBundle on in-memory SQLite) instead of a bare ContainerBuilder.
 */
final class BundleWiringTest extends BundleKernelTestCase
{
    public function testDoctrineIsTheDefaultEngine(): void
    {
        self::bootKernel();

        $this->assertInstanceOf(DoctrineRegistry::class, self::registry());
    }

    public function testEntitiesArePickedUpByDoctrineAutoMapping(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->assertInstanceOf(EntityManagerInterface::class, $em);

        $this->assertSame('registry', $em->getClassMetadata(RegistryKeyEntity::class)->getTableName());
        $this->assertSame('system', $em->getClassMetadata(SystemKeyEntity::class)->getTableName());
    }

    public function testDoctrineEngineWritesReadsAndDeletesThroughTheService(): void
    {
        self::bootKernel();
        self::createSchema();
        $registry = self::registry();

        foreach ([1, \PHP_INT_MAX] as $userId) {
            $this->assertTrue($registry->registryWrite($userId, 'k', 'n', RegistryKeyType::STRING, 'value'));
            $this->assertSame('value', $registry->registryRead($userId, 'k', 'n', RegistryKeyType::STRING));
            $this->assertTrue($registry->registryDelete($userId, 'k', 'n', RegistryKeyType::STRING));
            $this->assertFalse($registry->registryExists($userId, 'k', 'n', RegistryKeyType::STRING));
        }

        $this->assertTrue($registry->systemWrite('k', 'n', RegistryKeyType::INTEGER, 42));
        $this->assertSame(42, $registry->systemRead('k', 'n', RegistryKeyType::INTEGER));
        $this->assertTrue($registry->systemDelete('k', 'n', RegistryKeyType::INTEGER));
        $this->assertFalse($registry->systemExists('k', 'n', RegistryKeyType::INTEGER));
    }

    public function testDefaultValuesFileIsTheLastFallback(): void
    {
        self::bootKernel();
        self::createSchema();
        $registry = self::registry();

        // tests/fixtures/registry_defaults.yaml, configured as registry.globals.default_values
        $this->assertSame('dark', $registry->registryRead(5, 'app', 'theme', RegistryKeyType::STRING));
        $this->assertSame('2.0', $registry->systemRead('app', 'version', RegistryKeyType::STRING));
    }

    /**
     * The defaults file paths are "<key><delimiter><name>" with the configured
     * delimiter (docs/01-install.md), for both engines.
     */
    public function testDefaultValuesFileUsesTheConfiguredDelimiter(): void
    {
        foreach (['doctrine', 'redis'] as $engine) {
            self::ensureKernelShutdown();
            self::bootKernel(['scenario' => ['engine' => $engine, 'delimiter' => '|']]);
            if ('doctrine' === $engine) {
                self::createSchema();
            }

            $registry = self::registry();

            // tests/fixtures/registry_defaults_7c.yaml ('app|theme', 'app|version')
            $this->assertSame('dark', $registry->registryRead(5, 'app', 'theme', RegistryKeyType::STRING), $engine);
            $this->assertSame('2.0', $registry->systemRead('app', 'version', RegistryKeyType::STRING), $engine);
        }
    }

    public function testRedisEngineUsesTheConfiguredClientService(): void
    {
        self::bootKernel(['scenario' => ['engine' => 'redis']]);
        $container = self::getContainer();

        $registry = self::registry();
        $this->assertInstanceOf(RedisRegistry::class, $registry);

        $this->assertTrue($registry->registryWrite(7, 'k', 'n', RegistryKeyType::STRING, 'value'));
        $this->assertSame('value', $registry->registryRead(7, 'k', 'n', RegistryKeyType::STRING));

        // The value landed in the client configured as registry.redis.client_service.
        $client = $container->get('test.redis_client');
        $this->assertInstanceOf(InMemoryRedisClient::class, $client);
        $this->assertNotSame([], $client->hashes);
    }

    public function testRedisEngineNeedsNoDoctrine(): void
    {
        self::bootKernel(['scenario' => ['engine' => 'redis']]);

        $this->assertFalse(self::getContainer()->has('doctrine.orm.entity_manager'));
        $this->assertFalse(self::getContainer()->has(DoctrineRegistry::class));
    }

    public function testCrudControllersAreOffByDefault(): void
    {
        self::bootKernel();

        $this->assertFalse(self::getContainer()->has(RegistryController::class));
        $this->assertFalse(self::getContainer()->has(SystemController::class));
    }

    /**
     * Both engines behave the same through the service: a name containing ':'
     * is rejected and nothing is written; a key containing ':' round-trips
     * through write, read, the listing and delete.
     */
    public function testBothEnginesRejectADelimiterInNamesAndAcceptItInKeys(): void
    {
        foreach (['doctrine', 'redis'] as $engine) {
            self::ensureKernelShutdown();
            self::bootKernel(['scenario' => ['engine' => $engine]]);
            if ('doctrine' === $engine) {
                self::createSchema();
            }

            $registry = self::registry();

            foreach (['a:b', ':', 'a:', ':a', 'a:s'] as $name) {
                foreach ([
                    'registryWrite' => static fn (RegistryInterface $r): bool => $r->registryWrite(1, 'app', $name, RegistryKeyType::STRING, 'x'),
                    'systemWrite' => static fn (RegistryInterface $r): bool => $r->systemWrite('app', $name, RegistryKeyType::STRING, 'x'),
                ] as $method => $write) {
                    $context = sprintf('%s engine, %s("%s")', $engine, $method, $name);
                    try {
                        $write($registry);
                        $this->fail($context.' was not rejected');
                    } catch (RuntimeException $e) {
                        $this->assertSame('delimiter is not allowed in name', $e->getMessage(), $context);
                    }
                }
            }

            $this->assertSame([], $registry->registryAll(), $engine);
            $this->assertSame([], $registry->systemAll(), $engine);

            foreach (['x:y', ':', 'x:s'] as $key) {
                $context = sprintf('%s engine, key "%s"', $engine, $key);
                $this->assertTrue($registry->registryWrite(1, $key, 'n', RegistryKeyType::STRING, 'v'), $context);
                $this->assertTrue($registry->systemWrite($key, 'n', RegistryKeyType::STRING, 'v'), $context);
                $this->assertSame('v', $registry->registryRead(1, $key, 'n', RegistryKeyType::STRING), $context);
                $this->assertSame('v', $registry->systemRead($key, 'n', RegistryKeyType::STRING), $context);

                $all = $registry->registryAll();
                $this->assertCount(1, $all, $context);
                $this->assertInstanceOf(RegistryKeyInterface::class, $all[0]);
                $this->assertSame([1, $key, 'n', RegistryKeyType::STRING], [$all[0]->getUserId(), $all[0]->getKey(), $all[0]->getName(), $all[0]->getType()], $context);
                $all = $registry->systemAll();
                $this->assertCount(1, $all, $context);
                $this->assertInstanceOf(SystemKeyInterface::class, $all[0]);
                $this->assertSame([$key, 'n', RegistryKeyType::STRING], [$all[0]->getKey(), $all[0]->getName(), $all[0]->getType()], $context);

                $this->assertTrue($registry->registryDelete(1, $key, 'n', RegistryKeyType::STRING), $context);
                $this->assertTrue($registry->systemDelete($key, 'n', RegistryKeyType::STRING), $context);
                $this->assertSame([], $registry->registryAll(), $context);
                $this->assertSame([], $registry->systemAll(), $context);
            }
        }
    }
}
