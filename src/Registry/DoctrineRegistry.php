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

use Doctrine\ORM\EntityManagerInterface;
use jonasarts\Bundle\RegistryBundle\Engine\DoctrineRegistryEngine;

/**
 * DoctrineRegistry.
 *
 * Implementation of AbstractRegistry using doctrine for persistence.
 *
 * Final since 9.0. Type-hint and mock DoctrineRegistryInterface (or RegistryInterface), or
 * ListingRegistryInterface to list names (9.1).
 */
final class DoctrineRegistry extends AbstractRegistry implements DoctrineRegistryInterface
{
    public function __construct(EntityManagerInterface $em, ?string $default_values_filename = null, string $delimiter = ':')
    {
        parent::__construct($default_values_filename, $delimiter);

        // create the engine
        $this->engine = new DoctrineRegistryEngine($em);
    }
}
