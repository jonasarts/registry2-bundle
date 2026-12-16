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

namespace jonasarts\Bundle\RegistryBundle\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use jonasarts\Bundle\RegistryBundle\Controller\RegistryController;
use jonasarts\Bundle\RegistryBundle\Controller\SystemController;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyEntity;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyInterface;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyEntity;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyInterface;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Exception\RuntimeException;
use jonasarts\Bundle\RegistryBundle\Registry\DoctrineRegistry;
use jonasarts\Bundle\RegistryBundle\Registry\RedisRegistry;
use jonasarts\Bundle\RegistryBundle\Registry\RegistryInterface;
use jonasarts\Bundle\RegistryBundle\Tests\Support\BundleKernelTestCase;
use jonasarts\Bundle\RegistryBundle\Tests\Support\InMemoryRedisClient;
use jonasarts\Bundle\RegistryBundle\Tests\Support\RegistryConsumer;
use jonasarts\Bundle\RegistryBundle\Value\RegistryValueSource;
use Throwable;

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

    /**
     * ResolvingRegistryInterface and ListingRegistryInterface are autowired to
     * the same registry service as RegistryInterface, for both engines.
     */
    public function testResolvingRegistryInterfaceIsTheConfiguredRegistry(): void
    {
        foreach (['doctrine', 'redis'] as $engine) {
            self::ensureKernelShutdown();
            self::bootKernel(['scenario' => ['engine' => $engine]]);
            if ('doctrine' === $engine) {
                self::createSchema();
            }

            $consumer = self::getContainer()->get('test.registry_consumer');
            $this->assertInstanceOf(RegistryConsumer::class, $consumer);
            $this->assertSame($consumer->registry, $consumer->resolving, $engine);
            $this->assertSame($consumer->registry, $consumer->listing, $engine);

            $registry = $consumer->resolving;
            $registry->registryWrite(0, 'ui', 'theme', RegistryKeyType::STRING, 'light');
            $this->assertFalse($registry->registryWrite(\PHP_INT_MAX, 'ui', 'theme', RegistryKeyType::STRING, 'light'), $engine);

            $resolved = $registry->registryResolve(\PHP_INT_MAX, 'ui', 'theme', RegistryKeyType::STRING);
            $this->assertSame(['light', RegistryValueSource::USER_ZERO], [$resolved->value, $resolved->source], $engine);
            // tests/fixtures/registry_defaults.yaml
            $this->assertSame(RegistryValueSource::DEFAULTS_FILE, $registry->registryResolve(5, 'app', 'theme', RegistryKeyType::STRING)->source, $engine);

            // the caller's default replaces the defaults file
            $this->assertFalse($registry->registryWriteDefault(5, 'app', 'theme', RegistryKeyType::STRING, 'blue', 'blue'), $engine);
            $resolved = $registry->registryResolveDefault(5, 'app', 'theme', RegistryKeyType::STRING, 'blue');
            $this->assertSame(['blue', RegistryValueSource::CALLER_DEFAULT], [$resolved->value, $resolved->source], $engine);

            // the listing: the user's own names only
            $this->assertSame([], $consumer->listing->registryNames(\PHP_INT_MAX, 'ui'), $engine);
            $this->assertSame(['theme'], $consumer->listing->registryNames(0, 'ui'), $engine);
            $this->assertSame([], $consumer->listing->systemNames('ui'), $engine);
        }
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
     * Names that do or do not contain the configured delimiter: ':' is only
     * special while it is the delimiter.
     *
     * @return list<string>
     */
    public static function nameCandidates(string $delimiter): array
    {
        return array_values(array_unique([
            'a:b', ':', 'a:', ':a', 'a:s', 'a::b', '::', 'a|b', '|', 'a|s', 'plain',
            'a'.$delimiter.'b', $delimiter, 'a'.$delimiter, $delimiter.'a', 'a'.$delimiter.'s',
        ]));
    }

    /**
     * Both engines apply the same rule through the service (the facade): a
     * name containing the configured delimiter is rejected with the facade's
     * RuntimeException (an SPL RuntimeException, as in 8.1) and nothing is
     * written; every other name, including one with ':' when another delimiter
     * is configured, round-trips
     * through write, read, the listing and delete; a key containing the
     * delimiter round-trips too. Swept over delimiters and engines.
     */
    public function testBothEnginesRejectOnlyTheConfiguredDelimiterInNamesAndAcceptItInKeys(): void
    {
        foreach ([':', '|', '::'] as $delimiter) {
            foreach (['doctrine', 'redis'] as $engine) {
                self::ensureKernelShutdown();
                self::bootKernel(['scenario' => ['engine' => $engine, 'delimiter' => $delimiter]]);
                if ('doctrine' === $engine) {
                    self::createSchema();
                }

                $registry = self::registry();
                $accepted = 0;

                foreach (self::nameCandidates($delimiter) as $name) {
                    $context = sprintf('%s engine, delimiter "%s", name "%s"', $engine, $delimiter, $name);

                    if (str_contains($name, $delimiter)) {
                        foreach ([
                            'registryWrite' => static fn (RegistryInterface $r): bool => $r->registryWrite(1, 'app', $name, RegistryKeyType::STRING, 'x'),
                            'systemWrite' => static fn (RegistryInterface $r): bool => $r->systemWrite('app', $name, RegistryKeyType::STRING, 'x'),
                        ] as $method => $write) {
                            $thrown = null;

                            try {
                                $write($registry);
                            } catch (Throwable $e) {
                                $thrown = $e;
                            }

                            // exactly the facade's exception, not an engine's; still the SPL one of 8.1
                            $this->assertInstanceOf(Throwable::class, $thrown, $context.': '.$method.' was not rejected');
                            $this->assertSame(RuntimeException::class, $thrown::class, $context.': '.$method);
                            $this->assertInstanceOf(\RuntimeException::class, $thrown, $context.': '.$method);
                            $this->assertSame('delimiter is not allowed in name', $thrown->getMessage(), $context.': '.$method);
                        }

                        $this->assertSame([], $registry->registryAll(), $context);
                        $this->assertSame([], $registry->systemAll(), $context);

                        continue;
                    }

                    ++$accepted;
                    $this->assertKeyRoundTrips($registry, 'app', $name, $context);
                }

                // ':' is an ordinary character in names unless it is (part of) the delimiter
                $this->assertGreaterThanOrEqual(':' === $delimiter ? 4 : 5, $accepted, $engine.' '.$delimiter);

                foreach (['x'.$delimiter.'y', $delimiter, 'x'.$delimiter.'s', $delimiter.'x'] as $key) {
                    $this->assertKeyRoundTrips($registry, $key, 'n', sprintf('%s engine, delimiter "%s", key "%s"', $engine, $delimiter, $key));
                }
            }
        }
    }

    private function assertKeyRoundTrips(RegistryInterface $registry, string $key, string $name, string $context): void
    {
        $this->assertTrue($registry->registryWrite(1, $key, $name, RegistryKeyType::STRING, 'v'), $context);
        $this->assertTrue($registry->systemWrite($key, $name, RegistryKeyType::STRING, 'v'), $context);
        $this->assertSame('v', $registry->registryRead(1, $key, $name, RegistryKeyType::STRING), $context);
        $this->assertSame('v', $registry->systemRead($key, $name, RegistryKeyType::STRING), $context);

        $all = $registry->registryAll();
        $this->assertCount(1, $all, $context);
        $this->assertInstanceOf(RegistryKeyInterface::class, $all[0]);
        $this->assertSame([1, $key, $name, RegistryKeyType::STRING], [$all[0]->getUserId(), $all[0]->getKey(), $all[0]->getName(), $all[0]->getType()], $context);
        $all = $registry->systemAll();
        $this->assertCount(1, $all, $context);
        $this->assertInstanceOf(SystemKeyInterface::class, $all[0]);
        $this->assertSame([$key, $name, RegistryKeyType::STRING], [$all[0]->getKey(), $all[0]->getName(), $all[0]->getType()], $context);

        $this->assertTrue($registry->registryDelete(1, $key, $name, RegistryKeyType::STRING), $context);
        $this->assertTrue($registry->systemDelete($key, $name, RegistryKeyType::STRING), $context);
        $this->assertSame([], $registry->registryAll(), $context);
        $this->assertSame([], $registry->systemAll(), $context);
    }
}
