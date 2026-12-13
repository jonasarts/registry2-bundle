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

use jonasarts\Bundle\RegistryBundle\Entity\RegistryKey as RegKey;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKey as SysKey;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Exception\InvalidArgumentException;
use JsonException;
use RedisException;

/**
 * RedisRegistryEngine.
 *
 * @final since 8.2.0; extending this class is deprecated, it will be final in 9.0.
 *        Type-hint and mock RegistryEngineInterface instead.
 */
class RedisRegistryEngine implements RegistryEngineInterface
{
    use StringifyValue;

    /**
     * @var object phpredis client or predis client
     */
    private readonly object $redis;

    private readonly string $delimiter;

    private function getHashKey(string $key, ?int $user_id = null): string
    {
        $scope = null === $user_id ? 'system' : sprintf('registry%s%d', $this->delimiter, $user_id);

        return $this->prefix.$this->delimiter.$scope.$this->delimiter.$key;
    }

    /**
     * The hash field of a name: "<name><delimiter><type>".
     */
    private function getField(string $name, RegistryKeyType $type): string
    {
        return $name.$this->delimiter.$type->value;
    }

    /**
     * A name must not contain the delimiter, so a field stays readable as
     * "<name><delimiter><type>" by any client. The registry facade applies the
     * same rule first (RuntimeException); this is the safeguard for direct
     * engine use.
     *
     * @throws InvalidArgumentException if the name contains the delimiter
     */
    private function assertWritableName(string $name): void
    {
        if (str_contains($name, $this->delimiter)) {
            throw new InvalidArgumentException(sprintf('The name must not contain the delimiter "%s".', $this->delimiter));
        }
    }

    /**
     * Split a hash field into name and type. The type is the fixed suffix
     * "<delimiter><type>", so a name that contains the delimiter (stored before
     * names were checked) is still read back unchanged.
     *
     * @return array{string, RegistryKeyType}|null null for a field the engine cannot have written
     */
    private function parseField(string $field): ?array
    {
        foreach (RegistryKeyType::cases() as $type) {
            $suffix = $this->delimiter.$type->value;
            if (str_ends_with($field, $suffix)) {
                return [substr($field, 0, -\strlen($suffix)), $type];
            }
        }

        return null;
    }

    /**
     * Constructor.
     *
     * @throws InvalidArgumentException if the delimiter is empty or the client lacks a hash command
     */
    public function __construct(object $redis, private readonly string $prefix, string $registry_delimiter)
    {
        if ('' === $registry_delimiter) {
            throw new InvalidArgumentException('registry_delimiter must be non-empty');
        }

        if (
            !method_exists($redis, 'hExists')
            || !method_exists($redis, 'hDel')
            || !method_exists($redis, 'hGet')
            || !method_exists($redis, 'hSet')
            || !method_exists($redis, 'hGetAll')
            || !method_exists($redis, 'keys')
        ) {
            throw new InvalidArgumentException('Unsupported redis client');
        }

        $this->redis = $redis;
        $this->delimiter = $registry_delimiter;
    }

    /**
     * exists.
     */
    public function registryExists(int $user_id, string $key, string $name, RegistryKeyType $type): bool
    {
        return $this->redis->hExists($this->getHashKey($key, $user_id), $this->getField($name, $type)) > 0;
    }

    /**
     * del.
     */
    public function registryDelete(int $user_id, string $key, string $name, RegistryKeyType $type): bool
    {
        // false if failure, 0 if doesn't exist, long number of deleted keys
        $r = $this->redis->hDel($this->getHashKey($key, $user_id), $this->getField($name, $type));

        return (false != $r) && ($r > 0);
    }

    /**
     * get.
     */
    public function registryRead(int $user_id, string $key, string $name, RegistryKeyType $type): bool|string
    {
        $value = $this->redis->hGet($this->getHashKey($key, $user_id), $this->getField($name, $type));

        return is_string($value) ? $value : false;
    }

    /**
     * set.
     *
     * @throws InvalidArgumentException if the name contains the delimiter
     * @throws JsonException
     */
    public function registryWrite(int $user_id, string $key, string $name, RegistryKeyType $type, mixed $value): bool
    {
        $this->assertWritableName($name);

        return false !== $this->redis->hSet($this->getHashKey($key, $user_id), $this->getField($name, $type), $this->stringify($value));
    }

    /**
     * @return array<int, RegKey>
     *
     * @throws RedisException
     */
    public function registryAll(): array
    {
        $scope = $this->prefix.$this->delimiter.'registry'.$this->delimiter;
        /** @var non-empty-string $delimiter */
        $delimiter = $this->delimiter;

        /** @var array<int, string> $keys */
        $keys = $this->redis->keys($scope.'*');

        $entities = [];

        foreach ($keys as $hashKey) {
            if (!str_starts_with($hashKey, $scope)) {
                continue;
            }

            // "<user id><delimiter><key>"; the key may contain the delimiter
            $parts = explode($delimiter, substr($hashKey, \strlen($scope)), 2);
            if (2 !== \count($parts) || (string) (int) $parts[0] !== $parts[0]) {
                continue;
            }

            /** @var array<string, string> $values */
            $values = $this->redis->hGetAll($hashKey);
            foreach ($values as $field => $value) {
                $parsed = $this->parseField((string) $field);
                if (null === $parsed) {
                    continue;
                }

                $entities[] = RegKey::fromArray([
                    'user_id' => (int) $parts[0],
                    'key' => $parts[1],
                    'name' => $parsed[0],
                    'type' => $parsed[1]->value,
                    'value' => $value,
                ]);
            }
        }

        return $entities;
    }

    /** exists.
     */
    public function systemExists(string $key, string $name, RegistryKeyType $type): bool
    {
        return $this->redis->hExists($this->getHashKey($key), $this->getField($name, $type)) > 0;
    }

    /**
     * del.
     */
    public function systemDelete(string $key, string $name, RegistryKeyType $type): bool
    {
        // false if failure, 0 if doesn't exist, long number of deleted keys
        $r = $this->redis->hDel($this->getHashKey($key), $this->getField($name, $type));

        return (false !== $r) && ($r > 0);
    }

    /**
     * get.
     */
    public function systemRead(string $key, string $name, RegistryKeyType $type): bool|string
    {
        $value = $this->redis->hGet($this->getHashKey($key), $this->getField($name, $type));

        return is_string($value) ? $value : false;
    }

    // set
    /**
     * @throws InvalidArgumentException if the name contains the delimiter
     * @throws JsonException
     */
    public function systemWrite(string $key, string $name, RegistryKeyType $type, mixed $value): bool
    {
        $this->assertWritableName($name);

        return false !== $this->redis->hSet($this->getHashKey($key), $this->getField($name, $type), $this->stringify($value));
    }

    /**
     * @return array<int, SysKey>
     *
     * @throws RedisException
     */
    public function systemAll(): array
    {
        $scope = $this->prefix.$this->delimiter.'system'.$this->delimiter;

        /** @var array<int, string> $keys */
        $keys = $this->redis->keys($scope.'*');

        $entities = [];

        foreach ($keys as $hashKey) {
            if (!str_starts_with($hashKey, $scope)) {
                continue;
            }

            // the key is everything after the scope and may contain the delimiter
            $key = substr($hashKey, \strlen($scope));

            /** @var array<string, string> $values */
            $values = $this->redis->hGetAll($hashKey);
            foreach ($values as $field => $value) {
                $parsed = $this->parseField((string) $field);
                if (null === $parsed) {
                    continue;
                }

                $entities[] = SysKey::fromArray([
                    'key' => $key,
                    'name' => $parsed[0],
                    'type' => $parsed[1]->value,
                    'value' => $value,
                ]);
            }
        }

        return $entities;
    }
}
