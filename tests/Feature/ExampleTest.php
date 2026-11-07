<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * The node kernel answers /health through the Laravel bridge.
     */
    public function test_the_node_health_endpoint_responds(): void
    {
        $response = $this->get('/health');

        $response->assertStatus(200)
            ->assertJson(['status' => 'healthy']);
    }
}
