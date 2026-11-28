<?php

declare(strict_types=1);

namespace PestWeb;

use PHPUnit\Event\Code\ComparisonFailure;
use PHPUnit\Event\Code\Test;
use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Code\Throwable;
use PHPUnit\Event\Facade;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\ErroredSubscriber;
use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\FailedSubscriber;
use PHPUnit\Event\Test\MarkedIncomplete;
use PHPUnit\Event\Test\MarkedIncompleteSubscriber;
use PHPUnit\Event\Test\Passed;
use PHPUnit\Event\Test\PassedSubscriber;
use PHPUnit\Event\Test\Prepared;
use PHPUnit\Event\Test\PreparedSubscriber;
use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\Test\SkippedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;
use PHPUnit\Event\TestSuite\TestSuite;

/**
 * Turns PHPUnit events into one JSON line each in an append-only log, which resources/server.php serves.
 */
final class Recorder
{
    /** @var resource|null */
    private $log = null;

    private bool $failed = false;

    private bool $ended = false;

    private ?string $current = null;

    private int $currentStartedAt = 0;

    public function __construct(private readonly string $path, private readonly string $root) {}

    public function path(): string
    {
        return $this->path;
    }

    public function subscribe(): void
    {
        // PHPUnit wants one subscriber object per event type.
        Facade::instance()->registerSubscribers(
            new class($this) implements ExecutionStartedSubscriber
            {
                public function __construct(private Recorder $recorder) {}

                public function notify(ExecutionStarted $event): void
                {
                    $this->recorder->safely(fn () => $this->recorder->started($event->testSuite()));
                }
            },
            new class($this) implements PreparedSubscriber
            {
                public function __construct(private Recorder $recorder) {}

                public function notify(Prepared $event): void
                {
                    $this->recorder->safely(fn () => $this->recorder->prepared($event->test()));
                }
            },
            new class($this) implements PassedSubscriber
            {
                public function __construct(private Recorder $recorder) {}

                public function notify(Passed $event): void
                {
                    $this->recorder->safely(fn () => $this->recorder->result($event->test(), 'passed'));
                }
            },
            new class($this) implements FailedSubscriber
            {
                public function __construct(private Recorder $recorder) {}

                public function notify(Failed $event): void
                {
                    $this->recorder->safely(fn () => $this->recorder->result($event->test(), 'failed', failure: $this->recorder->failure(
                        $event->throwable(),
                        $event->hasComparisonFailure() ? $event->comparisonFailure() : null,
                    )));
                }
            },
            new class($this) implements ErroredSubscriber
            {
                public function __construct(private Recorder $recorder) {}

                public function notify(Errored $event): void
                {
                    $this->recorder->safely(fn () => $this->recorder->result($event->test(), 'errored', failure: $this->recorder->failure($event->throwable(), null)));
                }
            },
            new class($this) implements SkippedSubscriber
            {
                public function __construct(private Recorder $recorder) {}

                public function notify(Skipped $event): void
                {
                    // Pest marks ->todo() tests as skipped with this message.
                    $todo = $event->message() === '__TODO__';
                    $this->recorder->safely(fn () => $this->recorder->result($event->test(), $todo ? 'todo' : 'skipped', $todo ? null : $event->message()));
                }
            },
            new class($this) implements MarkedIncompleteSubscriber
            {
                public function __construct(private Recorder $recorder) {}

                public function notify(MarkedIncomplete $event): void
                {
                    $this->recorder->safely(fn () => $this->recorder->result($event->test(), 'incomplete', $event->throwable()->message()));
                }
            },
        );
    }

    /**
     * Runs one recording step; an exception turns recording off instead of breaking the test run.
     */
    public function safely(\Closure $step): void
    {
        if ($this->failed) {
            return;
        }

        try {
            $step();
        } catch (\Throwable) {
            $this->failed = true;
        }
    }

    public function started(TestSuite $suite): void
    {
        if ($this->failed) {
            return;
        }

        $tests = [];

        foreach ($suite->tests() as $test) {
            $tests[] = $this->describe($test);
        }

        $this->emit([
            'type' => 'start',
            'startedAt' => $this->now(),
            'app' => $this->app(),
            'pest' => function_exists('Pest\\version') ? \Pest\version() : null,
            'php' => PHP_VERSION,
            'tests' => $tests,
        ]);
    }

    public function prepared(Test $test): void
    {
        $this->current = $test->id();
        $this->currentStartedAt = hrtime(true);

        $this->emit(['type' => 'prepared', 'id' => $test->id()]);
    }

    /**
     * @param  array<string, mixed>|null  $failure
     */
    public function result(Test $test, string $status, ?string $message = null, ?array $failure = null): void
    {
        $duration = $this->current === $test->id()
            ? round((hrtime(true) - $this->currentStartedAt) / 1e6, 1)
            : null;

        $this->emit([
            'type' => 'result',
            'test' => $this->describe($test),
            'status' => $status,
            'duration' => $duration,
            'message' => $message,
            'failure' => $failure,
        ]);
    }

    public function end(?int $exitCode): void
    {
        // Only once, and only for a run that recorded something (with --parallel, the workers did the writing).
        clearstatcache(true, $this->path);

        if ($this->ended || ! is_file($this->path) || filesize($this->path) === 0) {
            return;
        }

        $this->ended = true;
        $this->emit(['type' => 'end', 'finishedAt' => $this->now(), 'exitCode' => $exitCode]);
    }

    /**
     * @return array<string, mixed>
     */
    public function failure(Throwable $throwable, ?ComparisonFailure $comparison): array
    {
        [$path, $line] = $this->locate($throwable->stackTrace());
        $class = $throwable->className();

        return [
            'type' => substr((string) strrchr('\\'.$class, '\\'), 1),
            'class' => $class,
            'message' => $throwable->message() !== '' ? $throwable->message() : $throwable->description(),
            'diff' => $comparison?->diff() ?: null,
            'file' => $path === null ? null : $this->relative($path),
            'line' => $line,
            'snippet' => $path === null ? null : $this->snippet($path, $line),
            'trace' => trim(str_replace($this->root.'/', '', $throwable->stackTrace())),
        ];
    }

    /**
     * @return array{id: string, name: string, filter: string, file: string, area: string}
     */
    private function describe(Test $test): array
    {
        $file = $this->relative($this->fileOf($test));
        $name = $filter = $test->name();

        if ($test instanceof TestMethod) {
            // "it works with data set "(1)"" -> name "it works with (1)", filter "it works".
            $pretty = $test->testDox()->prettifiedMethodName();
            $filter = (string) preg_replace('/ with data set ".*"$/s', '', $pretty);
            $name = $filter === $pretty ? $pretty : $filter.' with '.preg_replace('/^.* with data set "(.*)"$/s', '$1', $pretty);
        }

        $directory = dirname($file);

        return [
            'id' => $test->id(),
            'name' => $name,
            'filter' => $filter,
            'file' => $file,
            'area' => in_array($directory, ['.', 'tests'], true) ? 'tests' : (string) preg_replace('#^tests/#', '', $directory),
        ];
    }

    private function fileOf(Test $test): string
    {
        // Pest compiles test files into eval()'d classes; the real path is kept in a static property.
        if ($test instanceof TestMethod && property_exists($test->className(), '__filename')) {
            return (string) (new \ReflectionProperty($test->className(), '__filename'))->getValue();
        }

        return $test->file();
    }

    /**
     * The first stack frame outside vendor/ is where the test failed.
     *
     * @return array{0: string|null, 1: int|null}
     */
    private function locate(string $trace): array
    {
        preg_match_all('/^(.+):(\d+)$/m', $trace, $frames, PREG_SET_ORDER);

        foreach ($frames as [, $path, $line]) {
            if (is_file($path) && ! str_contains($path, '/vendor/')) {
                return [$path, (int) $line];
            }
        }

        return [null, null];
    }

    /**
     * @return list<array{0: int, 1: string}>
     */
    private function snippet(string $path, ?int $line): array
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];
        $from = max(1, (int) $line - 4);
        $to = min(count($lines), (int) $line + 4);
        $snippet = [];

        for ($number = $from; $number <= $to; $number++) {
            $snippet[] = [$number, $lines[$number - 1]];
        }

        return $snippet;
    }

    private function relative(string $path): string
    {
        return str_starts_with($path, $this->root.'/') ? substr($path, strlen($this->root) + 1) : $path;
    }

    private function now(): int
    {
        return (int) round(microtime(true) * 1000);
    }

    /**
     * The project's Composer name ("acme/shop"), which says more than /var/www/html.
     */
    private function app(): string
    {
        $composer = json_decode((string) @file_get_contents($this->root.'/composer.json'), true);

        return is_array($composer) && is_string($composer['name'] ?? null) ? $composer['name'] : basename($this->root);
    }

    /**
     * Appends one line. Parallel workers share the file, so each line is written under a lock.
     * Any failure turns recording off instead of failing the test run.
     *
     * @param  array<string, mixed>  $event
     */
    private function emit(array $event): void
    {
        if ($this->failed) {
            return;
        }

        try {
            $this->log ??= fopen($this->path, 'ab') ?: throw new \RuntimeException("Cannot open {$this->path}");
            $line = json_encode($event, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

            flock($this->log, LOCK_EX);
            fwrite($this->log, $line);
            fflush($this->log);
            flock($this->log, LOCK_UN);
        } catch (\Throwable) {
            $this->failed = true;
        }
    }
}
