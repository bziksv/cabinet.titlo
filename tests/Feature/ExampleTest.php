<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * Guests must be redirected to login before accessing the cabinet.
     *
     * @return void
     */
    public function testGuestIsRedirectedToLogin()
    {
        $response = $this->get('/');

        $response->assertRedirect('/login');
    }
}
