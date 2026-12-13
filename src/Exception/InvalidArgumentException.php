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
 * An argument the bundle does not accept, e.g. an empty delimiter, a name that
 * contains the delimiter (engine level) or an unsupported redis client.
 *
 * Extends the SPL {@see \InvalidArgumentException}, which the bundle threw
 * before 8.3, so callers catching that keep working.
 */
final class InvalidArgumentException extends \InvalidArgumentException implements RegistryException
{
}
