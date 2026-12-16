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

/**
 * The registry with resolution: a user's value, else user 0's value (the
 * shared default), else the defaults file - together with where the value
 * comes from and its stored form, in one round trip.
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
}
