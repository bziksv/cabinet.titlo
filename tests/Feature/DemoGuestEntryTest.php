<?php
namespace Tests\Feature;

use App\Http\Middleware\RedirectIfAuthenticated;
use App\Support\DemoCabinet;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NullSessionHandler;
use Tests\TestCase;

class DemoGuestEntryTest extends TestCase
{
    public function test_demo_can_open_both_auth_forms(): void
    {
        config(['cabinet-demo-cabinet.enabled' => true]);
        $user = new User();
        $user->email = DemoCabinet::email();
        $guard = \Mockery::mock();
        $guard->shouldReceive('check')->twice()->andReturn(true);
        $guard->shouldReceive('user')->twice()->andReturn($user);
        $guard->shouldReceive('logout')->twice();
        Auth::shouldReceive('guard')->with(null)->andReturn($guard);
        foreach (['login', 'register'] as $path) {
            $request = Request::create('/' . $path, 'GET');
            $session = new Store('demo-entry-test', new NullSessionHandler());
            $session->start();
            $session->put('demo_cabinet', true);
            $session->put('url.intended', '/');
            $id = $session->getId();
            $request->setLaravelSession($session);
            $result = (new RedirectIfAuthenticated())->handle($request, function () { return 'form'; });
            $this->assertSame('form', $result);
            $this->assertFalse($session->has('demo_cabinet'));
            $this->assertFalse($session->has('url.intended'));
            $this->assertNotSame($id, $session->getId());
            $this->assertNotEmpty($session->token());
        }
    }

    public function test_real_account_remains_logged_in(): void
    {
        config(['cabinet-demo-cabinet.enabled' => true]);
        $user = new User();
        $user->email = 'real-user@example.test';
        $guard = \Mockery::mock();
        $guard->shouldReceive('check')->once()->andReturn(true);
        $guard->shouldReceive('user')->once()->andReturn($user);
        $guard->shouldNotReceive('logout');
        Auth::shouldReceive('guard')->with(null)->andReturn($guard);
        $response = (new RedirectIfAuthenticated())->handle(Request::create('/register'), function () { $this->fail('Real account must stay authenticated'); });
        $this->assertSame(url('/'), $response->getTargetUrl());
    }
}
