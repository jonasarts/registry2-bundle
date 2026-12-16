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
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Id\SequenceGenerator;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;
use jonasarts\Bundle\RegistryBundle\Engine\DoctrineRegistryEngine;
use jonasarts\Bundle\RegistryBundle\Engine\WriteOutcome;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyEntity;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyEntity;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Registry\DoctrineRegistry;
use jonasarts\Bundle\RegistryBundle\Tests\Support\QueryLog;
use jonasarts\Bundle\RegistryBundle\Tests\Support\TestEntityManagerFactory;
use jonasarts\Bundle\RegistryBundle\Value\ValueSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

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
 * Also covers the 8.4 write path on the real platforms: the native upserts
 * (`ON CONFLICT` / `ON DUPLICATE KEY UPDATE`), the shared lock on user 0's
 * value, the one-query resolution and that no other pending change is flushed.
 *
 * SQLite is deliberately not the target here: its INTEGER is always 64 bit, so
 * it cannot reveal a too-narrow column mapping.
 *
 * @phpstan-import-type Params from DriverManager
 */
class DoctrineRegistryIntegrationTest extends TestCase
{
    private EntityManager $em;

    private DoctrineRegistryEngine $engine;

    private QueryLog $log;

    /** @var Params */
    private array $params;

    protected function setUp(): void
    {
        $url = getenv('REGISTRY_DATABASE_URL');
        if (false === $url || '' === $url) {
            $this->markTestSkipped('REGISTRY_DATABASE_URL not set');
        }

        $params = (new DsnParser(['pdo-mysql' => 'pdo_mysql', 'pdo-pgsql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']))->parse($url);

        $this->params = $params;
        $this->log = new QueryLog();
        $this->em = TestEntityManagerFactory::create($params, $this->log);
        try {
            $this->em->getConnection()->getNativeConnection(); // opens the connection
        } catch (DBALException $dbalException) {
            $this->markTestSkipped('database not reachable: '.$dbalException->getMessage());
        }

        TestEntityManagerFactory::recreateSchema($this->em);

        $this->engine = new DoctrineRegistryEngine($this->em);
        $this->log->reset();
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

    public function testUpsertUsesTheNativeStatementAndUpdatesInPlace(): void
    {
        $this->engine->registryWrite(\PHP_INT_MAX, 'ui', 'state', RegistryKeyType::STRING, 'a');
        $this->engine->registryWrite(\PHP_INT_MAX, 'ui', 'state', RegistryKeyType::INTEGER, 5);
        $this->engine->systemWrite('ui', 'state', RegistryKeyType::STRING, 'a');
        $this->engine->systemWrite('ui', 'state', RegistryKeyType::STRING, 'b');

        $this->assertCount(4, $this->log->sql);
        $native = $this->em->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'ON CONFLICT' : 'ON DUPLICATE KEY UPDATE';
        foreach ($this->log->sql as $sql) {
            $this->assertStringContainsString($native, $sql);
        }

        $connection = $this->em->getConnection();
        $this->assertSame([['i', '5']], $connection->fetchAllNumeric('SELECT type, value FROM registry'));
        $this->assertEquals(1, $connection->fetchOne('SELECT COUNT(*) FROM '.$connection->getDatabasePlatform()->quoteSingleIdentifier('system')));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function userProvider(): iterable
    {
        yield '2^62 + 1' => [2 ** 62 + 1];
        yield 'PHP_INT_MAX (2^63-1)' => [\PHP_INT_MAX];
    }

    #[DataProvider('userProvider')]
    public function testWriteRawCleansUpAgainstUserZero(int $userId): void
    {
        $this->engine->registryWrite(0, 'grid', 'cols', RegistryKeyType::ARRAY, '{}');

        $this->assertSame(WriteOutcome::UNCHANGED, $this->engine->registryWriteRaw($userId, 'grid', 'cols', RegistryKeyType::ARRAY, '{}', null));
        $this->assertSame(WriteOutcome::STORED, $this->engine->registryWriteRaw($userId, 'grid', 'cols', RegistryKeyType::ARRAY, '[]', null));
        $this->assertSame([['[]', '{}']], $this->engine->registryReadRaw($userId, [['grid', 'cols', RegistryKeyType::ARRAY]]));
        $this->assertSame(WriteOutcome::REMOVED, $this->engine->registryWriteRaw($userId, 'grid', 'cols', RegistryKeyType::ARRAY, '{}', null));
        $this->assertSame([[null, '{}']], $this->engine->registryReadRaw($userId, [['grid', 'cols', RegistryKeyType::ARRAY]]));

        // without a value of user 0: the fallback (defaults file) is the reference
        $this->assertSame(WriteOutcome::UNCHANGED, $this->engine->registryWriteRaw($userId, 'grid', 'other', RegistryKeyType::STRING, 'x', 'x'));
        $this->assertSame(WriteOutcome::STORED, $this->engine->registryWriteRaw($userId, 'grid', 'other', RegistryKeyType::STRING, 'y', 'x'));
    }

    public function testWriteRawLocksUserZerosRowAndIsOneTransaction(): void
    {
        $this->engine->registryWriteRaw(\PHP_INT_MAX, 'k', 'n', RegistryKeyType::STRING, 'v', null);

        $this->assertCount(2, $this->log->sql);
        $lock = $this->em->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'FOR SHARE' : 'LOCK IN SHARE MODE';
        $this->assertStringEndsWith($lock, $this->log->sql[0]);
        $this->assertFalse($this->em->getConnection()->isTransactionActive());
    }

    public function testWriteRawInsideAnOpenTransactionUsesASavepoint(): void
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        $this->engine->registryWriteRaw(\PHP_INT_MAX, 'k', 'n', RegistryKeyType::STRING, 'v', null);
        $this->assertTrue($connection->isTransactionActive());
        $connection->rollBack();

        $this->assertSame([[null, null]], $this->engine->registryReadRaw(\PHP_INT_MAX, [['k', 'n', RegistryKeyType::STRING]]));
    }

    public function testResolveManyIsOneQuery(): void
    {
        $user = 2 ** 62 + 1;
        $registry = new DoctrineRegistry($this->em);
        $registry->registryWrite(0, 'ui', 'theme', 's', 'light');
        $registry->registryWrite($user, 'ui', 'theme', 's', 'dark');
        $registry->registryWrite(0, 'grid', 'cols', 'a', ['filters' => new stdClass()]);
        $this->log->reset();

        $resolved = $registry->registryResolveMany($user, [
            'theme' => ['ui', 'theme', 's'],
            'cols' => ['grid', 'cols', 'a'],
            'none' => ['ui', 'none', 's'],
        ], json_objects: true);

        $this->assertCount(1, $this->log->sql);
        $this->assertSame(['dark', ValueSource::USER, 'light'], [$resolved['theme']->value, $resolved['theme']->source, $resolved['theme']->userZeroRaw]);
        $this->assertSame(ValueSource::USER_ZERO, $resolved['cols']->source);
        $this->assertSame('{"filters":{}}', json_encode($resolved['cols']->value));
        $this->assertSame(ValueSource::NONE, $resolved['none']->source);
    }

    public function testWritesDoNotFlushOtherPendingChanges(): void
    {
        $pending = (new SystemKeyEntity())->setKey('pending')->setName('n')->setType(RegistryKeyType::STRING)->setValue('x');
        $this->em->persist($pending);

        $registry = new DoctrineRegistry($this->em);
        $registry->registryWrite(\PHP_INT_MAX, 'k', 'n', 's', 'v');
        $registry->registryDelete(\PHP_INT_MAX, 'k', 'n', 's');
        $registry->systemWrite('k', 'n', 's', 'v');

        $connection = $this->em->getConnection();
        $system = $connection->getDatabasePlatform()->quoteSingleIdentifier('system');
        $this->assertEquals(0, $connection->fetchOne(sprintf("SELECT COUNT(*) FROM %s WHERE systemkey = 'pending'", $system)));
        $this->assertTrue($this->em->getUnitOfWork()->isScheduledForInsert($pending));

        $this->em->flush();
        $this->assertEquals(1, $connection->fetchOne(sprintf("SELECT COUNT(*) FROM %s WHERE systemkey = 'pending'", $system)));
    }

    /**
     * Schemas from older ORM versions use a sequence for the id (PostgreSQL):
     * the upsert draws the id from it.
     */
    public function testSequenceIdGeneratorIsSupported(): void
    {
        if (!$this->em->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->markTestSkipped('sequences: PostgreSQL only');
        }

        $this->em->getConnection()->close();
        $em = TestEntityManagerFactory::create($this->params);
        $metadata = $em->getClassMetadata(RegistryKeyEntity::class);
        $metadata->setIdGeneratorType(ClassMetadata::GENERATOR_TYPE_SEQUENCE);
        $metadata->setSequenceGeneratorDefinition(['sequenceName' => 'registry_id_seq_test', 'allocationSize' => '1', 'initialValue' => '100']);
        $metadata->setIdGenerator(new SequenceGenerator('registry_id_seq_test', 1));
        $em->getConnection()->executeStatement('DROP SEQUENCE IF EXISTS registry_id_seq_test');
        TestEntityManagerFactory::recreateSchema($em);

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
}
