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

namespace jonasarts\Bundle\RegistryBundle\Enum;

enum RegistryKeyType: string
{
    case BOOLEAN = 'b';
    case INTEGER = 'i';
    case FLOAT = 'f';
    case STRING = 's';
    case DATE = 'd';
    case TIME = 't';
    case ARRAY = 'a';
}
