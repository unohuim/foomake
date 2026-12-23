<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Activate your Foomake account</title>
    <style>
        :root{color-scheme:light;font:16px/1.55 system-ui,sans-serif;color:#17223c;background:#f3f5fb}
        body{margin:0}main{max-width:28rem;margin:clamp(1rem,8vh,5rem) auto;padding:clamp(1.25rem,5vw,2rem);background:#fff;border:1px solid #dce4f1;border-radius:1rem}
        @media(max-width:32rem){main{margin-inline:1rem}}
        h1{font-size:1.6rem;line-height:1.2;margin:.7rem 0}.brand{color:#5134aa;font-weight:750}
        p{margin:.65rem 0;overflow-wrap:anywhere}label{display:block;margin-top:1rem;font-weight:650}
        input{display:block;box-sizing:border-box;width:100%;margin:.3rem 0;padding:.7rem;border:1px solid #7885a2;border-radius:.45rem;font:inherit}
        a{color:#423399}button{margin-top:1.2rem;padding:.7rem 1rem;border:0;border-radius:.45rem;font:inherit;font-weight:650;color:#fff;background:#332685;cursor:pointer}
        small{display:block}.error{color:#982735}.status{color:#176341}
    </style>
</head>
<body>
<main>
    <span class="brand">Foomake</span>
    @if ($resending)
        <h1>Request an activation link</h1>
        @if (session('status')) <p role="status" class="status">{{ session('status') }}</p> @endif
        <p>Enter the email you verified in IQ after connecting your website.</p>
        <form method="POST" action="{{ route('website-activation.resend') }}">
            @csrf
            <label for="email">Foomake email address</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" maxlength="254" autocomplete="username" required>
            @error('email') <p class="error" role="alert">{{ $message }}</p> @enderror
            <button type="submit">Email an activation link</button>
        </form>
    @elseif ($email)
        <h1>Activate your Foomake account</h1>
        <p>{{ $email }} is your username. Create a password to sign in on Foomake.com.</p>
        <form method="POST" action="{{ $action }}">
            @csrf
            <label for="password">Create a password</label>
            <input id="password" type="password" name="password" required minlength="12" maxlength="72" autocomplete="new-password" aria-describedby="password-rules">
            <small id="password-rules">Use at least 12 characters.</small>
            @error('password') <p class="error" role="alert">{{ $message }}</p> @enderror
            <label for="password_confirmation">Confirm your password</label>
            <input id="password_confirmation" type="password" name="password_confirmation" required minlength="12" maxlength="72" autocomplete="new-password">
            <button type="submit">Activate my account</button>
        </form>
    @else
        <h1>This activation link is no longer valid</h1>
        <p>The link may have expired or already been used.</p>
        <p><a href="{{ route('website-activation.resend-form') }}">Request a new activation link</a></p>
    @endif
    <p><a href="{{ url('/login') }}">Back to Foomake sign-in</a></p>
</main>
</body>
</html>
