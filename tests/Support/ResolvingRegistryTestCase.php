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
use jonasarts\Bundle\RegistryBundle\Exception\RuntimeException;
use jonasarts\Bundle\RegistryBundle\Registry\ListingRegistryInterface;
use jonasarts\Bundle\RegistryBundle\Value\RegistryResolvedValue;
use jonasarts\Bundle\RegistryBundle\Value\RegistryValueSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The registry facade's resolution, its write clean-up and the name listing
 * (registryNames(), systemNames()). Each subclass sweeps
 * them over its registries (a built-in one and the same engine behind only
 * RegistryEngineInterface, the step-by-step path): all must behave the same.
 */
abstract class ResolvingRegistryTestCase extends TestCase
{
    protected const string DEFAULTS = __DIR__.'/../fixtures/registry_defaults.yaml';

    /** a 63-bit user id, as mapped from a UUID */
    protected const int USER = 0x7A3F_0000_0000_1234;

    /**
     * @return array<string, array{Closure(?string): ListingRegistryInterface}>
     */
    abstract public static function registryProvider(): array;

    /**
     * @param Closure(?string): ListingRegistryInterface $factory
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
     * @param Closure(?string): ListingRegistryInterface $factory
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
     * @param Closure(?string): ListingRegistryInterface $factory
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
     * @param Closure(?string): ListingRegistryInterface $factory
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
     * @param Closure(?string): ListingRegistryInterface $factory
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
     * @param Closure(?string): ListingRegistryInterface $factory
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

    /**
     * The caller's default replaces the defaults file; user 0's value still
     * comes first.
     *
     * @param Closure(?string): ListingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testWriteDefaultCleansUpAgainstTheCallersDefault(Closure $factory): void
    {
        $registry = $factory(self::DEFAULTS); // app:theme = dark

        $this->assertFalse($registry->registryWriteDefault(self::USER, 'app', 'theme', 's', 'blue', 'blue'));
        $this->assertFalse($registry->registryExists(self::USER, 'app', 'theme', 's'));

        // the defaults file is not consulted
        $this->assertTrue($registry->registryWriteDefault(self::USER, 'app', 'theme', 's', 'dark', 'blue'));
        $this->assertSame('dark', $registry->registryResolveDefault(self::USER, 'app', 'theme', 's', 'blue')->userRaw);
        $this->assertTrue($registry->registryWriteDefault(self::USER, 'app', 'theme', 's', 'blue', 'blue'));
        $this->assertFalse($registry->registryExists(self::USER, 'app', 'theme', 's'));
        $this->assertEquals(new RegistryResolvedValue('blue', RegistryValueSource::CALLER_DEFAULT, 'blue', null, null), $registry->registryResolveDefault(self::USER, 'app', 'theme', 's', 'blue'));

        // a value of user 0 replaces the caller's default as the reference
        $registry->registryWrite(0, 'app', 'theme', 's', 'light');
        $this->assertTrue($registry->registryWriteDefault(self::USER, 'app', 'theme', 's', 'blue', 'blue'));
        $this->assertSame(RegistryValueSource::USER, $registry->registryResolveDefault(self::USER, 'app', 'theme', 's', 'blue')->source);
        $this->assertTrue($registry->registryWriteDefault(self::USER, 'app', 'theme', 's', 'light', 'blue'));
        $this->assertEquals(new RegistryResolvedValue('light', RegistryValueSource::USER_ZERO, 'light', null, 'light'), $registry->registryResolveDefault(self::USER, 'app', 'theme', 's', 'blue'));
    }

    /**
     * The caller's default is compared by its stored form, like user 0's value.
     *
     * @param Closure(?string): ListingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testTheCallersDefaultIsComparedByStoredForm(Closure $factory): void
    {
        foreach (self::cleanUpProvider() as $case => [$type, $default, $own, $cleaned]) {
            $registry = $factory(null);
            $registry->registryWriteDefault(self::USER, 'k', 'n', $type, 'something else', $default);

            $this->assertTrue($registry->registryWriteDefault(self::USER, 'k', 'n', $type, $own, $default), $case);
            $this->assertSame(!$cleaned, $registry->registryExists(self::USER, 'k', 'n', $type), $case);
            $this->assertSame($cleaned ? RegistryValueSource::CALLER_DEFAULT : RegistryValueSource::USER, $registry->registryResolveDefault(self::USER, 'k', 'n', $type, $default)->source, $case);
        }
    }

    /**
     * The clean-up is invisible to the reader: whether a value was stored or
     * cleaned up, it resolves to its stored form decoded.
     *
     * @param Closure(?string): ListingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testTheCallersDefaultResolvesAsIfUserZeroHadStoredIt(Closure $factory): void
    {
        $registry = $factory(null);

        $this->assertFalse($registry->registryWriteDefault(self::USER, 'ui', 'flag', 'b', true, '1'));
        $this->assertEquals(new RegistryResolvedValue(true, RegistryValueSource::CALLER_DEFAULT, '1', null, null), $registry->registryResolveDefault(self::USER, 'ui', 'flag', 'b', '1'));

        $this->assertEquals(new RegistryResolvedValue(1.0, RegistryValueSource::CALLER_DEFAULT, '1', null, null), $registry->registryResolveDefault(self::USER, 'ui', 'zoom', 'f', 1));
        $this->assertSame(1_781_600_400, $registry->registryResolveDefault(self::USER, 'ui', 'since', 'd', new DateTimeImmutable('2026-06-16T11:00:00+02:00'))->value);

        $objects = $registry->registryResolveDefault(self::USER, 'grid', 'columns', 'a', ['filters' => new stdClass()], json_objects: true);
        $this->assertSame('{"filters":{}}', $objects->raw);
        $this->assertSame('{"filters":{}}', json_encode($objects->value));
        $this->assertSame(['filters' => []], $registry->registryResolveDefault(self::USER, 'grid', 'columns', 'a', ['filters' => new stdClass()])->value);
    }

    /**
     * A default of null is a real default: stored form '' (the stored form of
     * null), the defaults file stays out.
     *
     * @param Closure(?string): ListingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testANullDefaultIsARealDefault(Closure $factory): void
    {
        $registry = $factory(self::DEFAULTS); // app:theme = dark

        $this->assertEquals(new RegistryResolvedValue('', RegistryValueSource::CALLER_DEFAULT, '', null, null), $registry->registryResolveDefault(self::USER, 'app', 'theme', 's', null));
        $this->assertFalse($registry->registryWriteDefault(self::USER, 'app', 'theme', 's', null, null));
        $this->assertFalse($registry->registryWriteDefault(self::USER, 'app', 'theme', 's', '', null));
        $this->assertTrue($registry->registryWriteDefault(self::USER, 'app', 'theme', 's', 'dark', null));
        $this->assertTrue($registry->registryExists(self::USER, 'app', 'theme', 's'));

        // integer: null and 0 differ in stored form ('' vs '0')
        $this->assertTrue($registry->registryWriteDefault(self::USER, 'app', 'count', 'i', 0, null));
        $this->assertSame('0', $registry->registryResolveDefault(self::USER, 'app', 'count', 'i', null)->userRaw);
        $this->assertSame(0, $registry->registryResolveDefault(self::USER + 1, 'app', 'count', 'i', null)->value);
    }

    /**
     * User 0 always stores and never cleans up; its own row is USER.
     *
     * @param Closure(?string): ListingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testUserZeroIgnoresTheCallersDefault(Closure $factory): void
    {
        $registry = $factory(null);

        $this->assertSame(RegistryValueSource::CALLER_DEFAULT, $registry->registryResolveDefault(0, 'app', 'theme', 's', 'blue')->source);
        $this->assertTrue($registry->registryWriteDefault(0, 'app', 'theme', 's', 'blue', 'blue'));
        $this->assertTrue($registry->registryExists(0, 'app', 'theme', 's'));
        $this->assertEquals(new RegistryResolvedValue('blue', RegistryValueSource::USER, 'blue', 'blue', 'blue'), $registry->registryResolveDefault(0, 'app', 'theme', 's', 'other'));
    }

    /**
     * Entries with and without a caller's default (null included) in one call.
     *
     * @param Closure(?string): ListingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testResolveManyDefaultMixesEntriesWithAndWithoutDefault(Closure $factory): void
    {
        $registry = $factory(self::DEFAULTS); // app:theme = dark, app:count = 7
        $registry->registryWrite(0, 'ui', 'size', 'i', 12);
        $registry->registryWrite(self::USER, 'ui', 'mode', 's', 'compact');

        $resolved = $registry->registryResolveManyDefault(self::USER, [
            'file' => ['app', 'theme', 's'],
            'caller' => ['app', 'count', 'i', 3],
            'null' => ['app', 'none', 's', null],
            'none' => ['app', 'none', 's'],
            9 => ['ui', 'size', 'i', 5],
            'own' => ['ui', 'mode', RegistryKeyType::STRING, 'wide'],
        ]);

        $this->assertSame(['file', 'caller', 'null', 'none', 9, 'own'], array_keys($resolved));
        $this->assertEquals(new RegistryResolvedValue('dark', RegistryValueSource::DEFAULTS_FILE, null, null, null), $resolved['file']);
        $this->assertEquals(new RegistryResolvedValue(3, RegistryValueSource::CALLER_DEFAULT, '3', null, null), $resolved['caller']);
        $this->assertEquals(new RegistryResolvedValue('', RegistryValueSource::CALLER_DEFAULT, '', null, null), $resolved['null']);
        $this->assertEquals(new RegistryResolvedValue(null, RegistryValueSource::NONE, null, null, null), $resolved['none']);
        $this->assertEquals(new RegistryResolvedValue(12, RegistryValueSource::USER_ZERO, '12', null, '12'), $resolved[9]);
        $this->assertSame(['compact', RegistryValueSource::USER], [$resolved['own']->value, $resolved['own']->source]);
        $this->assertSame([], $registry->registryResolveManyDefault(self::USER, []));

        // registryResolveMany() ignores a fourth element
        $this->assertSame(RegistryValueSource::DEFAULTS_FILE, $registry->registryResolveMany(self::USER, [['app', 'count', 'i', 3]])[0]->source);
    }

    /**
     * @param Closure(?string): ListingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testWriteDefaultRejectsANameWithTheDelimiter(Closure $factory): void
    {
        $this->expectException(RuntimeException::class);

        $factory(null)->registryWriteDefault(self::USER, 'k', 'a:b', 's', 'x', 'y');
    }

    /**
     * Only the user's own names under exactly this key: not user 0's, not the
     * defaults file's, not another user's or hive's, not the system scope's.
     *
     * @param Closure(?string): ListingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testNamesListOnlyTheUsersOwnNamesOfTheKey(Closure $factory): void
    {
        $registry = $factory(self::DEFAULTS); // the defaults file has app:theme and app:count
        $registry->registryWrite(self::USER, 'app', 'display.12.34', 's', 'wide');
        $registry->registryWrite(self::USER, 'app', 'display.12.4', 'i', 3);
        $registry->registryWrite(self::USER, 'app', 'empty', 's', '');
        $registry->registryWrite(0, 'app', 'shared', 's', 'x');                  // user 0
        $registry->registryWrite(self::USER + 1, 'app', 'other.user', 's', 'x'); // another user
        $registry->registryWrite(self::USER, 'apps', 'other.hive', 's', 'x');    // another hive
        $registry->registryWrite(self::USER, 'ap', 'prefix.hive', 's', 'x');     // a prefix of the hive
        $registry->systemWrite('app', 'system', 's', 'x');                       // system scope

        $this->assertSame(['display.12.34', 'display.12.4', 'empty'], $registry->registryNames(self::USER, 'app'));
        $this->assertSame(['other.hive'], $registry->registryNames(self::USER, 'apps'));
        $this->assertSame(['other.user'], $registry->registryNames(self::USER + 1, 'app'));
        $this->assertSame([], $registry->registryNames(self::USER, 'none'));
        $this->assertSame([], $registry->registryNames(self::USER + 2, 'app'));
    }

    /**
     * User 0 is an ordinary caller: its own names, and nobody falls back to them.
     *
     * @param Closure(?string): ListingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testNamesOfUserZeroAreItsOwnWithoutFallback(Closure $factory): void
    {
        $registry = $factory(self::DEFAULTS);
        $registry->registryWrite(0, 'ui', 'theme', 's', 'light');
        $registry->registryWrite(0, 'ui', 'columns', 'a', ['a']);

        $this->assertSame(['columns', 'theme'], $registry->registryNames(0, 'ui'));
        $this->assertSame([], $registry->registryNames(self::USER, 'ui'));
        $this->assertSame([], $registry->registryNames(0, 'app')); // the defaults file is no stored value

        // a user's value equal to user 0's is cleaned up, so it is not listed
        $registry->registryWrite(self::USER, 'ui', 'theme', 's', 'dark');
        $this->assertSame(['theme'], $registry->registryNames(self::USER, 'ui'));
        $registry->registryWrite(self::USER, 'ui', 'theme', 's', 'light');
        $this->assertSame([], $registry->registryNames(self::USER, 'ui'));
        $this->assertSame(['columns', 'theme'], $registry->registryNames(0, 'ui'));
    }

    /**
     * Byte order (strcmp), no duplicates (a name stored with a second type is
     * listed once), a deleted name is gone; users that differ only above
     * bit 31 stay apart.
     *
     * @param Closure(?string): ListingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testNamesAreSortedByByteOrderAndUnique(Closure $factory): void
    {
        $registry = $factory(null);
        $user = self::USER & 0xFFFF_FFFF; // same low 32 bits as self::USER
        foreach (['b', 'B', 'a', '10', '9', 'ä', 'a.b', '_'] as $name) {
            $registry->registryWrite(self::USER, 'sort', $name, 's', 'x');
        }

        $registry->registryWrite(self::USER, 'sort', 'a', 'i', 1); // second type of 'a' (Redis: a second field)
        $registry->registryWrite($user, 'sort', 'low', 's', 'x');

        $this->assertSame(['10', '9', 'B', '_', 'a', 'a.b', 'b', 'ä'], $registry->registryNames(self::USER, 'sort'));
        $this->assertSame(['low'], $registry->registryNames($user, 'sort'));

        $registry->registryDelete(self::USER, 'sort', 'b', 's');
        $this->assertSame(['10', '9', 'B', '_', 'a', 'a.b', 'ä'], $registry->registryNames(self::USER, 'sort'));
    }

    /**
     * Only the system names of exactly this key: no user values (not even
     * user 0's), no defaults file; byte order, each name once.
     *
     * @param Closure(?string): ListingRegistryInterface $factory
     */
    #[DataProvider('registryProvider')]
    public function testSystemNamesListOnlyTheSystemNamesOfTheKey(Closure $factory): void
    {
        $registry = $factory(self::DEFAULTS); // the defaults file has system app:version
        foreach (['b', 'B', '10', '9', 'mail.host', 'empty'] as $name) {
            $registry->systemWrite('app', $name, 's', 'empty' === $name ? '' : 'x');
        }

        $registry->systemWrite('app', 'b', 'i', 2);              // second type of 'b'
        $registry->systemWrite('apps', 'other.hive', 's', 'x');  // another key
        $registry->systemWrite('ap', 'prefix.hive', 's', 'x');   // a prefix of the key
        $registry->registryWrite(0, 'app', 'user.zero', 's', 'x');
        $registry->registryWrite(self::USER, 'app', 'user', 's', 'x');

        $this->assertSame(['10', '9', 'B', 'b', 'empty', 'mail.host'], $registry->systemNames('app'));
        $this->assertSame(['other.hive'], $registry->systemNames('apps'));
        $this->assertSame([], $registry->systemNames('none'));
        $this->assertSame(['user'], $registry->registryNames(self::USER, 'app'));

        $registry->systemDelete('app', 'mail.host', 's');
        $this->assertSame(['10', '9', 'B', 'b', 'empty'], $registry->systemNames('app'));
    }
}
