<?php

namespace Tests\Feature;

use App\Http\Controllers\DemoCabinetController;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NullSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class DemoCabinetExitTest extends TestCase
{
    public function test_registration_exits_demo_and_redirects_to_cabinet_registration(): void
    {
        $this->assertDemoExit('register', route('register'));
    }

    public function test_exit_redirects_to_login_not_marketing(): void
    {
        $this->assertDemoExit(null, route('login'));
    }

    public function test_external_destination_is_not_used(): void
    {
        $this->assertDemoExit('https://example.org/', route('login'));
    }

    private function assertDemoExit(?string $destination, string $expected): void
    {
        Auth::shouldReceive('logout')->once();
        $request = Request::create('/demo-cabinet/exit', 'POST', ['destination' => $destination]);
        $session = new Store('demo-exit-test', new NullSessionHandler());
        $session->start();
        $session->put('demo_cabinet', true);
        $session->put('url.intended', '/');
        $oldId = $session->getId();
        $request->setLaravelSession($session);
        $response = (new DemoCabinetController())->exit($request);
        $this->assertSame($expected, $response->getTargetUrl());
        $this->assertFalse($session->has('demo_cabinet'));
        $this->assertFalse($session->has('url.intended'));
        $this->assertNotSame($oldId, $session->getId());
        $this->assertNotEmpty($session->token());
    }
}
