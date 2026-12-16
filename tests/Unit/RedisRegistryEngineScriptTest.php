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
use jonasarts\Bundle\RegistryBundle\Engine\RegistryWriteOutcome;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use jonasarts\Bundle\RegistryBundle\Exception\InvalidArgumentException;
use jonasarts\Bundle\RegistryBundle\Exception\RuntimeException;
use jonasarts\Bundle\RegistryBundle\Registry\RedisRegistry;
use jonasarts\Bundle\RegistryBundle\Tests\Support\InMemoryRedisClient;
use jonasarts\Bundle\RegistryBundle\Tests\Support\ScriptingRedisClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RedisCluster;

/**
 * The Redis engine's atomic methods: how they call the Lua scripts (the
 * scripts themselves run against a live redis in the integration suite) and
 * the step-by-step path of clients that cannot send scripts.
 */
final class RedisRegistryEngineScriptTest extends TestCase
{
    public function testWriteRawSendsOneEvalWithBothHashes(): void
    {
        $redis = new ScriptingRedisClient();
        $redis->reply = 1;
        $engine = new RedisRegistryEngine($redis, 'app', ':');

        $this->assertSame(RegistryWriteOutcome::STORED, $engine->registryWriteRaw(\PHP_INT_MAX, 'ui', 'theme', RegistryKeyType::STRING, 'dark', 'light'));

        $this->assertCount(1, $redis->commands);
        [$command, $script, $numKeys, $userHash, $sharedHash, $field, $raw, $hasFallback, $fallback] = $redis->commands[0];
        $this->assertSame('EVAL', $command);
        $this->assertIsString($script);
        $this->assertStringContainsString("redis.call('HGET', KEYS[2], ARGV[1])", $script);
        $this->assertSame(['2', 'app:registry:9223372036854775807:ui', 'app:registry:0:ui', 'theme:s', 'dark', '1', 'light'], [$numKeys, $userHash, $sharedHash, $field, $raw, $hasFallback, $fallback]);
    }

    /**
     * registryWriteDefault() hands the caller's default, in its stored form, to
     * the script as the fallback, in place of the defaults file's value.
     */
    public function testWriteDefaultSendsTheCallersDefaultAsFallback(): void
    {
        $redis = new ScriptingRedisClient();
        $redis->reply = 1;
        $registry = new RedisRegistry($redis, 'app', ':', __DIR__.'/../fixtures/registry_defaults.yaml'); // app:theme = dark

        $this->assertTrue($registry->registryWriteDefault(\PHP_INT_MAX, 'app', 'theme', 's', 'blue', true));
        $this->assertSame(['blue', '1', '1'], array_slice($redis->commands[0], 6));

        $this->assertTrue($registry->registryWriteDefault(\PHP_INT_MAX, 'app', 'theme', 's', 'blue', null));
        $this->assertSame(['blue', '1', ''], array_slice($redis->commands[1], 6));
    }

    public function testWriteRawWithoutFallbackFlagsIt(): void
    {
        $redis = new ScriptingRedisClient();
        $redis->reply = 2;
        $engine = new RedisRegistryEngine($redis, 'app', ':');

        $this->assertSame(RegistryWriteOutcome::UNCHANGED, $engine->registryWriteRaw(1, 'ui', 'theme', RegistryKeyType::STRING, 'dark', null));
        $this->assertSame(['0', ''], array_slice($redis->commands[0], 7));
    }

    /**
     * @return array<string, array{mixed, RegistryWriteOutcome}>
     */
    public static function writeReplyProvider(): array
    {
        return [
            'stored' => [1, RegistryWriteOutcome::STORED],
            'unchanged' => [2, RegistryWriteOutcome::UNCHANGED],
            'removed' => [3, RegistryWriteOutcome::REMOVED],
            'removed (string reply)' => ['3', RegistryWriteOutcome::REMOVED],
        ];
    }

    #[DataProvider('writeReplyProvider')]
    public function testWriteRawMapsTheScriptReply(mixed $reply, RegistryWriteOutcome $outcome): void
    {
        $redis = new ScriptingRedisClient();
        $redis->reply = $reply;

        $this->assertSame($outcome, (new RedisRegistryEngine($redis, 'app', ':'))->registryWriteRaw(1, 'k', 'n', RegistryKeyType::STRING, 'v', null));
    }

    public function testWriteRawRejectsAnUnexpectedReply(): void
    {
        $redis = new ScriptingRedisClient();
        $redis->reply = false;

        $this->expectException(RuntimeException::class);

        (new RedisRegistryEngine($redis, 'app', ':'))->registryWriteRaw(1, 'k', 'n', RegistryKeyType::STRING, 'v', null);
    }

    public function testWriteRawForUserZeroSetsWithoutScript(): void
    {
        $redis = new ScriptingRedisClient();
        $engine = new RedisRegistryEngine($redis, 'app', ':');

        $this->assertSame(RegistryWriteOutcome::STORED, $engine->registryWriteRaw(0, 'k', 'n', RegistryKeyType::STRING, 'v', 'v'));
        $this->assertSame([], $redis->commands);
        $this->assertSame('v', $redis->hGet('app:registry:0:k', 'n:s'));
    }

    public function testWriteRawRejectsANameWithTheDelimiter(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new RedisRegistryEngine(new ScriptingRedisClient(), 'app', ':'))->registryWriteRaw(1, 'k', 'a:b', RegistryKeyType::STRING, 'v', null);
    }

    public function testReadRawSendsOneEvalAndMapsTheReply(): void
    {
        $redis = new ScriptingRedisClient();
        $redis->reply = ['dark', 'light', false, '12'];
        $engine = new RedisRegistryEngine($redis, 'app', ':');

        $raw = $engine->registryReadRaw(5, [
            'theme' => ['ui', 'theme', RegistryKeyType::STRING],
            'size' => ['ui', 'size', RegistryKeyType::INTEGER],
        ]);

        $this->assertSame(['theme' => ['dark', 'light'], 'size' => [null, '12']], $raw);
        $this->assertCount(1, $redis->commands);
        $this->assertSame(
            ['4', 'app:registry:5:ui', 'app:registry:0:ui', 'app:registry:5:ui', 'app:registry:0:ui', 'theme:s', 'size:i'],
            array_slice($redis->commands[0], 2),
        );
    }

    public function testReadRawRejectsAReplyOfTheWrongLength(): void
    {
        $redis = new ScriptingRedisClient();
        $redis->reply = ['only one'];

        $this->expectException(RuntimeException::class);

        (new RedisRegistryEngine($redis, 'app', ':'))->registryReadRaw(5, [['ui', 'theme', RegistryKeyType::STRING]]);
    }

    public function testReadRawOfNoEntriesSendsNothing(): void
    {
        $redis = new ScriptingRedisClient();

        $this->assertSame([], (new RedisRegistryEngine($redis, 'app', ':'))->registryReadRaw(5, []));
        $this->assertSame([], $redis->commands);
    }

    #[RequiresPhpExtension('redis')]
    public function testPhpredisClusterClientsTakeTheStepByStepPath(): void
    {
        $cluster = new class extends RedisCluster {
            /** @var array<string, array<string, string>> */
            public array $hashes = [];

            public bool $scripted = false;

            public function __construct()
            {
                // no connection: only the overridden commands are used
            }

            /**
             * @param array<mixed>|string $key_or_address
             */
            public function rawCommand(array|string $key_or_address, string $command, mixed ...$args): mixed
            {
                $this->scripted = true;

                return null;
            }

            public function hGet(string $key, string $member): mixed
            {
                return $this->hashes[$key][$member] ?? false;
            }

            public function hSet(string $key, mixed ...$fields_and_vals): int
            {
                $this->hashes[$key][(string) $fields_and_vals[0]] = (string) $fields_and_vals[1];

                return 1;
            }
        };

        $engine = new RedisRegistryEngine($cluster, 'app', ':');
        $this->assertSame(RegistryWriteOutcome::STORED, $engine->registryWriteRaw(1, 'k', 'n', RegistryKeyType::STRING, 'v', null));
        $this->assertSame([['v', null]], $engine->registryReadRaw(1, [['k', 'n', RegistryKeyType::STRING]]));
        $this->assertFalse($cluster->scripted);
    }

    public function testClientsWithoutRawCommandTakeTheStepByStepPath(): void
    {
        $engine = new RedisRegistryEngine(new InMemoryRedisClient(), 'app', ':');
        $engine->registryWriteRaw(0, 'k', 'n', RegistryKeyType::STRING, 'shared', null);

        $this->assertSame(RegistryWriteOutcome::UNCHANGED, $engine->registryWriteRaw(1, 'k', 'n', RegistryKeyType::STRING, 'shared', null));
        $this->assertSame(RegistryWriteOutcome::STORED, $engine->registryWriteRaw(1, 'k', 'n', RegistryKeyType::STRING, 'own', null));
        $this->assertSame([['own', 'shared']], $engine->registryReadRaw(1, [['k', 'n', RegistryKeyType::STRING]]));
        $this->assertSame(RegistryWriteOutcome::REMOVED, $engine->registryWriteRaw(1, 'k', 'n', RegistryKeyType::STRING, 'shared', null));
        $this->assertSame(RegistryWriteOutcome::UNCHANGED, $engine->registryWriteRaw(1, 'k', 'no shared value', RegistryKeyType::STRING, 'file', 'file'));
    }
}
