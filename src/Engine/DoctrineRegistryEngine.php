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

namespace jonasarts\Bundle\RegistryBundle\Engine;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectRepository;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyEntity as RegKey;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyEntity as SysKey;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use JsonException;

/**
 * DoctrineRegistryEngine.
 *
 * Reads go through the ORM repositories; writes and deletes go through DBAL
 * (an upsert on the unique index, resp. a DELETE), so they never flush the
 * EntityManager: pending changes of other entities stay pending. A managed
 * registry or system entity of the written entry is detached afterwards, so a
 * later read in the same request does not see a stale copy.
 *
 * Final since 9.0. Type-hint and mock RegistryEngineInterface.
 */
final class DoctrineRegistryEngine implements AtomicRegistryEngineInterface, ListingRegistryEngineInterface
{
    use StringifyValue;

    /** entries per query of registryReadRaw() (4 parameters each) */
    private const int READ_CHUNK = 500;

    /**
     * @var ObjectRepository<RegKey> doctrine repository for registry keys
     */
    private readonly ObjectRepository $registry;

    /**
     * @var ObjectRepository<SysKey> doctrine repository for system keys
     */
    private readonly ObjectRepository $system;

    /**
     * @var array<class-string, array{table: string, columns: array<string, string>, sequence: ?string}>
     */
    private array $tables = [];

    /**
     * Constructor.
     */
    public function __construct(/**
     * @var EntityManagerInterface entity manager
     */
        private readonly EntityManagerInterface $em)
    {
        // get repositories
        $this->registry = $this->em->getRepository(RegKey::class);
        $this->system = $this->em->getRepository(SysKey::class);
    }

    /**
     * exists.
     */
    public function registryExists(int $user_id, string $key, string $name, RegistryKeyType $type): bool
    {
        return $this->registry->findOneBy(['user_id' => $user_id, 'key' => $key, 'name' => $name, 'type' => $type->value]) instanceof RegKey;
    }

    /**
     * del.
     */
    public function registryDelete(int $user_id, string $key, string $name, RegistryKeyType $type): bool
    {
        $deleted = $this->delete(RegKey::class, ['user_id' => $user_id, 'key' => $key, 'name' => $name, 'type' => $type->value]);
        $this->detachRegistryKey($user_id, $key, $name);

        return $deleted > 0;
    }

    /**
     * get.
     */
    public function registryRead(int $user_id, string $key, string $name, RegistryKeyType $type): bool|string
    {
        $entity = $this->registry->findOneBy(['user_id' => $user_id, 'key' => $key, 'name' => $name, 'type' => $type->value]);

        if ($entity instanceof RegKey) {
            return $entity->getValue();
        }

        return false;
    }

    /**
     * set.
     *
     * @throws JsonException
     */
    public function registryWrite(int $user_id, string $key, string $name, RegistryKeyType $type, mixed $value): bool
    {
        $this->upsert(RegKey::class, ['user_id' => $user_id, 'key' => $key, 'name' => $name], $type, $this->stringify($value));
        $this->detachRegistryKey($user_id, $key, $name);

        return true;
    }

    /**
     * One query (per 500 entries): a UNION ALL of one indexed lookup per entry,
     * each for `userid IN (:user_id, 0)`.
     *
     * @template K of array-key
     *
     * @param array<K, array{string, string, RegistryKeyType}> $entries
     *
     * @return array<K, array{?string, ?string}>
     */
    public function registryReadRaw(int $user_id, array $entries): array
    {
        /** @var array<K, string> $own */
        $own = [];
        /** @var array<K, string> $shared */
        $shared = [];

        $table = $this->table(RegKey::class);
        $c = $table['columns'];
        $connection = $this->em->getConnection();

        foreach (array_chunk(array_keys($entries), self::READ_CHUNK) as $indexes) {
            $selects = [];
            $params = [];
            $types = [];
            foreach ($indexes as $position => $index) {
                [$key, $name, $type] = $entries[$index];
                $selects[] = sprintf(
                    'SELECT %d AS idx, %s AS uid, %s AS val FROM %s WHERE %s IN (?, 0) AND %s = ? AND %s = ? AND %s = ?',
                    $position, $c['user_id'], $c['value'], $table['table'], $c['user_id'], $c['key'], $c['name'], $c['type'],
                );
                array_push($params, $user_id, $key, $name, $type->value);
                array_push($types, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING);
            }

            foreach ($connection->fetchAllAssociative(implode(' UNION ALL ', $selects), $params, $types) as $row) {
                $position = $row['idx'];
                $uid = $row['uid'];
                $value = $row['val'];
                if (!is_numeric($position) || !isset($indexes[(int) $position]) || !is_numeric($uid) || !is_string($value)) {
                    continue;
                }

                $index = $indexes[(int) $position];
                // BIGINT may come back as a string; compare as string, no int overflow
                if ('0' === (string) $uid) {
                    $shared[$index] = $value;
                }

                if ('0' !== (string) $uid || 0 === $user_id) {
                    $own[$index] = $value;
                }
            }
        }

        $result = [];
        foreach (array_keys($entries) as $index) {
            $result[$index] = [$own[$index] ?? null, $shared[$index] ?? null];
        }

        return $result;
    }

    /**
     * One transaction: user 0's value is read with a shared lock (PostgreSQL
     * `FOR SHARE`, MySQL/MariaDB `LOCK IN SHARE MODE`), then the user's value is
     * deleted or upserted. Inside an open transaction of the application this
     * runs in a savepoint (or, without savepoint support, as part of it).
     */
    public function registryWriteRaw(int $user_id, string $key, string $name, RegistryKeyType $type, string $raw, ?string $fallback_raw): RegistryWriteOutcome
    {
        $coordinates = ['user_id' => $user_id, 'key' => $key, 'name' => $name];

        if (0 === $user_id) {
            $this->upsert(RegKey::class, $coordinates, $type, $raw);
            $this->detachRegistryKey($user_id, $key, $name);

            return RegistryWriteOutcome::STORED;
        }

        $connection = $this->em->getConnection();
        $table = $this->table(RegKey::class);
        $c = $table['columns'];

        $outcome = $this->atomically($connection, function (Connection $connection) use ($table, $c, $coordinates, $type, $raw, $fallback_raw): RegistryWriteOutcome {
            $platform = $connection->getDatabasePlatform();
            $lock = match (true) {
                $platform instanceof PostgreSQLPlatform => ' FOR SHARE',
                $platform instanceof AbstractMySQLPlatform => ' LOCK IN SHARE MODE',
                default => '',
            };

            $shared = $connection->fetchOne(
                sprintf('SELECT %s FROM %s WHERE %s = 0 AND %s = ? AND %s = ? AND %s = ?%s', $c['value'], $table['table'], $c['user_id'], $c['key'], $c['name'], $c['type'], $lock),
                [$coordinates['key'], $coordinates['name'], $type->value],
            );
            $reference = is_string($shared) ? $shared : $fallback_raw;

            if ($reference === $raw) {
                $deleted = $this->delete(RegKey::class, $coordinates + ['type' => $type->value]);

                return $deleted > 0 ? RegistryWriteOutcome::REMOVED : RegistryWriteOutcome::UNCHANGED;
            }

            $this->upsert(RegKey::class, $coordinates, $type, $raw);

            return RegistryWriteOutcome::STORED;
        });

        $this->detachRegistryKey($user_id, $key, $name);

        return $outcome;
    }

    /**
     * One query on the unique index (userid, registrykey, name), through DBAL:
     * no hydration, nothing flushed.
     *
     * @return list<string>
     */
    public function registryNames(int $user_id, string $key): array
    {
        $table = $this->table(RegKey::class);
        $c = $table['columns'];

        $names = $this->em->getConnection()->fetchFirstColumn(
            sprintf('SELECT %s FROM %s WHERE %s = ? AND %s = ?', $c['name'], $table['table'], $c['user_id'], $c['key']),
            [$user_id, $key],
            [ParameterType::INTEGER, ParameterType::STRING],
        );

        return array_values(array_filter($names, is_string(...)));
    }

    /**
     * One query on the unique index (systemkey, name), through DBAL.
     *
     * @return list<string>
     */
    public function systemNames(string $key): array
    {
        $table = $this->table(SysKey::class);
        $c = $table['columns'];

        $names = $this->em->getConnection()->fetchFirstColumn(
            sprintf('SELECT %s FROM %s WHERE %s = ?', $c['name'], $table['table'], $c['key']),
            [$key],
            [ParameterType::STRING],
        );

        return array_values(array_filter($names, is_string(...)));
    }

    /**
     * @return array<int, RegKey>
     */
    public function registryAll(): array
    {
        /** @var array<int, RegKey> $entities */
        $entities = $this->em
            ->getRepository(RegKey::class)
            ->findAll();

        return $entities;
    }

    /**
     * exists.
     */
    public function systemExists(string $key, string $name, RegistryKeyType $type): bool
    {
        return $this->system->findOneBy(['key' => $key, 'name' => $name, 'type' => $type->value]) instanceof SysKey;
    }

    /**
     * del.
     */
    public function systemDelete(string $key, string $name, RegistryKeyType $type): bool
    {
        $deleted = $this->delete(SysKey::class, ['key' => $key, 'name' => $name, 'type' => $type->value]);
        $this->detachSystemKey($key, $name);

        return $deleted > 0;
    }

    /**
     * get.
     */
    public function systemRead(string $key, string $name, RegistryKeyType $type): bool|string
    {
        $entity = $this->system->findOneBy(['key' => $key, 'name' => $name, 'type' => $type->value]);

        if ($entity instanceof SysKey) {
            return $entity->getValue();
        }

        return false;
    }

    /**
     * set.
     *
     * @throws JsonException
     */
    public function systemWrite(string $key, string $name, RegistryKeyType $type, mixed $value): bool
    {
        $this->upsert(SysKey::class, ['key' => $key, 'name' => $name], $type, $this->stringify($value));
        $this->detachSystemKey($key, $name);

        return true;
    }

    /**
     * @return array<int, SysKey>
     */
    public function systemAll(): array
    {
        /** @var array<int, SysKey> $entities */
        $entities = $this->em
            ->getRepository(SysKey::class)
            ->findAll();

        return $entities;
    }

    /**
     * Table and quoted column names from the ORM mapping (naming strategy,
     * quoting and id generator included).
     *
     * @param class-string<RegKey|SysKey> $class
     *
     * @return array{table: string, columns: array<string, string>, sequence: ?string}
     */
    private function table(string $class): array
    {
        if (isset($this->tables[$class])) {
            return $this->tables[$class];
        }

        $metadata = $this->em->getClassMetadata($class);
        $platform = $this->em->getConnection()->getDatabasePlatform();
        $quoting = $this->em->getConfiguration()->getQuoteStrategy();

        $columns = [];
        foreach ($metadata->getFieldNames() as $field) {
            $columns[$field] = $quoting->getColumnName($field, $metadata, $platform);
        }

        $sequence = $metadata->isIdGeneratorSequence()
            ? $quoting->getSequenceName($metadata->sequenceGeneratorDefinition, $metadata, $platform)
            : null;

        return $this->tables[$class] = [
            'table' => $quoting->getTableName($metadata, $platform),
            'columns' => $columns,
            'sequence' => $sequence,
        ];
    }

    /**
     * Insert the entry or, if its unique key exists, update type and value:
     * `ON CONFLICT … DO UPDATE` (PostgreSQL, SQLite), `ON DUPLICATE KEY UPDATE`
     * (MySQL, MariaDB), otherwise UPDATE and, if nothing matched, INSERT in a
     * transaction.
     *
     * @param class-string<RegKey|SysKey> $class
     * @param array<string, int|string>   $coordinates field => value of the unique key
     */
    private function upsert(string $class, array $coordinates, RegistryKeyType $type, string $value): void
    {
        $connection = $this->em->getConnection();
        $platform = $connection->getDatabasePlatform();
        $table = $this->table($class);
        $c = $table['columns'];

        $values = $coordinates + ['type' => $type->value, 'value' => $value];
        $types = array_map(static fn (int|string $v): ParameterType => is_int($v) ? ParameterType::INTEGER : ParameterType::STRING, array_values($values));

        $conflict = implode(', ', array_map(static fn (string $field): string => $c[$field], array_keys($coordinates)));

        if (!$platform instanceof PostgreSQLPlatform && !$platform instanceof SQLitePlatform && !$platform instanceof AbstractMySQLPlatform) {
            $this->atomically($connection, function (Connection $connection) use ($table, $c, $coordinates, $type, $value, $values, $types): void {
                $where = implode(' AND ', array_map(static fn (string $field): string => $c[$field].' = ?', array_keys($coordinates)));
                $updated = $connection->executeStatement(
                    sprintf('UPDATE %s SET %s = ?, %s = ? WHERE %s', $table['table'], $c['type'], $c['value'], $where),
                    [$type->value, $value, ...array_values($coordinates)],
                    [ParameterType::STRING, ParameterType::STRING, ...array_slice($types, 0, \count($coordinates))],
                );

                if (0 === (int) $updated) {
                    $this->insert($connection, $table, $values, $types, '');
                }
            });

            return;
        }

        if ($platform instanceof AbstractMySQLPlatform) {
            // the new values as parameters again: VALUES() is deprecated in MySQL 8.0.20+, MariaDB lacks the alias form
            $this->insert($connection, $table, $values, $types, sprintf(' ON DUPLICATE KEY UPDATE %s = ?, %s = ?', $c['type'], $c['value']), [$type->value, $value]);

            return;
        }

        $this->insert($connection, $table, $values, $types, sprintf(' ON CONFLICT (%3$s) DO UPDATE SET %1$s = EXCLUDED.%1$s, %2$s = EXCLUDED.%2$s', $c['type'], $c['value'], $conflict));
    }

    /**
     * Run $operation in a transaction; inside an open transaction on a platform
     * without savepoints, run it as part of that transaction.
     *
     * @template T
     *
     * @param Closure(Connection): T $operation
     *
     * @return T
     */
    private function atomically(Connection $connection, Closure $operation): mixed
    {
        if ($connection->isTransactionActive() && !$connection->getDatabasePlatform()->supportsSavepoints()) {
            return $operation($connection);
        }

        return $connection->transactional($operation);
    }

    /**
     * @param array{table: string, columns: array<string, string>, sequence: ?string} $table
     * @param array<string, int|string>                                               $values        field => value
     * @param list<ParameterType>                                                     $types
     * @param list<string>                                                            $suffix_params string parameters of $suffix
     */
    private function insert(Connection $connection, array $table, array $values, array $types, string $suffix, array $suffix_params = []): void
    {
        if (null !== $table['sequence']) {
            $id = $connection->fetchOne($connection->getDatabasePlatform()->getSequenceNextValSQL($table['sequence']));
            $values = ['id' => (int) (is_numeric($id) ? $id : 0)] + $values;
            array_unshift($types, ParameterType::INTEGER);
        }

        $columns = implode(', ', array_map(static fn (string $field): string => $table['columns'][$field], array_keys($values)));
        $placeholders = implode(', ', array_fill(0, \count($values), '?'));

        $connection->executeStatement(
            sprintf('INSERT INTO %s (%s) VALUES (%s)%s', $table['table'], $columns, $placeholders, $suffix),
            [...array_values($values), ...$suffix_params],
            [...$types, ...array_fill(0, \count($suffix_params), ParameterType::STRING)],
        );
    }

    /**
     * @param class-string<RegKey|SysKey> $class
     * @param array<string, int|string>   $match field => value
     */
    private function delete(string $class, array $match): int
    {
        $table = $this->table($class);
        $where = implode(' AND ', array_map(static fn (string $field): string => $table['columns'][$field].' = ?', array_keys($match)));

        return (int) $this->em->getConnection()->executeStatement(
            sprintf('DELETE FROM %s WHERE %s', $table['table'], $where),
            array_values($match),
            array_map(static fn (int|string $v): ParameterType => is_int($v) ? ParameterType::INTEGER : ParameterType::STRING, array_values($match)),
        );
    }

    /**
     * Detach a managed registry entity of this entry (written past the ORM), so
     * the next read loads the stored state instead of the identity map's copy.
     */
    private function detachRegistryKey(int $user_id, string $key, string $name): void
    {
        $unitOfWork = $this->em->getUnitOfWork();
        foreach ($unitOfWork->getIdentityMap()[$this->em->getClassMetadata(RegKey::class)->rootEntityName] ?? [] as $entity) {
            if ($entity instanceof RegKey && !$unitOfWork->isUninitializedObject($entity)
                && $entity->getUserId() === $user_id && $entity->getKey() === $key && $entity->getName() === $name) {
                $unitOfWork->detach($entity);
            }
        }
    }

    /**
     * Detach a managed system entity of this entry (see detachRegistryKey()).
     */
    private function detachSystemKey(string $key, string $name): void
    {
        $unitOfWork = $this->em->getUnitOfWork();
        foreach ($unitOfWork->getIdentityMap()[$this->em->getClassMetadata(SysKey::class)->rootEntityName] ?? [] as $entity) {
            if ($entity instanceof SysKey && !$unitOfWork->isUninitializedObject($entity)
                && $entity->getKey() === $key && $entity->getName() === $name) {
                $unitOfWork->detach($entity);
            }
        }
    }
}
