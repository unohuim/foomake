# IQ web account access and connection emails

## Website sign-in

Laravel owns web authentication, account access and transactional email. Production `/login` currently opens the password login form. Qualify passwordless email sign-in for the same verified Foomake identity in a website browser. Preserve existing MRP sign-in and password recovery. The canonical login destination is `https://foomake.com/login`.

Establish a first-party web session after email verification and regenerate the session identifier. Apply the existing verification lifetimes, rate limits, anti-enumeration responses, single-use verification, role checks and audit rules. Installation and IQ commercial approval credentials cannot be used as web login credentials. WordPress links to Laravel without sending an email address, bearer, code or other credential in the URL. Update IQ's confirmation to describe web sign-in by email code once the production web flow is verified.

## Transactional emails

Trigger connection messages after the signed enrollment and account linkage commit. A new IQ account qualifies for a welcome email after its first successful website connection, including when account creation and connection happen in separate sessions. Persist eligibility and delivery intent. Send an existing customer a confirmation for a newly connected website.

Deduplicate welcome delivery on the account and initial website confirmation on the account and logical website. A retry, failed or abandoned enrollment, repeat proof exchange, credential refresh or recovery must not enqueue a second welcome or initial connection message. Record delivery intent transactionally and retry through the publisher queue after commit.

Send both messages only to the account's verified registered address. Include the registered email address, the connected website, the Foomake.com login link, and clear passwordless login instructions. The welcome message also explains where to manage the account, subscriptions and licenses. Both messages give Foomake support information. Keep verification codes, installation credentials, agency master credentials and other client information out of these templates.

## Acceptance

Verify the browser signs in to the same account used by IQ. Verify one welcome after new-account connection and one confirmation for a new website on an existing account. Exercise failed enrollment, exact replay, lost credentials, concurrent processing and a queued retry. Verify the instructions and links in deployed Laravel and installed IQ.

Passwordless web sign-in and the connection emails require Laravel implementation and production verification. WordPress continues to use Laravel for verification and account connection.
