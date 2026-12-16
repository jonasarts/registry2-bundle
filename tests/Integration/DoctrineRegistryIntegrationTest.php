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

use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\BigIntType;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use jonasarts\Bundle\RegistryBundle\Engine\DoctrineRegistryEngine;
use jonasarts\Bundle\RegistryBundle\Engine\RegistryWriteOutcome;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyEntity;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyEntity;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Registry\DoctrineRegistry;
use jonasarts\Bundle\RegistryBundle\Tests\Support\QueryLog;
use jonasarts\Bundle\RegistryBundle\Tests\Support\TestEntityManagerFactory;
use jonasarts\Bundle\RegistryBundle\Value\RegistryValueSource;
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
 * PostgreSQL-only cases live in DoctrinePostgreSqlIntegrationTest, so this
 * class runs without a skip on every platform (CI: --fail-on-skipped).
 *
 * WARNING: the `registry` and `system` tables of that database are dropped and
 * recreated. Point it at a throwaway database only.
 *
 * Also covers the 8.4 write path on the real platforms: the native upserts
 * (`ON CONFLICT` / `ON DUPLICATE KEY UPDATE`), the shared lock on user 0's
 * value, the one-query resolution and that no other pending change is flushed,
 * and since 9.1 the name listing (one query on the unique index).
 *
 * SQLite is deliberately not the target here: its INTEGER is always 64 bit, so
 * it cannot reveal a too-narrow column mapping.
 */
class DoctrineRegistryIntegrationTest extends TestCase
{
    private EntityManager $em;

    private DoctrineRegistryEngine $engine;

    private QueryLog $log;

    protected function setUp(): void
    {
        $params = TestEntityManagerFactory::databaseParams();
        if (null === $params) {
            $this->markTestSkipped('REGISTRY_DATABASE_URL not set');
        }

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

        $this->assertSame(RegistryWriteOutcome::UNCHANGED, $this->engine->registryWriteRaw($userId, 'grid', 'cols', RegistryKeyType::ARRAY, '{}', null));
        $this->assertSame(RegistryWriteOutcome::STORED, $this->engine->registryWriteRaw($userId, 'grid', 'cols', RegistryKeyType::ARRAY, '[]', null));
        $this->assertSame([['[]', '{}']], $this->engine->registryReadRaw($userId, [['grid', 'cols', RegistryKeyType::ARRAY]]));
        $this->assertSame(RegistryWriteOutcome::REMOVED, $this->engine->registryWriteRaw($userId, 'grid', 'cols', RegistryKeyType::ARRAY, '{}', null));
        $this->assertSame([[null, '{}']], $this->engine->registryReadRaw($userId, [['grid', 'cols', RegistryKeyType::ARRAY]]));

        // without a value of user 0: the fallback (defaults file) is the reference
        $this->assertSame(RegistryWriteOutcome::UNCHANGED, $this->engine->registryWriteRaw($userId, 'grid', 'other', RegistryKeyType::STRING, 'x', 'x'));
        $this->assertSame(RegistryWriteOutcome::STORED, $this->engine->registryWriteRaw($userId, 'grid', 'other', RegistryKeyType::STRING, 'y', 'x'));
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

    /**
     * The caller's default: compared atomically (one transaction, user 0's row
     * locked), resolved in one query, for 64-bit user ids.
     */
    #[DataProvider('userProvider')]
    public function testWriteDefaultCleansUpAgainstTheCallersDefault(int $userId): void
    {
        $registry = new DoctrineRegistry($this->em);
        $lock = $this->em->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'FOR SHARE' : 'LOCK IN SHARE MODE';

        $this->log->reset();
        $this->assertFalse($registry->registryWriteDefault($userId, 'grid', 'cols', 'a', new stdClass(), new stdClass()));
        $this->assertCount(2, $this->log->sql);
        $this->assertStringEndsWith($lock, $this->log->sql[0]);

        $this->assertTrue($registry->registryWriteDefault($userId, 'grid', 'cols', 'a', [], new stdClass()));
        $this->assertSame([['[]', null]], $this->engine->registryReadRaw($userId, [['grid', 'cols', RegistryKeyType::ARRAY]]));
        $this->assertTrue($registry->registryWriteDefault($userId, 'grid', 'cols', 'a', new stdClass(), new stdClass()));
        $this->assertSame([[null, null]], $this->engine->registryReadRaw($userId, [['grid', 'cols', RegistryKeyType::ARRAY]]));
        $this->assertFalse($this->em->getConnection()->isTransactionActive());

        // user 0's value comes before the caller's default
        $registry->registryWrite(0, 'ui', 'flag', 'b', true);
        $this->assertTrue($registry->registryWriteDefault($userId, 'ui', 'flag', 'b', false, false));
        $this->assertTrue($registry->registryWriteDefault($userId, 'ui', 'flag', 'b', '1', false));
        $this->assertFalse($registry->registryExists($userId, 'ui', 'flag', 'b'));

        $this->log->reset();
        $resolved = $registry->registryResolveManyDefault($userId, [
            'cols' => ['grid', 'cols', 'a', ['filters' => new stdClass()]],
            'flag' => ['ui', 'flag', 'b', false],
            'none' => ['ui', 'none', 's'],
        ], json_objects: true);
        $this->assertCount(1, $this->log->sql);
        $this->assertSame([RegistryValueSource::CALLER_DEFAULT, '{"filters":{}}'], [$resolved['cols']->source, json_encode($resolved['cols']->value)]);
        $this->assertSame([true, RegistryValueSource::USER_ZERO], [$resolved['flag']->value, $resolved['flag']->source]);
        $this->assertSame(RegistryValueSource::NONE, $resolved['none']->source);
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
        $this->assertSame(['dark', RegistryValueSource::USER, 'light'], [$resolved['theme']->value, $resolved['theme']->source, $resolved['theme']->userZeroRaw]);
        $this->assertSame(RegistryValueSource::USER_ZERO, $resolved['cols']->source);
        $this->assertSame('{"filters":{}}', json_encode($resolved['cols']->value));
        $this->assertSame(RegistryValueSource::NONE, $resolved['none']->source);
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
     * registryNames(): only the user's own names of exactly this key, sorted;
     * 64-bit user ids; user 0 without fallback; no system values.
     */
    public function testNamesListTheUsersOwnNamesOfTheKey(): void
    {
        $user = 2 ** 62 + 1;
        $low = 1; // same low 32 bits as $user
        $registry = new DoctrineRegistry($this->em);
        $registry->registryWrite($user, 'display', 'node.2.field.10', 's', 'x');
        $registry->registryWrite($user, 'display', 'node.10.field.2', 'i', 4);
        $registry->registryWrite($user, 'display', 'empty', 's', '');
        $registry->registryWrite(0, 'display', 'shared', 's', 'x');
        $registry->registryWrite($low, 'display', 'low', 's', 'x');
        $registry->registryWrite(\PHP_INT_MAX, 'display', 'max', 's', 'x');
        $registry->registryWrite($user, 'displays', 'other.hive', 's', 'x');
        $registry->systemWrite('display', 'system', 's', 'x');
        $registry->systemWrite('display', 'mail.host', 's', 'x');
        $registry->systemWrite('displays', 'other.system', 's', 'x');
        $this->log->reset();

        $this->assertSame(['empty', 'node.10.field.2', 'node.2.field.10'], $registry->registryNames($user, 'display'));
        $this->assertCount(1, $this->log->sql);

        $this->assertSame(['shared'], $registry->registryNames(0, 'display'));
        $this->assertSame(['low'], $registry->registryNames($low, 'display'));
        $this->assertSame(['max'], $registry->registryNames(\PHP_INT_MAX, 'display'));
        $this->assertSame(['other.hive'], $registry->registryNames($user, 'displays'));
        $this->assertSame([], $registry->registryNames($user + 1, 'display'));
        $this->assertSame([], $registry->registryNames($user, 'none'));

        // the system scope: its own names, one query, no user values
        $this->log->reset();
        $this->assertSame(['mail.host', 'system'], $registry->systemNames('display'));
        $this->assertCount(1, $this->log->sql);
        $this->assertSame(['other.system'], $registry->systemNames('displays'));
        $this->assertSame([], $registry->systemNames('none'));

        // a value equal to user 0's is cleaned up and no longer listed
        $registry->registryWrite($user, 'display', 'shared', 's', 'own');
        $this->assertSame(['empty', 'node.10.field.2', 'node.2.field.10', 'shared'], $registry->registryNames($user, 'display'));
        $registry->registryWrite($user, 'display', 'shared', 's', 'x');
        $this->assertSame(['empty', 'node.10.field.2', 'node.2.field.10'], $registry->registryNames($user, 'display'));
    }

    /**
     * The key matches like it does for registryRead() / systemRead(): the database collation
     * decides (MariaDB's default is case-insensitive, PostgreSQL's is not).
     */
    public function testNamesMatchTheKeyLikeRegistryExists(): void
    {
        $registry = new DoctrineRegistry($this->em);
        $registry->registryWrite(7, 'Display', 'n', 's', 'x');

        $registry->systemWrite('Display', 'm', 's', 'x');

        foreach (['Display', 'display', 'DISPLAY'] as $key) {
            $this->assertSame($registry->registryExists(7, $key, 'n', 's') ? ['n'] : [], $registry->registryNames(7, $key), $key);
            $this->assertSame($registry->systemExists($key, 'm', 's') ? ['m'] : [], $registry->systemNames($key), $key);
        }
    }

    /**
     * The listing queries can use the unique indexes: (userid, registrykey,
     * name) for registryNames(), (systemkey, name) for systemNames().
     */
    public function testNamesQueriesUseTheUniqueIndexes(): void
    {
        $registry = new DoctrineRegistry($this->em);
        $registry->registryWrite(2 ** 40, 'display', 'n', 's', 'x');
        $registry->systemWrite('display', 'n', 's', 'x');
        $this->log->reset();
        $registry->registryNames(2 ** 40, 'display');
        $registry->systemNames('display');
        $this->assertCount(2, $this->log->sql);

        $this->assertIndexLookup($this->log->sql[0], [2 ** 40, 'display'], [ParameterType::INTEGER, ParameterType::STRING], 'uix_userid_key_name', 2);
        $this->assertIndexLookup($this->log->sql[1], ['display'], [ParameterType::STRING], 'uix_key_name', 1);
    }

    /**
     * EXPLAIN shows a lookup on $index with all conditions as index
     * conditions (not a filter over a full index scan).
     *
     * @param list<int|string>    $params
     * @param list<ParameterType> $types
     */
    private function assertIndexLookup(string $sql, array $params, array $types, string $index, int $conditions): void
    {
        $connection = $this->em->getConnection();
        $explain = 'EXPLAIN '.$sql;

        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            // a table this small is scanned anyway; forbid that to see the index
            $connection->executeStatement('SET enable_seqscan = off');
            try {
                $plan = implode("\n", array_filter($connection->fetchFirstColumn($explain, $params, $types), is_string(...)));
            } finally {
                $connection->executeStatement('RESET enable_seqscan');
            }

            $this->assertMatchesRegularExpression('/Index (Only )?Scan using '.$index.' /', $plan, $sql);
            $this->assertMatchesRegularExpression(2 === $conditions
                ? '/Index Cond: \(\(userid = [^)]*\) AND \(\(?registrykey\)?(::text)? = /'
                : '/Index Cond: \(\(?systemkey\)?(::text)? = /', $plan, $sql);
            $this->assertStringNotContainsString('Filter:', $plan, $sql);

            return;
        }

        $row = $connection->fetchAssociative($explain, $params, $types);
        $this->assertIsArray($row);
        $this->assertSame([$index, 'ref', implode(',', array_fill(0, $conditions, 'const'))], [$row['key'], $row['type'], $row['ref']], $sql);
    }
}
