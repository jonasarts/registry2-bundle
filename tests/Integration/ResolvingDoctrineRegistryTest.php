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

use Closure;
use jonasarts\Bundle\RegistryBundle\Engine\DoctrineRegistryEngine;
use jonasarts\Bundle\RegistryBundle\Registry\DoctrineRegistry;
use jonasarts\Bundle\RegistryBundle\Registry\ListingRegistryInterface;
use jonasarts\Bundle\RegistryBundle\Tests\Support\PlainEngine;
use jonasarts\Bundle\RegistryBundle\Tests\Support\PlainEngineRegistry;
use jonasarts\Bundle\RegistryBundle\Tests\Support\QueryLog;
use jonasarts\Bundle\RegistryBundle\Tests\Support\ResolvingRegistryTestCase;
use jonasarts\Bundle\RegistryBundle\Tests\Support\TestEntityManagerFactory;

/**
 * Resolution and clean-up on the Doctrine registry (in-memory SQLite) and on
 * the Doctrine engine behind only RegistryEngineInterface.
 */
final class ResolvingDoctrineRegistryTest extends ResolvingRegistryTestCase
{
    /**
     * @return array<string, array{Closure(?string): ListingRegistryInterface}>
     */
    public static function registryProvider(): array
    {
        return [
            'doctrine' => [static fn (?string $defaults): ListingRegistryInterface => new DoctrineRegistry(TestEntityManagerFactory::sqlite(), $defaults)],
            'plain engine (doctrine)' => [static fn (?string $defaults): ListingRegistryInterface => new PlainEngineRegistry(new PlainEngine(new DoctrineRegistryEngine(TestEntityManagerFactory::sqlite())), $defaults)],
        ];
    }

    public function testResolvingManyEntriesIsOneQuery(): void
    {
        $log = new QueryLog();
        $registry = new DoctrineRegistry(TestEntityManagerFactory::sqlite($log), self::DEFAULTS);
        $registry->registryWrite(0, 'app', 'theme', 's', 'light');
        $log->reset();

        $registry->registryResolveMany(self::USER, [
            ['app', 'theme', 's'],
            ['app', 'count', 'i'],
            ['app', 'none', 's'],
            ['grid', 'columns', 'a'],
        ]);

        $this->assertCount(1, $log->sql);
    }

    public function testNamesAreOneQuery(): void
    {
        $log = new QueryLog();
        $registry = new DoctrineRegistry(TestEntityManagerFactory::sqlite($log));
        $registry->registryWrite(self::USER, 'display', 'b', 's', 'x');
        $registry->registryWrite(self::USER, 'display', 'a', 'i', 1);
        $log->reset();

        $this->assertSame(['a', 'b'], $registry->registryNames(self::USER, 'display'));
        $this->assertCount(1, $log->sql);
        $this->assertSame('SELECT name FROM registry WHERE userid = ? AND registrykey = ?', $log->sql[0]);

        $registry->systemWrite('display', 'b', 's', 'x');
        $log->reset();
        $this->assertSame(['b'], $registry->systemNames('display'));
        $this->assertCount(1, $log->sql);
        $this->assertSame('SELECT name FROM "system" WHERE systemkey = ?', $log->sql[0]);
    }
}
