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

namespace jonasarts\Bundle\RegistryBundle\Form\Type;

use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;

/**
 * Validates the submitted value against the key's type, the way
 * AbstractRegistry decodes a stored string on read, so the form only accepts
 * values that read back as their type.
 *
 * @internal
 */
trait TypedValueValidation
{
    private function addTypedValueValidation(FormBuilderInterface $builder): void
    {
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event): void {
            $form = $event->getForm();
            // In edit mode the type field is disabled and holds the key's type.
            $type = $form->get('type')->getData();
            $value = $form->get('value')->getData();

            if (!$type instanceof RegistryKeyType || !is_string($value)) {
                return;
            }

            $error = self::typedValueError($type, $value);
            if (null !== $error) {
                $form->get('value')->addError(new FormError($error));
            }
        });
    }

    /**
     * @return string|null the error message, null if the value is valid for the type
     */
    private static function typedValueError(RegistryKeyType $type, string $value): ?string
    {
        return match ($type) {
            // read as (int): an integer literal in range (not 1.5 or 1e3, which
            // (int) would silently truncate or expand)
            RegistryKeyType::INTEGER => 1 === preg_match('/^[+-]?\d+$/D', $value) && is_numeric($value) && is_int($value + 0)
                ? null : 'The value is not a valid integer.',
            // read as (float); out-of-range literals such as 1e999 would be INF
            RegistryKeyType::FLOAT => is_numeric($value) && is_finite((float) $value)
                ? null : 'The value is not a valid number.',
            // read as (bool): '' and '0' are false, '1' is true (how the registry
            // stores and the edit form shows them); (bool) 'false' would be true
            RegistryKeyType::BOOLEAN => in_array($value, ['', '0', '1'], true)
                ? null : 'The value is not a valid boolean (1 for true, 0 or empty for false).',
            // read as a unix timestamp if numeric, else with strtotime()
            RegistryKeyType::DATE => is_numeric($value) || false !== strtotime($value)
                ? null : 'The value is not a valid date (e.g. 2026-11-29 or a unix timestamp).',
            RegistryKeyType::TIME => is_numeric($value) || false !== strtotime($value)
                ? null : 'The value is not a valid time (e.g. 12:30:00 or a unix timestamp).',
            // read with json_decode(..., true); the type promises an array
            RegistryKeyType::ARRAY => is_array(json_decode($value, true))
                ? null : 'The value is not a valid array (a JSON array or object, e.g. [1, 2] or {"a": 1}).',
            RegistryKeyType::STRING => null,
        };
    }
}
