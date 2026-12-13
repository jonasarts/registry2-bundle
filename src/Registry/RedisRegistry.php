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

use jonasarts\Bundle\RegistryBundle\Engine\RedisRegistryEngine;

/**
 * RedisRegistry.
 *
 * Implementation of AbstractRegistry using redis for persistence.
 *
 * @final since 8.2.0; extending this class is deprecated, it will be final in 9.0.
 *        Type-hint and mock RedisRegistryInterface (or RegistryInterface) instead.
 */
class RedisRegistry extends AbstractRegistry implements RedisRegistryInterface
{
    public function __construct(object $redis, string $registry_prefix, string $registry_delimiter, ?string $default_values_filename = null)
    {
        parent::__construct($default_values_filename, $registry_delimiter);

        // create the engine
        $this->engine = new RedisRegistryEngine($redis, $registry_prefix, $registry_delimiter);
    }
}
