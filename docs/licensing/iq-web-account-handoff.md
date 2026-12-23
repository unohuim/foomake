# IQ website account activation

The website uses an activation link followed by password creation. This direction supersedes the proposal for passwordless website login. IQ email-code verification still connects and recovers websites independently. Laravel creates the identity and tenant, issues and consumes website activation links, and delivers account email. No password is sent by email.

## WordPress integration

- Existing `POST /api/commercial/v1/iq/human-auth/requests/{challengeId}/exchange` success includes `account.website_activation_status` alongside the existing account properties.
- Read current status with `GET /api/commercial/v1/iq/human-session` using the current IQ **human** session bearer. Success is HTTP 200, with no-store account data and no newly issued bearer. A missing, invalid, expired or revoked human token returns HTTP 403. An installation credential cannot read this endpoint.
- The value is `pending` for newly created IQ accounts until a user completes website activation. The value is `activated` for existing verified accounts and accounts that complete activation. Refresh after returning to the workspace or when opening account navigation. On missing or unknown status, keep the Foomake.com menu item hidden.
- Show the Foomake.com menu item only after an authoritative `activated` result. On a successful IQ connection with `pending` status, tell the merchant to check their verified address for an activation link. If needed, link to `https://foomake.com/account/activation` to request another email. Existing users can sign in with their established password at `https://foomake.com/login`.

Example response from the refresh endpoint

```json
{
  "account": {
    "user_id": "7",
    "tenant_id": "9",
    "email_verified": true,
    "permissions": [],
    "product_grants": [],
    "website_activation_status": "pending"
  }
}
```

The account status exposes no password, activation token or site credential. Use the IQ human session, not a cross-origin browser sign-in or a local WordPress setting, to determine the menu state.

## Delivery and activation

Successful new enrollment writes the email intent in the same database transaction, once per pending account or once per new website and existing user. Recovery and credential rotation do not enqueue emails. The scheduled `iq:deliver-website-account-emails` command sends due mail and retries provider failures. Activation links expire 24 hours after dispatch. Resend is throttled and supersedes the previous link. A successful submission consumes activation atomically, sets the password, logs the user into the existing tenant, and regenerates the session. Normal MRP authentication and previously established passwords retain their existing behavior.

Accept only after a real production IQ signup sends the activation message to a controlled inbox, the recipient follows the link, sets a password, enters the original tenant, and the live IQ API reads `activated`. Verify repeating enrollment or recovery does not duplicate mail. The WordPress menu and messaging change ships separately with the IQ consumer.

## Request activation from Sites

Call `POST /api/commercial/v1/iq/account-activation/emails` with the verified human bearer from the matching connected installation. Send an empty body. Laravel selects the verified email address from the session, enforces the existing cooldown and reuses the activation outbox. HTTP 202 with `{"requested":true}` means the request was accepted or already queued. It does not assert delivery. HTTP 403 means the human session or site binding is unavailable, 409 means the account is active, 422 means the body included fields, and 429 indicates throttling. An activated account continues to use the existing status endpoint. The public resend form remains available for merchants outside WordPress.
