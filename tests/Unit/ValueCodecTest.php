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

use DateTimeImmutable;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Value\ValueCodec;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Stringable;

final class ValueCodecTest extends TestCase
{
    /**
     * @return array<string, array{RegistryKeyType, mixed, string}>
     */
    public static function encodeProvider(): array
    {
        $stringable = new class implements Stringable {
            public function __toString(): string
            {
                return 'str';
            }
        };

        return [
            'string' => [RegistryKeyType::STRING, 'a b', 'a b'],
            'int' => [RegistryKeyType::INTEGER, \PHP_INT_MAX, '9223372036854775807'],
            'true' => [RegistryKeyType::BOOLEAN, true, '1'],
            'false' => [RegistryKeyType::BOOLEAN, false, ''],
            'float' => [RegistryKeyType::FLOAT, 0.1, '0.1'],
            'whole float' => [RegistryKeyType::FLOAT, 1.0, '1'],
            'null' => [RegistryKeyType::STRING, null, ''],
            'list' => [RegistryKeyType::ARRAY, [1, 2], '[1,2]'],
            'empty array' => [RegistryKeyType::ARRAY, [], '[]'],
            'empty object' => [RegistryKeyType::ARRAY, new stdClass(), '{}'],
            'map' => [RegistryKeyType::ARRAY, ['a' => ['b' => new stdClass()]], '{"a":{"b":{}}}'],
            'stringable' => [RegistryKeyType::STRING, $stringable, 'str'],
            'date' => [RegistryKeyType::DATE, new DateTimeImmutable('2026-12-16T00:00:00+00:00'), '2026-12-16T00:00:00+00:00'],
            'time' => [RegistryKeyType::TIME, new DateTimeImmutable('2026-12-16T08:30:00+01:00'), '2026-12-16T08:30:00+01:00'],
            'date as timestamp' => [RegistryKeyType::DATE, 1_765_843_200, '1765843200'],
        ];
    }

    #[DataProvider('encodeProvider')]
    public function testEncode(RegistryKeyType $type, mixed $value, string $expected): void
    {
        $this->assertSame($expected, ValueCodec::encode($type, $value));
    }

    public function testEncodeThrowsOnValuesJsonCannotEncode(): void
    {
        $this->expectException(JsonException::class);

        ValueCodec::encode(RegistryKeyType::ARRAY, [\NAN]);
    }

    /**
     * @return array<string, array{RegistryKeyType, string, mixed}>
     */
    public static function decodeProvider(): array
    {
        return [
            'int' => [RegistryKeyType::INTEGER, '9223372036854775807', \PHP_INT_MAX],
            'bool' => [RegistryKeyType::BOOLEAN, '1', true],
            'bool empty' => [RegistryKeyType::BOOLEAN, '', false],
            'bool "0"' => [RegistryKeyType::BOOLEAN, '0', false],
            'float' => [RegistryKeyType::FLOAT, '0.1', 0.1],
            'string' => [RegistryKeyType::STRING, ' x ', ' x '],
            'date timestamp' => [RegistryKeyType::DATE, '1765843200', 1_765_843_200],
            'date iso' => [RegistryKeyType::DATE, '2026-12-16T00:00:00+00:00', 1_797_379_200],
            'array object as array' => [RegistryKeyType::ARRAY, '{"a":{}}', ['a' => []]],
            'array list' => [RegistryKeyType::ARRAY, '[1,2]', [1, 2]],
        ];
    }

    #[DataProvider('decodeProvider')]
    public function testDecode(RegistryKeyType $type, string $raw, mixed $expected): void
    {
        $this->assertSame($expected, ValueCodec::decode($type, $raw));
    }

    public function testDecodeWithJsonObjectsKeepsObjects(): void
    {
        $value = ValueCodec::decode(RegistryKeyType::ARRAY, '{"a":{},"b":[],"c":[{}]}', true);

        $this->assertInstanceOf(stdClass::class, $value);
        $this->assertEquals(new stdClass(), $value->a);
        $this->assertSame([], $value->b);
        $this->assertEquals([new stdClass()], $value->c);
        $this->assertSame('{"a":{},"b":[],"c":[{}]}', json_encode($value));
        $this->assertSame([], ValueCodec::decode(RegistryKeyType::ARRAY, '[]', true));
    }

    public function testJsonObjectsIsIgnoredForOtherTypes(): void
    {
        $this->assertSame('{}', ValueCodec::decode(RegistryKeyType::STRING, '{}', true));
    }

    /**
     * The stored form round-trips: decode(encode(x)) encodes to the same string.
     */
    #[DataProvider('encodeProvider')]
    public function testStoredFormIsStable(RegistryKeyType $type, mixed $value, string $expected): void
    {
        if (RegistryKeyType::DATE === $type || RegistryKeyType::TIME === $type) {
            $this->assertIsInt(ValueCodec::decode($type, $expected));

            return;
        }

        $this->assertSame($expected, ValueCodec::encode($type, ValueCodec::decode($type, $expected, true)));
    }
}
