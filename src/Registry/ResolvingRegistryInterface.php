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

use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Exception\RegistryException;
use jonasarts\Bundle\RegistryBundle\Value\RegistryResolvedValue;
use JsonException;

/**
 * The registry with resolution: a user's value, else user 0's value (the
 * shared default), else the defaults file - together with where the value
 * comes from and its stored form, in one round trip.
 *
 * The *Default() methods take the default from the caller (e.g. a settings
 * catalog with defaults in code) in place of the defaults file: user 0's
 * value, else the caller's default. It is compared and resolved by its stored
 * form ({@see \jonasarts\Bundle\RegistryBundle\Value\ValueCodec}), exactly as
 * if user 0 had stored it, and reported as
 * {@see \jonasarts\Bundle\RegistryBundle\Value\RegistryValueSource::CALLER_DEFAULT}.
 * A default of null is a real default (stored form: the empty string).
 *
 * Both built-in registries implement it; the bundle aliases this interface to
 * the configured one, so it can be type-hinted like RegistryInterface.
 */
interface ResolvingRegistryInterface extends RegistryInterface
{
    /**
     * Resolve one registry value.
     *
     * The effective value follows the order of registryRead(): the user's
     * stored value, else user 0's, else the defaults file, else none. Which one
     * wins is decided by whether a value is stored, not by its decoded value.
     *
     * @param bool $json_objects for ARRAY keys: return JSON objects as \stdClass,
     *                           so `{}` and `[]` stay distinguishable (registryRead()
     *                           returns both as an empty array)
     *
     * @throws RegistryException
     */
    public function registryResolve(int $user_id, string $key, string $name, string|RegistryKeyType $type, bool $json_objects = false): RegistryResolvedValue;

    /**
     * Resolve several registry values of one user in one round trip (one SQL
     * query per 500 entries with the Doctrine engine).
     *
     * @template K of array-key
     *
     * @param array<K, array{string, string, string|RegistryKeyType}> $entries      [key, name, type]
     * @param bool                                                    $json_objects see registryResolve()
     *
     * @return array<K, RegistryResolvedValue> in the order and with the keys of $entries
     *
     * @throws RegistryException
     */
    public function registryResolveMany(int $user_id, array $entries, bool $json_objects = false): array;

    /**
     * Write like registryWrite(), with $default in place of the defaults file:
     * for a user other than 0, a value whose stored form equals user 0's value
     * (else $default's) is not stored, and the user's own value is deleted
     * instead. With a built-in engine, comparison and write are one atomic
     * step. For user 0 the value is always stored and $default is ignored.
     *
     * @return bool true if the value was stored or the user's own value deleted
     *
     * @throws RegistryException with RuntimeException if the name contains the delimiter
     * @throws JsonException     if the value or the default cannot be encoded as JSON
     */
    public function registryWriteDefault(int $user_id, string $key, string $name, string|RegistryKeyType $type, mixed $value, mixed $default): bool;

    /**
     * Resolve like registryResolve(), with $default in place of the defaults
     * file: the user's value, else user 0's, else $default (source
     * CALLER_DEFAULT, `raw` its stored form, `value` that stored form decoded,
     * as if user 0 had stored it).
     *
     * @param bool $json_objects see registryResolve()
     *
     * @throws RegistryException
     * @throws JsonException     if the default cannot be encoded as JSON
     */
    public function registryResolveDefault(int $user_id, string $key, string $name, string|RegistryKeyType $type, mixed $default, bool $json_objects = false): RegistryResolvedValue;

    /**
     * Resolve several values of one user in one round trip, like
     * registryResolveMany(). An entry with a fourth element (null included)
     * resolves with it as the caller's default, like registryResolveDefault();
     * an entry without one resolves like registryResolveMany() (defaults file).
     *
     * @template K of array-key
     *
     * @param array<K, array{0: string, 1: string, 2: string|RegistryKeyType, 3?: mixed}> $entries      [key, name, type, default?]
     * @param bool                                                                        $json_objects see registryResolve()
     *
     * @return array<K, RegistryResolvedValue> in the order and with the keys of $entries
     *
     * @throws RegistryException
     * @throws JsonException     if a default cannot be encoded as JSON
     */
    public function registryResolveManyDefault(int $user_id, array $entries, bool $json_objects = false): array;
}
