<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class TmuxScriptsTest extends TestCase
{
    private const string REQUESTED_VERSION = '9.9';

    /** @param list<string> $input
     * @param  list<string>  $expected
     */
    #[DataProvider('wrapperProvider')]
    public function test_wrappers_preserve_literal_arguments_and_worker_status(string $name, array $input, array $expected): void
    {
        $root = sys_get_temp_dir().'/nntmux-script-'.bin2hex(random_bytes(8));
        $scripts = $root.'/app/Services/Tmux/Scripts';
        mkdir($scripts, 0700, true);
        copy(base_path('app/Services/Tmux/Scripts/'.$name.'.php'), $scripts.'/'.$name.'.php');
        file_put_contents($root.'/artisan', '<?php echo json_encode(array_slice($argv, 1)); exit(7);');
        try {
            $process = new Process([PHP_BINARY, $scripts.'/'.$name.'.php', ...$input], $root);
            $process->run();
            $this->assertSame(7, $process->getExitCode(), $process->getErrorOutput());
            $this->assertSame($expected, json_decode($process->getOutput(), true));
        } finally {
            app('files')->deleteDirectory($root);
        }
    }

    /** @return array<string, array{string, list<string>, list<string>}> */
    public static function wrapperProvider(): array
    {
        return [
            'monitor' => ['monitor', ['--session=custom session; literal'], ['tmux:monitor', '--session=custom session; literal']],
            'groups' => ['update_groups', [], ['groups:update']],
            'predb zero' => ['postprocess_pre', ['0'], ['predb:check', '0']],
            'fix names' => ['groupfixrelnames', ['standard a 25 1 2'], ['releases:fix-names-group', 'standard', '--guid-char=a', '--limit=25']],
            'predb names' => ['groupfixrelnames', ['predbft a 25 1 2'], ['releases:fix-names-group', 'predbft', '--limit=25', '--thread=1', '--workers=2']],
        ];
    }

    public function test_installer_stops_on_failure_and_cleans_only_its_unique_temporary_directory(): void
    {
        $root = $this->installerSandbox(installedTmux: 'tmux 0.1', curl: 'exit 9');
        mkdir($root.'/tmux', 0700);
        file_put_contents($root.'/tmux/keep', 'unrelated');
        try {
            $process = $this->runInstaller($root);

            $this->assertSame(9, $process->getExitCode(), $process->getErrorOutput());
            $this->assertSame('unrelated', file_get_contents($root.'/tmux/keep'));
            $this->assertSame([], glob($root.'/nntmux-tmux.*'));
        } finally {
            app('files')->deleteDirectory($root);
        }
    }

    public function test_installer_skips_the_build_when_the_requested_version_is_already_installed(): void
    {
        $root = $this->installerSandbox(installedTmux: 'tmux '.self::REQUESTED_VERSION, curl: 'exit 9');
        try {
            $process = $this->runInstaller($root);

            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $this->assertStringContainsString('already installed', $process->getOutput());
            $this->assertFileDoesNotExist($root.'/sudo.log');
        } finally {
            app('files')->deleteDirectory($root);
        }
    }

    public function test_installer_rebuilds_an_installed_version_when_forced(): void
    {
        $root = $this->installerSandbox(installedTmux: 'tmux '.self::REQUESTED_VERSION, curl: 'exit 9');
        try {
            $process = $this->runInstaller($root, ['--force']);

            $this->assertSame(9, $process->getExitCode(), $process->getErrorOutput());
            $this->assertFileExists($root.'/sudo.log');
        } finally {
            app('files')->deleteDirectory($root);
        }
    }

    public function test_installer_installs_nothing_when_the_tarball_checksum_does_not_match(): void
    {
        $writeUnexpectedTarball = 'while [ "$#" -gt 0 ]; do if [ "$1" = "-o" ]; then printf tampered > "$2"; fi; shift; done';
        $root = $this->installerSandbox(installedTmux: 'tmux 0.1', curl: $writeUnexpectedTarball);
        try {
            $process = $this->runInstaller($root);

            $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
            $this->assertStringContainsString('Checksum mismatch', $process->getErrorOutput());
            $this->assertStringNotContainsString('make install', (string) file_get_contents($root.'/sudo.log'));
            $this->assertSame([], glob($root.'/nntmux-tmux.*'));
        } finally {
            app('files')->deleteDirectory($root);
        }
    }

    public function test_installer_refuses_another_version_without_its_checksum(): void
    {
        $root = $this->installerSandbox(installedTmux: 'tmux 0.1', curl: 'exit 9');
        try {
            $process = $this->runInstaller($root, [], ['TMUX_SHA256' => false]);

            $this->assertSame(2, $process->getExitCode(), $process->getErrorOutput());
            $this->assertStringContainsString('TMUX_SHA256', $process->getErrorOutput());
            $this->assertFileDoesNotExist($root.'/sudo.log');
        } finally {
            app('files')->deleteDirectory($root);
        }
    }

    /**
     * Fake sudo (records its arguments), tmux and curl on a private PATH so the
     * installer never touches the host.
     */
    private function installerSandbox(string $installedTmux, string $curl): string
    {
        $root = sys_get_temp_dir().'/nntmux-install-'.bin2hex(random_bytes(8));
        mkdir($root.'/bin', 0700, true);
        $fakes = [
            'sudo' => 'echo "$*" >> '.escapeshellarg($root.'/sudo.log'),
            'tmux' => 'echo '.escapeshellarg($installedTmux),
            'curl' => $curl,
        ];
        foreach ($fakes as $name => $body) {
            file_put_contents($root.'/bin/'.$name, "#!/bin/sh\n{$body}\n");
            chmod($root.'/bin/'.$name, 0700);
        }

        return $root;
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string|false>  $environment
     */
    private function runInstaller(string $root, array $arguments = [], array $environment = []): Process
    {
        $process = new Process(['bash', base_path('install_tmux.sh'), ...$arguments], base_path(), [
            'PATH' => $root.'/bin:'.getenv('PATH'),
            'TMPDIR' => $root,
            'TMUX_VERSION' => self::REQUESTED_VERSION,
            'TMUX_SHA256' => str_repeat('0', 64),
            ...$environment,
        ]);
        $process->run();

        return $process;
    }
}
