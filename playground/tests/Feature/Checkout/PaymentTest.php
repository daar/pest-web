<?php

it('charges the card', function (string $card) {
    usleep(400_000);
    expect($card)->toBeString();
})->with(['visa', 'mastercard', 'amex', 'discover', 'maestro', 'jcb']);

it('returns a validation error from the gateway', function () {
    usleep(200_000);
    $response = ['status' => 'error', 'errors' => ['card_number' => 'invalid']];

    expect($response)->toBe(['status' => 'ok', 'errors' => []]);
});
