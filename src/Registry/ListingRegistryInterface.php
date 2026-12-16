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

use jonasarts\Bundle\RegistryBundle\Exception\RegistryException;

/**
 * The resolving registry that can also list what is stored under a key: the
 * names of a user (e.g. for an overview of a user's own settings) and the
 * names of the system scope.
 *
 * Both built-in registries implement it; the bundle aliases this interface to
 * the configured one, so it can be type-hinted like ResolvingRegistryInterface.
 */
interface ListingRegistryInterface extends ResolvingRegistryInterface
{
    /**
     * The names of the values stored for $user_id under $key (user scope only).
     *
     * Only the user's own values count: no fallback to user 0, no defaults
     * file, no system values. User 0 gets its own names. A name stored with
     * more than one type is listed once. The key matches like it does for
     * registryRead() (with the Doctrine engine the database collation decides).
     *
     * @return list<string> sorted by byte order (strcmp); [] if there is none
     *
     * @throws RegistryException
     */
    public function registryNames(int $user_id, string $key): array;

    /**
     * The names of the system values stored under $key (system scope only, no
     * user values, no defaults file). A name stored with more than one type is
     * listed once. The key matches like it does for systemRead().
     *
     * @return list<string> sorted by byte order (strcmp); [] if there is none
     *
     * @throws RegistryException
     */
    public function systemNames(string $key): array;
}
