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
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Id\SequenceGenerator;
use Doctrine\ORM\Mapping\ClassMetadata;
use jonasarts\Bundle\RegistryBundle\Engine\DoctrineRegistryEngine;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyEntity;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Tests\Support\TestEntityManagerFactory;
use PHPUnit\Framework\TestCase;

/**
 * DoctrineRegistryEngine cases that exist on PostgreSQL only.
 *
 * Part of the `integration` suite. Skips unless REGISTRY_DATABASE_URL points at
 * PostgreSQL, e.g. `pdo-pgsql://postgres:postgres@127.0.0.1:5432/registry_test`.
 * Kept apart from DoctrineRegistryIntegrationTest, which runs on MariaDB too
 * and must not skip there (CI: --fail-on-skipped).
 *
 * WARNING: the `registry` table and the sequence `registry_id_seq_test` of that
 * database are dropped and recreated. Point it at a throwaway database only.
 *
 * @phpstan-import-type Params from DriverManager
 */
final class DoctrinePostgreSqlIntegrationTest extends TestCase
{
    /** @var Params */
    private array $params;

    protected function setUp(): void
    {
        $params = TestEntityManagerFactory::databaseParams();
        if (null === $params) {
            $this->markTestSkipped('REGISTRY_DATABASE_URL not set');
        }

        $em = TestEntityManagerFactory::create($params);
        try {
            $platform = $em->getConnection()->getDatabasePlatform();
        } catch (DBALException $dbalException) {
            $this->markTestSkipped('database not reachable: '.$dbalException->getMessage());
        } finally {
            $em->getConnection()->close();
        }

        if (!$platform instanceof PostgreSQLPlatform) {
            $this->markTestSkipped('REGISTRY_DATABASE_URL is not PostgreSQL');
        }

        $this->params = $params;
    }

    /**
     * Schemas from older ORM versions use a sequence for the id: the upsert
     * draws the id from it.
     */
    public function testSequenceIdGeneratorIsSupported(): void
    {
        $em = $this->sequenceEntityManager();

        try {
            $engine = new DoctrineRegistryEngine($em);
            $engine->registryWrite(1, 'k', 'n', RegistryKeyType::STRING, 'a');
            $engine->registryWrite(1, 'k', 'n', RegistryKeyType::STRING, 'b');
            $engine->registryWrite(2, 'k', 'n', RegistryKeyType::STRING, 'c');

            $this->assertSame([[100, 'b'], [102, 'c']], array_map(
                static fn (array $row): array => [is_numeric($row[0]) ? (int) $row[0] : $row[0], $row[1]],
                $em->getConnection()->fetchAllNumeric('SELECT id, value FROM registry ORDER BY id'),
            ));
        } finally {
            $em->getConnection()->executeStatement('DROP TABLE IF EXISTS registry');
            $em->getConnection()->executeStatement('DROP SEQUENCE IF EXISTS registry_id_seq_test');
            $em->getConnection()->close();
        }
    }

    /**
     * An EntityManager whose registry entity draws its id from the sequence
     * `registry_id_seq_test` (start 100), with freshly created tables.
     */
    private function sequenceEntityManager(): EntityManager
    {
        $em = TestEntityManagerFactory::create($this->params);
        $metadata = $em->getClassMetadata(RegistryKeyEntity::class);
        $metadata->setIdGeneratorType(ClassMetadata::GENERATOR_TYPE_SEQUENCE);
        $metadata->setSequenceGeneratorDefinition(['sequenceName' => 'registry_id_seq_test', 'allocationSize' => '1', 'initialValue' => '100']);
        $metadata->setIdGenerator(new SequenceGenerator('registry_id_seq_test', 1));
        $em->getConnection()->executeStatement('DROP SEQUENCE IF EXISTS registry_id_seq_test');
        TestEntityManagerFactory::recreateSchema($em);

        return $em;
    }
}
