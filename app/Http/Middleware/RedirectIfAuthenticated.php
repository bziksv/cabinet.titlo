<?php

namespace App\Http\Middleware;

use Closure;
use App\Support\DemoCabinet;
use Illuminate\Support\Facades\Auth;

class RedirectIfAuthenticated
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @param  string|null  $guard
     * @return mixed
     */
    public function handle($request, Closure $next, $guard = null)
    {
        $auth = Auth::guard($guard);
        if ($auth->check()) {
            // Демо — просмотр, а не личный аккаунт. Ссылки с витрины должны
            // открывать формы входа/регистрации и в соседней вкладке.
            if ($request->isMethod('GET')
                && ($request->is('login') || $request->is('register'))
                && DemoCabinet::isDemoUser($auth->user())) {
                $auth->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            } else {
                return redirect('/');
            }
        }

        return $next($request);
    }
}
