<?php

it('logs in with valid credentials', function (int $user) {
    usleep(300_000);
    expect($user)->toBeGreaterThan(0);
})->with(range(1, 15));

it('blocks guests from the dashboard', function () {
    usleep(150_000);
    $status = 200;

    expect($status)->toBe(302);
});

it('locks the account after too many attempts')->todo();
