<?php

namespace Tests\Feature;

use App\Exceptions\DomainException;
use Illuminate\Support\Facades\Route;
use Tests\DatabaseTestCase;

class LoginThrottleAndErrorsTest extends DatabaseTestCase
{
    private const ATTEMPTS_BEFORE_BLOCK = 5;

    private function failedLogin(string $email)
    {
        return $this->postJson('/api/login', ['email' => $email, 'password' => 'wrong-password']);
    }

    public function test_login_is_throttled_per_email_without_blocking_other_emails(): void
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS_BEFORE_BLOCK; $attempt++) {
            $this->failedLogin('victim@example.com')->assertStatus(401);
        }

        $this->failedLogin('victim@example.com')->assertStatus(429);
        $this->failedLogin('someone-else@example.com')->assertStatus(401);
    }

    public function test_unexpected_exceptions_are_rendered_without_internal_detail(): void
    {
        Route::get('/api/_boom', fn () => throw new \RuntimeException('SQLSTATE[23505]: secret table detail'));

        $response = $this->getJson('/api/_boom');

        $response->assertStatus(500)->assertJson(['error' => DomainException::GENERIC_SERVER_ERROR_MESSAGE]);
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
    }
}
