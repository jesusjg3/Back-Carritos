<?php

namespace Tests\Feature;

use Tests\DatabaseTestCase;
use Illuminate\Support\Facades\Hash;

/**
 * Tests that the authentication API returns a valid JWT and appropriate HTTP status.
 *
 * Why: Guarantees that the login endpoint works before any other protected
 * resource is accessed. This prevents downstream failures when other tests
 * assume a token is available.
 */
class AuthApiTest extends DatabaseTestCase
{
    /**
     * Ensure a user can log in and receives a JWT.
     */
    public function test_user_can_login_and_receives_jwt(): void
    {
        // Arrange: create a user with known credentials.
        $plainPassword = 'Secret123!';
        $user = $this->createUserWithRole('pasajero', [
            'email'    => 'tester@example.com',
            'password' => Hash::make($plainPassword),
        ]);

        // Act: call the login endpoint.
        $loginResponse = $this->postJson('/api/login', [
            'email'    => $user->email,
            'password' => $plainPassword,
        ]);

        // Assert: HTTP 200 and a JSON structure that contains a JWT.
        $loginResponse->assertStatus(200);
        $loginResponse->assertJsonStructure([
            'access_token',
            'token_type',
            'expires_in',
        ]);
    }

    /**
     * Verify that token refresh works and returns a new JWT.
     */
    public function test_refresh_endpoint_returns_new_jwt(): void
    {
        // Arrange: authenticate a user and obtain a token.
        $user = $this->createUserWithRole('pasajero');
        $initialToken = $this->json('POST', '/api/login', [
            'email'    => $user->email,
            'password' => 'password', // factory default password
        ])->json('access_token');

        // Act: call the refresh endpoint with the initial token.
        $refreshResponse = $this->withHeaders([
            'Authorization' => "Bearer $initialToken",
        ])->postJson('/api/refresh');

        // Assert: a new token is issued and differs from the original.
        $refreshResponse->assertStatus(200);
        $newToken = $refreshResponse->json('access_token');
        $this->assertNotEquals($initialToken, $newToken);
    }
}
