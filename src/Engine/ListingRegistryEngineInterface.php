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

use jonasarts\Bundle\RegistryBundle\Exception\RegistryException;

/**
 * Engine operations that list the names stored under a key (of a user, resp.
 * of the system scope), in one round trip each.
 *
 * Both built-in engines implement it. The registry facade uses it when its
 * engine does and falls back to {@see RegistryEngineInterface::registryAll()}
 * resp. systemAll() otherwise, so custom engines keep working unchanged.
 */
interface ListingRegistryEngineInterface extends RegistryEngineInterface
{
    /**
     * The names of the values stored for $user_id under $key, in any order
     * and possibly with duplicates (one per stored type); the registry facade
     * removes duplicates and sorts.
     *
     * @return list<string>
     *
     * @throws RegistryException
     */
    public function registryNames(int $user_id, string $key): array;

    /**
     * The names of the system values stored under $key, like registryNames().
     *
     * @return list<string>
     *
     * @throws RegistryException
     */
    public function systemNames(string $key): array;
}
