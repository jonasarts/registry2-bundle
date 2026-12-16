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

namespace jonasarts\Bundle\RegistryBundle\Value;

/**
 * Where a resolved registry value comes from.
 *
 * @see RegistryResolvedValue
 */
enum RegistryValueSource: string
{
    /** A value stored for the requested user id (for user 0: its own row). */
    case USER = 'user';

    /** No value of the user; the value stored for user 0 (the shared default). */
    case USER_ZERO = 'user_zero';

    /** Neither the user nor user 0 has a value; the defaults file has one. */
    case DEFAULTS_FILE = 'defaults_file';

    /** No value anywhere. */
    case NONE = 'none';

    /**
     * Neither the user nor user 0 has a value; the default given by the caller
     * applies (only from the *Default() methods of
     * {@see \jonasarts\Bundle\RegistryBundle\Registry\ResolvingRegistryInterface}).
     */
    case CALLER_DEFAULT = 'caller_default';
}
