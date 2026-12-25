<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    public function show()
    {
        return view('login', ['configured' => is_string(config('services.mixie.password')) && strlen(config('services.mixie.password')) >= 16]);
    }

    public function login(Request $request)
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:1024']]);
        $password = config('services.mixie.password');

        if (! is_string($password) || strlen($password) < 16 || ! hash_equals($password, $data['password'])) {
            throw ValidationException::withMessages(['password' => 'Invalid password or login is not configured.']);
        }

        $request->session()->regenerate();
        $request->session()->put('mixie_login', hash('sha256', $password));

        return redirect()->route('home');
    }

    public function logout(Request $request)
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
