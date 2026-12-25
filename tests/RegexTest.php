<?php

declare(strict_types=1);

use App\Core\Validation\Patterns;

/** @param list<string> $valid @param list<string> $invalid */
function assertPattern(string $pattern, array $valid, array $invalid): void
{
    foreach ($valid as $text) {
        assertSame([$text, 1], [$text, preg_match($pattern, $text)]);
    }

    foreach ($invalid as $text) {
        assertSame([$text, false], [$text, preg_match($pattern, $text) === 1]);
    }
}

test('regex: person names', function (): void {
    assertPattern(
        Patterns::PERSON_NAME,
        ['Sok Dara', 'សុខ ដារ៉ា', "O'Brien", 'Jean-Luc', 'Dr. Lim', 'Zoë', 'A'],
        ['', ' Dara', '-Dara', 'R2D2', 'Dara_Sok', '<b>Dara</b>', "Dara\n", "Da\tra", 'Dara@Sok', "\xB1"],
    );
});

test('regex: phone numbers', function (): void {
    assertPattern(
        Patterns::PHONE,
        ['012345678', '012 345 678', '+855 12 345 678', '+855-12-345-678', '123456'],
        ['', '12345', '012  345 678', '012--345-678', '012 345 678 ', '++855 12345', '855+12345', 'phone123456',
            '(012) 345 678', "012345678\n", str_repeat('1', 21)],
    );
});

test('regex: passwords need a letter, a digit and 8 characters', function (): void {
    assertPattern(
        Patterns::PASSWORD,
        ['abcdefg1', '1234567a', 'Secret pass 1', 'ពាក្យសម្ងាត់1'],
        ['', 'abc1', 'abcdefgh', '12345678', '!!!!!!!!'],
    );
});

test('regex: token format', function (): void {
    assertPattern(
        Patterns::TOKEN,
        [str_repeat('0', 64), bin2hex(random_bytes(32))],
        ['', str_repeat('a', 63), str_repeat('a', 65), str_repeat('A', 64), str_repeat('g', 64), str_repeat('a', 64) . "\n"],
    );
});
