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

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use InvalidArgumentException;
use jonasarts\Bundle\RegistryBundle\Engine\DoctrineRegistryEngine;
use jonasarts\Bundle\RegistryBundle\Entity\RegistryKeyEntity;
use jonasarts\Bundle\RegistryBundle\Entity\SystemKeyEntity;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

class DoctrineRegistryEngineTest extends TestCase
{
    /**
     * Creates an engine wired with the given em/repos. Unprovided dependencies default to stubs.
     *
     * @param EntityRepository<RegistryKeyEntity>|null $registryRepo
     * @param EntityRepository<SystemKeyEntity>|null   $systemRepo
     */
    private function createEngine(
        (EntityManagerInterface&Stub)|null $em = null,
        ?EntityRepository $registryRepo = null,
        ?EntityRepository $systemRepo = null,
    ): DoctrineRegistryEngine {
        $regRepo = $registryRepo ?? $this->createStub(EntityRepository::class);
        $sysRepo = $systemRepo ?? $this->createStub(EntityRepository::class);
        $entityManager = $em ?? $this->createStub(EntityManagerInterface::class);

        $entityManager->method('getRepository')
            ->willReturnCallback(static fn (string $class) => match ($class) {
                RegistryKeyEntity::class => $regRepo,
                SystemKeyEntity::class => $sysRepo,
                default => throw new InvalidArgumentException('Unknown: '.$class),
            });

        return new DoctrineRegistryEngine($entityManager);
    }

    // --- Registry Exists ---

    public function testRegistryExistsReturnsTrue(): void
    {
        $entity = new RegistryKeyEntity();
        $entity->setUserId(1)->setKey('k')->setName('n')->setType(RegistryKeyType::STRING)->setValue('v');

        $repo = $this->createMock(EntityRepository::class);
        $repo->expects($this->once())
            ->method('findOneBy')
            ->with(['user_id' => 1, 'key' => 'k', 'name' => 'n', 'type' => 's'])
            ->willReturn($entity);

        $engine = $this->createEngine(registryRepo: $repo);

        $this->assertTrue($engine->registryExists(1, 'k', 'n', RegistryKeyType::STRING));
    }

    public function testRegistryExistsReturnsFalse(): void
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->expects($this->once())
            ->method('findOneBy')
            ->with(['user_id' => 1, 'key' => 'k', 'name' => 'n', 'type' => 'i'])
            ->willReturn(null);

        $engine = $this->createEngine(registryRepo: $repo);

        $this->assertFalse($engine->registryExists(1, 'k', 'n', RegistryKeyType::INTEGER));
    }

    // --- Registry Read ---

    public function testRegistryReadReturnsValue(): void
    {
        $entity = new RegistryKeyEntity();
        $entity->setUserId(1)->setKey('k')->setName('n')->setType(RegistryKeyType::INTEGER)->setValue('42');

        $repo = $this->createMock(EntityRepository::class);
        $repo->expects($this->once())
            ->method('findOneBy')
            ->with(['user_id' => 1, 'key' => 'k', 'name' => 'n', 'type' => 'i'])
            ->willReturn($entity);

        $engine = $this->createEngine(registryRepo: $repo);

        $this->assertSame('42', $engine->registryRead(1, 'k', 'n', RegistryKeyType::INTEGER));
    }

    public function testRegistryReadReturnsFalseWhenNotFound(): void
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->expects($this->once())
            ->method('findOneBy')
            ->with(['user_id' => 1, 'key' => 'k', 'name' => 'n', 'type' => 's'])
            ->willReturn(null);

        $engine = $this->createEngine(registryRepo: $repo);

        $this->assertFalse($engine->registryRead(1, 'k', 'n', RegistryKeyType::STRING));
    }

    public function testRegistryReadIncludesTypeInQuery(): void
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->expects($this->once())
            ->method('findOneBy')
            ->with($this->callback(static fn (array $criteria): bool => array_key_exists('type', $criteria) && 'i' === $criteria['type']))
            ->willReturn(null);

        $engine = $this->createEngine(registryRepo: $repo);

        $engine->registryRead(1, 'k', 'n', RegistryKeyType::INTEGER);
    }

    // --- Registry All ---

    public function testRegistryAllReturnsEntities(): void
    {
        $entities = [new RegistryKeyEntity(), new RegistryKeyEntity()];

        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findAll')->willReturn($entities);

        $engine = $this->createEngine(registryRepo: $repo);

        $this->assertCount(2, $engine->registryAll());
    }

    // --- System Exists ---

    public function testSystemExistsReturnsTrue(): void
    {
        $entity = new SystemKeyEntity();
        $entity->setKey('k')->setName('n')->setType(RegistryKeyType::STRING)->setValue('v');

        $repo = $this->createMock(EntityRepository::class);
        $repo->expects($this->once())
            ->method('findOneBy')
            ->with(['key' => 'k', 'name' => 'n', 'type' => 's'])
            ->willReturn($entity);

        $engine = $this->createEngine(systemRepo: $repo);

        $this->assertTrue($engine->systemExists('k', 'n', RegistryKeyType::STRING));
    }

    public function testSystemExistsReturnsFalse(): void
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->expects($this->once())
            ->method('findOneBy')
            ->with(['key' => 'k', 'name' => 'n', 'type' => 'i'])
            ->willReturn(null);

        $engine = $this->createEngine(systemRepo: $repo);

        $this->assertFalse($engine->systemExists('k', 'n', RegistryKeyType::INTEGER));
    }

    // --- System Read ---

    public function testSystemReadReturnsValue(): void
    {
        $entity = new SystemKeyEntity();
        $entity->setKey('k')->setName('n')->setType(RegistryKeyType::INTEGER)->setValue('99');

        $repo = $this->createMock(EntityRepository::class);
        $repo->expects($this->once())
            ->method('findOneBy')
            ->with(['key' => 'k', 'name' => 'n', 'type' => 'i'])
            ->willReturn($entity);

        $engine = $this->createEngine(systemRepo: $repo);

        $this->assertSame('99', $engine->systemRead('k', 'n', RegistryKeyType::INTEGER));
    }

    public function testSystemReadReturnsFalseWhenNotFound(): void
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->expects($this->once())
            ->method('findOneBy')
            ->with(['key' => 'k', 'name' => 'n', 'type' => 's'])
            ->willReturn(null);

        $engine = $this->createEngine(systemRepo: $repo);

        $this->assertFalse($engine->systemRead('k', 'n', RegistryKeyType::STRING));
    }

    public function testSystemReadIncludesTypeInQuery(): void
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->expects($this->once())
            ->method('findOneBy')
            ->with($this->callback(static fn (array $criteria): bool => array_key_exists('type', $criteria) && 'f' === $criteria['type']))
            ->willReturn(null);

        $engine = $this->createEngine(systemRepo: $repo);

        $engine->systemRead('k', 'n', RegistryKeyType::FLOAT);
    }

    // --- System All ---

    public function testSystemAllReturnsEntities(): void
    {
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findAll')->willReturn([new SystemKeyEntity()]);

        $engine = $this->createEngine(systemRepo: $repo);

        $this->assertCount(1, $engine->systemAll());
    }

    public function testSystemAllReturnsEmptyArray(): void
    {
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findAll')->willReturn([]);

        $engine = $this->createEngine(systemRepo: $repo);

        $this->assertSame([], $engine->systemAll());
    }

    // --- 64-bit user ids (UUID-derived ids are mapped onto 0 .. 2^63-1) ---

    public function testUserIdColumnIsMappedAsBigint(): void
    {
        $metadata = new ClassMetadata(RegistryKeyEntity::class);
        $metadata->initializeReflection(new RuntimeReflectionService());
        (new AttributeDriver([]))->loadMetadataForClass(RegistryKeyEntity::class, $metadata);

        // 'integer' is 32 bit on MariaDB/PostgreSQL and rejects/clamps ids >= 2^31
        $this->assertSame('bigint', $metadata->getTypeOfField('user_id'));
        $this->assertSame('userid', $metadata->getColumnName('user_id'));
        $this->assertFalse($metadata->isNullable('user_id'));
    }
}
