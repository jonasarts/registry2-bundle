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

use jonasarts\Bundle\RegistryBundle\Registry\ListingRegistryInterface;
use jonasarts\Bundle\RegistryBundle\Registry\RegistryInterface;
use jonasarts\Bundle\RegistryBundle\Registry\ResolvingRegistryInterface;

/**
 * Stands in for an application service that type-hints RegistryInterface (and
 * ResolvingRegistryInterface, ListingRegistryInterface) and gets them through autowiring (registered by TestKernel as `test.registry_consumer`).
 */
final readonly class RegistryConsumer
{
    public function __construct(public RegistryInterface $registry, public ResolvingRegistryInterface $resolving, public ListingRegistryInterface $listing)
    {
    }
}
