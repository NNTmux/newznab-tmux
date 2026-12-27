<?php

declare(strict_types=1);

namespace App\Services\NameFixing\Checkers;

use App\Services\NameFixing\Data\NameFixResult;
use App\Services\NameFixing\Patterns\GamePatterns;

/**
 * Name checker for Game releases.
 *
 * Checks release names against game-specific patterns including modern consoles,
 * PC games with scene groups, DLC/updates, and repacks.
 */
class GameNameChecker extends AbstractNameChecker
{
    protected int $priority = 30;

    protected string $name = 'Game';

    /**
     * {@inheritdoc}
     */
    protected function getPatterns(): array
    {
        return GamePatterns::getAllPatterns();
    }

    /**
     * {@inheritdoc}
     */
    protected function formatMethod(string $patternName): string
    {
        $methodMap = [
            'MODERN_CONSOLE' => 'Modern console release',
            'REGION_CONSOLE' => 'Videogames with region',
            'CONSOLE_SCENE_GROUP' => 'Console with scene group',
            'PC_SCENE_GROUP' => 'PC game with scene group',
        ];

        return $methodMap[$patternName] ?? $this->patternNameToMethod($patternName);
    }

    public function check(object $release, string $textstring): ?NameFixResult
    {
        // Try console patterns first
        foreach (GamePatterns::getConsolePatterns() as $patternName => $pattern) {
            if (preg_match($pattern, $textstring, $matches)) {
                return NameFixResult::fromMatch(
                    newName: $matches[0],
                    method: $this->formatMethod($patternName),
                    checkerName: $this->getName(),
                    confidence: 0.90,
                );
            }
        }

        $candidate = GamePatterns::sceneTitle($textstring);

        return $candidate === null ? null : NameFixResult::fromMatch(
            $candidate, $this->formatMethod('PC_SCENE_GROUP'), $this->getName(), confidence: 0.85,
        );
    }
}
