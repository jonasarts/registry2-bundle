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

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware as DriverMiddleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyEntity;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyEntity;
use Psr\Log\LoggerInterface;

/**
 * EntityManagers for the engine tests: in-memory SQLite or a real database
 * (REGISTRY_DATABASE_URL), mapped from the bundle's entities.
 *
 * @phpstan-import-type Params from DriverManager
 */
final class TestEntityManagerFactory
{
    /**
     * An EntityManager on an in-memory SQLite database with the registry and
     * system tables.
     *
     * @param LoggerInterface|null $logger receives every SQL statement (DBAL logging middleware)
     */
    public static function sqlite(?LoggerInterface $logger = null): EntityManager
    {
        $em = self::create(['driver' => 'pdo_sqlite', 'memory' => true], $logger);
        self::recreateSchema($em);

        return $em;
    }

    /**
     * The connection parameters of REGISTRY_DATABASE_URL (e.g.
     * `pdo-pgsql://postgres:postgres@127.0.0.1:5432/registry_test`), or null
     * when it is not set.
     *
     * @return Params|null
     */
    public static function databaseParams(): ?array
    {
        $url = getenv('REGISTRY_DATABASE_URL');
        if (false === $url || '' === $url) {
            return null;
        }

        return (new DsnParser(['pdo-mysql' => 'pdo_mysql', 'pdo-pgsql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']))->parse($url);
    }

    /**
     * @param Params                 $params      DBAL connection parameters
     * @param list<DriverMiddleware> $middlewares further driver middlewares (e.g. a different platform)
     */
    public static function create(array $params, ?LoggerInterface $logger = null, array $middlewares = []): EntityManager
    {
        // Supported range is doctrine/orm ^3.0 (lowest deps run 3.0): older 3.x
        // only has the previous factory name, and native lazy objects need
        // PHP 8.4 and a newer ORM; otherwise Doctrine's generated proxies apply.
        $config = method_exists(ORMSetup::class, 'createAttributeMetadataConfig')
            ? ORMSetup::createAttributeMetadataConfig([__DIR__.'/../../src/Entity'], true)
            : ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../../src/Entity'], true);

        if (\PHP_VERSION_ID >= 80400 && method_exists($config, 'enableNativeLazyObjects')) {
            $config->enableNativeLazyObjects(true);
        } else {
            // Generated proxies need a directory (the newer factory sets none).
            $config->setProxyDir(sys_get_temp_dir().'/registry2-bundle-proxies');
            $config->setProxyNamespace('RegistryBundleTestProxies');
        }

        if ($logger instanceof LoggerInterface) {
            $middlewares[] = new LoggingMiddleware($logger);
        }

        $config->setMiddlewares($middlewares);

        return new EntityManager(DriverManager::getConnection($params, $config), $config);
    }

    /**
     * Drop and create the registry and system tables.
     */
    public static function recreateSchema(EntityManager $em): void
    {
        $schemaTool = new SchemaTool($em);
        $classes = [
            $em->getClassMetadata(RegistryKeyEntity::class),
            $em->getClassMetadata(SystemKeyEntity::class),
        ];
        $schemaTool->dropSchema($classes);
        $schemaTool->createSchema($classes);
    }

    /**
     * Driver middleware that reports another platform than the driver's own,
     * e.g. to exercise the generic SQL path of the engine on SQLite.
     */
    public static function platformMiddleware(callable $platform): DriverMiddleware
    {
        return new class($platform) implements DriverMiddleware {
            /** @var callable(): \Doctrine\DBAL\Platforms\AbstractPlatform */
            private $platform;

            public function __construct(callable $platform)
            {
                $this->platform = $platform;
            }

            public function wrap(Driver $driver): Driver
            {
                return new class($driver, $this->platform) extends DriverMiddleware\AbstractDriverMiddleware {
                    /** @var callable(): \Doctrine\DBAL\Platforms\AbstractPlatform */
                    private $platform;

                    public function __construct(Driver $driver, callable $platform)
                    {
                        parent::__construct($driver);
                        $this->platform = $platform;
                    }

                    public function getDatabasePlatform(\Doctrine\DBAL\ServerVersionProvider $versionProvider): \Doctrine\DBAL\Platforms\AbstractPlatform
                    {
                        return ($this->platform)();
                    }
                };
            }
        };
    }
}
