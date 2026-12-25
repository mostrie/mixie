<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireMixieLogin
{
    public function handle(Request $request, Closure $next): Response
    {
        $password = config('services.mixie.password');
        $sessionPassword = $request->session()->get('mixie_login');

        if (! is_string($password) || strlen($password) < 16 || ! is_string($sessionPassword) || ! hash_equals(hash('sha256', $password), $sessionPassword)) {
            return redirect()->route('login');
        }

        return $next($request);
    }
}
