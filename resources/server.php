<?php

declare(strict_types=1);

/*
 * Router for PHP's built-in server.
 *
 * Two modes:
 *   - PEST_WEB_LOG=<file>  one run: what `pest --web` starts.
 *   - PEST_WEB_RUNS=<dir>  every *.ndjson under <dir> (one level of app folders allowed): the always-on viewer.
 *                          The page shows the newest run unless ?run=<id> picks another.
 *
 *   /                 the dashboard
 *   /runs             recent runs, newest first
 *   /events?from=N    raw event log from byte offset N (the dashboard polls this)
 *   /results.json     every test with its status (?failed=1 for failures only)
 *   /failures.md      failures as Markdown, ready to paste into an AI chat (?id=... for one test)
 *
 * Every data route takes ?run=<id>; without it, it answers for the newest run.
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

header('Cache-Control: no-store');

switch ($path) {
    case '/':
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__.'/index.html');
        break;

    case '/dashboard.css':
        header('Content-Type: text/css');
        readfile(__DIR__.'/dashboard.css');
        break;

    case '/laravel.js':
        header('Content-Type: text/javascript');
        readfile(__DIR__.'/vendor/laravel/scripts.js');
        break;

    case '/runs':
        header('Content-Type: application/json');
        echo json_encode(pest_web_runs(), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        break;

    case '/events':
        [$id, $log] = pest_web_log($_GET['run'] ?? null);
        header('X-Run-Id: '.$id);
        header('Content-Type: application/x-ndjson');

        $from = max(0, (int) ($_GET['from'] ?? 0));
        $handle = $log === null ? false : @fopen($log, 'rb');
        $data = '';

        if ($handle !== false) {
            fseek($handle, $from);
            $data = (string) stream_get_contents($handle);
        }

        // Only hand out complete lines; a half-written one comes with the next poll.
        $end = strrpos($data, "\n");
        $data = $end === false ? '' : substr($data, 0, $end + 1);

        header('X-Next-Offset: '.($from + strlen($data)));
        echo $data;
        break;

    case '/results.json':
        [$id, $log] = pest_web_log($_GET['run'] ?? null);
        $state = ['run' => $id] + pest_web_state($log);

        if (isset($_GET['failed'])) {
            $state['tests'] = array_values(array_filter($state['tests'], 'pest_web_is_failure'));
        }

        header('Content-Type: application/json');
        echo json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        break;

    case '/failures.md':
        [, $log] = pest_web_log($_GET['run'] ?? null);
        header('Content-Type: text/markdown; charset=utf-8');
        echo pest_web_markdown(pest_web_state($log), $_GET['id'] ?? null);
        break;

    default:
        http_response_code(404);
        echo 'Not found';
}

/**
 * Recent runs, newest first.
 *
 * @return list<array{id: string, app: string, modified: int, size: int}>
 */
function pest_web_runs(): array
{
    $single = getenv('PEST_WEB_LOG');

    if (is_string($single) && $single !== '') {
        return is_file($single) ? [['id' => basename($single), 'app' => '', 'modified' => filemtime($single), 'size' => filesize($single)]] : [];
    }

    $directory = rtrim((string) getenv('PEST_WEB_RUNS'), '/');
    $files = [...(glob($directory.'/*.ndjson') ?: []), ...(glob($directory.'/*/*.ndjson') ?: [])];
    $runs = [];

    foreach ($files as $file) {
        $id = substr($file, strlen($directory) + 1);
        $runs[] = ['id' => $id, 'app' => str_contains($id, '/') ? dirname($id) : '', 'modified' => (int) filemtime($file), 'size' => (int) filesize($file)];
    }

    usort($runs, fn (array $a, array $b) => [$b['modified'], $b['id']] <=> [$a['modified'], $a['id']]);

    return array_slice($runs, 0, 50);
}

/**
 * The run asked for, or the newest one.
 *
 * @return array{0: string, 1: string|null} run id and log file
 */
function pest_web_log(?string $run): array
{
    $single = getenv('PEST_WEB_LOG');

    if (is_string($single) && $single !== '') {
        return [basename($single), $single];
    }

    $runs = pest_web_runs();
    $ids = array_column($runs, 'id');
    $id = $run !== null && in_array($run, $ids, true) ? $run : ($ids[0] ?? '');

    return [$id, $id === '' ? null : rtrim((string) getenv('PEST_WEB_RUNS'), '/').'/'.$id];
}

/**
 * Replays the event log into the current state of the run.
 *
 * @return array<string, mixed>
 */
function pest_web_state(?string $log): array
{
    $state = ['status' => 'waiting', 'app' => null, 'startedAt' => null, 'finishedAt' => null, 'exitCode' => null, 'summary' => [], 'tests' => []];
    $lines = $log === null ? [] : (@file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);

    foreach ($lines as $line) {
        $event = json_decode($line, true);

        match ($event['type'] ?? null) {
            'start' => (function () use (&$state, $event) {
                // --parallel workers each announce their own batch: merge them into one run.
                $state['status'] = $state['status'] === 'finished' ? 'finished' : 'running';
                $state['startedAt'] = min($state['startedAt'] ?? PHP_INT_MAX, $event['startedAt']);
                $state['app'] ??= $event['app'] ?? null;
                $state['pest'] = $event['pest'] ?? null;
                $state['php'] = $event['php'] ?? null;

                foreach ($event['tests'] as $test) {
                    $state['tests'][$test['id']] ??= $test + ['status' => 'pending', 'duration' => null, 'message' => null, 'failure' => null];
                }
            })(),
            'result' => $state['tests'][$event['test']['id']] = [
                ...($state['tests'][$event['test']['id']] ?? $event['test']),
                'status' => $event['status'],
                'duration' => $event['duration'],
                'message' => $event['message'],
                'failure' => $event['failure'],
            ],
            'end' => (function () use (&$state, $event) {
                $state['status'] = 'finished';
                $state['finishedAt'] = $event['finishedAt'];
                $state['exitCode'] = $event['exitCode'];
            })(),
            default => null,
        };
    }

    $state['tests'] = array_values($state['tests']);
    $statuses = array_count_values(array_column($state['tests'], 'status'));
    $state['summary'] = [
        'total' => count($state['tests']),
        'passed' => $statuses['passed'] ?? 0,
        'failed' => ($statuses['failed'] ?? 0) + ($statuses['errored'] ?? 0),
        'skipped' => ($statuses['skipped'] ?? 0) + ($statuses['todo'] ?? 0) + ($statuses['incomplete'] ?? 0),
        'pending' => $statuses['pending'] ?? 0,
    ];

    return $state;
}

function pest_web_is_failure(array $test): bool
{
    return in_array($test['status'], ['failed', 'errored'], true);
}

function pest_web_markdown(array $state, ?string $id): string
{
    $failures = array_values(array_filter(
        $state['tests'],
        fn (array $test) => pest_web_is_failure($test) && ($id === null || $test['id'] === $id),
    ));

    $s = $state['summary'];
    $md = $id === null
        ? "# Pest test failures\n\nRun {$state['status']}: {$s['total']} tests, {$s['passed']} passed, {$s['failed']} failed, {$s['skipped']} skipped, {$s['pending']} pending.\n\n"
        : '';

    if ($failures === []) {
        return $md."No failures.\n";
    }

    foreach ($failures as $index => $test) {
        $f = $test['failure'] ?? [];
        $heading = $id === null ? '## '.($index + 1).'. ' : '## ';
        $md .= "{$heading}{$test['file']} › {$test['name']}\n\n";
        $md .= '- Error: `'.($f['class'] ?? $test['status'])."`\n";

        if (isset($f['file'])) {
            $md .= "- Location: `{$f['file']}:{$f['line']}`\n";
        }

        $md .= "- Re-run: `vendor/bin/pest {$test['file']} --filter=".escapeshellarg(preg_quote($test['filter'], '/'))."`\n\n";
        $md .= "```text\n".trim((string) ($f['message'] ?? ''))."\n```\n\n";

        if (! empty($f['diff'])) {
            $md .= "```diff\n".trim($f['diff'])."\n```\n\n";
        }

        if (! empty($f['snippet'])) {
            $md .= "```php\n";

            foreach ($f['snippet'] as [$number, $code]) {
                $md .= ($number === $f['line'] ? '>' : ' ').str_pad((string) $number, 4, ' ', STR_PAD_LEFT)." | {$code}\n";
            }

            $md .= "```\n\n";
        }

        if (! empty($f['trace'])) {
            $md .= "Stack trace:\n\n```text\n{$f['trace']}\n```\n\n";
        }
    }

    return $md;
}
