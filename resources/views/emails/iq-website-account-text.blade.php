{{ $activation ? 'Welcome to Foomake' : 'Your website is connected to Foomake' }}

Website: {{ $website }}
Username: {{ $email }}

@if ($activation)
Your website is connected through IQ. Verify your Foomake account and create a password:
{!! $actionUrl !!}

The link expires in 24 hours and can be used once. Sign in with your email and new password:
{{ url('/login') }}
@else
Sign in using your existing Foomake email and password:
{!! $actionUrl !!}
@endif

Use your Foomake workspace to manage websites, subscriptions and licenses.

Support: Open Foomake → Support inside IQ in WordPress or visit {{ $supportUrl }}
