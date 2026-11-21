<?php

declare(strict_types=1);

namespace jonasarts\Bundle\RegistryBundle\Tests;

use InvalidArgumentException;
use jonasarts\Bundle\RegistryBundle\Engine\RedisRegistryEngine;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKey;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKey;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Interface matching the Redis methods required by RedisRegistryEngine.
 * Used solely for mocking in tests.
 */
interface TestRedisClient
{
    public function hExists(string $key, string $field): int|bool;

    public function hDel(string $key, string ...$fields): int|false;

    public function hGet(string $key, string $field): string|false;

    public function hSet(string $key, string $field, string $value): int|false;

    public function hGetAll(string $key): array;

    public function keys(string $pattern): array;
}

/**
 * Minimal in-memory hash store implementing the redis methods the engine uses.
 */
final class InMemoryRedisClient implements TestRedisClient
{
    /** @var array<string, array<string, string>> */
    public array $hashes = [];

    public function hExists(string $key, string $field): int
    {
        return isset($this->hashes[$key][$field]) ? 1 : 0;
    }

    public function hDel(string $key, string ...$fields): int
    {
        $deleted = 0;
        foreach ($fields as $field) {
            if (isset($this->hashes[$key][$field])) {
                unset($this->hashes[$key][$field]);
                ++$deleted;
            }
        }

        if ([] === ($this->hashes[$key] ?? null)) {
            unset($this->hashes[$key]);
        }

        return $deleted;
    }

    public function hGet(string $key, string $field): string|false
    {
        return $this->hashes[$key][$field] ?? false;
    }

    public function hSet(string $key, string $field, string $value): int
    {
        $new = isset($this->hashes[$key][$field]) ? 0 : 1;
        $this->hashes[$key][$field] = $value;

        return $new;
    }

    public function hGetAll(string $key): array
    {
        return $this->hashes[$key] ?? [];
    }

    public function keys(string $pattern): array
    {
        return array_values(array_filter(array_keys($this->hashes), static fn (string $k): bool => fnmatch($pattern, $k)));
    }
}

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
}
