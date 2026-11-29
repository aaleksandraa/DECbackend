<?php

namespace Tests\Feature;

use Tests\TestCase;

class WidgetCorsTest extends TestCase
{
    public function test_widget_preflight_allows_an_external_salon_site(): void
    {
        $response = $this->call('OPTIONS', '/api/v1/widget/frizerski-salon-mr-barber', [], [], [], [
            'HTTP_ORIGIN' => 'https://mrbarber.ba',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-widget-key',
        ]);

        $response->assertNoContent();
        $response->assertHeader('Access-Control-Allow-Origin', 'https://mrbarber.ba');
        $response->assertHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
    }
}
