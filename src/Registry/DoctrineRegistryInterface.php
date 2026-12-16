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

namespace jonasarts\Bundle\RegistryBundle\Registry;

/**
 * DoctrineRegistryInterface.
 *
 * Interface to the registry service: the full public API of the registry
 * class, so it can be type-hinted and mocked (the class is final).
 */
interface DoctrineRegistryInterface extends ResolvingRegistryInterface
{
}
