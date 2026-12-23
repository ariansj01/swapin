-- Aggregate observations after explicit, same-session consent only.
-- Empty output means no eligible real observations; never replace with zero
-- conversion or infer Direct from a missing referrer.
WITH proofs AS (
    SELECT id, user_id, created_at AS consent_at,
           JSON_UNQUOTE(JSON_EXTRACT(meta_json, '$.preauth_session_key')) AS guest_session_key
    FROM user_events
    WHERE event_type = 'identity_link_consent'
      AND user_id IS NOT NULL
      AND JSON_UNQUOTE(JSON_EXTRACT(meta_json, '$.consent_version')) = 'same_session_v1'
), eligible AS (
    SELECT p.id AS proof_id, p.user_id, g.acquisition_source, g.acquisition_medium,
           ROW_NUMBER() OVER (PARTITION BY p.id ORDER BY g.created_at, g.id) AS guest_order
    FROM proofs p
    JOIN user_events g ON g.session_key = p.guest_session_key
      AND g.user_id IS NULL AND g.anon_id IS NOT NULL
      AND g.created_at <= p.consent_at
      AND g.created_at >= p.consent_at - INTERVAL 30 MINUTE
    WHERE p.guest_session_key REGEXP '^[a-f0-9]{64}$'
      AND NOT EXISTS (
          SELECT 1 FROM user_events x
          WHERE x.session_key = p.guest_session_key AND x.user_id IS NOT NULL
      )
      AND NOT EXISTS (
          SELECT 1 FROM user_events g2
          WHERE g2.session_key = p.guest_session_key AND g2.user_id IS NULL
            AND g2.anon_id IS NOT NULL AND g2.anon_id <> g.anon_id
      )
      AND NOT EXISTS (
          SELECT 1 FROM proofs p2
          WHERE p2.guest_session_key = p.guest_session_key AND p2.user_id <> p.user_id
      )
)
SELECT COALESCE(acquisition_source, 'unattributed') AS observed_source,
       COALESCE(acquisition_medium, 'unattributed') AS observed_medium,
       COUNT(*) AS consented_sessions,
       COUNT(DISTINCT user_id) AS consented_users
FROM eligible
WHERE guest_order = 1
GROUP BY observed_source, observed_medium
ORDER BY consented_sessions DESC;
