<?php

namespace Tests\Feature;

use Tests\TestCase;

class HstsMiddlewareTest extends TestCase
{
    public function test_production_responses_include_the_hsts_header(): void
    {
        config(['app.env' => 'production']);

        $this->get(route('login'))
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_non_production_responses_do_not_include_the_hsts_header(): void
    {
        config(['app.env' => 'testing']);

        $this->get(route('login'))
            ->assertHeaderMissing('Strict-Transport-Security');
    }
}
