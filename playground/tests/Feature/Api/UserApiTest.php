<?php

it('lists users', function (int $page) {
    usleep(350_000);
    expect($page)->toBeInt();
})->with(range(1, 10));

it('creates a user', function () {
    usleep(200_000);
    throw new RuntimeException('SQLSTATE[23000]: Integrity constraint violation: Duplicate entry for key users.email');
});

it('deletes a user', function () {
    //
})->skip('needs soft deletes first');
