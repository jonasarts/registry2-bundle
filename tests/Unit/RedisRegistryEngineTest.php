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

use jonasarts\Bundle\RegistryBundle\Engine\RedisRegistryEngine;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKey;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKey;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Exception\InvalidArgumentException;
use jonasarts\Bundle\RegistryBundle\Tests\Support\InMemoryRedisClient;
use jonasarts\Bundle\RegistryBundle\Tests\Support\TestRedisClient;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

class RedisRegistryEngineTest extends TestCase
{
    private const string PREFIX = 'reg';

    private const string DELIMITER = ':';

    private function createEngine(TestRedisClient&MockObject $redis): RedisRegistryEngine
    {
        return new RedisRegistryEngine($redis, self::PREFIX, self::DELIMITER);
    }

    // --- Constructor validation ---

    public function testConstructorRejectsEmptyDelimiter(): void
    {
        $redis = $this->createStub(TestRedisClient::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('registry_delimiter must be non-empty');

        new RedisRegistryEngine($redis, 'prefix', '');
    }

    public function testConstructorRejectsUnsupportedClient(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported redis client');

        new RedisRegistryEngine(new stdClass(), 'prefix', ':');
    }

    // --- Registry: type->value used in field names ---

    public function testRegistryExistsUsesTypeValue(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hExists')
            ->with('reg:registry:1:app', 'theme:s')
            ->willReturn(1);

        $engine = $this->createEngine($redis);

        $this->assertTrue($engine->registryExists(1, 'app', 'theme', RegistryKeyType::STRING));
    }

    public function testRegistryExistsReturnsFalse(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hExists')
            ->with('reg:registry:1:app', 'theme:s')
            ->willReturn(0);

        $engine = $this->createEngine($redis);

        $this->assertFalse($engine->registryExists(1, 'app', 'theme', RegistryKeyType::STRING));
    }

    public function testRegistryReadUsesTypeValue(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hGet')
            ->with('reg:registry:1:app', 'theme:s')
            ->willReturn('dark');

        $engine = $this->createEngine($redis);

        $this->assertSame('dark', $engine->registryRead(1, 'app', 'theme', RegistryKeyType::STRING));
    }

    public function testRegistryReadReturnsFalseWhenNotFound(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hGet')
            ->with('reg:registry:5:k', 'n:i')
            ->willReturn(false);

        $engine = $this->createEngine($redis);

        $this->assertFalse($engine->registryRead(5, 'k', 'n', RegistryKeyType::INTEGER));
    }

    public function testRegistryWriteUsesTypeValue(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hSet')
            ->with('reg:registry:1:app', 'theme:s', 'dark')
            ->willReturn(1);

        $engine = $this->createEngine($redis);

        $this->assertTrue($engine->registryWrite(1, 'app', 'theme', RegistryKeyType::STRING, 'dark'));
    }

    public function testRegistryWriteReturnsFalseOnFailure(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hSet')
            ->willReturn(false);

        $engine = $this->createEngine($redis);

        $this->assertFalse($engine->registryWrite(1, 'k', 'n', RegistryKeyType::STRING, 'v'));
    }

    public function testRegistryDeleteUsesTypeValue(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hDel')
            ->with('reg:registry:1:app', 'theme:s')
            ->willReturn(1);

        $engine = $this->createEngine($redis);

        $this->assertTrue($engine->registryDelete(1, 'app', 'theme', RegistryKeyType::STRING));
    }

    public function testRegistryDeleteReturnsFalseWhenNotFound(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hDel')
            ->willReturn(0);

        $engine = $this->createEngine($redis);

        $this->assertFalse($engine->registryDelete(1, 'k', 'n', RegistryKeyType::STRING));
    }

    public function testRegistryDeleteReturnsFalseOnFailure(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hDel')
            ->willReturn(false);

        $engine = $this->createEngine($redis);

        $this->assertFalse($engine->registryDelete(1, 'k', 'n', RegistryKeyType::STRING));
    }

    // --- Registry: all types use type->value ---

    public function testRegistryReadWithIntegerType(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hGet')
            ->with('reg:registry:1:k', 'n:i')
            ->willReturn('42');

        $engine = $this->createEngine($redis);

        $this->assertSame('42', $engine->registryRead(1, 'k', 'n', RegistryKeyType::INTEGER));
    }

    public function testRegistryReadWithBooleanType(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hGet')
            ->with('reg:registry:1:k', 'n:b')
            ->willReturn('1');

        $engine = $this->createEngine($redis);

        $this->assertSame('1', $engine->registryRead(1, 'k', 'n', RegistryKeyType::BOOLEAN));
    }

    public function testRegistryReadWithFloatType(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hGet')
            ->with('reg:registry:1:k', 'n:f')
            ->willReturn('3.14');

        $engine = $this->createEngine($redis);

        $this->assertSame('3.14', $engine->registryRead(1, 'k', 'n', RegistryKeyType::FLOAT));
    }

    public function testRegistryReadWithDateType(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hGet')
            ->with('reg:registry:1:k', 'n:d')
            ->willReturn('1700000000');

        $engine = $this->createEngine($redis);

        $this->assertSame('1700000000', $engine->registryRead(1, 'k', 'n', RegistryKeyType::DATE));
    }

    public function testRegistryReadWithTimeType(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hGet')
            ->with('reg:registry:1:k', 'n:t')
            ->willReturn('45000');

        $engine = $this->createEngine($redis);

        $this->assertSame('45000', $engine->registryRead(1, 'k', 'n', RegistryKeyType::TIME));
    }

    public function testRegistryReadWithArrayType(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hGet')
            ->with('reg:registry:1:k', 'n:a')
            ->willReturn('{"x":1}');

        $engine = $this->createEngine($redis);

        $this->assertSame('{"x":1}', $engine->registryRead(1, 'k', 'n', RegistryKeyType::ARRAY));
    }

    // --- Registry: stringify ---

    public function testRegistryWriteStringifiesInt(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hSet')
            ->with('reg:registry:1:k', 'n:i', '42')
            ->willReturn(1);

        $engine = $this->createEngine($redis);

        $this->assertTrue($engine->registryWrite(1, 'k', 'n', RegistryKeyType::INTEGER, 42));
    }

    public function testRegistryWriteJsonEncodesArray(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hSet')
            ->with('reg:registry:1:k', 'n:a', '{"x":1}')
            ->willReturn(1);

        $engine = $this->createEngine($redis);

        $this->assertTrue($engine->registryWrite(1, 'k', 'n', RegistryKeyType::ARRAY, ['x' => 1]));
    }

    public function testRegistryWriteStringifiesBool(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hSet')
            ->with('reg:registry:1:k', 'n:b', '1')
            ->willReturn(1);

        $engine = $this->createEngine($redis);

        $this->assertTrue($engine->registryWrite(1, 'k', 'n', RegistryKeyType::BOOLEAN, true));
    }

    public function testRegistryWriteStringifiesNull(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hSet')
            ->with('reg:registry:1:k', 'n:s', '')
            ->willReturn(1);

        $engine = $this->createEngine($redis);

        $this->assertTrue($engine->registryWrite(1, 'k', 'n', RegistryKeyType::STRING, null));
    }

    // --- Registry All ---

    public function testRegistryAllReturnsEntities(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('keys')
            ->with('reg:registry:*')
            ->willReturn(['reg:registry:1:app']);
        $redis->expects($this->once())
            ->method('hGetAll')
            ->with('reg:registry:1:app')
            ->willReturn(['theme:s' => 'dark', 'count:i' => '5']);

        $engine = $this->createEngine($redis);
        $result = $engine->registryAll();

        $this->assertCount(2, $result);
        $this->assertInstanceOf(RegistryKey::class, $result[0]);
        $this->assertSame(1, $result[0]->getUserId());
        $this->assertSame('app', $result[0]->getKey());
        $this->assertSame('theme', $result[0]->getName());
        $this->assertSame(RegistryKeyType::STRING, $result[0]->getType());
        $this->assertSame('dark', $result[0]->getValue());
    }

    public function testRegistryAllReturnsEmptyArray(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('keys')
            ->willReturn([]);

        $engine = $this->createEngine($redis);

        $this->assertSame([], $engine->registryAll());
    }

    // --- Registry names ---

    /**
     * One HKEYS on the user's hash of the key: never KEYS (nor HGETALL);
     * the type suffix is cut off, foreign fields are skipped.
     */
    public function testNamesReadTheFieldsOfOneHash(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hKeys')
            ->with('reg:registry:9223372036854775807:display')
            ->willReturn(['12.34:s', 'b:x:i', 'a:s', 'a:i', 'foreign', 'legacy:name:a']);
        $redis->expects($this->never())->method('keys');
        $redis->expects($this->never())->method('hGetAll');

        // in field order, with duplicates: the registry facade sorts and dedupes
        $this->assertSame(['12.34', 'b:x', 'a', 'a', 'legacy:name'], $this->createEngine($redis)->registryNames(\PHP_INT_MAX, 'display'));
    }

    public function testSystemNamesReadTheFieldsOfTheSystemHash(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hKeys')
            ->with('reg:system:mail')
            ->willReturn(['host:s', 'port:i', 'foreign']);
        $redis->expects($this->never())->method('keys');
        $redis->expects($this->never())->method('hGetAll');

        $this->assertSame(['host', 'port'], $this->createEngine($redis)->systemNames('mail'));
    }

    public function testNamesOfAMissingHashAreEmpty(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())->method('hKeys')->with('reg:registry:0:none')->willReturn([]);

        $this->assertSame([], $this->createEngine($redis)->registryNames(0, 'none'));
    }

    /**
     * A client with only the hash commands the constructor requires (no
     * hKeys()) still works: the field names come from HGETALL.
     */
    public function testNamesWithoutHKeysUseTheFieldsOfHGetAll(): void
    {
        $store = new InMemoryRedisClient();
        $store->hSet('reg:registry:5:ui', 'theme:s', 'dark');
        $store->hSet('reg:registry:5:ui', 'size:i', '3');
        $store->hSet('reg:registry:0:ui', 'shared:s', 'x');
        $store->hSet('reg:system:ui', 'system:s', 'x');

        $client = new readonly class($store) {
            public function __construct(private InMemoryRedisClient $store)
            {
            }

            public function hExists(string $key, string $field): int
            {
                return $this->store->hExists($key, $field);
            }

            public function hDel(string $key, string ...$fields): int
            {
                return $this->store->hDel($key, ...$fields);
            }

            public function hGet(string $key, string $field): string|false
            {
                return $this->store->hGet($key, $field);
            }

            public function hSet(string $key, string $field, string $value): int
            {
                return $this->store->hSet($key, $field, $value);
            }

            /**
             * @return array<string, string>
             */
            public function hGetAll(string $key): array
            {
                return $this->store->hGetAll($key);
            }

            /**
             * @return list<string>
             */
            public function keys(string $pattern): array
            {
                throw new LogicException('KEYS must not be used');
            }
        };

        $engine = new RedisRegistryEngine($client, self::PREFIX, self::DELIMITER);

        $this->assertSame(['theme', 'size'], $engine->registryNames(5, 'ui'));
        $this->assertSame([], $engine->registryNames(6, 'ui'));
        $this->assertSame(['system'], $engine->systemNames('ui'));
    }

    // --- System: type->value used in field names ---

    public function testSystemExistsUsesTypeValue(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hExists')
            ->with('reg:system:config', 'debug:b')
            ->willReturn(1);

        $engine = $this->createEngine($redis);

        $this->assertTrue($engine->systemExists('config', 'debug', RegistryKeyType::BOOLEAN));
    }

    public function testSystemExistsReturnsFalse(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hExists')
            ->with('reg:system:config', 'debug:b')
            ->willReturn(0);

        $engine = $this->createEngine($redis);

        $this->assertFalse($engine->systemExists('config', 'debug', RegistryKeyType::BOOLEAN));
    }

    public function testSystemReadUsesTypeValue(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hGet')
            ->with('reg:system:config', 'version:s')
            ->willReturn('2.0');

        $engine = $this->createEngine($redis);

        $this->assertSame('2.0', $engine->systemRead('config', 'version', RegistryKeyType::STRING));
    }

    public function testSystemReadReturnsFalseWhenNotFound(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hGet')
            ->willReturn(false);

        $engine = $this->createEngine($redis);

        $this->assertFalse($engine->systemRead('k', 'n', RegistryKeyType::STRING));
    }

    public function testSystemWriteUsesTypeValue(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hSet')
            ->with('reg:system:config', 'version:s', '2.0')
            ->willReturn(1);

        $engine = $this->createEngine($redis);

        $this->assertTrue($engine->systemWrite('config', 'version', RegistryKeyType::STRING, '2.0'));
    }

    public function testSystemWriteReturnsFalseOnFailure(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hSet')
            ->willReturn(false);

        $engine = $this->createEngine($redis);

        $this->assertFalse($engine->systemWrite('k', 'n', RegistryKeyType::STRING, 'v'));
    }

    public function testSystemDeleteUsesTypeValue(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hDel')
            ->with('reg:system:config', 'debug:b')
            ->willReturn(1);

        $engine = $this->createEngine($redis);

        $this->assertTrue($engine->systemDelete('config', 'debug', RegistryKeyType::BOOLEAN));
    }

    public function testSystemDeleteReturnsFalseWhenNotFound(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hDel')
            ->willReturn(0);

        $engine = $this->createEngine($redis);

        $this->assertFalse($engine->systemDelete('k', 'n', RegistryKeyType::STRING));
    }

    public function testSystemDeleteReturnsFalseOnFailure(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hDel')
            ->willReturn(false);

        $engine = $this->createEngine($redis);

        $this->assertFalse($engine->systemDelete('k', 'n', RegistryKeyType::STRING));
    }

    // --- System All ---

    public function testSystemAllReturnsEntities(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('keys')
            ->with('reg:system:*')
            ->willReturn(['reg:system:config']);
        $redis->expects($this->once())
            ->method('hGetAll')
            ->with('reg:system:config')
            ->willReturn(['version:s' => '2.0', 'timeout:i' => '30']);

        $engine = $this->createEngine($redis);
        $result = $engine->systemAll();

        $this->assertCount(2, $result);
        $this->assertInstanceOf(SystemKey::class, $result[0]);
        $this->assertSame('config', $result[0]->getKey());
        $this->assertSame('version', $result[0]->getName());
        $this->assertSame(RegistryKeyType::STRING, $result[0]->getType());
        $this->assertSame('2.0', $result[0]->getValue());
    }

    public function testSystemAllReturnsEmptyArray(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('keys')
            ->willReturn([]);

        $engine = $this->createEngine($redis);

        $this->assertSame([], $engine->systemAll());
    }

    // --- Hash key format ---

    public function testRegistryHashKeyIncludesUserId(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hGet')
            ->with('reg:registry:42:mykey', 'myname:s')
            ->willReturn('val');

        $engine = $this->createEngine($redis);

        $engine->registryRead(42, 'mykey', 'myname', RegistryKeyType::STRING);
    }

    public function testSystemHashKeyOmitsUserId(): void
    {
        $redis = $this->createMock(TestRedisClient::class);
        $redis->expects($this->once())
            ->method('hGet')
            ->with('reg:system:mykey', 'myname:s')
            ->willReturn('val');

        $engine = $this->createEngine($redis);

        $engine->systemRead('mykey', 'myname', RegistryKeyType::STRING);
    }

    // --- 64-bit user ids (UUID-derived ids are mapped onto 0 .. 2^63-1) ---

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function bigUserIdProvider(): iterable
    {
        yield '2^31 (first id beyond INT)' => [2 ** 31, 'reg:registry:2147483648:ui'];
        yield '2^32 + 1' => [2 ** 32 + 1, 'reg:registry:4294967297:ui'];
        yield 'PHP_INT_MAX (2^63-1)' => [\PHP_INT_MAX, 'reg:registry:9223372036854775807:ui'];
    }

    #[DataProvider('bigUserIdProvider')]
    public function testBigUserIdRoundTrip(int $userId, string $expectedHashKey): void
    {
        $redis = new InMemoryRedisClient();
        $engine = new RedisRegistryEngine($redis, self::PREFIX, self::DELIMITER);

        $this->assertFalse($engine->registryExists($userId, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertTrue($engine->registryWrite($userId, 'ui', 'state', RegistryKeyType::STRING, 'open'));

        // the full decimal id is part of the hash key, nothing is truncated
        $this->assertSame([$expectedHashKey], array_keys($redis->hashes));

        $this->assertTrue($engine->registryExists($userId, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertSame('open', $engine->registryRead($userId, 'ui', 'state', RegistryKeyType::STRING));

        $all = $engine->registryAll();
        $this->assertCount(1, $all);
        $this->assertSame($userId, $all[0]->getUserId());

        $this->assertTrue($engine->registryDelete($userId, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertFalse($engine->registryExists($userId, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertFalse($engine->registryRead($userId, 'ui', 'state', RegistryKeyType::STRING));
    }

    public function testUsersDifferingOnlyAboveBit31AreIsolated(): void
    {
        $userA = (1 << 32) | 7;
        $userB = (2 << 32) | 7;

        $engine = new RedisRegistryEngine(new InMemoryRedisClient(), self::PREFIX, self::DELIMITER);
        $engine->registryWrite($userA, 'ui', 'state', RegistryKeyType::STRING, 'a');

        $this->assertFalse($engine->registryExists($userB, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertFalse($engine->registryRead($userB, 'ui', 'state', RegistryKeyType::STRING));

        $engine->registryWrite($userB, 'ui', 'state', RegistryKeyType::STRING, 'b');

        $this->assertSame('a', $engine->registryRead($userA, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertSame('b', $engine->registryRead($userB, 'ui', 'state', RegistryKeyType::STRING));

        $engine->registryDelete($userA, 'ui', 'state', RegistryKeyType::STRING);

        $this->assertFalse($engine->registryExists($userA, 'ui', 'state', RegistryKeyType::STRING));
        $this->assertSame('b', $engine->registryRead($userB, 'ui', 'state', RegistryKeyType::STRING));
    }

    // --- Delimiter in names and keys ---

    /**
     * Delimiters and prefixes swept by the delimiter tests: single and
     * multi-character delimiters, and a prefix that contains the delimiter.
     *
     * @return list<array{string, string}> [delimiter, prefix]
     */
    private function delimiterSetups(): array
    {
        $setups = [];
        foreach ([':', '|', '::', '.', '/'] as $delimiter) {
            $setups[] = [$delimiter, 'reg'];
            $setups[] = [$delimiter, 'my'.$delimiter.'app'];
        }

        return $setups;
    }

    /**
     * Names that contain the delimiter, incl. ones that end in "<delimiter><type
     * letter>" and so look like a name/type pair themselves.
     *
     * @return list<string>
     */
    private function namesWithDelimiter(string $d): array
    {
        $names = ['a'.$d.'b', $d.'a', 'a'.$d, $d, 'a'.$d.$d.'b'];
        foreach (RegistryKeyType::cases() as $type) {
            $names[] = 'a'.$d.$type->value;
        }

        return array_values(array_unique($names));
    }

    /**
     * @return list<string>
     */
    private function keysWithDelimiter(string $d): array
    {
        return ['app', 'x'.$d.'y', $d, 'x'.$d.'s', '7'.$d.'x'];
    }

    /**
     * Fields stored before names were checked (or by another client) may
     * contain the delimiter. The listing splits the type off at the end, so it
     * reports exactly the stored (key, name, type), and deleting a listed entry
     * removes exactly its own field: never a sibling such as name "a" with type
     * "b" for the field "a:b:s".
     */
    public function testAllListsAndDeleteHitsExactlyFieldsWhoseNamesContainTheDelimiter(): void
    {
        foreach ($this->delimiterSetups() as [$d, $prefix]) {
            $redis = new InMemoryRedisClient();
            $engine = new RedisRegistryEngine($redis, $prefix, $d);

            $expectedRegistry = [];
            $expectedSystem = [];
            foreach ($this->keysWithDelimiter($d) as $key) {
                foreach ([...$this->namesWithDelimiter($d), 'a', 'b'] as $name) {
                    foreach (RegistryKeyType::cases() as $type) {
                        $value = json_encode([$key, $name, $type->value], \JSON_THROW_ON_ERROR);
                        $redis->hashes[$prefix.$d.'registry'.$d.'7'.$d.$key][$name.$d.$type->value] = $value;
                        $redis->hashes[$prefix.$d.'system'.$d.$key][$name.$d.$type->value] = $value;
                        $expectedRegistry[] = [7, $key, $name, $type, $value];
                        $expectedSystem[] = [$key, $name, $type, $value];
                    }
                }
            }

            $context = sprintf('delimiter "%s", prefix "%s"', $d, $prefix);
            $registry = array_map(static fn (RegistryKey $k): array => [$k->getUserId(), $k->getKey(), $k->getName(), $k->getType(), $k->getValue()], $engine->registryAll());
            $system = array_map(static fn (SystemKey $k): array => [$k->getKey(), $k->getName(), $k->getType(), $k->getValue()], $engine->systemAll());
            $this->assertEqualsCanonicalizing($expectedRegistry, $registry, $context);
            $this->assertEqualsCanonicalizing($expectedSystem, $system, $context);

            $fields = static fn (): int => array_sum(array_map(count(...), $redis->hashes));
            $total = $fields();
            foreach ($registry as [$userId, $key, $name, $type]) {
                $hash = $prefix.$d.'registry'.$d.$userId.$d.$key;
                $this->assertTrue($engine->registryDelete($userId, $key, $name, $type), $context.', '.$name);
                $this->assertArrayNotHasKey($name.$d.$type->value, $redis->hashes[$hash] ?? [], $context.', '.$name);
                $this->assertSame(--$total, $fields(), $context.', '.$name);
            }

            foreach ($system as [$key, $name, $type]) {
                $hash = $prefix.$d.'system'.$d.$key;
                $this->assertTrue($engine->systemDelete($key, $name, $type), $context.', '.$name);
                $this->assertArrayNotHasKey($name.$d.$type->value, $redis->hashes[$hash] ?? [], $context.', '.$name);
                $this->assertSame(--$total, $fields(), $context.', '.$name);
            }

            $this->assertSame([], $redis->hashes, $context);
        }
    }

    /**
     * Writing a name that contains the delimiter is rejected and writes
     * nothing, for registry and system keys.
     */
    public function testWriteRejectsANameContainingTheDelimiter(): void
    {
        foreach ($this->delimiterSetups() as [$d, $prefix]) {
            $redis = new InMemoryRedisClient();
            $engine = new RedisRegistryEngine($redis, $prefix, $d);

            foreach ($this->namesWithDelimiter($d) as $name) {
                foreach ([
                    'registryWrite' => static fn (): bool => $engine->registryWrite(1, 'app', $name, RegistryKeyType::STRING, 'x'),
                    'systemWrite' => static fn (): bool => $engine->systemWrite('app', $name, RegistryKeyType::STRING, 'x'),
                ] as $method => $write) {
                    $context = sprintf('%s("%s") with delimiter "%s"', $method, $name, $d);
                    try {
                        $write();
                        $this->fail($context.' was not rejected');
                    } catch (InvalidArgumentException $e) {
                        $this->assertSame(sprintf('The name must not contain the delimiter "%s".', $d), $e->getMessage(), $context);
                    }
                }
            }

            $this->assertSame([], $redis->hashes, 'delimiter "'.$d.'"');
        }
    }

    /**
     * Keys may contain the delimiter: the key is the rest of the hash key after
     * the fixed scope (and user id), so it round-trips through write, the
     * listing and delete.
     */
    public function testKeysContainingTheDelimiterRoundTrip(): void
    {
        foreach ($this->delimiterSetups() as [$d, $prefix]) {
            foreach ($this->keysWithDelimiter($d) as $key) {
                $redis = new InMemoryRedisClient();
                $engine = new RedisRegistryEngine($redis, $prefix, $d);
                $context = sprintf('key "%s", delimiter "%s", prefix "%s"', $key, $d, $prefix);

                $this->assertTrue($engine->registryWrite(7, $key, 'n', RegistryKeyType::INTEGER, 5), $context);
                $this->assertTrue($engine->systemWrite($key, 'n', RegistryKeyType::INTEGER, 5), $context);

                $all = $engine->registryAll();
                $this->assertCount(1, $all, $context);
                $this->assertSame([7, $key, 'n', RegistryKeyType::INTEGER, '5'], [$all[0]->getUserId(), $all[0]->getKey(), $all[0]->getName(), $all[0]->getType(), $all[0]->getValue()], $context);
                $all = $engine->systemAll();
                $this->assertCount(1, $all, $context);
                $this->assertSame([$key, 'n', RegistryKeyType::INTEGER, '5'], [$all[0]->getKey(), $all[0]->getName(), $all[0]->getType(), $all[0]->getValue()], $context);

                $this->assertTrue($engine->registryDelete(7, $key, 'n', RegistryKeyType::INTEGER), $context);
                $this->assertTrue($engine->systemDelete($key, 'n', RegistryKeyType::INTEGER), $context);
                $this->assertSame([], $redis->hashes, $context);
            }
        }
    }

    /**
     * Entries the engine cannot have written (no type suffix, an unknown type,
     * a non-numeric user id, no key part) are skipped; they do not break the
     * listing of the valid entries next to them.
     */
    public function testAllSkipsUnparsableEntries(): void
    {
        foreach ($this->delimiterSetups() as [$d, $prefix]) {
            $redis = new InMemoryRedisClient();
            $engine = new RedisRegistryEngine($redis, $prefix, $d);
            $context = sprintf('delimiter "%s", prefix "%s"', $d, $prefix);

            $invalidFields = ['plain' => 'x', 'name'.$d.'zz' => 'x', 'name'.$d => 'x', 'name'.$d.'S' => 'x', 'names' => 'x'];
            $redis->hashes[$prefix.$d.'registry'.$d.'7'.$d.'app'] = $invalidFields + ['ok'.$d.'s' => 'v'];
            $redis->hashes[$prefix.$d.'registry'.$d.'abc'.$d.'app'] = ['ok'.$d.'s' => 'x'];
            $redis->hashes[$prefix.$d.'registry'.$d.'7'] = ['ok'.$d.'s' => 'x'];
            $redis->hashes[$prefix.$d.'registry'.$d.'07'.$d.'app'] = ['ok'.$d.'s' => 'x'];
            $redis->hashes[$prefix.$d.'system'.$d.'app'] = $invalidFields + ['ok'.$d.'s' => 'v'];

            $registry = $engine->registryAll();
            $this->assertCount(1, $registry, $context);
            $this->assertSame([7, 'app', 'ok', RegistryKeyType::STRING, 'v'], [$registry[0]->getUserId(), $registry[0]->getKey(), $registry[0]->getName(), $registry[0]->getType(), $registry[0]->getValue()], $context);

            $system = $engine->systemAll();
            $this->assertCount(1, $system, $context);
            $this->assertSame(['app', 'ok', RegistryKeyType::STRING, 'v'], [$system[0]->getKey(), $system[0]->getName(), $system[0]->getType(), $system[0]->getValue()], $context);
        }
    }
}
