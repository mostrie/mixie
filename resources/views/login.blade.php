<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Sign in - Mixie</title>
    @vite('resources/js/app.js')
</head>
<body>
<div id="app"></div>
<noscript>JavaScript is required to use Mixie.</noscript>
<script>
window.mixieBootstrap = @js([
    'page' => 'login',
    'configured' => $configured,
    'error' => $errors->first(),
    'loginUrl' => route('login'),
]);
</script>
</body>
</html>
