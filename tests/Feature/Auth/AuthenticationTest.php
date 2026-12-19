<?php

use App\Models\User;

test('login route redirects to the home login drawer', function () {
    $response = $this->get('/login');

    $response->assertRedirect('/?auth=login');
});

test('cached login routes send posts to credential validation', function () {
    $router = app('router');
    $router->setCompiledRoutes($router->getRoutes()->compile());

    $this->postJson('/login')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'password']);
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post('/logout');

    $this->assertGuest();
    $response->assertRedirect('/');
});
