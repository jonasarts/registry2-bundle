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

namespace jonasarts\Bundle\RegistryBundle\Value;

/**
 * A registry value together with its origin and its stored (raw) form.
 *
 * Returned by {@see \jonasarts\Bundle\RegistryBundle\Registry\ResolvingRegistryInterface}.
 * The raw values are the strings exactly as stored by the engine, so callers can
 * show "own value" and "shared default" side by side without a second query.
 */
final readonly class RegistryResolvedValue
{
    /**
     * @param mixed               $value       the effective value, decoded for its type (null for NONE)
     * @param RegistryValueSource $source      where the effective value comes from
     * @param string|null         $raw         the stored form of the effective value; null for DEFAULTS_FILE and NONE
     * @param string|null         $userRaw     the stored form of the requested user's value, if any
     * @param string|null         $userZeroRaw the stored form of user 0's value, if any (for user 0: equal to $userRaw)
     */
    public function __construct(
        public mixed $value,
        public RegistryValueSource $source,
        public ?string $raw,
        public ?string $userRaw,
        public ?string $userZeroRaw,
    ) {
    }
}
