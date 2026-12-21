<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2025 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Utils;

use Symfony\Component\HttpFoundation\Request;

use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormTypeInterface;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use LogicException;

final class FormHelper
{
	/**
	 * @param class-string<FormTypeInterface<array<string, mixed>>> $formTypeClass
	 * @param array<string, mixed>|null $data
	 * @param array<string, mixed> $options
	 * @psalm-return FormInterface<array<string, mixed>>
	 * @phpstan-return FormInterface
	 */
	public static function formCreator(
		FormFactoryInterface $formFactory,
		Request $request,
		string $formTypeClass,
		?array $data = null,
		array $options = []
	): FormInterface {

		// a named form takes its prefix from form_name; without one it is unnamed
		/** @var mixed $formName */
		$formName = $options['form_name'] ?? null;
		if ($formName !== null && !is_string($formName)) {
			throw new LogicException('form_name must be text, not ' . get_debug_type($formName));
		}
		if ($formName !== null && $formName !== '') {
			// Create named form with prefix
			$form = $formFactory->createNamed($formName, $formTypeClass, $data, $options);
		} else {
			$form = $formFactory->create($formTypeClass, $data, $options);
		}

		/**
		 * @psalm-var FormInterface<array<string, mixed>> $form the data type $formTypeClass declares
		 * @phpstan-var FormInterface $form
		 */
		// handle form submit
		$form->handleRequest($request);

		return $form;
	}

	/**
	 * A validly submitted form's data. Symfony always gives one, so null is a
	 * bug and fails instead of reading as an empty form.
	 * @psalm-param FormInterface<array<string, mixed>> $form
	 * @phpstan-param FormInterface $form
	 * @return array<string, mixed>
	 */
	public static function submittedData(FormInterface $form): array {
		/** @var mixed $data */
		$data = $form->getData();
		if ($data === null) {
			throw new LogicException("Submitted form '{$form->getName()}' has no data");
		}
		// no form here has a data_class: its data is the fields by name
		if (!is_array($data)) {
			throw new LogicException("Submitted form '{$form->getName()}' data is " . get_debug_type($data) . ', not its fields');
		}
		foreach (array_keys($data) as $field) {
			if (!is_string($field)) {
				throw new LogicException("Submitted form '{$form->getName()}' has a field without a name");
			}
		}
		/** @var array<string, mixed> $data keyed by field name, checked above */
		return $data;
	}

	// a text field the form requires (NotBlank) or the caller has checked: anything but a string is a bug
	public static function text(mixed $value, string $field): string {
		return is_string($value) ? $value : throw new LogicException("Form field '{$field}' must be text, not " . get_debug_type($value));
	}

	// an optional text field: null when left empty, text otherwise; anything else is a bug
	public static function optionalText(mixed $value, string $field): ?string {
		return $value === null ? null : self::text($value, $field);
	}

	/**
	 * $options with $class added to attr.class, as the forms style themselves;
	 * an attr that is not an array, or a class that is not text, is a bug
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>
	 */
	public static function withClass(array $options, string $class): array {
		/** @var mixed $attr */
		$attr = $options['attr'] ?? [];
		if (!is_array($attr)) {
			throw new LogicException("Form option 'attr' must be an array, not " . get_debug_type($attr));
		}
		/** @var mixed $current */
		$current = $attr['class'] ?? '';
		if (!is_string($current)) {
			throw new LogicException("Form option 'attr.class' must be text, not " . get_debug_type($current));
		}
		$attr['class'] = trim("{$current} {$class}");
		$options['attr'] = $attr;
		return $options;
	}

	// a form option the form needs as text: missing or another type is a bug in the caller
	/** @param array<array-key, mixed> $options */
	public static function textOption(array $options, string $name): string {
		/** @var mixed $value */
		$value = $options[$name] ?? null;
		return is_string($value) ? $value : throw new LogicException("Form option '{$name}' must be text, not " . get_debug_type($value));
	}

	/**
	 * a form option holding text values, as a list; absent is none, anything else is a bug
	 * @param array<array-key, mixed> $options
	 * @return list<string>
	 */
	public static function textListOption(array $options, string $name): array {
		/** @var mixed $values */
		$values = $options[$name] ?? [];
		if (!is_array($values)) {
			throw new LogicException("Form option '{$name}' must be a list of text, not " . get_debug_type($values));
		}
		$list = [];
		/** @var mixed $value */
		foreach ($values as $value) {
			if (!is_string($value)) {
				throw new LogicException("Form option '{$name}' must be a list of text, not of " . get_debug_type($value));
			}
			$list[] = $value;
		}
		return $list;
	}

	/**
	 * Tri-state disable_notifications for the user and profile forms.
	 * NULL follows $default; the choices are strings because ChoiceType
	 * cannot carry a null choice value.
	 * @psalm-param FormBuilderInterface<array<string, mixed>> $builder
	 * @phpstan-param FormBuilderInterface $builder
	 */
	public static function addNotificationsField(FormBuilderInterface $builder, bool $default): void {
		$builder->add('disable_notifications', ChoiceType::class, [
			'label' => 'Notifications',
			'required' => true,
			'choices' => [
				'Default (' . ($default ? 'Yes' : 'No') . ')' => 'default',
				'Yes' => 'on',
				'No' => 'off',
			],
			'attr' => [
				'class' => 'disable_notifications',
				'title' => 'Mail notifications for quarantined mails',
			],
		]);

		$builder->get('disable_notifications')->addModelTransformer(new CallbackTransformer(
			fn (?bool $value): string => $value === null ? 'default' : ($value ? 'off' : 'on'),
			fn (?string $choice): ?bool => match ($choice) {
				'on' => false,
				'off' => true,
				default => null,
			},
		));
	}
}
