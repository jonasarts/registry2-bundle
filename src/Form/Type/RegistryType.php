<?php

declare(strict_types=1);

/*
 * This file is part of the jonasarts Registry bundle package.
 *
 * (c) Jonas Hauser <symfony@jonasarts.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace jonasarts\Bundle\RegistryBundle\Form\Type;

use jonasarts\Bundle\RegistryBundle\Entity\RegistryKey;
use jonasarts\Bundle\RegistryBundle\Enum\RegistryKeyType;
use LogicException;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Symfony Form.
 *
 * @final since 8.2.0; extending this class is deprecated, it will be final in 9.0.
 *        Use a form type extension instead.
 */
class RegistryType extends AbstractType
{
    use TypedValueValidation;

    /**
     * @param array{mode: 'new'|'edit'|null, name_delimiter: non-empty-string, csrf_protection?: bool, csrf_token_manager?: object} $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // Fail closed: never render or accept this form without CSRF protection.
        if (true !== ($options['csrf_protection'] ?? null) || !isset($options['csrf_token_manager'])) {
            throw new LogicException(sprintf('The registry CRUD UI requires CSRF protection for forms: install symfony/security-csrf and enable framework.csrf_protection and framework.form.csrf_protection (%s).', self::class));
        }

        // In edit mode the identity (user id, key, name, type) comes from the
        // validated URL parameters only: disabled fields are rendered for
        // display but ignore submitted data, so a tampered POST cannot redirect
        // the write to another key.
        $read_only = 'edit' == $options['mode'];

        $builder
            ->add('user_id', IntegerType::class, [
                'constraints' => [
                    new NotNull(),
                    new PositiveOrZero(),
                ],
                // An empty field submits null; leave the property unset and let
                // NotNull report it instead of failing in setUserId(int).
                'setter' => static function (RegistryKey $registryKey, ?int $userId): void {
                    if (null !== $userId) {
                        $registryKey->setUserId($userId);
                    }
                },
                'required' => true,
                'disabled' => $read_only,
            ])
            ->add('key', TextType::class, [
                'constraints' => [
                    new NotBlank(),
                    new Length(max: 255),
                ],
                'required' => true,
                'disabled' => $read_only,
            ])
            ->add('name', TextType::class, [
                'constraints' => [
                    new NotBlank(),
                    new Length(max: 255),
                    // The registry rejects a name containing the configured
                    // delimiter (registry.globals.delimiter): the defaults file
                    // uses "<key><delimiter><name>" paths and the redis engine
                    // "<name><delimiter><type>" fields. Any other character,
                    // including ':' with another delimiter, is allowed.
                    new Callback(static function (mixed $name, ExecutionContextInterface $context) use ($options): void {
                        if (is_string($name) && str_contains($name, $options['name_delimiter'])) {
                            $context->addViolation(sprintf('The name must not contain "%s".', $options['name_delimiter']));
                        }
                    }),
                ],
                'required' => true,
                'disabled' => $read_only,
            ])
            // EnumType maps the submitted value ('i', 'b', ...) to RegistryKeyType;
            // a plain ChoiceType passed the string to setType(RegistryKeyType).
            ->add('type', EnumType::class, [
                'class' => RegistryKeyType::class,
                'choice_label' => static fn (RegistryKeyType $type): string => match ($type) {
                    RegistryKeyType::INTEGER => 'Integer',
                    RegistryKeyType::BOOLEAN => 'Boolean',
                    RegistryKeyType::STRING => 'String',
                    RegistryKeyType::FLOAT => 'Float',
                    RegistryKeyType::DATE => 'DateTime',
                    RegistryKeyType::TIME => 'Time',
                    RegistryKeyType::ARRAY => 'Array',
                },
                'required' => true,
                'disabled' => $read_only,
            ])
            // An empty textarea is an empty string (also how boolean false is
            // stored), never null: setValue() only takes a string. The value is
            // not trimmed, so a string with surrounding whitespace survives an
            // edit saved unchanged.
            ->add('value', TextareaType::class, [
                'empty_data' => '',
                'trim' => false,
                'required' => false,
            ]);

        $this->addTypedValueValidation($builder);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => RegistryKey::class,
            'mode' => null,
            // the delimiter a name must not contain; the controllers pass the
            // configured registry.globals.delimiter
            'name_delimiter' => ':',
        ]);
        $resolver->setAllowedTypes('name_delimiter', 'string');
        $resolver->setAllowedValues('name_delimiter', static fn (string $delimiter): bool => '' !== $delimiter);

        // CSRF protection must not depend on the application's form defaults.
        // Without the CSRF form extension (framework.form.csrf_protection:
        // false) these options do not exist; buildForm() then refuses to build.
        if ($resolver->isDefined('csrf_protection')) {
            $resolver->setDefaults([
                'csrf_protection' => true,
                'csrf_token_id' => 'registry_key_form',
            ]);
        }
    }
}
