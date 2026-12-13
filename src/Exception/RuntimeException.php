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

namespace jonasarts\Bundle\RegistryBundle\Exception;

/**
 * A write the registry refuses at runtime: the name contains the configured
 * delimiter (`registryWrite()` / `systemWrite()`).
 *
 * Extends the SPL {@see \RuntimeException}, which the bundle threw before 8.3
 * (same message), so callers catching that keep working.
 */
final class RuntimeException extends \RuntimeException implements RegistryException
{
}
