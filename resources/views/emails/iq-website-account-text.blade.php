{{ $welcome ? 'Welcome to Foomake' : 'Your website is connected to Foomake' }}

Website: {{ $website }}
Sign-in email: {{ $email }}

@if ($welcome)
Your Foomake account is verified. Enter your email address on the sign-in screen and choose Send magic link.
You can set a password later using Forgot password on the sign-in screen.
@else
Sign in with a magic link or your existing password.
@endif

{!! $actionUrl !!}

Use your Foomake workspace to manage websites, subscriptions and licenses.

Support: Open Foomake → Support inside IQ in WordPress or visit {{ $supportUrl }}
