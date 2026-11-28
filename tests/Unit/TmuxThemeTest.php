<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Tmux\TmuxTheme;
use App\Services\Tmux\TmuxVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TmuxThemeTest extends TestCase
{
    private const string PRIVATE_USE_GLYPH = '/[\x{E000}-\x{F8FF}\x{F0000}-\x{10FFFD}]/u';

    #[DataProvider('scrollbarSupport')]
    public function test_scrollbars_use_the_best_mode_the_server_supports(string $version, ?string $expected): void
    {
        $options = $this->theme($version)->windowOptions();

        $this->assertSame($expected, $options['pane-scrollbars'] ?? null);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function scrollbarSupport(): iterable
    {
        yield 'before scrollbars existed' => ['3.5a', null];
        yield 'modal only' => ['3.6', 'modal'];
        yield 'still modal' => ['3.7c', 'modal'];
        yield 'auto-hide' => ['3.8', 'auto-hide'];
    }

    public function test_scrollbars_can_be_turned_off(): void
    {
        $options = $this->theme('3.8', ['scrollbars' => false])->windowOptions();

        $this->assertArrayNotHasKey('pane-scrollbars', $options);
    }

    public function test_messages_fill_the_status_line_on_servers_that_need_an_explicit_fill(): void
    {
        $this->assertStringNotContainsString('fill=', $this->theme('3.6')->sessionOptions()['message-style']);
        $this->assertStringContainsString('fill=colour75', $this->theme('3.7')->sessionOptions()['message-style']);
    }

    public function test_configured_colours_replace_the_defaults(): void
    {
        $theme = $this->theme('3.8', ['colors' => ['accent' => 'colour200']]);

        $this->assertSame('fg=colour200', $theme->windowOptions()['pane-active-border-style']);
        $this->assertSame('fg=colour238', $theme->windowOptions()['pane-border-style']);
    }

    public function test_nerd_font_glyphs_are_only_used_when_enabled(): void
    {
        $withGlyphs = $this->theme('3.8', useNerdFonts: true);
        $plain = $this->theme('3.8', useNerdFonts: false);

        $this->assertMatchesRegularExpression(self::PRIVATE_USE_GLYPH, $withGlyphs->sessionOptions()['status-left']);
        foreach ([...$plain->sessionOptions(), ...$plain->windowOptions()] as $name => $value) {
            $this->assertDoesNotMatchRegularExpression(self::PRIVATE_USE_GLYPH, $value, $name);
        }
    }

    public function test_no_value_ends_with_a_semicolon_that_tmux_would_read_as_a_separator(): void
    {
        $theme = $this->theme('3.8');

        foreach ([...$theme->sessionOptions(), ...$theme->windowOptions()] as $name => $value) {
            $this->assertStringEndsNotWith(';', $value, $name);
        }
    }

    /** @param array<string, mixed> $config */
    private function theme(string $version, array $config = [], bool $useNerdFonts = true): TmuxTheme
    {
        return new TmuxTheme($config, TmuxVersion::parse($version), $useNerdFonts);
    }
}
