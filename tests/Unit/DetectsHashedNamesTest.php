<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Traits\DetectsHashedNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DetectsHashedNamesTest extends TestCase
{
    /**
     * @return array<string, array{string, int}>
     */
    public static function characterTransitionProvider(): array
    {
        return [
            'single case letters never change type' => ['abcdef', 0],
            'digits only never change type' => ['123456', 0],
            'lower to upper is one transition' => ['aB', 1],
            'upper to lower is one transition' => ['Ab', 1],
            'letter to digit is one transition' => ['a1', 1],
            'digit to letter is one transition' => ['1a', 1],
            'upper letter to digit counts once, not twice' => ['A1', 1],
            'every boundary of a mixed token is counted' => ['aB3dE', 4],
            'neighbouring digits between letters add nothing' => ['a12b', 2],
            'empty string has no transitions' => ['', 0],
            'single character has no transitions' => ['a', 0],
        ];
    }

    #[DataProvider('characterTransitionProvider')]
    public function test_counts_character_type_transitions(string $value, int $expectedTransitions): void
    {
        $detector = new class
        {
            use DetectsHashedNames;

            public function transitionsIn(string $value): int
            {
                return $this->countCharacterTransitions($value);
            }
        };

        $this->assertSame($expectedTransitions, $detector->transitionsIn($value));
    }
}
