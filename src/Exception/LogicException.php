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
 * A setup error of the application: the CRUD UI forms are built without CSRF
 * protection.
 *
 * Extends the SPL {@see \LogicException}, which the bundle threw before 8.3, so
 * callers catching that keep working.
 */
final class LogicException extends \LogicException implements RegistryException
{
}
