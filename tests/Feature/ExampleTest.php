<?php

test('the home page sends visitors into the application', function () {
    $this->get(route('home'))->assertRedirect('/dashboard');
});
