<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Tmux\TmuxLayoutBuilder;
use App\Services\Tmux\TmuxSessionManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

class TmuxLayoutBuilderTest extends TestCase
{
    protected function tearDown(): void
    {
        Container::setInstance(null);

        parent::tearDown();
    }

    public function test_it_uses_nerd_font_icons_when_enabled(): void
    {
        $builder = $this->makeBuilder(true);

        $this->assertSame('󰍹 Monitor', $builder->paneDisplayName('Monitor'));
        $this->assertSame('󰻞 IRC', $builder->windowDisplayName('IRC'));
        $this->assertSame('custom-pane', $builder->paneDisplayName('custom-pane'));
    }

    public function test_it_falls_back_to_plain_labels_when_nerd_fonts_are_disabled(): void
    {
        $builder = $this->makeBuilder(false);

        $this->assertSame('Monitor', $builder->paneDisplayName('Monitor'));
        $this->assertSame('IRC', $builder->windowDisplayName('IRC'));
        $this->assertSame('custom-pane', $builder->paneDisplayName('custom-pane'));
    }

    public function test_every_pane_and_window_has_an_icon_in_front_of_its_label(): void
    {
        $builder = $this->makeBuilder(true);

        foreach ($builder->paneNames() as $name) {
            $this->assertMatchesRegularExpression('/^\S+ \S/u', $builder->paneDisplayName($name), $name);
        }
        foreach ($builder->windowNames() as $name) {
            $this->assertMatchesRegularExpression('/^\S+ \S/u', $builder->windowDisplayName($name), $name);
        }
    }

    /**
     * Raw private-use glyphs have been stripped from these files by tooling before; escapes survive.
     */
    public function test_tmux_sources_spell_private_use_glyphs_as_escapes(): void
    {
        $root = dirname(__DIR__, 2);
        $sources = [...glob($root.'/app/Services/Tmux/*.php'), $root.'/config/tmux.php', $root.'/config/tmux.conf'];

        foreach ($sources as $source) {
            $this->assertDoesNotMatchRegularExpression(
                '/[\x{E000}-\x{F8FF}\x{F0000}-\x{10FFFD}]/u',
                (string) file_get_contents($source),
                $source,
            );
        }
    }

    private function makeBuilder(bool $useNerdFonts): object
    {
        $container = new Container;
        $container->instance('config', new Repository([
            'tmux.config_file' => '/tmp/tmux.conf',
            'tmux.fonts.use_nerd_fonts' => $useNerdFonts,
        ]));

        Container::setInstance($container);

        $sessionManager = new class extends TmuxSessionManager
        {
            public function getSessionName(): string
            {
                return 'test-session';
            }
        };

        return new class($sessionManager) extends TmuxLayoutBuilder
        {
            public function paneDisplayName(string $name): string
            {
                return $this->getPaneDisplayName($name);
            }

            public function windowDisplayName(string $name): string
            {
                return $this->getWindowDisplayName($name);
            }

            /** @return list<string> */
            public function paneNames(): array
            {
                return array_keys($this->paneIcons);
            }

            /** @return list<string> */
            public function windowNames(): array
            {
                return array_keys($this->windowIcons);
            }
        };
    }
}
