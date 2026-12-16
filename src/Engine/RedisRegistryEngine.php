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
use jonasarts\Bundle\RegistryBundle\Exception\RuntimeException;
use JsonException;
use RedisException;

/**
 * RedisRegistryEngine.
 *
 * registryNames() and systemNames() read the fields of one hash (HKEYS),
 * never KEYS or SCAN.
 *
 * registryReadRaw() and registryWriteRaw() run as one Lua script (EVAL) each:
 * one round trip, and the write with its clean-up is atomic. That needs a
 * client that can send raw commands (phpredis: `rawCommand()`) and a
 * standalone, sentinel or replicated server. With `RedisCluster` (the user's
 * and user 0's hashes lie in different slots) or a client with only the hash
 * commands, the same steps run one by one: same result, but not atomic.
 *
 * Final since 9.0. Type-hint and mock RegistryEngineInterface.
 */
final readonly class RedisRegistryEngine implements AtomicRegistryEngineInterface, ListingRegistryEngineInterface
{
    use StringifyValue;

    /**
     * KEYS: user hash, user 0 hash; ARGV: field, value, has fallback ('0'/'1'), fallback.
     * Returns 1 = stored, 2 = unchanged, 3 = removed.
     */
    private const string WRITE_SCRIPT = <<<'LUA'
        local shared = redis.call('HGET', KEYS[2], ARGV[1])
        if not shared and ARGV[3] == '1' then shared = ARGV[4] end
        if shared == ARGV[2] then
            return 2 + redis.call('HDEL', KEYS[1], ARGV[1])
        end
        redis.call('HSET', KEYS[1], ARGV[1], ARGV[2])
        return 1
        LUA;

    /**
     * KEYS: per entry the user hash and the user 0 hash; ARGV: per entry the field.
     * Returns per entry both values (nil if none).
     */
    private const string READ_SCRIPT = <<<'LUA'
        local result = {}
        for i = 1, #ARGV do
            result[2 * i - 1] = redis.call('HGET', KEYS[2 * i - 1], ARGV[i])
            result[2 * i] = redis.call('HGET', KEYS[2 * i], ARGV[i])
        end
        return result
        LUA;

    /**
     * @var object phpredis client (\Redis, \RedisCluster) or a client with the same hash methods
     */
    private object $redis;

    private string $delimiter;

    /** whether the client can send the Lua scripts (rawCommand(), not a cluster) */
    private bool $scripts;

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
    public function __construct(object $redis, private string $prefix, string $registry_delimiter)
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
        $this->scripts = self::supportsScripts($redis);
    }

    /**
     * Whether the client can send the Lua scripts: it needs rawCommand()
     * (phpredis). A cluster keeps the user's and user 0's hash in
     * different slots (CROSSSLOT), so RedisCluster takes the step-by-step path.
     */
    private static function supportsScripts(object $redis): bool
    {
        return !is_a($redis, 'RedisCluster') && method_exists($redis, 'rawCommand');
    }

    /**
     * Run a Lua script in one round trip.
     *
     * @param list<string> $keys
     * @param list<string> $args
     */
    private function evalScript(string $script, array $keys, array $args): mixed
    {
        $command = ['EVAL', $script, (string) \count($keys), ...$keys, ...$args];

        return method_exists($this->redis, 'rawCommand') ? $this->redis->rawCommand(...$command) : null;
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
     * @template K of array-key
     *
     * @param array<K, array{string, string, RegistryKeyType}> $entries
     *
     * @return array<K, array{?string, ?string}>
     *
     * @throws RuntimeException if the server answers the script unexpectedly
     */
    public function registryReadRaw(int $user_id, array $entries): array
    {
        if ([] === $entries) {
            return [];
        }

        $keys = [];
        $fields = [];
        foreach ($entries as [$key, $name, $type]) {
            $keys[] = $this->getHashKey($key, $user_id);
            $keys[] = $this->getHashKey($key, 0);
            $fields[] = $this->getField($name, $type);
        }

        if ($this->scripts) {
            $reply = $this->evalScript(self::READ_SCRIPT, $keys, $fields);
            if (!is_array($reply) || \count($reply) !== \count($keys)) {
                throw new RuntimeException('Unexpected reply of the registry read script.');
            }

            $values = array_map(static fn (mixed $value): ?string => is_string($value) ? $value : null, array_values($reply));
        } else {
            $values = [];
            foreach ($keys as $i => $hashKey) {
                $value = $this->redis->hGet($hashKey, $fields[intdiv($i, 2)]);
                $values[] = is_string($value) ? $value : null;
            }
        }

        $result = [];
        $i = 0;
        foreach (array_keys($entries) as $index) {
            $result[$index] = [$values[$i] ?? null, $values[$i + 1] ?? null];
            $i += 2;
        }

        return $result;
    }

    /**
     * @throws InvalidArgumentException if the name contains the delimiter
     * @throws RuntimeException         if the server answers the script unexpectedly
     */
    public function registryWriteRaw(int $user_id, string $key, string $name, RegistryKeyType $type, string $raw, ?string $fallback_raw): RegistryWriteOutcome
    {
        $this->assertWritableName($name);

        $hashKey = $this->getHashKey($key, $user_id);
        $field = $this->getField($name, $type);

        if (0 === $user_id) {
            $this->redis->hSet($hashKey, $field, $raw);

            return RegistryWriteOutcome::STORED;
        }

        $sharedKey = $this->getHashKey($key, 0);

        if ($this->scripts) {
            $reply = $this->evalScript(self::WRITE_SCRIPT, [$hashKey, $sharedKey], [$field, $raw, null === $fallback_raw ? '0' : '1', $fallback_raw ?? '']);

            return match (is_numeric($reply) ? (int) $reply : null) {
                1 => RegistryWriteOutcome::STORED,
                2 => RegistryWriteOutcome::UNCHANGED,
                3 => RegistryWriteOutcome::REMOVED,
                default => throw new RuntimeException('Unexpected reply of the registry write script.'),
            };
        }

        $shared = $this->redis->hGet($sharedKey, $field);
        $reference = is_string($shared) ? $shared : $fallback_raw;

        if ($reference === $raw) {
            $deleted = $this->redis->hDel($hashKey, $field);

            return is_int($deleted) && $deleted > 0 ? RegistryWriteOutcome::REMOVED : RegistryWriteOutcome::UNCHANGED;
        }

        $this->redis->hSet($hashKey, $field, $raw);

        return RegistryWriteOutcome::STORED;
    }

    /**
     * The fields of the user's hash of $key (HKEYS; with a client without
     * hKeys(), the keys of HGETALL), without the type suffix. A field the
     * engine cannot have written is skipped.
     *
     * @return list<string>
     */
    public function registryNames(int $user_id, string $key): array
    {
        return $this->fieldNames($this->getHashKey($key, $user_id));
    }

    /**
     * The fields of the system hash of $key, like registryNames().
     *
     * @return list<string>
     */
    public function systemNames(string $key): array
    {
        return $this->fieldNames($this->getHashKey($key));
    }

    /**
     * The names in the fields of one hash.
     *
     * @return list<string>
     */
    private function fieldNames(string $hashKey): array
    {
        if (method_exists($this->redis, 'hKeys')) {
            $fields = $this->redis->hKeys($hashKey);
        } else {
            $all = $this->redis->hGetAll($hashKey);
            $fields = is_array($all) ? array_keys($all) : [];
        }

        $names = [];
        foreach (is_array($fields) ? $fields : [] as $field) {
            // a field ends in "<delimiter><type>", so it is never an integer array key
            $parsed = is_string($field) ? $this->parseField($field) : null;
            if (null !== $parsed) {
                $names[] = $parsed[0];
            }
        }

        return $names;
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
