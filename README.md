# pest-web

A live dashboard for Pest runs, styled as an extension of Laravel's exception page.

It shows:

- overall progress, elapsed time and ETA
- progress per area (test directory); click an area to list its tests
- every failure with its message, diff, highlighted source and stack trace
- the slowest tests, and recent runs

## Install

```bash
composer config repositories.pest-web vcs https://github.com/daar/pest-web
composer require --dev daar/pest-web
```

Requires Pest 5 and PHP 8.4 or newer.

## Use

Once installed, **every Pest run is recorded** to `storage/pest-web/runs/` (a temp directory outside Laravel),
including `--parallel` runs. Recording never serves anything, never waits and never changes Pest's exit code;
if it fails, it turns itself off for that run. `PEST_WEB=0` turns it off.

There are two ways to look at the runs:

- **`vendor/bin/pest --web`** serves this run at <http://127.0.0.1:8123> and keeps serving it until you press
  Ctrl+C (so it then exits with 130 instead of Pest's exit code; don't use `--web` in CI).
- **The always-on viewer** watches one or more apps and shows their newest run, live:

  ```bash
  bin/pest-web-viewer ~/Develop/app-one ~/Develop/app-two
  ```

  It starts a small `php:8.4-cli` container on <http://localhost:8123> that restarts with Docker.
  Useful when tests run somewhere you don't type `--web`, such as a deploy script or a container.

Environment variables:

- `PEST_WEB=0` turns recording off.
- `PEST_WEB_RUNS` changes where runs are recorded.
- `PEST_WEB_PORT` / `PEST_WEB_HOST` change the `--web` server's port (default `8123`) and bind address
  (default `127.0.0.1`).

## For AI agents

While the server runs, these give the results in a form you can paste or fetch:

- `/failures.md`: every failure as Markdown, with location, re-run command, diff, source and trace (`?id=<test id>` for one)
- `/results.json`: every test with its status (`?failed=1` for failures only)

The page has "Copy as Markdown" and "Copy as JSON" buttons for the same content.

## Limitations

- `pest --web --parallel` records the run but does not start the server; use the always-on viewer for parallel runs.
- With `--parallel`, each worker announces its tests when it starts a batch, so the total (and the ETA) grows
  during the run.
- The last 30 runs per app are kept.

## How it works

- `src/Plugin.php` picks the run's log file and puts its path in the environment, so `--parallel` workers
  append to the same file. It also handles `--web`.
- `src/Recorder.php` listens to PHPUnit's test events and appends one JSON line per event, under a lock.
- `src/Runs.php` decides where runs live and prunes old ones.
- `resources/server.php` serves the page, the log (from a byte offset, so polling stays cheap), the run list and
  the Markdown/JSON reports, for one run (`--web`) or a directory of runs (the viewer).
- `resources/index.html` polls the log and renders the dashboard.

## Styling

The markup and Tailwind classes follow laravel/framework's exception renderer components
(`src/Illuminate/Foundation/resources/exceptions/renderer`). `resources/vendor/laravel/scripts.js` is that
renderer's compiled bundle, copied unchanged (MIT, see `resources/vendor/laravel/LICENSE.md`); it provides the
Shiki syntax highlighting and clipboard helper.

`resources/dashboard.css` is compiled with Tailwind v4 and committed, so users need neither Node nor a CDN.
After changing classes in `resources/index.html`:

```bash
npm install
npm run build
```

## Trying it

`playground/` is a sample project that requires this plugin through a Composer path repository:

```bash
cd playground && composer install && vendor/bin/pest --web
```

Without PHP installed locally, the same thing in Docker:

```bash
docker run --init --rm -it -u $(id -u):$(id -g) -e PEST_WEB_HOST=0.0.0.0 \
  -p 127.0.0.1:8123:8123 -v "$PWD":/app -w /app/playground \
  php:8.4-cli vendor/bin/pest --web
```
