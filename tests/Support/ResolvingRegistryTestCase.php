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

namespace jonasarts\Bundle\RegistryBundle\Tests\Support;

use Closure;
use DateTimeImmutable;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Registry\ResolvingRegistryInterface;
use jonasarts\Bundle\RegistryBundle\Value\RegistryResolvedValue;
use jonasarts\Bundle\RegistryBundle\Value\RegistryValueSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The registry facade's resolution and its write clean-up. Each subclass sweeps
 * them over its registries (a built-in one and the same engine behind only
 * RegistryEngineInterface, the step-by-step path): all must behave the same.
 */
abstract class ResolvingRegistryTestCase extends TestCase
{
    protected const string DEFAULTS = __DIR__.'/../fixtures/registry_defaults.yaml';

    /** a 63-bit user id, as mapped from a UUID */
    protected const int USER = 0x7A3F_0000_0000_1234;

    /**
     * @return array<string, array{Closure(?string): ResolvingRegistryInterface}>
     */
    abstract public static function registryProvider(): array;

    /**
     * @param Closure(?string): ResolvingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testResolveReportsTheSourceAndTheStoredValues(Closure $factory): void
    {
        $registry = $factory(self::DEFAULTS);
        $registry->registryWrite(0, 'app', 'theme', 's', 'light');
        $registry->registryWrite(self::USER, 'app', 'theme', 's', 'blue');
        $registry->registryWrite(0, 'app', 'size', 'i', 12);

        $this->assertEquals(new RegistryResolvedValue('blue', RegistryValueSource::USER, 'blue', 'blue', 'light'), $registry->registryResolve(self::USER, 'app', 'theme', 's'));
        $this->assertEquals(new RegistryResolvedValue(12, RegistryValueSource::USER_ZERO, '12', null, '12'), $registry->registryResolve(self::USER, 'app', 'size', 'i'));
        $this->assertEquals(new RegistryResolvedValue(7, RegistryValueSource::DEFAULTS_FILE, null, null, null), $registry->registryResolve(self::USER, 'app', 'count', 'i'));
        $this->assertEquals(new RegistryResolvedValue(null, RegistryValueSource::NONE, null, null, null), $registry->registryResolve(self::USER, 'app', 'none', 's'));

        // user 0's own row counts as its own value
        $this->assertEquals(new RegistryResolvedValue('light', RegistryValueSource::USER, 'light', 'light', 'light'), $registry->registryResolve(0, 'app', 'theme', 's'));

        // same effective values as the unchanged read methods
        $this->assertSame('blue', $registry->registryRead(self::USER, 'app', 'theme', 's'));
        $this->assertSame(12, $registry->registryRead(self::USER, 'app', 'size', 'i'));
        $this->assertSame(7, $registry->registryRead(self::USER, 'app', 'count', 'i'));
        $this->assertNull($registry->registryRead(self::USER, 'app', 'none', 's'));
    }

    /**
     * @param Closure(?string): ResolvingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testResolveManyKeepsKeysAndOrder(Closure $factory): void
    {
        $registry = $factory(null);
        $registry->registryWrite(0, 'ui', 'b', 'b', true);
        $registry->registryWrite(self::USER, 'ui', 'a', 'f', 1.5);

        $resolved = $registry->registryResolveMany(self::USER, [
            'second' => ['ui', 'b', RegistryKeyType::BOOLEAN],
            'first' => ['ui', 'a', 'float'],
            3 => ['ui', 'c', 's'],
        ]);

        $this->assertSame(['second', 'first', 3], array_keys($resolved));
        $this->assertTrue($resolved['second']->value);
        $this->assertSame(RegistryValueSource::USER_ZERO, $resolved['second']->source);
        $this->assertSame(1.5, $resolved['first']->value);
        $this->assertSame(RegistryValueSource::NONE, $resolved[3]->source);
        $this->assertSame([], $registry->registryResolveMany(self::USER, []));
    }

    /**
     * @param Closure(?string): ResolvingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testJsonObjectsKeepObjectsDistinctFromLists(Closure $factory): void
    {
        $registry = $factory(null);
        $registry->registryWrite(0, 'grid', 'columns', 'a', ['filters' => new stdClass(), 'order' => []]);

        $this->assertSame('{"filters":{},"order":[]}', $registry->registryResolve(self::USER, 'grid', 'columns', 'a')->raw);

        $objects = $registry->registryResolve(self::USER, 'grid', 'columns', 'a', json_objects: true)->value;
        $this->assertInstanceOf(stdClass::class, $objects);
        $this->assertInstanceOf(stdClass::class, $objects->filters);
        $this->assertSame([], $objects->order);
        $this->assertSame('{"filters":{},"order":[]}', json_encode($objects));

        // type 'a' unchanged: associative arrays, {} and [] both an empty array
        $this->assertSame(['filters' => [], 'order' => []], $registry->registryResolve(self::USER, 'grid', 'columns', 'a')->value);
        $this->assertSame(['filters' => [], 'order' => []], $registry->registryRead(self::USER, 'grid', 'columns', 'a'));
    }

    /**
     * The clean-up compares stored forms: [user 0's value, the user's value, cleaned up?].
     *
     * @return array<string, array{string, mixed, mixed, bool}>
     */
    public static function cleanUpProvider(): array
    {
        return [
            'bool true = "1"' => ['b', true, '1', true],
            'bool "1" = true' => ['b', '1', true, true],
            'bool false vs "0"' => ['b', false, '0', false],
            'int 7 = "7"' => ['i', 7, '7', true],
            'float 1.0 = int 1' => ['f', 1.0, 1, true],
            'float 1.5 vs "1.50"' => ['f', 1.5, '1.50', false],
            'string equal' => ['s', 'x', 'x', true],
            'string case differs' => ['s', 'x', 'X', false],
            'json object vs list' => ['a', new stdClass(), [], false],
            'json list vs object' => ['a', [], new stdClass(), false],
            'json equal' => ['a', ['a' => 1], ['a' => 1], true],
            'json key order differs' => ['a', ['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1], false],
            'date as DateTime = ISO string' => ['d', new DateTimeImmutable('2026-12-16T10:00:00+01:00'), '2026-12-16T10:00:00+01:00', true],
        ];
    }

    /**
     * @param Closure(?string): ResolvingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testTheCleanUpComparesStoredForms(Closure $factory): void
    {
        foreach (self::cleanUpProvider() as $case => [$type, $shared, $own, $cleaned]) {
            $registry = $factory(null);
            $registry->registryWrite(0, 'k', 'n', $type, $shared);
            $registry->registryWrite(self::USER, 'k', 'n', $type, 'something else');

            $this->assertTrue($registry->registryWrite(self::USER, 'k', 'n', $type, $own), $case);
            $this->assertSame(!$cleaned, $registry->registryExists(self::USER, 'k', 'n', $type), $case);
            $this->assertSame($cleaned ? RegistryValueSource::USER_ZERO : RegistryValueSource::USER, $registry->registryResolve(self::USER, 'k', 'n', $type)->source, $case);
        }
    }

    /**
     * @param Closure(?string): ResolvingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testWriteReturnsFalseOnlyWhenEqualAndNothingStored(Closure $factory): void
    {
        $registry = $factory(null);

        $this->assertTrue($registry->registryWrite(0, 'k', 'n', 's', 'x'));
        $this->assertFalse($registry->registryWrite(self::USER, 'k', 'n', 's', 'x'));
        $this->assertTrue($registry->registryWrite(self::USER, 'k', 'n', 's', 'y'));
        $this->assertTrue($registry->registryWrite(self::USER, 'k', 'n', 's', 'x'));
        $this->assertFalse($registry->registryExists(self::USER, 'k', 'n', 's'));
    }

    /**
     * Without a value of user 0 the defaults file's value is the shared default.
     *
     * @param Closure(?string): ResolvingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testTheCleanUpFallsBackToTheDefaultsFile(Closure $factory): void
    {
        $registry = $factory(self::DEFAULTS);

        $this->assertFalse($registry->registryWrite(self::USER, 'app', 'theme', 's', 'dark'));
        $this->assertFalse($registry->registryWrite(self::USER, 'app', 'count', 'i', 7));
        $this->assertTrue($registry->registryWrite(self::USER, 'app', 'count', 'i', 8));
        $this->assertSame(RegistryValueSource::USER, $registry->registryResolve(self::USER, 'app', 'count', 'i')->source);

        // a value of user 0 replaces the file as the reference
        $registry->registryWrite(0, 'app', 'theme', 's', 'light');
        $this->assertTrue($registry->registryWrite(self::USER, 'app', 'theme', 's', 'dark'));
        $this->assertSame('dark', $registry->registryRead(self::USER, 'app', 'theme', 's'));
    }
}
