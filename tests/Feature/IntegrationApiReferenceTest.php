<?php
namespace Tests\Feature;

use Tests\TestCase;

class IntegrationApiReferenceTest extends TestCase
{
    public function test_reference_covers_every_key_authenticated_v1_route(): void
    {
        $actual = [];
        foreach (app('router')->getRoutes() as $route) {
            if (strpos($route->uri(), 'api/v1/') !== 0) continue;
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $actual[] = $method . ' /' . substr($route->uri(), strlen('api/v1/'));
            }
        }
        $documented = array_map(function ($item) { return $item['method'] . ' ' . $item['path']; }, config('integration_api_docs'));
        sort($actual); sort($documented);
        $this->assertSame($actual, $documented);
    }

    public function test_reference_renders_examples_limits_and_no_real_key(): void
    {
        $html = view('integration.partials.api-reference')->render();
        $this->assertStringContainsString('YOUR_API_KEY', $html);
        $this->assertStringContainsString('retry_after', $html);
        $this->assertStringContainsString('Content-Type: application/json', $html);
        $this->assertStringContainsString('12 000', $html);
        $this->assertStringContainsString('50 000', $html);
        $this->assertStringNotContainsString('xmlriver', strtolower($html));
    }
}
