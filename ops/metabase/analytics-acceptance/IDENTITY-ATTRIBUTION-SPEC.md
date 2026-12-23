# Identity and attribution

Current behavior: anonymous ID and a hashed session key are stored with allowed events; authenticated events may carry `user_id`. Acquisition labels come from the server session, not a browser beacon. The prior release introduced first-observed, session-scoped UTM/referrer classification; an absent or suppressed source remains `Unattributed` rather than invented `Direct`.

Permitted linkage for a conversion report requires the same consented session or authenticated user, compatible entity IDs, timestamp ordering in UTC, and a documented attribution window. A coincidental listing ID or temporal proximity alone is insufficient. Anonymous-to-user linking and first-touch persistence need explicit privacy rules and provenance; do not retroactively link unrelated sessions or users.

The deployed PR #13 stops the `/api/track` endpoint from retroactively assigning every old event with a long-lived anonymous cookie to the currently signed-in account. On a shared device this could misattribute another person's guest activity. New authenticated events still carry the authenticated `user_id`; old anonymous rows are preserved. An isolated HTTP test confirmed that an older anonymous event remained unassigned after an authenticated beacon using the same anonymous cookie. No historical Production rows were rewritten.

The legacy `behavior_link_anon()` callable now returns zero and never updates historical rows. It had no application callers after PR #13; the isolated event contract asserts that it performs no database query. The older `behavior-e2e-audit.php` expectation was updated to preserve anonymous rows. This closes a latent path for cross-user reassignment without claiming an approved anonymous-to-user link.

Current gaps: no accepted evidence for an end-to-end Anonymous → Session → User → Listing → Offer → Match → Trade chain across all flows; no historical backfill; match/recommendation exposure IDs require producer-level validation. Full product conversion remains unavailable where linkage is absent. Any future anonymous-to-user link requires a consent and provenance policy and a session-scoped implementation.

Acceptance for a future change: isolated identity tests for registration/login/session rotation and two distinct users; no cross-user join; consent/opt-out respected; matched object IDs and chronological order proven; Production aggregate quality counts without personal identifiers in artifacts.
