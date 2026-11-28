<?php

declare(strict_types=1);

namespace PestWeb;

/**
 * Where run logs live: storage/pest-web/runs in a Laravel app, a temp directory otherwise.
 */
final class Runs
{
    private const KEEP = 30;

    public static function directory(string $root): string
    {
        $directory = getenv('PEST_WEB_RUNS') ?: (is_dir($root.'/storage')
            ? $root.'/storage/pest-web/runs'
            : sys_get_temp_dir().'/pest-web/'.md5($root));

        if (! is_dir($directory)) {
            @mkdir($directory, 0777, true);
        }

        // Keep the logs out of git without asking the app to change its .gitignore.
        $ignore = dirname($directory).'/.gitignore';

        if (str_ends_with(dirname($directory), '/pest-web') && ! is_file($ignore)) {
            @file_put_contents($ignore, "*\n");
        }

        self::prune($directory);

        return $directory;
    }

    private static function prune(string $directory): void
    {
        $runs = glob($directory.'/*.ndjson') ?: [];

        if (count($runs) <= self::KEEP) {
            return;
        }

        usort($runs, fn (string $a, string $b) => filemtime($b) <=> filemtime($a));

        foreach (array_slice($runs, self::KEEP) as $old) {
            @unlink($old);
        }
    }
}
