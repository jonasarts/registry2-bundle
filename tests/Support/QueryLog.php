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

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Collects the SQL the DBAL logging middleware reports, to count round trips.
 */
final class QueryLog extends AbstractLogger
{
    /** @var list<string> SQL of every executed query / statement */
    public array $sql = [];

    /**
     * The untyped $message keeps the signature compatible with psr/log 1.x
     * (lowest dependencies) as well as 2.x / 3.x.
     *
     * @param array<array-key, mixed> $context
     */
    public function log(mixed $level, mixed $message, array $context = []): void
    {
        if (!is_string($message) && !$message instanceof Stringable) {
            return;
        }

        if (str_starts_with((string) $message, 'Executing') && isset($context['sql']) && is_string($context['sql'])) {
            $this->sql[] = $context['sql'];
        }
    }

    public function reset(): void
    {
        $this->sql = [];
    }
}
