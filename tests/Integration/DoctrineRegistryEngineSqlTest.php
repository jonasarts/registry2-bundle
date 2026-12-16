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

use Doctrine\DBAL\Platforms\DB2Platform;
use Doctrine\ORM\EntityManager;
use jonasarts\Bundle\RegistryBundle\Engine\DoctrineRegistryEngine;
use jonasarts\Bundle\RegistryBundle\Engine\RegistryWriteOutcome;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyEntity;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyEntity;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Tests\Support\QueryLog;
use jonasarts\Bundle\RegistryBundle\Tests\Support\TestEntityManagerFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * DoctrineRegistryEngine on a real (in-memory SQLite) database: writes and
 * deletes go through DBAL and must leave the EntityManager's other pending
 * changes alone; the raw read resolves user 0 in one query.
 */
final class DoctrineRegistryEngineSqlTest extends TestCase
{
    private EntityManager $em;

    private QueryLog $log;

    private DoctrineRegistryEngine $engine;

    protected function setUp(): void
    {
        $this->log = new QueryLog();
        $this->em = TestEntityManagerFactory::sqlite($this->log);
        $this->engine = new DoctrineRegistryEngine($this->em);
        $this->log->reset();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $table): array
    {
        return $this->em->getConnection()->fetchAllAssociative(sprintf('SELECT * FROM %s ORDER BY id', $table));
    }

    /**
     * @return array<string, array{RegistryKeyType, mixed, string}>
     */
    public static function storedFormProvider(): array
    {
        return [
            'string' => [RegistryKeyType::STRING, 'hello', 'hello'],
            'int' => [RegistryKeyType::INTEGER, 42, '42'],
            'bool true' => [RegistryKeyType::BOOLEAN, true, '1'],
            'bool false' => [RegistryKeyType::BOOLEAN, false, ''],
            'float' => [RegistryKeyType::FLOAT, 3.14, '3.14'],
            'null' => [RegistryKeyType::STRING, null, ''],
            'array' => [RegistryKeyType::ARRAY, ['x' => 1], '{"x":1}'],
            'empty object' => [RegistryKeyType::ARRAY, new stdClass(), '{}'],
        ];
    }

    #[DataProvider('storedFormProvider')]
    public function testRegistryWriteStoresTheStringifiedValue(RegistryKeyType $type, mixed $value, string $stored): void
    {
        $this->assertTrue($this->engine->registryWrite(1, 'k', 'n', $type, $value));

        $rows = $this->rows('registry');
        $this->assertCount(1, $rows);
        $this->assertSame($stored, $rows[0]['value']);
        $this->assertSame($type->value, $rows[0]['type']);
        $this->assertSame($stored, $this->engine->registryRead(1, 'k', 'n', $type));
    }

    public function testRegistryWriteUpdatesTheExistingRowIncludingItsType(): void
    {
        $this->engine->registryWrite(1, 'k', 'n', RegistryKeyType::STRING, 'old');
        $this->engine->registryWrite(1, 'k', 'n', RegistryKeyType::INTEGER, 7);

        $rows = $this->rows('registry');
        $this->assertCount(1, $rows);
        $this->assertSame(['i', '7'], [$rows[0]['type'], $rows[0]['value']]);
    }

    public function testRegistryWriteIsOneStatement(): void
    {
        $this->engine->registryWrite(1, 'k', 'n', RegistryKeyType::STRING, 'v');

        $this->assertCount(1, $this->log->sql);
        $this->assertStringContainsString('ON CONFLICT', $this->log->sql[0]);
    }

    public function testRegistryDeleteDeletesOnlyTheMatchingType(): void
    {
        $this->engine->registryWrite(1, 'k', 'n', RegistryKeyType::STRING, 'v');

        $this->assertFalse($this->engine->registryDelete(1, 'k', 'n', RegistryKeyType::INTEGER));
        $this->assertFalse($this->engine->registryDelete(2, 'k', 'n', RegistryKeyType::STRING));
        $this->assertTrue($this->engine->registryDelete(1, 'k', 'n', RegistryKeyType::STRING));
        $this->assertSame([], $this->rows('registry'));
        $this->assertFalse($this->engine->registryDelete(1, 'k', 'n', RegistryKeyType::STRING));
    }

    public function testSystemWriteUpsertsAndSystemDeleteDeletes(): void
    {
        $this->assertTrue($this->engine->systemWrite('k', 'n', RegistryKeyType::ARRAY, ['a' => 1]));
        $this->assertTrue($this->engine->systemWrite('k', 'n', RegistryKeyType::STRING, 'new'));

        $rows = $this->rows('"system"');
        $this->assertCount(1, $rows);
        $this->assertSame(['s', 'new'], [$rows[0]['type'], $rows[0]['value']]);
        $this->assertSame('new', $this->engine->systemRead('k', 'n', RegistryKeyType::STRING));

        $this->assertFalse($this->engine->systemDelete('k', 'n', RegistryKeyType::ARRAY));
        $this->assertTrue($this->engine->systemDelete('k', 'n', RegistryKeyType::STRING));
        $this->assertFalse($this->engine->systemExists('k', 'n', RegistryKeyType::STRING));
    }

    /**
     * Writes and deletes must not flush the EntityManager: a pending insert of
     * another entity and a pending change of another managed entity stay
     * pending (and unwritten) until the application flushes.
     */
    public function testWritesAndDeletesDoNotFlushOtherPendingChanges(): void
    {
        $this->engine->registryWrite(5, 'other', 'n', RegistryKeyType::STRING, 'stored');
        $this->engine->registryWrite(0, 'k', 'n', RegistryKeyType::STRING, 'shared');
        $this->em->clear();

        $foreignInsert = (new SystemKeyEntity())->setKey('pending')->setName('n')->setType(RegistryKeyType::STRING)->setValue('x');
        $this->em->persist($foreignInsert);
        $foreignChange = $this->em->getRepository(RegistryKeyEntity::class)->findOneBy(['user_id' => 5, 'key' => 'other']);
        $this->assertInstanceOf(RegistryKeyEntity::class, $foreignChange);
        $foreignChange->setValue('changed');

        $this->engine->registryWrite(1, 'k', 'n', RegistryKeyType::STRING, 'a');
        $this->engine->registryWriteRaw(2, 'k', 'n', RegistryKeyType::STRING, 'b', null);
        $this->engine->registryWriteRaw(1, 'k', 'n', RegistryKeyType::STRING, 'shared', null);
        $this->engine->registryDelete(2, 'k', 'n', RegistryKeyType::STRING);
        $this->engine->systemWrite('sys', 'n', RegistryKeyType::STRING, 'v');
        $this->engine->systemDelete('sys', 'n', RegistryKeyType::STRING);

        $connection = $this->em->getConnection();
        $this->assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM "system"'));
        $this->assertSame('stored', $connection->fetchOne('SELECT value FROM registry WHERE userid = 5'));

        $unitOfWork = $this->em->getUnitOfWork();
        $this->assertTrue($unitOfWork->isScheduledForInsert($foreignInsert));
        $this->assertTrue($this->em->contains($foreignChange));

        $this->em->flush();

        $this->assertEquals(1, $connection->fetchOne('SELECT COUNT(*) FROM "system"'));
        $this->assertSame('changed', $connection->fetchOne('SELECT value FROM registry WHERE userid = 5'));
    }

    public function testAWriteDetachesTheStaleManagedEntityOfThatEntryOnly(): void
    {
        $this->engine->registryWrite(1, 'k', 'n', RegistryKeyType::STRING, 'old');
        $this->engine->registryWrite(1, 'k', 'other', RegistryKeyType::STRING, 'keep');
        $this->engine->systemWrite('k', 'n', RegistryKeyType::STRING, 'old');

        // load into the identity map
        $this->assertSame('old', $this->engine->registryRead(1, 'k', 'n', RegistryKeyType::STRING));
        $this->assertSame('keep', $this->engine->registryRead(1, 'k', 'other', RegistryKeyType::STRING));
        $this->assertSame('old', $this->engine->systemRead('k', 'n', RegistryKeyType::STRING));
        $other = $this->em->getRepository(RegistryKeyEntity::class)->findOneBy(['user_id' => 1, 'name' => 'other']);
        $this->assertInstanceOf(RegistryKeyEntity::class, $other);

        $this->engine->registryWrite(1, 'k', 'n', RegistryKeyType::STRING, 'new');
        $this->engine->systemWrite('k', 'n', RegistryKeyType::STRING, 'new');

        $this->assertSame('new', $this->engine->registryRead(1, 'k', 'n', RegistryKeyType::STRING));
        $this->assertSame('new', $this->engine->systemRead('k', 'n', RegistryKeyType::STRING));
        $this->assertTrue($this->em->contains($other));

        $this->engine->registryDelete(1, 'k', 'n', RegistryKeyType::STRING);
        $this->assertFalse($this->engine->registryRead(1, 'k', 'n', RegistryKeyType::STRING));
    }

    // --- registryWriteRaw: write with the clean-up against user 0 ---

    public function testWriteRawForUserZeroStoresWithoutComparing(): void
    {
        $this->assertSame(RegistryWriteOutcome::STORED, $this->engine->registryWriteRaw(0, 'k', 'n', RegistryKeyType::STRING, 'v', 'v'));
        $this->assertSame('v', $this->engine->registryRead(0, 'k', 'n', RegistryKeyType::STRING));
    }

    public function testWriteRawEqualToUserZeroDeletesTheUsersValue(): void
    {
        $this->engine->registryWrite(0, 'k', 'n', RegistryKeyType::BOOLEAN, '1');
        $this->engine->registryWrite(7, 'k', 'n', RegistryKeyType::BOOLEAN, '');

        $this->assertSame(RegistryWriteOutcome::REMOVED, $this->engine->registryWriteRaw(7, 'k', 'n', RegistryKeyType::BOOLEAN, '1', null));
        $this->assertFalse($this->engine->registryExists(7, 'k', 'n', RegistryKeyType::BOOLEAN));
        $this->assertSame(RegistryWriteOutcome::UNCHANGED, $this->engine->registryWriteRaw(7, 'k', 'n', RegistryKeyType::BOOLEAN, '1', null));
        $this->assertCount(1, $this->rows('registry'));
    }

    public function testWriteRawDifferentFromUserZeroStores(): void
    {
        $this->engine->registryWrite(0, 'k', 'n', RegistryKeyType::ARRAY, '{}');

        $this->assertSame(RegistryWriteOutcome::STORED, $this->engine->registryWriteRaw(7, 'k', 'n', RegistryKeyType::ARRAY, '[]', null));
        $this->assertSame('[]', $this->engine->registryRead(7, 'k', 'n', RegistryKeyType::ARRAY));
    }

    public function testWriteRawComparesWithTheFallbackOnlyWhenUserZeroHasNoValue(): void
    {
        $this->assertSame(RegistryWriteOutcome::UNCHANGED, $this->engine->registryWriteRaw(7, 'k', 'n', RegistryKeyType::STRING, 'file', 'file'));
        $this->assertSame(RegistryWriteOutcome::STORED, $this->engine->registryWriteRaw(7, 'k', 'n', RegistryKeyType::STRING, 'other', 'file'));
        $this->assertSame(RegistryWriteOutcome::REMOVED, $this->engine->registryWriteRaw(7, 'k', 'n', RegistryKeyType::STRING, 'file', 'file'));

        // user 0's value wins over the fallback
        $this->engine->registryWrite(0, 'k', 'n', RegistryKeyType::STRING, 'db');
        $this->assertSame(RegistryWriteOutcome::STORED, $this->engine->registryWriteRaw(7, 'k', 'n', RegistryKeyType::STRING, 'file', 'file'));
        $this->assertSame(RegistryWriteOutcome::REMOVED, $this->engine->registryWriteRaw(7, 'k', 'n', RegistryKeyType::STRING, 'db', 'file'));
    }

    public function testWriteRawIgnoresAUserZeroValueOfAnotherType(): void
    {
        $this->engine->registryWrite(0, 'k', 'n', RegistryKeyType::STRING, '1');

        $this->assertSame(RegistryWriteOutcome::STORED, $this->engine->registryWriteRaw(7, 'k', 'n', RegistryKeyType::INTEGER, '1', null));
    }

    public function testWriteRawIsOneTransactionWithTwoStatements(): void
    {
        $this->engine->registryWriteRaw(7, 'k', 'n', RegistryKeyType::STRING, 'v', null);

        $this->assertCount(2, $this->log->sql);
        $this->assertStringStartsWith('SELECT', $this->log->sql[0]);
        $this->assertStringStartsWith('INSERT', $this->log->sql[1]);
    }

    public function testWriteRawJoinsAnOpenTransaction(): void
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        $this->engine->registryWriteRaw(7, 'k', 'n', RegistryKeyType::STRING, 'v', null);
        $connection->rollBack();

        $this->assertSame([], $this->rows('registry'));
    }

    // --- registryReadRaw: user and user 0 in one query ---

    public function testReadRawReturnsBothValuesPerEntryInOneQuery(): void
    {
        $this->engine->registryWrite(0, 'ui', 'theme', RegistryKeyType::STRING, 'light');
        $this->engine->registryWrite(\PHP_INT_MAX, 'ui', 'theme', RegistryKeyType::STRING, 'dark');
        $this->engine->registryWrite(0, 'ui', 'size', RegistryKeyType::INTEGER, 12);
        $this->engine->registryWrite(\PHP_INT_MAX, 'ui', 'lang', RegistryKeyType::STRING, 'de');
        $this->engine->registryWrite(\PHP_INT_MAX - 1, 'ui', 'size', RegistryKeyType::INTEGER, 99);
        $this->log->reset();

        $raw = $this->engine->registryReadRaw(\PHP_INT_MAX, [
            'theme' => ['ui', 'theme', RegistryKeyType::STRING],
            'size' => ['ui', 'size', RegistryKeyType::INTEGER],
            'lang' => ['ui', 'lang', RegistryKeyType::STRING],
            'none' => ['ui', 'none', RegistryKeyType::STRING],
            'wrong type' => ['ui', 'theme', RegistryKeyType::INTEGER],
        ]);

        $this->assertCount(1, $this->log->sql);
        $this->assertSame([
            'theme' => ['dark', 'light'],
            'size' => [null, '12'],
            'lang' => ['de', null],
            'none' => [null, null],
            'wrong type' => [null, null],
        ], $raw);
    }

    public function testReadRawForUserZeroReturnsItsValueTwice(): void
    {
        $this->engine->registryWrite(0, 'ui', 'theme', RegistryKeyType::STRING, 'light');

        $this->assertSame([['light', 'light']], $this->engine->registryReadRaw(0, [['ui', 'theme', RegistryKeyType::STRING]]));
    }

    public function testReadRawOfNoEntriesRunsNoQuery(): void
    {
        $this->assertSame([], $this->engine->registryReadRaw(1, []));
        $this->assertSame([], $this->log->sql);
    }

    public function testReadRawSplitsLargeRequestsInChunksOf500(): void
    {
        $entries = [];
        for ($i = 0; $i < 1001; ++$i) {
            $entries[] = ['k', 'n'.$i, RegistryKeyType::STRING];
        }

        $this->engine->registryWrite(0, 'k', 'n1000', RegistryKeyType::STRING, 'last');
        $this->log->reset();

        $raw = $this->engine->registryReadRaw(1, $entries);

        $this->assertCount(3, $this->log->sql);
        $this->assertCount(1001, $raw);
        $this->assertSame([null, 'last'], $raw[1000]);
    }

    // --- 64-bit user ids (UUID-derived ids are mapped onto 0 .. 2^63-1) ---

    /**
     * @return iterable<string, array{int}>
     */
    public static function bigUserIdProvider(): iterable
    {
        yield '2^31 (first id beyond INT)' => [2 ** 31];
        yield '2^32 + 1' => [2 ** 32 + 1];
        yield '2^62 + 1' => [2 ** 62 + 1];
        yield 'PHP_INT_MAX (2^63-1)' => [\PHP_INT_MAX];
    }

    #[DataProvider('bigUserIdProvider')]
    public function testBigUserIdRoundTrip(int $userId): void
    {
        $this->assertFalse($this->engine->registryExists($userId, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertTrue($this->engine->registryWrite($userId, 'ui', 'state', RegistryKeyType::STRING, 'open'));
        $this->assertTrue($this->engine->registryExists($userId, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertSame('open', $this->engine->registryRead($userId, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertSame([['open', null]], $this->engine->registryReadRaw($userId, [['ui', 'state', RegistryKeyType::STRING]]));

        $all = $this->engine->registryAll();
        $this->assertCount(1, $all);
        $this->assertSame($userId, $all[0]->getUserId());

        $this->assertTrue($this->engine->registryDelete($userId, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertFalse($this->engine->registryExists($userId, 'ui', 'state', RegistryKeyType::STRING));
    }

    public function testUsersDifferingOnlyAboveBit31AreIsolated(): void
    {
        // identical low 32 bits; a 32-bit column would truncate/clamp both to the same row
        $userA = (1 << 32) | 7;
        $userB = (2 << 32) | 7;

        $this->engine->registryWrite($userA, 'ui', 'state', RegistryKeyType::STRING, 'a');
        $this->assertFalse($this->engine->registryRead($userB, 'ui', 'state', RegistryKeyType::STRING));

        $this->engine->registryWriteRaw($userB, 'ui', 'state', RegistryKeyType::STRING, 'b', null);

        $this->assertSame('a', $this->engine->registryRead($userA, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertSame([['b', null]], $this->engine->registryReadRaw($userB, [['ui', 'state', RegistryKeyType::STRING]]));

        $this->engine->registryDelete($userA, 'ui', 'state', RegistryKeyType::STRING);
        $this->assertSame('b', $this->engine->registryRead($userB, 'ui', 'state', RegistryKeyType::STRING));
    }

    // --- platforms without a native upsert ---

    /**
     * On a platform other than PostgreSQL, MySQL/MariaDB and SQLite the engine
     * falls back to UPDATE and, if nothing matched, INSERT (here: the DB2
     * platform's SQL against SQLite, which understands it).
     */
    public function testOtherPlatformsUpdateOrInsert(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'registry2-generic-');
        $this->assertIsString($file);

        try {
            TestEntityManagerFactory::recreateSchema($sqlite = TestEntityManagerFactory::create(['driver' => 'pdo_sqlite', 'path' => $file]));
            $sqlite->getConnection()->close();

            $log = new QueryLog();
            $em = TestEntityManagerFactory::create(['driver' => 'pdo_sqlite', 'path' => $file], $log, [
                TestEntityManagerFactory::platformMiddleware(static fn (): DB2Platform => new DB2Platform()),
            ]);
            $engine = new DoctrineRegistryEngine($em);

            $engine->registryWrite(1, 'k', 'n', RegistryKeyType::STRING, 'a');
            $engine->registryWrite(1, 'k', 'n', RegistryKeyType::STRING, 'b');
            $engine->systemWrite('k', 'n', RegistryKeyType::STRING, 'c');

            // (the ORM reads would use DB2's FETCH FIRST, which SQLite lacks)
            $connection = $em->getConnection();
            $this->assertSame([['s', 'b']], $connection->fetchAllNumeric('SELECT type, value FROM registry'));
            $this->assertSame([['s', 'c']], $connection->fetchAllNumeric('SELECT type, value FROM "system"'));
            $this->assertSame(RegistryWriteOutcome::STORED, $engine->registryWriteRaw(2, 'k', 'n', RegistryKeyType::STRING, 'd', null));
            foreach ($log->sql as $sql) {
                $this->assertStringNotContainsString('ON CONFLICT', $sql);
            }

            $em->getConnection()->close();
        } finally {
            @unlink($file);
        }
    }
}
