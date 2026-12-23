# Privacy and data quality

At the previous read-only Production snapshot, five observed event types totaled 5,252 rows: `view_page=3531`, `view_listing=655`, `click_listing=746`, `search=317`, `login=3`. This is a historical snapshot, not a current recount. Nine aggregate data-quality checks then passed. No new search result impression/click observations were present, so the related rate correctly remained NULL.

There are 317 older `user_events.keywords` values containing free search text from before the privacy cutoff. Current `behavior_normalize_event()` sets `keywords=NULL` and whitelists metadata fields, excluding message, phone, token, URL and free text. The 317 older values were not deleted or rewritten. Their retention or cleanup requires an approved policy and a scoped privacy review; no raw values should be exported into this report.

PII metadata flags inside Metabase are descriptive metadata, not column-level access control in OSS. General analytics users should not gain raw-table self-service access. Previous non-admin API checks rejected native SQL and raw table queries while permitting aggregate dashboards; UI and export checks must be repeated before wider user access. Public Sharing stays disabled.

The deployed `result_position` field is bounded 1–100, numeric, and limited to search result observations. Server-only `result_count` is derived from the actual query; the browser cannot forge it. Neither carries query text or a user-supplied URL. The deployed API change stops blanket historical anonymous-cookie reassignment to a newly authenticated account. Existing Production events were not rewritten.
