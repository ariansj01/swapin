# Remembered devices

After successful OTP or verified Google login, a checked box issues one grant per browser profile for regular users. At most five active grants are allowed. The oldest is revoked on overflow. The database holds HMAC digests, including consumed digests for detecting replay, and UTC epoch deadlines. The local key is separate from uploads, is generated once at release, and must never be logged or committed. It is not a database credential.

The idle deadline is seven days from issuance, successful rotation or a user-activated same-origin document navigation with a valid session and matching current cookie. No operation extends the original fourteen-day deadline. A stale digest revokes its family. Reusing an old cookie after a concurrent restore may therefore require a fresh sign-in.

The recovery button posts to the login handler. It requires the session CSRF proof, same-origin browser metadata, user activation, a top-level navigation and a separate rate limit. Unsupported browsers retain primary sign-in. A restored session uses a distinct session field, with server-side authorization limited to a list of read-only page scripts. It does not carry OTP or Google verification state. Other actions require primary sign-in. The app does not replay a pending write. Device recovery does not link anonymous analytics identities.

Current-device logout also invalidates the remembered grant. A primary session can revoke one or all saved grants in the account screen. Ordinary sessions on unrelated devices are unaffected. Account deactivation invalidates grants. Revocation is checked at the next server request.

## Deployment and rollback

The deployment lock and preflight guards precede the verified release archive and the schema check. Only the two new tables may be created. Initial installation refuses existing non-empty device tables. No operational table is altered. The migration uses the existing non-root application role. If CREATE is denied, use the authorized DBA process for the reviewed SQL migration without widening grants. Do not retry using administrator credentials. No key is created before the post-deploy gates.

To stop recovery, place the empty marker storage/auth/remember.disabled under the release storage directory. Verify the checkbox is absent, any previously issued device-bound session is refused and ordinary OTP still works. Keep it in place through rollback. Before re-enabling, invalidate outstanding grants in an authorized maintenance window. Never restore spent credentials from an older database backup. A clean key replacement invalidates persistent cookies but does not itself revoke all PHP sessions. Retain the additive tables and prefer reverting the reviewed release through the normal guarded workflow. The previous application ignores remembered_uid. The key must remain outside source archives.

Run tests/remember-browser.py with Python, Playwright, Chrome, Docker and PHP with pdo_mysql. It creates a throwaway loopback MariaDB instance, runs the SQL twice and uses the real PHP login, session helpers, grant handler and logout with synthetic provider responses. It never uses the production configuration. The SMS provider, external Google exchange, installed Android PWA, live authenticated sessions and TLS require independent acceptance.
