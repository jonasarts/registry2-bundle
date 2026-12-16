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

namespace jonasarts\Bundle\RegistryBundle\Registry;

use DateTimeInterface;
use jonasarts\Bundle\RegistryBundle\Engine\AtomicRegistryEngineInterface;
use jonasarts\Bundle\RegistryBundle\Engine\ListingRegistryEngineInterface;
use jonasarts\Bundle\RegistryBundle\Engine\RegistryEngineInterface;
use jonasarts\Bundle\RegistryBundle\Engine\RegistryWriteOutcome;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyInterface;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyInterface;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Exception\InvalidArgumentException;
use jonasarts\Bundle\RegistryBundle\Exception\RegistryException;
use jonasarts\Bundle\RegistryBundle\Exception\RuntimeException;
use jonasarts\Bundle\RegistryBundle\Value\RegistryResolvedValue;
use jonasarts\Bundle\RegistryBundle\Value\RegistryValueSource;
use jonasarts\Bundle\RegistryBundle\Value\ValueCodec;
use JsonException;
use Symfony\Component\Yaml\Yaml;

/**
 * The registry logic.
 *
 * This class contains the business logic for registry keys.
 */
abstract class AbstractRegistry implements ListingRegistryInterface
{
    protected RegistryEngineInterface $engine;

    /** boolean, use default key-name/value array */
    protected bool $use_yaml = false;

    /** @var array<string, array<string, scalar>> default key-name/value array */
    protected array $yaml = [];

    /** field delimiter (registry.globals.delimiter): defaults-file paths "<key><delimiter><name>", not allowed in names */
    protected string $delimiter = ':';

    private function optimizeType(string|RegistryKeyType $type): RegistryKeyType
    {
        if ($type instanceof RegistryKeyType) {
            return $type;
        }

        // type is string
        return match (trim(strtolower($type))) {
            'i', 'int', 'integer' => RegistryKeyType::INTEGER,
            'b', 'bln', 'boolean' => RegistryKeyType::BOOLEAN,
            // 's', 'str', 'string' => RegistryKeyType::STRING,
            'f', 'flt', 'float' => RegistryKeyType::FLOAT,
            'd', 'dat', 'date' => RegistryKeyType::DATE,
            't', 'tim', 'time' => RegistryKeyType::TIME,
            'a', 'arr', 'array' => RegistryKeyType::ARRAY,
            default => RegistryKeyType::STRING,
        };
    }

    /**
     * Constructor.
     *
     * @param string $delimiter registry.globals.delimiter (non-empty)
     *
     * @throws InvalidArgumentException when $delimiter is empty
     */
    public function __construct(?string $default_values_filename = null, string $delimiter = ':')
    {
        if ('' === $delimiter) {
            throw new InvalidArgumentException('delimiter must be non-empty');
        }

        $this->delimiter = $delimiter;

        if (is_string($default_values_filename) && file_exists($default_values_filename)) {
            $parsed = Yaml::parseFile($default_values_filename);
            if (is_array($parsed)) {
                /** @var array<string, array<string, scalar>> $yaml */
                $yaml = [];
                foreach ($parsed as $scope => $entries) {
                    if (!is_string($scope) || !is_array($entries)) {
                        continue;
                    }

                    foreach ($entries as $entryKey => $entryValue) {
                        if (!is_string($entryKey) || !is_scalar($entryValue)) {
                            continue;
                        }

                        $yaml[$scope][$entryKey] = $entryValue;
                    }
                }

                $this->yaml = $yaml;
            }

            $this->use_yaml = true;
        }
    }

    public function registryExists(int $user_id, string $key, string $name, string|RegistryKeyType $type): bool
    {
        return $this->engine->registryExists($user_id, $key, $name, $this->optimizeType($type));
    }

    public function re(int $uid, string $k, string $n, string|RegistryKeyType $t): bool
    {
        return $this->registryExists($uid, $k, $n, $t);
    }

    public function registryDelete(int $user_id, string $key, string $name, string|RegistryKeyType $type): bool
    {
        return $this->engine->registryDelete($user_id, $key, $name, $this->optimizeType($type));
    }

    public function rd(int $uid, string $k, string $n, string|RegistryKeyType $t): bool
    {
        return $this->registryDelete($uid, $k, $n, $t);
    }

    public function registryReadDefault(int $user_id, string $key, string $name, string|RegistryKeyType $type, mixed $default): mixed
    {
        $type = $this->optimizeType($type);

        $value = $this->engine->registryRead($user_id, $key, $name, $type);
        if (false === $value) {
            $value = $this->engine->registryRead(0, $key, $name, $type);
        }

        if (is_string($value)) {
            return $this->decodeTypedValue($type, $value);
        }

        return $this->normalizeDefaultValue($type, $default);
    }

    public function rrd(int $uid, string $k, string $n, string|RegistryKeyType $t, mixed $d): mixed
    {
        return $this->registryReadDefault($uid, $k, $n, $t, $d);
    }

    public function registryRead(int $user_id, string $key, string $name, string|RegistryKeyType $type): mixed
    {
        $result = $this->registryReadDefault($user_id, $key, $name, $type, null);

        if (null === $result && $this->use_yaml) {
            $result = $this->readDefaultKeyValue('registry', $key, $name, $type);
        }

        return $result;
    }

    public function rr(int $uid, string $k, string $n, string|RegistryKeyType $t): mixed
    {
        return $this->registryRead($uid, $k, $n, $t);
    }

    public function registryReadOnce(int $user_id, string $key, string $name, string|RegistryKeyType $type): mixed
    {
        $r = $this->registryRead($user_id, $key, $name, $type);
        $this->registryDelete($user_id, $key, $name, $type);

        return $r;
    }

    public function rro(int $uid, string $k, string $n, string|RegistryKeyType $t): mixed
    {
        return $this->registryReadOnce($uid, $k, $n, $t);
    }

    /**
     * Writes the value; for a user other than 0, a value equal to user 0's
     * value (else to the defaults file's) is not stored and the user's own
     * value is deleted instead. Values are compared by their stored form
     * ({@see ValueCodec::encode()}). With a built-in engine, comparison and
     * write are one atomic step and nothing else is flushed.
     *
     * @return bool true if the value was stored or the user's own value deleted
     *
     * @throws RegistryException with RuntimeException if the name contains the delimiter
     * @throws JsonException     if the value cannot be encoded as JSON
     */
    public function registryWrite(int $user_id, string $key, string $name, string|RegistryKeyType $type, mixed $value): bool
    {
        if (str_contains($name, $this->delimiter)) {
            throw new RuntimeException('delimiter is not allowed in name');
        }

        $internal_type = $this->optimizeType($type);
        $fallback_raw = 0 !== $user_id ? $this->defaultsFileRaw($key, $name, $internal_type) : null;

        return $this->writeWithFallback($user_id, $key, $name, $internal_type, $value, $fallback_raw);
    }

    /**
     * @throws RegistryException with RuntimeException if the name contains the delimiter
     * @throws JsonException     if the value or the default cannot be encoded as JSON
     */
    public function registryWriteDefault(int $user_id, string $key, string $name, string|RegistryKeyType $type, mixed $value, mixed $default): bool
    {
        if (str_contains($name, $this->delimiter)) {
            throw new RuntimeException('delimiter is not allowed in name');
        }

        $internal_type = $this->optimizeType($type);
        $fallback_raw = 0 !== $user_id ? ValueCodec::encode($internal_type, $default) : null;

        return $this->writeWithFallback($user_id, $key, $name, $internal_type, $value, $fallback_raw);
    }

    /**
     * @throws RegistryException
     */
    public function registryResolve(int $user_id, string $key, string $name, string|RegistryKeyType $type, bool $json_objects = false): RegistryResolvedValue
    {
        return $this->registryResolveMany($user_id, [[$key, $name, $type]], $json_objects)[0];
    }

    /**
     * @template K of array-key
     *
     * @param array<K, array{string, string, string|RegistryKeyType}> $entries
     *
     * @return array<K, RegistryResolvedValue>
     *
     * @throws RegistryException
     */
    public function registryResolveMany(int $user_id, array $entries, bool $json_objects = false): array
    {
        $typed = [];
        foreach ($entries as $index => [$key, $name, $type]) {
            $typed[$index] = [$key, $name, $this->optimizeType($type)];
        }

        return $this->resolveTyped($user_id, $typed, [], $json_objects);
    }

    /**
     * @throws RegistryException
     * @throws JsonException     if the default cannot be encoded as JSON
     */
    public function registryResolveDefault(int $user_id, string $key, string $name, string|RegistryKeyType $type, mixed $default, bool $json_objects = false): RegistryResolvedValue
    {
        return $this->registryResolveManyDefault($user_id, [[$key, $name, $type, $default]], $json_objects)[0];
    }

    /**
     * @template K of array-key
     *
     * @param array<K, array{0: string, 1: string, 2: string|RegistryKeyType, 3?: mixed}> $entries
     *
     * @return array<K, RegistryResolvedValue>
     *
     * @throws RegistryException
     * @throws JsonException     if a default cannot be encoded as JSON
     */
    public function registryResolveManyDefault(int $user_id, array $entries, bool $json_objects = false): array
    {
        $typed = [];
        $defaults = [];
        foreach ($entries as $index => $entry) {
            $type = $this->optimizeType($entry[2]);
            $typed[$index] = [$entry[0], $entry[1], $type];

            // present, null included: the caller's default; absent: the defaults file
            if (array_key_exists(3, $entry)) {
                $defaults[$index] = ValueCodec::encode($type, $entry[3]);
            }
        }

        return $this->resolveTyped($user_id, $typed, $defaults, $json_objects);
    }

    /**
     * @throws RegistryException with RuntimeException if the name contains the delimiter
     * @throws JsonException     if the value cannot be encoded as JSON
     */
    public function rw(int $uid, string $k, string $n, string|RegistryKeyType $t, mixed $v): bool
    {
        return $this->registryWrite($uid, $k, $n, $t, $v);
    }

    /**
     * @return array<int, mixed>
     */
    public function registryAll(): array
    {
        return $this->engine->registryAll();
    }

    /**
     * With an engine without {@see ListingRegistryEngineInterface}, the names
     * are taken from registryAll() (every stored value is loaded): its entries
     * that implement RegistryKeyInterface count.
     *
     * @return list<string>
     *
     * @throws RegistryException
     */
    public function registryNames(int $user_id, string $key): array
    {
        if ($this->engine instanceof ListingRegistryEngineInterface) {
            $names = $this->engine->registryNames($user_id, $key);
        } else {
            $names = [];
            foreach ($this->engine->registryAll() as $entry) {
                if ($entry instanceof RegistryKeyInterface && $entry->getUserId() === $user_id && $entry->getKey() === $key) {
                    $names[] = $entry->getName();
                }
            }
        }

        return self::sortedNames($names);
    }

    public function systemExists(string $key, string $name, string|RegistryKeyType $type): bool
    {
        return $this->engine->systemExists($key, $name, $this->optimizeType($type));
    }

    public function se(string $k, string $n, string|RegistryKeyType $t): bool
    {
        return $this->systemExists($k, $n, $t);
    }

    public function systemDelete(string $key, string $name, string|RegistryKeyType $type): bool
    {
        return $this->engine->systemDelete($key, $name, $this->optimizeType($type));
    }

    public function sd(string $k, string $n, string|RegistryKeyType $t): bool
    {
        return $this->systemDelete($k, $n, $t);
    }

    public function systemReadDefault(string $key, string $name, string|RegistryKeyType $type, mixed $default): mixed
    {
        $type = $this->optimizeType($type);

        $value = $this->engine->systemRead($key, $name, $type);
        if (is_string($value)) {
            return $this->decodeTypedValue($type, $value);
        }

        return $this->normalizeDefaultValue($type, $default);
    }

    public function srd(string $k, string $n, string|RegistryKeyType $t, mixed $d): mixed
    {
        return $this->systemReadDefault($k, $n, $t, $d);
    }

    public function systemRead(string $key, string $name, string|RegistryKeyType $type): mixed
    {
        $result = $this->systemReadDefault($key, $name, $type, null);

        if (null === $result && $this->use_yaml) {
            $result = $this->readDefaultKeyValue('system', $key, $name, $type);
        }

        return $result;
    }

    public function sr(string $k, string $n, string|RegistryKeyType $t): mixed
    {
        return $this->systemRead($k, $n, $t);
    }

    public function systemReadOnce(string $key, string $name, string|RegistryKeyType $type): mixed
    {
        $r = $this->systemRead($key, $name, $type);
        $this->systemDelete($key, $name, $type);

        return $r;
    }

    public function sro(string $k, string $n, string|RegistryKeyType $t): mixed
    {
        return $this->systemReadOnce($k, $n, $t);
    }

    /**
     * @throws RuntimeException
     */
    public function systemWrite(string $key, string $name, string|RegistryKeyType $type, mixed $value): bool
    {
        if (str_contains($name, $this->delimiter)) {
            throw new RuntimeException('delimiter is not allowed in name');
        }

        $internal_type = $this->optimizeType($type);

        if ((RegistryKeyType::DATE === $internal_type || RegistryKeyType::TIME === $internal_type) && $value instanceof DateTimeInterface) {
            $value = $value->format('c');
        }

        return $this->engine->systemWrite($key, $name, $internal_type, $value);
    }

    /**
     * @throws RuntimeException
     */
    public function sw(string $k, string $n, string|RegistryKeyType $t, mixed $v): bool
    {
        return $this->systemWrite($k, $n, $t, $v);
    }

    /**
     * @return array<int, mixed>
     */
    public function systemAll(): array
    {
        return $this->engine->systemAll();
    }

    /**
     * With an engine without {@see ListingRegistryEngineInterface}, the names
     * are taken from systemAll() (every stored system value is loaded): its
     * entries that implement SystemKeyInterface count.
     *
     * @return list<string>
     *
     * @throws RegistryException
     */
    public function systemNames(string $key): array
    {
        if ($this->engine instanceof ListingRegistryEngineInterface) {
            $names = $this->engine->systemNames($key);
        } else {
            $names = [];
            foreach ($this->engine->systemAll() as $entry) {
                if ($entry instanceof SystemKeyInterface && !$entry instanceof RegistryKeyInterface && $entry->getKey() === $key) {
                    $names[] = $entry->getName();
                }
            }
        }

        return self::sortedNames($names);
    }

    /**
     * Each name once, sorted by byte order (strcmp).
     *
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function sortedNames(array $names): array
    {
        $names = array_unique($names, \SORT_STRING);
        sort($names, \SORT_STRING);

        return $names;
    }

    /**
     * Store the encoded value, or - for a user other than 0, if it equals user
     * 0's value, else $fallback_raw - delete the user's own value instead.
     *
     * @param string|null $fallback_raw stored form of the default that applies when user 0 has no value
     *
     * @throws RegistryException
     * @throws JsonException     if the value cannot be encoded as JSON
     */
    private function writeWithFallback(int $user_id, string $key, string $name, RegistryKeyType $type, mixed $value, ?string $fallback_raw): bool
    {
        $raw = ValueCodec::encode($type, $value);

        if ($this->engine instanceof AtomicRegistryEngineInterface) {
            return RegistryWriteOutcome::UNCHANGED !== $this->engine->registryWriteRaw($user_id, $key, $name, $type, $raw, $fallback_raw);
        }

        // engines without atomic support: the same steps one by one
        if (0 !== $user_id) {
            $shared = $this->engine->registryRead(0, $key, $name, $type);
            $reference = is_string($shared) ? $shared : $fallback_raw;
            if ($reference === $raw) {
                return $this->registryDelete($user_id, $key, $name, $type);
            }
        }

        if ((RegistryKeyType::DATE === $type || RegistryKeyType::TIME === $type) && $value instanceof DateTimeInterface) {
            $value = $value->format('c');
        }

        return $this->engine->registryWrite($user_id, $key, $name, $type, $value);
    }

    /**
     * The user's value, else user 0's, else the caller's default (stored form,
     * if $defaults has the entry), else the defaults file, else none.
     *
     * @template K of array-key
     *
     * @param array<K, array{string, string, RegistryKeyType}> $typed
     * @param array<K, string>                                 $defaults stored form of the caller's default per entry
     *
     * @return array<K, RegistryResolvedValue>
     *
     * @throws RegistryException
     */
    private function resolveTyped(int $user_id, array $typed, array $defaults, bool $json_objects): array
    {
        if ($this->engine instanceof AtomicRegistryEngineInterface) {
            $raws = $this->engine->registryReadRaw($user_id, $typed);
        } else {
            $raws = [];
            foreach ($typed as $index => [$key, $name, $type]) {
                $own = $this->engine->registryRead($user_id, $key, $name, $type);
                $shared = 0 === $user_id ? $own : $this->engine->registryRead(0, $key, $name, $type);
                $raws[$index] = [is_string($own) ? $own : null, is_string($shared) ? $shared : null];
            }
        }

        $resolved = [];
        foreach ($typed as $index => [$key, $name, $type]) {
            [$own, $shared] = $raws[$index] ?? [null, null];

            if (null !== $own) {
                $resolved[$index] = new RegistryResolvedValue(ValueCodec::decode($type, $own, $json_objects), RegistryValueSource::USER, $own, $own, $shared);
            } elseif (null !== $shared) {
                $resolved[$index] = new RegistryResolvedValue(ValueCodec::decode($type, $shared, $json_objects), RegistryValueSource::USER_ZERO, $shared, null, $shared);
            } elseif (array_key_exists($index, $defaults)) {
                $resolved[$index] = new RegistryResolvedValue(ValueCodec::decode($type, $defaults[$index], $json_objects), RegistryValueSource::CALLER_DEFAULT, $defaults[$index], null, null);
            } elseif ($this->use_yaml && isset($this->yaml['registry']) && array_key_exists($key.$this->delimiter.$name, $this->yaml['registry'])) {
                $resolved[$index] = new RegistryResolvedValue($this->readDefaultKeyValue('registry', $key, $name, $type, $json_objects), RegistryValueSource::DEFAULTS_FILE, null, null, null);
            } else {
                $resolved[$index] = new RegistryResolvedValue(null, RegistryValueSource::NONE, null, null, null);
            }
        }

        return $resolved;
    }

    /**
     * The stored form the defaults file's value would have if user 0 had
     * stored it; null if the file has none.
     *
     * @throws JsonException
     */
    private function defaultsFileRaw(string $key, string $name, RegistryKeyType $type): ?string
    {
        $path = $key.$this->delimiter.$name;

        if (!$this->use_yaml || !isset($this->yaml['registry']) || !array_key_exists($path, $this->yaml['registry'])) {
            return null;
        }

        return ValueCodec::encode($type, $this->yaml['registry'][$path]);
    }

    private function readDefaultKeyValue(string $scope, string $key, string $name, string|RegistryKeyType $type, bool $json_objects = false): mixed
    {
        $path = $key.$this->delimiter.$name;

        if (!isset($this->yaml[$scope]) || !array_key_exists($path, $this->yaml[$scope])) {
            return null;
        }

        $value = $this->yaml[$scope][$path];

        if (is_string($value)) {
            return ValueCodec::decode($this->optimizeType($type), $value, $json_objects);
        }

        return $this->normalizeDefaultValue($this->optimizeType($type), $value);
    }

    private function decodeTypedValue(RegistryKeyType $type, string $value): mixed
    {
        return ValueCodec::decode($type, $value);
    }

    private function normalizeDefaultValue(RegistryKeyType $type, mixed $default): mixed
    {
        if (null === $default) {
            return null;
        }

        return match ($type) {
            RegistryKeyType::INTEGER => is_numeric($default) ? (int) $default : 0,
            RegistryKeyType::BOOLEAN => (bool) $default,
            RegistryKeyType::STRING => is_scalar($default) ? (string) $default : '',
            RegistryKeyType::FLOAT => is_numeric($default) ? (float) $default : 0.0,
            RegistryKeyType::DATE, RegistryKeyType::TIME => $default instanceof DateTimeInterface
                ? $default
                : (is_int($default)
                    ? $default
                    : (is_string($default) ? strtotime($default) : null)),
            RegistryKeyType::ARRAY => is_array($default) ? $default : [],
        };
    }
}
