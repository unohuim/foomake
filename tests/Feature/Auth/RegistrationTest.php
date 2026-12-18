<?php

test('registration screen can be rendered', function () {
    $this->withoutVite();
    $response = $this->get('/?auth=register');

    $response->assertStatus(200);
});

test('new users can register', function () {
    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('iq.index', absolute: false));
});
