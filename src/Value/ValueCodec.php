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

use DateTimeInterface;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use JsonException;

/**
 * The stored form of registry values: the one place that turns a PHP value into
 * the string an engine stores, and that string back into a PHP value.
 *
 * The registry compares values by their stored form (e.g. when a user's value
 * equals user 0's value), so two values are equal exactly when they would be
 * stored as the same string: for a boolean key `true` and `'1'` are equal, for
 * an array key the JSON object `{}` and the JSON list `[]` are not.
 */
final class ValueCodec
{
    /**
     * The string an engine stores for $value under $type.
     *
     * Dates and times given as DateTimeInterface are stored in ISO 8601 (`c`),
     * arrays and objects without __toString() as JSON, everything else as its
     * PHP string conversion.
     *
     * @throws JsonException if $value cannot be encoded as JSON
     */
    public static function encode(RegistryKeyType $type, mixed $value): string
    {
        if ((RegistryKeyType::DATE === $type || RegistryKeyType::TIME === $type) && $value instanceof DateTimeInterface) {
            return $value->format('c');
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value) || is_bool($value) || null === $value) {
            return (string) $value;
        }

        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        return json_encode($value, \JSON_THROW_ON_ERROR);
    }

    /**
     * The PHP value of a stored string, as the registry's read methods return it.
     *
     * @param bool $json_objects for ARRAY keys: decode JSON objects as \stdClass
     *                           (so `{}` stays distinguishable from `[]`) instead of
     *                           associative arrays; ignored for other types
     */
    public static function decode(RegistryKeyType $type, string $raw, bool $json_objects = false): mixed
    {
        return match ($type) {
            RegistryKeyType::INTEGER => (int) $raw,
            RegistryKeyType::BOOLEAN => (bool) $raw,
            RegistryKeyType::STRING => $raw,
            RegistryKeyType::FLOAT => (float) $raw,
            RegistryKeyType::DATE, RegistryKeyType::TIME => is_numeric($raw) ? (int) $raw : strtotime($raw),
            RegistryKeyType::ARRAY => json_decode($raw, !$json_objects),
        };
    }
}
