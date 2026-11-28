<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Tmux\TmuxVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TmuxVersionTest extends TestCase
{
    #[DataProvider('reportedVersions')]
    public function test_it_compares_the_reported_server_version_with_a_required_one(string $reported, string $required, bool $expected): void
    {
        $this->assertSame($expected, TmuxVersion::parse($reported)->atLeast($required));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function reportedVersions(): iterable
    {
        yield 'same release' => ['3.8', '3.8', true];
        yield 'older release' => ['3.5a', '3.6', false];
        yield 'patch letter is ignored' => ['3.6b', '3.6', true];
        yield 'minor is numeric, not lexical' => ['3.10', '3.8', true];
        yield 'next major' => ['4.0', '3.8', true];
        yield 'development build of a release' => ['next-3.9', '3.8', true];
        yield 'master is newer than any release' => ['master', '9.9', true];
        yield 'output of tmux -V' => ["tmux 3.7b\n", '3.7', true];
        yield 'unreadable counts as the baseline' => ['', TmuxVersion::BASELINE, true];
        yield 'unreadable is not newer than the baseline' => ['garbage', '3.4', false];
    }
}
