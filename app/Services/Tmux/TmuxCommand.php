<?php

declare(strict_types=1);

namespace App\Services\Tmux;

final class TmuxCommand
{
    /** @param list<string> $arguments
     * @return list<string>
     */
    public static function arguments(array $arguments): array
    {
        $socket = config('tmux.socket_name', '');

        return array_merge(['tmux', '-u'], $socket === '' ? [] : ['-L', $socket], $arguments);
    }

    /**
     * Several tmux commands in one invocation; tmux stops at the first one that fails.
     *
     * @param  list<string>  ...$commands
     * @return list<string>
     */
    public static function sequence(array ...$commands): array
    {
        $arguments = [];
        foreach ($commands as $command) {
            if ($arguments !== []) {
                $arguments[] = ';';
            }
            array_push($arguments, ...self::literal($command));
        }

        return self::arguments($arguments);
    }

    /**
     * tmux treats a trailing semicolon in an argv item as a command separator.
     *
     * @param  list<string>  $arguments
     * @return list<string>
     */
    public static function literal(array $arguments): array
    {
        return array_map(static fn (string $argument): string => str_ends_with($argument, ';')
            ? substr($argument, 0, -1).'\\;' : $argument, $arguments);
    }

    /** @return list<string> */
    public static function monitor(string $session): array
    {
        return [PHP_BINARY, base_path('artisan'), 'tmux:monitor', '--session='.$session];
    }
}
