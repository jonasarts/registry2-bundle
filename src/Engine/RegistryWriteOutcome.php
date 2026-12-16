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

namespace jonasarts\Bundle\RegistryBundle\Engine;

/**
 * Result of {@see AtomicRegistryEngineInterface::registryWriteRaw()}.
 */
enum RegistryWriteOutcome
{
    /** The value was inserted or updated. */
    case STORED;

    /** The value equals the shared default; the user's own value was deleted. */
    case REMOVED;

    /** The value equals the shared default and the user had no own value. */
    case UNCHANGED;
}
