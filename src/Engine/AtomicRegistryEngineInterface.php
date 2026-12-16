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

use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Exception\RegistryException;

/**
 * Engine operations on stored (raw) values that resolve user 0's shared default
 * in one round trip and write with the clean-up in one atomic step.
 *
 * Both built-in engines implement it. The registry facade uses it when its
 * engine does and falls back to the plain {@see RegistryEngineInterface}
 * methods otherwise, so custom engines keep working unchanged.
 */
interface AtomicRegistryEngineInterface extends RegistryEngineInterface
{
    /**
     * The stored values of $user_id and of user 0 for each entry, read in one
     * round trip (for the Doctrine engine: one SQL query per 500 entries).
     *
     * An entry matches like registryRead() does: same key, name and type.
     *
     * @template K of array-key
     *
     * @param array<K, array{string, string, RegistryKeyType}> $entries [key, name, type]
     *
     * @return array<K, array{?string, ?string}> per entry: [value of $user_id, value of user 0]; null if none
     *
     * @throws RegistryException
     */
    public function registryReadRaw(int $user_id, array $entries): array;

    /**
     * Store $raw for $user_id, or - if it equals the shared default - delete
     * the user's own value instead, in one atomic step.
     *
     * The shared default is the value stored for user 0 under the same key,
     * name and type, or $fallback_raw when user 0 has none (the defaults file).
     * Values are compared by their stored form. For user 0 itself nothing is
     * compared: $raw is stored and $fallback_raw is ignored.
     *
     * Writes only this one entry: no other pending change is flushed.
     *
     * @throws RegistryException
     */
    public function registryWriteRaw(int $user_id, string $key, string $name, RegistryKeyType $type, string $raw, ?string $fallback_raw): RegistryWriteOutcome;
}
