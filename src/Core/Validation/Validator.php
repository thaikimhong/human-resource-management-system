<?php

declare(strict_types=1);

namespace App\Core\Validation;

/** Checks an array of input. It knows nothing about HTTP or storage. */
final class Validator
{
    /**
     * Returns only the fields that have rules, so unexpected input such as "roleId"
     * cannot slip through to storage. A blank string or null becomes null.
     *
     * @param array<string, mixed>      $data
     * @param array<string, list<Rule>> $rules
     * @param bool $partial For partial updates: fields that are absent are not checked
     * @return array<string, scalar|null>
     * @throws ValidationException listing the first problem of every failing field
     */
    public static function validate(array $data, array $rules, bool $partial = false): array
    {
        $clean = [];
        $errors = [];

        foreach ($rules as $field => $fieldRules) {
            $present = array_key_exists($field, $data);
            $value = $data[$field] ?? null;
            $blank = $value === null || (is_string($value) && trim($value) === '');

            if ($blank) {
                $required = array_filter($fieldRules, static fn (Rule $rule): bool => $rule->isRequired) !== [];

                if ($required && ($present || !$partial)) {
                    $errors[$field] = 'This field is required.';
                } elseif ($present) {
                    $clean[$field] = null;
                }

                continue;
            }

            if (!is_scalar($value)) {
                $errors[$field] = 'Must be a single value.';
                continue;
            }

            foreach ($fieldRules as $rule) {
                $problem = $rule->check($value);

                if ($problem !== null) {
                    $errors[$field] = $problem;
                    continue 2;
                }
            }

            $clean[$field] = $value;
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $clean;
    }
}
