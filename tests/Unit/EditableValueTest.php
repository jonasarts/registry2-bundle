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

namespace jonasarts\Bundle\RegistryBundle\Tests\Unit;

use DateTimeInterface;
use jonasarts\Bundle\RegistryBundle\Controller\EditableValue;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use PHPUnit\Framework\TestCase;

class EditableValueTest extends TestCase
{
    /**
     * Calls the private trait method through a class that uses the trait.
     */
    private function valueToString(RegistryKeyType $type, mixed $value): string
    {
        $sut = new class {
            use EditableValue;

            public function call(RegistryKeyType $type, mixed $value): string
            {
                return $this->valueToString($type, $value);
            }
        };

        return $sut->call($type, $value);
    }

    public function testNullBecomesEmptyString(): void
    {
        $this->assertSame('', $this->valueToString(RegistryKeyType::STRING, null));
    }

    public function testStringIsReturnedAsIs(): void
    {
        $this->assertSame('hello', $this->valueToString(RegistryKeyType::STRING, 'hello'));
    }

    public function testIntegerIsStringified(): void
    {
        $this->assertSame('42', $this->valueToString(RegistryKeyType::INTEGER, 42));
    }

    public function testFloatIsStringified(): void
    {
        $this->assertSame('0.5', $this->valueToString(RegistryKeyType::FLOAT, 0.5));
    }

    public function testBooleanIsStringified(): void
    {
        $this->assertSame('1', $this->valueToString(RegistryKeyType::BOOLEAN, true));
        $this->assertSame('', $this->valueToString(RegistryKeyType::BOOLEAN, false));
    }

    /**
     * A date/time timestamp is shown with date, time and UTC offset (ATOM), so it is
     * read back (strtotime(), as AbstractRegistry does) as the same timestamp
     * in any default timezone: neither cut to midnight (date only) nor moved
     * to the current day (time only).
     */
    public function testDateAndTimeTimestampsAreShownLosslessly(): void
    {
        $timezoneBefore = date_default_timezone_get();

        try {
            foreach (['UTC', 'Europe/Zurich', 'America/St_Johns', 'Asia/Kathmandu', 'Pacific/Kiritimati'] as $timezone) {
                date_default_timezone_set($timezone);
                foreach ([\PHP_INT_MIN >> 32, -1, 0, 1, 951_782_400, 1_711_846_800, 1_795_967_100, 2_147_483_648, 4_102_444_799] as $ts) {
                    foreach ([RegistryKeyType::DATE, RegistryKeyType::TIME] as $type) {
                        $shown = $this->valueToString($type, $ts);
                        $context = sprintf('%s, %s, %d: "%s"', $timezone, $type->name, $ts, $shown);

                        // the local time, or UTC where the local offset has seconds
                        $this->assertContains($shown, [date(DateTimeInterface::ATOM, $ts), gmdate(DateTimeInterface::ATOM, $ts)], $context);
                        $this->assertSame($ts, strtotime($shown), $context);
                    }
                }
            }
        } finally {
            date_default_timezone_set($timezoneBefore);
        }
    }

    public function testAlreadyStringDateIsLeftUntouched(): void
    {
        // a non-int DATE value falls through to the string branch
        $this->assertSame('2013-10-16', $this->valueToString(RegistryKeyType::DATE, '2013-10-16'));
    }

    public function testArrayIsJsonEncoded(): void
    {
        $data = ['a' => 'b', 'c' => 1];

        $this->assertSame(json_encode($data, \JSON_THROW_ON_ERROR), $this->valueToString(RegistryKeyType::ARRAY, $data));
    }
}
