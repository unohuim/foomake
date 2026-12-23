<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in to Foomake</title>
    <style nonce="{{ $nonce }}">
        body{margin:0;background:#f3f5fb;color:#17223c;font:16px/1.55 system-ui,sans-serif}
        main{box-sizing:border-box;max-width:34rem;margin:8vh auto;padding:2rem;background:#fff;border-radius:1rem}
        strong,a{color:#443194}a[hidden]{display:none}h1{font-size:1.65rem}
        @media(max-width:600px){main{margin:1rem}}
    </style>
</head>
<body>
<main>
    <strong>Foomake</strong>
    <h1>Signing you in</h1>
    <p id="status" role="status">Opening your Foomake account…</p>
    <a id="retry" href="/login" hidden>Back to sign in</a>
    <noscript><p>Enable JavaScript to use this link, or <a href="/login">sign in with a password</a>.</p></noscript>
</main>
<script nonce="{{ $nonce }}">
    (() => {
        const purpose = @js($purpose);
        const origin = @js($origin);
        const challenge = @js($challenge);
        const csrf = @js(csrf_token());
        const failed = () => {
            document.getElementById('status').textContent = 'This sign-in link is unavailable. Return to sign in to request a new one.';
            document.getElementById('retry').hidden = false;
        };
        let submitting = false;
        async function redeem(grant) {
            if (submitting) return;
            if (typeof grant !== 'string' || !/^[a-f0-9]{64}$/.test(grant)) return failed();
            submitting = true;
            try {
                const response = await fetch('/sign-in/' + purpose, {
                    method: 'POST', credentials: 'same-origin', cache: 'no-store',
                    headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf},
                    body: JSON.stringify({grant}),
                });
                if (!response.ok) return failed();
                const result = await response.json();
                if (!['/iq', '/dashboard'].includes(result.redirect)) return failed();
                window.opener = null;
                window.location.replace(result.redirect);
            } catch {
                failed();
            }
        }
        if (purpose === 'magic') {
            const grant = window.location.hash.slice(1);
            window.history.replaceState(null, '', window.location.pathname);
            void redeem(grant);
            return;
        }
        if (!window.opener) return failed();
        window.addEventListener('message', event => {
            if (event.origin === origin && event.source === window.opener && event.data?.type === 'foomake-iq-sign-in-grant'
                && event.data.challenge === challenge) void redeem(event.data.grant);
        });
        window.opener.postMessage({type: 'foomake-iq-sign-in-challenge', challenge}, origin);
        window.setTimeout(() => { if (!submitting) failed(); }, 120000);
    })();
</script>
</body>
</html>
