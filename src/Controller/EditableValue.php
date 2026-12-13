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

namespace jonasarts\Bundle\RegistryBundle\Controller;

use DateTimeInterface;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use JsonException;

/**
 * Shared rendering of a stored value into an editable form string,
 * used by the CRUD controllers.
 */
trait EditableValue
{
    /**
     * Convert a (typed) stored value into the string shown in the edit form.
     *
     * Date/time values are decoded to unix timestamps on read; render them as a
     * human-readable but lossless ATOM string (date, time and UTC offset), which
     * the form accepts and strtotime() reads back as the same timestamp. A date
     * or time alone would save a different point in time when the form is
     * submitted unchanged (midnight, or the time of day on the current date).
     *
     * @throws JsonException
     */
    private function valueToString(RegistryKeyType $type, mixed $value): string
    {
        if (null === $value) {
            return '';
        }

        if ((RegistryKeyType::DATE === $type || RegistryKeyType::TIME === $type) && is_int($value)) {
            $local = date(DateTimeInterface::ATOM, $value);

            // ATOM has no seconds in the offset: historic local mean times
            // (e.g. -03:30:52) would be off by those seconds, so fall back to UTC.
            return strtotime($local) === $value ? $local : gmdate(DateTimeInterface::ATOM, $value);
        }

        return match (true) {
            is_string($value) => $value,
            is_scalar($value) => (string) $value,
            $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
            default => json_encode($value, \JSON_THROW_ON_ERROR),
        };
    }
}
