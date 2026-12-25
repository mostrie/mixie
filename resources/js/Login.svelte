<script>
    let { data } = $props();
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
</script>

<main class="login-panel">
    <h1>Mixie</h1>
    <p>Sign in to make a mix.</p>
    {#if !data.configured}<p class="error">Set MIXIE_PASSWORD to at least 16 characters in the server's .env file to enable sign-in.</p>{/if}
    {#if data.error}<p class="error" role="alert">{data.error}</p>{/if}
    <form method="post" action={data.loginUrl}>
        <input type="hidden" name="_token" value={csrf}>
        <label class="field" for="password">Password</label>
        <input id="password" name="password" type="password" required autocomplete="current-password">
        <button class="submit" type="submit">Sign in</button>
    </form>
</main>
