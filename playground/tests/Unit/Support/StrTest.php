<?php

it('slugs strings', function (string $input) {
    usleep(120_000);
    expect(strtolower($input))->toBeString();
})->with(['Hello', 'World', 'Pest', 'Web', 'Plugin', 'Live', 'Results', 'Dashboard', 'Areas', 'Failures', 'Copy', 'Markdown', 'Json', 'Agents', 'Done']);
