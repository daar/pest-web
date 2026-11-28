<?php

declare(strict_types=1);

namespace PestWeb;

use Pest\Contracts\Plugins\AddsOutput;
use Pest\Contracts\Plugins\HandlesArguments;
use Pest\Plugins\Concerns\HandleArguments;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Records every Pest run to storage/pest-web/runs/*.ndjson for the dashboard (set PEST_WEB=0 to turn that off).
 * `pest --web` additionally serves the dashboard for this run and keeps it up until Ctrl+C.
 *
 * Recording never changes Pest's exit code: any problem just turns it off for that run.
 */
final class Plugin implements AddsOutput, HandlesArguments
{
    use HandleArguments;

    private ?Recorder $recorder = null;

    /** True in the process that started the run; false in --parallel workers, which append to its log. */
    private bool $owner = false;

    private string $url = '';

    /** @var resource|null */
    private $server = null;

    public function __construct(private readonly OutputInterface $output)
    {
        // Runs before any plugin handles arguments, so the log path is in the environment
        // before Pest's Parallel plugin spawns its workers.
        if (getenv('PEST_WEB') === '0') {
            return;
        }

        try {
            $root = (string) getcwd();
            $log = getenv('PEST_WEB_LOG');

            if (! is_string($log) || $log === '') {
                $this->owner = true;
                $log = Runs::directory($root).'/'.date('Ymd-His').'-'.getmypid().'.ndjson';
                putenv("PEST_WEB_LOG={$log}");
                $_ENV['PEST_WEB_LOG'] = $_SERVER['PEST_WEB_LOG'] = $log;
            }

            $this->recorder = new Recorder($log, $root);

            if ($this->owner) {
                // With --parallel, Pest exits inside its own argument handling, so this is the only end we get.
                register_shutdown_function(fn () => $this->recorder?->end(null));
            }
        } catch (\Throwable) {
            $this->recorder = null;
        }
    }

    public function handleArguments(array $arguments): array
    {
        $web = $this->hasArgument('--web', $arguments);
        $arguments = $this->popArgument('--web', $arguments);

        if ($this->recorder === null) {
            return $arguments;
        }

        try {
            $this->recorder->subscribe();

            if ($web && $this->owner && ! $this->startServer($this->recorder->path())) {
                $web = false;
            }
        } catch (\Throwable) {
            $this->recorder = null;
        }

        if (! $web) {
            $this->server = null;
        }

        return $arguments;
    }

    public function addOutput(int $exitCode): int
    {
        if ($this->recorder === null || ! $this->owner) {
            return $exitCode;
        }

        $this->recorder->end($exitCode);

        if ($this->server !== null) {
            $this->output->writeln("\n  <fg=cyan>Web:</> results at <options=bold>{$this->url}</> — press Ctrl+C to stop.\n");

            // Keep the page reachable until the user stops us (Ctrl+C also stops the server).
            while (is_resource($this->server) && proc_get_status($this->server)['running']) {
                sleep(1);
            }
        }

        return $exitCode;
    }

    private function startServer(string $log): bool
    {
        $host = getenv('PEST_WEB_HOST') ?: '127.0.0.1';
        $port = getenv('PEST_WEB_PORT') ?: '8123';

        $this->url = 'http://'.($host === '0.0.0.0' ? 'localhost' : $host).":{$port}";

        $this->server = proc_open(
            [PHP_BINARY, '-S', "{$host}:{$port}", dirname(__DIR__).'/resources/server.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            null,
            [...getenv(), 'PEST_WEB_LOG' => $log],
        ) ?: null;

        // Give the server a moment to bind; it exits right away if the port is taken.
        usleep(200_000);

        if (! is_resource($this->server) || ! proc_get_status($this->server)['running']) {
            $this->server = null;
            $this->output->writeln("\n  <fg=red>Web:</> could not start a server on {$host}:{$port} (port in use?). Set PEST_WEB_PORT to another port.");

            return false;
        }

        $this->output->writeln("\n  <fg=cyan>Web:</> live results at <options=bold>{$this->url}</>");

        return true;
    }
}
