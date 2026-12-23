# Identity and attribution

Current behavior: anonymous ID and a hashed session key are stored with allowed events; authenticated events may carry `user_id`. Acquisition labels come from the server session, not a browser beacon. The prior release introduced first-observed, session-scoped UTM/referrer classification; an absent or suppressed source remains `Unattributed` rather than invented `Direct`.

Permitted linkage for a conversion report requires the same consented session or authenticated user, compatible entity IDs, timestamp ordering in UTC, and a documented attribution window. A coincidental listing ID or temporal proximity alone is insufficient. Anonymous-to-user linking and first-touch persistence need explicit privacy rules and provenance; do not retroactively link unrelated sessions or users.

Current gaps: no accepted evidence for an end-to-end Anonymous → Session → User → Listing → Offer → Match → Trade chain across all flows; no historical backfill; match/recommendation exposure IDs require producer-level validation. Full product conversion remains unavailable where linkage is absent.

Acceptance for a future change: isolated identity tests for registration/login/session rotation and two distinct users; no cross-user join; consent/opt-out respected; matched object IDs and chronological order proven; Production aggregate quality counts without personal identifiers in artifacts.
