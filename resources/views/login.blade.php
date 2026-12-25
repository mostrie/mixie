<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in - Mixie</title>
    <style>
        :root { color-scheme: dark; font-family: system-ui, sans-serif; background: #101117; color: #eeeef2; }
        main { max-width: 380px; margin: 12vh auto; padding: 28px; background: #1a1c25; border: 1px solid #30323e; border-radius: 14px; }
        h1 { margin-top: 0; } p { color: #a7a9b5; } label { display: block; margin: 20px 0 8px; }
        input, button { box-sizing: border-box; width: 100%; padding: 12px; font: inherit; border-radius: 8px; }
        input { border: 1px solid #454754; color: white; background: #101117; }
        button { margin-top: 16px; border: 0; background: #e5a944; color: #19130a; font-weight: bold; cursor: pointer; }
        .error { color: #ffbf9f; }
    </style>
</head>
<body>
<main>
    <h1>Mixie</h1>
    <p>Sign in to make a mix.</p>
    @if (! $configured)<p class="error">Set MIXIE_PASSWORD to at least 16 characters in the server's .env file to enable sign-in.</p>@endif
    @if ($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
    <form method="post" action="{{ route('login') }}">
        @csrf
        <label for="password">Password</label>
        <input id="password" name="password" type="password" required autofocus autocomplete="current-password">
        <button type="submit">Sign in</button>
    </form>
</main>
</body>
</html>
