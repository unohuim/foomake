<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;background:#f3f5fb;color:#17223c;font:16px/1.55 Arial,sans-serif">
<div style="max-width:560px;margin:auto;padding:20px">
    <div style="background:#201644;color:#fff;padding:18px 22px;font-weight:bold;font-size:20px">Foomake</div>
    <div style="background:#fff;padding:22px;overflow-wrap:anywhere">
        <h1 style="font-size:23px;line-height:1.25;margin-top:0">{{ $welcome ? 'Welcome to Foomake' : 'Your website is connected' }}</h1>
        <p><strong>Website:</strong> {{ $website }}<br><strong>Username:</strong> {{ $email }}</p>
        @if ($welcome)
            <p>Your Foomake account is verified. To open your account, enter the email address above on the sign-in screen and choose Send magic link.</p>
            <p>You can set a password later using Forgot password on the sign-in screen.</p>
        @else
            <p>Sign in with the email above using a magic link or your existing password.</p>
        @endif
        <p><a href="{{ $actionUrl }}" style="display:inline-block;padding:12px 18px;background:#443194;color:#fff;text-decoration:none;border-radius:6px;font-weight:bold">Sign in to Foomake</a></p>
        <p>Use your existing Foomake password to sign in with the email address above.</p>
        @endif
        <p><a href="{{ $actionUrl }}" style="display:inline-block;padding:12px 18px;background:#443194;color:#fff;text-decoration:none;border-radius:6px;font-weight:bold">{{ $welcome ? 'Activate my Foomake account' : 'Sign in to Foomake' }}</a></p>
        @if ($welcome)
            <p>The activation link expires in 24 hours and can be used once. After activation, sign in at <a href="{{ url('/login') }}">Foomake.com</a> with your email and new password.</p>
        @endif
        <p>Use your Foomake workspace to manage websites, subscriptions and licenses. For help, open Foomake → Support inside IQ in WordPress or visit <a href="{{ $supportUrl }}">Foomake Support</a>.</p>
    </div>
</div>
</body>
</html>
