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

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use jonasarts\Bundle\RegistryBundle\Engine\DoctrineRegistryEngine;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyEntity;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyEntity;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * DoctrineRegistryEngine against a real database (MariaDB / PostgreSQL).
 *
 * Part of the `integration` suite. Skips unless REGISTRY_DATABASE_URL is set,
 * e.g. `pdo-mysql://root:root@127.0.0.1:3306/registry_test` or
 * `pdo-pgsql://postgres:postgres@127.0.0.1:5432/registry_test`.
 *
 * WARNING: the `registry` and `system` tables of that database are dropped and
 * recreated. Point it at a throwaway database only.
 *
 * SQLite is deliberately not the target here: its INTEGER is always 64 bit, so
 * it cannot reveal a too-narrow column mapping.
 */
class DoctrineRegistryIntegrationTest extends TestCase
{
    private EntityManager $em;

    private DoctrineRegistryEngine $engine;

    protected function setUp(): void
    {
        $url = getenv('REGISTRY_DATABASE_URL');
        if (false === $url || '' === $url) {
            $this->markTestSkipped('REGISTRY_DATABASE_URL not set');
        }

        $params = (new DsnParser(['pdo-mysql' => 'pdo_mysql', 'pdo-pgsql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']))->parse($url);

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

        $connection = DriverManager::getConnection($params, $config);
        try {
            $connection->getNativeConnection(); // opens the connection
        } catch (DBALException $dbalException) {
            $this->markTestSkipped('database not reachable: '.$dbalException->getMessage());
        }

        $this->em = new EntityManager($connection, $config);

        $schemaTool = new SchemaTool($this->em);
        $classes = [
            $this->em->getClassMetadata(RegistryKeyEntity::class),
            $this->em->getClassMetadata(SystemKeyEntity::class),
        ];
        $schemaTool->dropSchema($classes);
        $schemaTool->createSchema($classes);

        $this->engine = new DoctrineRegistryEngine($this->em);
    }

    protected function tearDown(): void
    {
        if (isset($this->em)) {
            $this->em->getConnection()->close();
        }
    }

    public function testUserIdColumnIsBigintAndSchemaIsInSync(): void
    {
        $schemaManager = $this->em->getConnection()->createSchemaManager();
        // DBAL < 4.3 (lowest deps) only has introspectTable()
        $table = method_exists($schemaManager, 'introspectTableByUnquotedName')
            ? $schemaManager->introspectTableByUnquotedName('registry')
            : $schemaManager->introspectTable('registry');

        $this->assertInstanceOf(BigIntType::class, $table->getColumn('userid')->getType());

        // equivalent of doctrine:schema:validate (mapping vs. database)
        $classes = [
            $this->em->getClassMetadata(RegistryKeyEntity::class),
            $this->em->getClassMetadata(SystemKeyEntity::class),
        ];
        $this->assertSame([], (new SchemaTool($this->em))->getUpdateSchemaSql($classes));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function bigUserIdProvider(): iterable
    {
        yield '2^31 (first id beyond INT)' => [2 ** 31];
        yield '2^32 + 1' => [2 ** 32 + 1];
        yield 'PHP_INT_MAX (2^63-1)' => [\PHP_INT_MAX];
    }

    #[DataProvider('bigUserIdProvider')]
    public function testBigUserIdRoundTrip(int $userId): void
    {
        $this->assertFalse($this->engine->registryExists($userId, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertTrue($this->engine->registryWrite($userId, 'ui', 'state', RegistryKeyType::STRING, 'open'));

        // force re-hydration from the database instead of the identity map
        $this->em->clear();

        $this->assertTrue($this->engine->registryExists($userId, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertSame('open', $this->engine->registryRead($userId, 'ui', 'state', RegistryKeyType::STRING));

        $all = $this->engine->registryAll();
        $this->assertCount(1, $all);
        $this->assertSame($userId, $all[0]->getUserId());

        $this->em->clear();

        $this->assertTrue($this->engine->registryDelete($userId, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertFalse($this->engine->registryExists($userId, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertFalse($this->engine->registryRead($userId, 'ui', 'state', RegistryKeyType::STRING));
    }

    public function testUsersDifferingOnlyAboveBit31AreIsolated(): void
    {
        // identical low 32 bits; a clamped/truncated 32-bit column would collide
        $userA = (1 << 32) | 7;
        $userB = (2 << 32) | 7;

        $this->engine->registryWrite($userA, 'ui', 'state', RegistryKeyType::STRING, 'a');
        $this->em->clear();

        $this->assertFalse($this->engine->registryExists($userB, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertFalse($this->engine->registryRead($userB, 'ui', 'state', RegistryKeyType::STRING));

        // must not hit uix_userid_key_name
        $this->engine->registryWrite($userB, 'ui', 'state', RegistryKeyType::STRING, 'b');
        $this->em->clear();

        $this->assertSame('a', $this->engine->registryRead($userA, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertSame('b', $this->engine->registryRead($userB, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertCount(2, $this->engine->registryAll());

        $this->engine->registryDelete($userA, 'ui', 'state', RegistryKeyType::STRING);
        $this->em->clear();

        $this->assertFalse($this->engine->registryExists($userA, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertSame('b', $this->engine->registryRead($userB, 'ui', 'state', RegistryKeyType::STRING));
    }
}
