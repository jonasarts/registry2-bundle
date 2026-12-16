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

namespace jonasarts\Bundle\RegistryBundle\Tests\Integration;

use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyInterface;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyInterface;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Registry\RedisRegistry;
use jonasarts\Bundle\RegistryBundle\Value\RegistryValueSource;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;
use stdClass;

/**
 * End-to-end integration test for RedisRegistry against a real redis server.
 *
 * Part of the `integration` test suite. It is self-contained (no ordering
 * dependencies). It is opt-in: it runs only when REDIS_HOST is set (port:
 * REDIS_PORT, default 6379), so a local run never touches a redis it was not
 * pointed at; it skips when REDIS_HOST is unset, the phpredis extension is
 * missing or the server is not reachable. It deletes all keys under its prefix.
 */
class RegistryTest extends TestCase
{
    private const string PREFIX = 'bundle-test';

    private const string DELIMITER = '/';

    private const int USER = 2;

    private Redis $redis;

    private RedisRegistry $registry;

    protected function setUp(): void
    {
        if (!\extension_loaded('redis')) {
            $this->markTestSkipped('phpredis extension not available');
        }

        $host = getenv('REDIS_HOST');
        if (false === $host || '' === $host) {
            $this->markTestSkipped('REDIS_HOST not set (the live redis test is opt-in)');
        }

        $port = (int) (getenv('REDIS_PORT') ?: 6379);

        $redis = new Redis();
        try {
            if (!@$redis->connect($host, $port, 1.0)) {
                $this->markTestSkipped(sprintf('redis not reachable at %s:%d', $host, $port));
            }
        } catch (RedisException) {
            $this->markTestSkipped(sprintf('redis not reachable at %s:%d', $host, $port));
        }

        $this->redis = $redis;
        $this->flush();
        $this->registry = new RedisRegistry($redis, self::PREFIX, self::DELIMITER);
    }

    protected function tearDown(): void
    {
        if (isset($this->redis)) {
            $this->flush();
        }
    }

    private function flush(): void
    {
        /** @var array<int, string> $keys */
        $keys = $this->redis->keys(self::PREFIX.self::DELIMITER.'*');
        foreach ($keys as $key) {
            $this->redis->del($key);
        }
    }

    public function testStringRoundTrip(): void
    {
        $this->registry->registryWrite(self::USER, 'key', 'str', RegistryKeyType::STRING, 'hello');

        $this->assertTrue($this->registry->registryExists(self::USER, 'key', 'str', RegistryKeyType::STRING));
        $this->assertSame('hello', $this->registry->registryRead(self::USER, 'key', 'str', RegistryKeyType::STRING));
    }

    public function testIntegerRoundTrip(): void
    {
        $this->registry->registryWrite(self::USER, 'key', 'int', RegistryKeyType::INTEGER, 42);

        $this->assertSame(42, $this->registry->registryRead(self::USER, 'key', 'int', RegistryKeyType::INTEGER));
    }

    public function testBooleanRoundTrip(): void
    {
        $this->registry->registryWrite(self::USER, 'key', 'bln_t', RegistryKeyType::BOOLEAN, true);
        $this->registry->registryWrite(self::USER, 'key', 'bln_f', RegistryKeyType::BOOLEAN, false);

        $this->assertTrue($this->registry->registryRead(self::USER, 'key', 'bln_t', RegistryKeyType::BOOLEAN));
        $this->assertFalse($this->registry->registryRead(self::USER, 'key', 'bln_f', RegistryKeyType::BOOLEAN));
    }

    public function testFloatRoundTrip(): void
    {
        $this->registry->registryWrite(self::USER, 'key', 'flt', RegistryKeyType::FLOAT, 0.5);

        $this->assertSame(0.5, $this->registry->registryRead(self::USER, 'key', 'flt', RegistryKeyType::FLOAT));
    }

    public function testArrayRoundTrip(): void
    {
        $data = ['a' => 'b', 'c' => 1];
        $this->registry->registryWrite(self::USER, 'key', 'arr', RegistryKeyType::ARRAY, $data);

        $this->assertSame($data, $this->registry->registryRead(self::USER, 'key', 'arr', RegistryKeyType::ARRAY));
    }

    public function testDateRoundTrip(): void
    {
        $this->registry->registryWrite(self::USER, 'key', 'dat', RegistryKeyType::DATE, '2013-10-16');

        $this->assertSame(
            strtotime('2013-10-16'),
            $this->registry->registryRead(self::USER, 'key', 'dat', RegistryKeyType::DATE),
        );
    }

    public function testUser0FallbackForRegistry(): void
    {
        // value only present for user 0; reading as USER must fall back to it
        $this->registry->registryWrite(0, 'key', 'shared', RegistryKeyType::STRING, 'global');

        $this->assertSame('global', $this->registry->registryRead(self::USER, 'key', 'shared', RegistryKeyType::STRING));
    }

    public function testSystemRoundTrip(): void
    {
        $this->registry->systemWrite('key', 'str', RegistryKeyType::STRING, 'sys');

        $this->assertTrue($this->registry->systemExists('key', 'str', RegistryKeyType::STRING));
        $this->assertSame('sys', $this->registry->systemRead('key', 'str', RegistryKeyType::STRING));
    }

    public function testDeleteRemovesKey(): void
    {
        $this->registry->registryWrite(self::USER, 'key', 'tmp', RegistryKeyType::STRING, 'x');
        $this->assertTrue($this->registry->registryExists(self::USER, 'key', 'tmp', RegistryKeyType::STRING));

        $this->registry->registryDelete(self::USER, 'key', 'tmp', RegistryKeyType::STRING);
        $this->assertFalse($this->registry->registryExists(self::USER, 'key', 'tmp', RegistryKeyType::STRING));
    }

    public function testBigUserIdsRoundTripAndStayIsolated(): void
    {
        // UUID-derived user ids span 0 .. 2^63-1; these differ only above bit 31
        $userA = (1 << 32) | self::USER;
        $userB = \PHP_INT_MAX;

        $this->registry->registryWrite($userA, 'key', 'big', RegistryKeyType::STRING, 'a');

        $this->assertTrue($this->registry->registryExists($userA, 'key', 'big', RegistryKeyType::STRING));
        $this->assertSame('a', $this->registry->registryRead($userA, 'key', 'big', RegistryKeyType::STRING));
        $this->assertFalse($this->registry->registryExists(self::USER, 'key', 'big', RegistryKeyType::STRING));
        $this->assertFalse($this->registry->registryExists($userB, 'key', 'big', RegistryKeyType::STRING));

        $this->registry->registryWrite($userB, 'key', 'big', RegistryKeyType::STRING, 'b');
        $this->assertSame('b', $this->registry->registryRead($userB, 'key', 'big', RegistryKeyType::STRING));

        $this->registry->registryDelete($userA, 'key', 'big', RegistryKeyType::STRING);
        $this->assertFalse($this->registry->registryExists($userA, 'key', 'big', RegistryKeyType::STRING));
        $this->assertSame('b', $this->registry->registryRead($userB, 'key', 'big', RegistryKeyType::STRING));
    }

    /**
     * A prefix and a key that contain the delimiter (here the default ':')
     * round-trip through the listings against a real server: the listing
     * splits user id and key correctly, and deleting the listed entry removes
     * exactly that entry.
     */
    public function testPrefixAndKeyContainingTheDelimiterRoundTripThroughTheListings(): void
    {
        // like 'my:app'; kept under this test's own prefix
        $prefix = self::PREFIX.':my:app';
        $flush = function () use ($prefix): void {
            /** @var array<int, string> $keys */
            $keys = $this->redis->keys($prefix.':*');
            foreach ($keys as $key) {
                $this->redis->del($key);
            }
        };

        $flush();

        try {
            $registry = new RedisRegistry($this->redis, $prefix, ':');
            $key = 'a:b:'.self::USER;

            $this->assertTrue($registry->registryWrite(self::USER, $key, 'n', RegistryKeyType::STRING, 'r'));
            $this->assertTrue($registry->systemWrite($key, 'n', RegistryKeyType::INTEGER, 7));

            $all = $registry->registryAll();
            $this->assertCount(1, $all);
            $this->assertInstanceOf(RegistryKeyInterface::class, $all[0]);
            $this->assertSame([self::USER, $key, 'n', RegistryKeyType::STRING, 'r'], [$all[0]->getUserId(), $all[0]->getKey(), $all[0]->getName(), $all[0]->getType(), $all[0]->getValue()]);
            $this->assertTrue($registry->registryDelete($all[0]->getUserId(), $all[0]->getKey(), $all[0]->getName(), $all[0]->getType()));
            $this->assertSame([], $registry->registryAll());

            $all = $registry->systemAll();
            $this->assertCount(1, $all);
            $this->assertInstanceOf(SystemKeyInterface::class, $all[0]);
            $this->assertSame([$key, 'n', RegistryKeyType::INTEGER, '7'], [$all[0]->getKey(), $all[0]->getName(), $all[0]->getType(), $all[0]->getValue()]);
            $this->assertTrue($registry->systemDelete($all[0]->getKey(), $all[0]->getName(), $all[0]->getType()));
            $this->assertSame([], $registry->systemAll());
        } finally {
            $flush();
        }
    }

    /**
     * The atomic Lua write script (phpredis rawCommand) against the real server.
     */
    public function testScriptedWriteCleansUpAtomically(): void
    {
        $registry = $this->registry;
        $user = \PHP_INT_MAX;

        $registry->registryWrite(0, 'grid', 'cols', 'a', new stdClass());
        $this->assertFalse($registry->registryWrite($user, 'grid', 'cols', 'a', new stdClass()));
        $this->assertTrue($registry->registryWrite($user, 'grid', 'cols', 'a', []));
        $this->assertSame('[]', $this->redis->hGet(self::PREFIX.'/registry/'.$user.'/grid', 'cols/a'));
        $this->assertTrue($registry->registryWrite($user, 'grid', 'cols', 'a', new stdClass()));
        $this->assertFalse($this->redis->hExists(self::PREFIX.'/registry/'.$user.'/grid', 'cols/a'));

        $registry->registryWrite(0, 'ui', 'flag', 'b', true);
        $registry->registryWrite($user, 'ui', 'flag', 'b', false);
        $this->assertTrue($registry->registryWrite($user, 'ui', 'flag', 'b', '1'));
        $this->assertFalse($registry->registryExists($user, 'ui', 'flag', 'b'));
    }

    /**
     * The Lua read script against the real server.
     */
    public function testScriptedResolveReadsBothUsersInOneScript(): void
    {
        $registry = $this->registry;
        $user = 2 ** 62 + 1;

        $registry->registryWrite(0, 'ui', 'theme', 's', 'light');
        $registry->registryWrite($user, 'ui', 'theme', 's', 'blue');
        $registry->registryWrite(0, 'grid', 'cols', 'a', ['filters' => new stdClass()]);

        $resolved = $registry->registryResolveMany($user, [
            'theme' => ['ui', 'theme', 's'],
            'cols' => ['grid', 'cols', 'a'],
            'none' => ['ui', 'none', 's'],
        ], json_objects: true);

        $this->assertSame(['blue', RegistryValueSource::USER, 'blue', 'light'], [$resolved['theme']->value, $resolved['theme']->source, $resolved['theme']->userRaw, $resolved['theme']->userZeroRaw]);
        $this->assertSame([RegistryValueSource::USER_ZERO, '{"filters":{}}'], [$resolved['cols']->source, json_encode($resolved['cols']->value)]);
        $this->assertSame([null, RegistryValueSource::NONE, null, null], [$resolved['none']->value, $resolved['none']->source, $resolved['none']->userRaw, $resolved['none']->userZeroRaw]);
    }

    /**
     * The Lua write script with the caller's default as fallback, and the
     * resolution with it, against the real server (64-bit user ids).
     */
    public function testScriptedWriteCleansUpAgainstTheCallersDefault(): void
    {
        $registry = $this->registry;
        $user = 2 ** 62 + 1;
        $hash = self::PREFIX.'/registry/'.$user.'/grid';

        $this->assertFalse($registry->registryWriteDefault($user, 'grid', 'cols', 'a', new stdClass(), new stdClass()));
        $this->assertTrue($registry->registryWriteDefault($user, 'grid', 'cols', 'a', [], new stdClass()));
        $this->assertSame('[]', $this->redis->hGet($hash, 'cols/a'));
        $this->assertTrue($registry->registryWriteDefault($user, 'grid', 'cols', 'a', new stdClass(), new stdClass()));
        $this->assertFalse($this->redis->hExists($hash, 'cols/a'));

        // user 0's value comes before the caller's default
        $registry->registryWrite(0, 'ui', 'flag', 'b', true);
        $this->assertTrue($registry->registryWriteDefault(\PHP_INT_MAX, 'ui', 'flag', 'b', false, false));
        $this->assertTrue($registry->registryWriteDefault(\PHP_INT_MAX, 'ui', 'flag', 'b', '1', false));
        $this->assertFalse($registry->registryExists(\PHP_INT_MAX, 'ui', 'flag', 'b'));

        $resolved = $registry->registryResolveManyDefault($user, [
            'cols' => ['grid', 'cols', 'a', ['filters' => new stdClass()]],
            'flag' => ['ui', 'flag', 'b', false],
            'none' => ['ui', 'none', 's'],
        ], json_objects: true);
        $this->assertSame([RegistryValueSource::CALLER_DEFAULT, '{"filters":{}}'], [$resolved['cols']->source, json_encode($resolved['cols']->value)]);
        $this->assertSame([true, RegistryValueSource::USER_ZERO], [$resolved['flag']->value, $resolved['flag']->source]);
        $this->assertSame(RegistryValueSource::NONE, $resolved['none']->source);
    }

    /**
     * registryNames() / systemNames() against the real server: one HKEYS on
     * the user's resp. the system hash, no KEYS; only the names of exactly
     * this scope and key.
     */
    public function testNamesReadOneHashWithoutKeys(): void
    {
        $user = (1 << 32) | self::USER; // differs from self::USER only above bit 31
        $this->registry->registryWrite($user, 'display', 'node.2.field.10', RegistryKeyType::STRING, 'x');
        $this->registry->registryWrite($user, 'display', 'node.10.field.2', RegistryKeyType::INTEGER, 4);
        $this->registry->registryWrite($user, 'display', 'node.10.field.2', RegistryKeyType::STRING, 'second type');
        $this->registry->registryWrite($user, 'display', 'empty', RegistryKeyType::STRING, '');
        $this->registry->registryWrite(0, 'display', 'shared', RegistryKeyType::STRING, 'x');
        $this->registry->registryWrite(self::USER, 'display', 'low', RegistryKeyType::STRING, 'x');
        $this->registry->registryWrite($user, 'display/sub', 'sub.hive', RegistryKeyType::STRING, 'x');
        $this->registry->systemWrite('display', 'system', RegistryKeyType::STRING, 'x');

        $keysBefore = $this->commandCalls('keys');
        $hkeysBefore = $this->commandCalls('hkeys');

        $this->assertSame(['empty', 'node.10.field.2', 'node.2.field.10'], $this->registry->registryNames($user, 'display'));

        $this->assertSame($keysBefore, $this->commandCalls('keys'));
        $this->assertSame($hkeysBefore + 1, $this->commandCalls('hkeys'));

        $this->assertSame(['shared'], $this->registry->registryNames(0, 'display'));
        $this->assertSame(['low'], $this->registry->registryNames(self::USER, 'display'));
        $this->assertSame(['sub.hive'], $this->registry->registryNames($user, 'display/sub'));
        $this->assertSame([], $this->registry->registryNames(\PHP_INT_MAX, 'display'));
        $this->assertSame([], $this->registry->registryNames($user, 'none'));

        // the system scope: one HKEYS on its hash, no user values
        $this->registry->systemWrite('display', 'mail.host', RegistryKeyType::STRING, 'x');
        $keysBefore = $this->commandCalls('keys');
        $hkeysBefore = $this->commandCalls('hkeys');
        $this->assertSame(['mail.host', 'system'], $this->registry->systemNames('display'));
        $this->assertSame($keysBefore, $this->commandCalls('keys'));
        $this->assertSame($hkeysBefore + 1, $this->commandCalls('hkeys'));
        $this->assertSame([], $this->registry->systemNames('display/sub'));
    }

    /**
     * How often the server ran a command (INFO commandstats).
     */
    private function commandCalls(string $command): int
    {
        $stats = $this->redis->info('commandstats');
        $this->assertIsArray($stats);
        $line = $stats['cmdstat_'.$command] ?? '';
        $this->assertIsString($line);

        return preg_match('/calls=(\d+)/', $line, $match) ? (int) $match[1] : 0;
    }
}
