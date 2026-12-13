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

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyEntity;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyEntity;
use jonasarts\Bundle\RegistryBundle\Registry\RegistryInterface;
use Override;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Boots TestKernel with a scenario: self::bootKernel(['scenario' => [...]]) or
 * self::createClient(['scenario' => [...]]).
 */
abstract class BundleKernelTestCase extends WebTestCase
{
    /**
     * @var callable|null exception handler active before the test
     */
    private $exceptionHandlerBefore;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->exceptionHandlerBefore = $this->currentExceptionHandler();
    }

    /**
     * Booting the kernel registers Symfony's ErrorHandler as exception handler,
     * and some Symfony versions (e.g. 7.0, the lowest supported) do not remove it
     * on shutdown. Undo exactly what this test added (same approach as
     * phpqrcode-bundle), so PHPUnit does not flag the test as risky and no
     * foreign handler is removed.
     */
    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        for ($i = 0; $i < 10 && $this->currentExceptionHandler() !== $this->exceptionHandlerBefore; ++$i) {
            restore_exception_handler();
        }
    }

    /**
     * Read the active exception handler without changing it (get_exception_handler()
     * needs PHP 8.5): set_exception_handler() pushes and returns the current one,
     * restore_exception_handler() pops it back.
     */
    private function currentExceptionHandler(): ?callable
    {
        $handler = set_exception_handler(null);
        restore_exception_handler();

        return $handler;
    }

    /**
     * @param array{environment?: string, debug?: bool, scenario?: array{engine?: 'doctrine'|'redis', ui?: bool, delimiter?: string, form_csrf?: bool, csrf_default_off?: bool}} $options
     */
    #[Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new TestKernel($options['environment'] ?? 'test', $options['debug'] ?? true, $options['scenario'] ?? []);
    }

    /**
     * The registry as an application service receives it (autowired RegistryInterface).
     */
    protected static function registry(): RegistryInterface
    {
        $consumer = self::getContainer()->get('test.registry_consumer');
        self::assertInstanceOf(RegistryConsumer::class, $consumer);

        return $consumer->registry;
    }

    /**
     * Fresh schema in the kernel's in-memory SQLite database.
     */
    protected static function createSchema(): void
    {
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        (new SchemaTool($em))->createSchema([
            $em->getClassMetadata(RegistryKeyEntity::class),
            $em->getClassMetadata(SystemKeyEntity::class),
        ]);
    }
}
