<?php

declare(strict_types=1);

use App\Core\Validation\Rule;
use App\Core\Validation\ValidationException;
use App\Core\Validation\Validator;

/** @return array<string, string> The errors, or [] if the value passes. */
function errorsFor(mixed $value, Rule ...$rules): array
{
    try {
        Validator::validate(['f' => $value], ['f' => $rules]);

        return [];
    } catch (ValidationException $e) {
        return $e->errors;
    }
}

test('each rule accepts good values and rejects bad ones', function (): void {
    $cases = [
        [Rule::string(), ['a'], [1, true]],
        [Rule::integer(), [0, -3], ['3', 1.5, 1.0, true]],
        [Rule::numeric(), [1, 1.5], ['1', false, INF]],
        [Rule::boolean(), [true, false], [0, 'true']],
        [Rule::email(), ['a@example.com'], ['a@', 'plain', 5]],
        [Rule::date(), ['2026-12-31', '2028-02-29'], ['2026-02-29', '2026-13-01', '1/2/2026', "2026-01-01\n", 5]],
        [Rule::in(['A', 'B', 1]), ['A', 1], ['a', 'C', '1']],
        [Rule::minLength(2), ['ab', 'សុ'], ['a', 12]],
        [Rule::maxLength(2), ['ab', 'សុ'], ['abc', 1]],
    ];

    foreach ($cases as [$rule, $good, $bad]) {
        foreach ($good as $value) {
            assertSame([], errorsFor($value, $rule));
        }
        foreach ($bad as $value) {
            assertSame(['f'], array_keys(errorsFor($value, $rule)));
        }
    }
});

test('required rejects missing, null and blank; optional turns blank into null', function (): void {
    foreach ([[], ['f' => null], ['f' => '  ']] as $data) {
        $e = assertThrows(ValidationException::class, fn () => Validator::validate($data, ['f' => [Rule::required()]]));
        assertSame(['f' => 'This field is required.'], $e->errors);
    }

    assertSame([], errorsFor(0, Rule::required()));
    assertSame([], errorsFor(false, Rule::required()));
    assertSame(['f' => null], Validator::validate(['f' => ''], ['f' => [Rule::email()]]));
    assertSame([], Validator::validate([], ['f' => [Rule::email()]]));
});

test('arrays are never accepted as a value', function (): void {
    assertSame(['f' => 'Must be a single value.'], errorsFor(['a'], Rule::required()));
});

test('every failing field is reported, one problem each', function (): void {
    $e = assertThrows(ValidationException::class, fn () => Validator::validate(
        ['name' => 5, 'email' => 'x'],
        [
            'name' => [Rule::required(), Rule::string(), Rule::minLength(2)],
            'email' => [Rule::email()],
            'hireDate' => [Rule::required(), Rule::date()],
        ],
    ));

    assertSame([
        'name' => 'Must be a string.',
        'email' => 'Must be a valid email address.',
        'hireDate' => 'This field is required.',
    ], $e->errors);
});

test('success returns only fields that have rules', function (): void {
    assertSame(
        ['name' => 'John'],
        Validator::validate(['name' => 'John', 'roleId' => 1], ['name' => [Rule::required()]]),
    );
});

test('partial validation skips absent fields but not blank ones', function (): void {
    $rules = ['name' => [Rule::required()], 'email' => [Rule::required(), Rule::email()]];

    assertSame(['name' => 'A'], Validator::validate(['name' => 'A'], $rules, partial: true));
    assertThrows(ValidationException::class, fn () => Validator::validate(['name' => ''], $rules, partial: true));
});
