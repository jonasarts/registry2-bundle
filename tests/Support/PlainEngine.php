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

use jonasarts\Bundle\RegistryBundle\Engine\RegistryEngineInterface;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;

/**
 * An engine with only the plain RegistryEngineInterface (like a custom engine
 * written before 8.4): hides the atomic methods of the engine it wraps, so the
 * registry takes its step-by-step path.
 */
final readonly class PlainEngine implements RegistryEngineInterface
{
    public function __construct(private RegistryEngineInterface $inner)
    {
    }

    public function registryExists(int $user_id, string $key, string $name, RegistryKeyType $type): bool
    {
        return $this->inner->registryExists($user_id, $key, $name, $type);
    }

    public function registryDelete(int $user_id, string $key, string $name, RegistryKeyType $type): bool
    {
        return $this->inner->registryDelete($user_id, $key, $name, $type);
    }

    public function registryRead(int $user_id, string $key, string $name, RegistryKeyType $type): mixed
    {
        return $this->inner->registryRead($user_id, $key, $name, $type);
    }

    public function registryWrite(int $user_id, string $key, string $name, RegistryKeyType $type, mixed $value): bool
    {
        return $this->inner->registryWrite($user_id, $key, $name, $type, $value);
    }

    public function registryAll(): array
    {
        return $this->inner->registryAll();
    }

    public function systemExists(string $key, string $name, RegistryKeyType $type): bool
    {
        return $this->inner->systemExists($key, $name, $type);
    }

    public function systemDelete(string $key, string $name, RegistryKeyType $type): bool
    {
        return $this->inner->systemDelete($key, $name, $type);
    }

    public function systemRead(string $key, string $name, RegistryKeyType $type): mixed
    {
        return $this->inner->systemRead($key, $name, $type);
    }

    public function systemWrite(string $key, string $name, RegistryKeyType $type, mixed $value): bool
    {
        return $this->inner->systemWrite($key, $name, $type, $value);
    }

    public function systemAll(): array
    {
        return $this->inner->systemAll();
    }
}
