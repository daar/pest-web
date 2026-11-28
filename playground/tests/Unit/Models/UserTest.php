<?php

it('casts attributes', function (int $n) {
    usleep(150_000);
    expect($n)->toBeInt();
})->with(range(1, 20));
