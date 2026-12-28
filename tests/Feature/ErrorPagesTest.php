<?php

it('shows each error in plain words without the database', function (int $status, string $title) {
    $html = view('errors.'.$status)->render();

    expect($html)->toContain($title)->toContain('Belbur Aqua')->not->toContain('Sign in');
})->with([[403, 'You cannot open this page'], [404, 'This page is not here'], [419, 'This page was open too long'],
    [429, 'Too many tries'], [500, 'Something went wrong'], [503, 'Back in a few minutes']]);

it('answers a wrong address with our own page', function () {
    $this->get('/no-such-page')->assertNotFound()->assertSee('This page is not here');
});
