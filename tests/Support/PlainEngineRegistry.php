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
use jonasarts\Bundle\RegistryBundle\Registry\AbstractRegistry;

/**
 * A registry on an arbitrary engine (AbstractRegistry's extension point).
 */
final class PlainEngineRegistry extends AbstractRegistry
{
    public function __construct(RegistryEngineInterface $engine, ?string $default_values_filename = null)
    {
        parent::__construct($default_values_filename);
        $this->engine = $engine;
    }
}
