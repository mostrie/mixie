<?php

namespace Tests\Feature;

use Tests\TestCase;

class LoginTest extends TestCase
{
    public function test_private_routes_require_authentication(): void
    {
        config(['services.mixie.password' => 'a-strong-test-password']);

        $this->get('/')->assertRedirect(route('login'));
        $this->get('/filters?library=1')->assertRedirect(route('login'));
        $this->get('/seed-tracks?library=1&search=ab')->assertRedirect(route('login'));
        $this->get('/seed-suggestions?library=1&seed=42')->assertRedirect(route('login'));
        $this->get('/automatic-playlist-genres')->assertRedirect(route('login'));
        $this->get('/playlists/90/details')->assertRedirect(route('login'));
        $this->post('/playlists/90/rename')->assertRedirect(route('login'));
        $this->post('/playlists/90/delete')->assertRedirect(route('login'));
        $this->post('/playlists/90/items/101')->assertRedirect(route('login'));
        $this->post('/playlists', [])->assertRedirect(route('login'));
    }

    public function test_login_and_logout(): void
    {
        config(['services.mixie.password' => 'a-strong-test-password']);

        $this->post('/login', ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->post('/login', ['password' => 'a-strong-test-password'])->assertRedirect(route('home'));
        $this->post('/logout')->assertRedirect(route('login'));
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_unconfigured_and_changed_passwords_do_not_allow_access(): void
    {
        config(['services.mixie.password' => 'short']);
        $this->post('/login', ['password' => 'short'])->assertSessionHasErrors('password');
        $this->withSession(['mixie_login' => hash('sha256', 'old-password-123456')]);
        config(['services.mixie.password' => 'new-password-123456']);
        $this->get('/')->assertRedirect(route('login'));
    }

    public function test_login_attempts_are_rate_limited(): void
    {
        config(['services.mixie.password' => 'a-strong-test-password']);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['password' => 'wrong'])->assertSessionHasErrors('password');
        }
        $this->post('/login', ['password' => 'a-strong-test-password'])->assertStatus(429);
    }
}
