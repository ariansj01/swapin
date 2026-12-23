# AI pricing and recommendation acceptance

AI moderation of listings and AI pricing are separate data products. A moderation recommendation or `listings.estimated_value` does not prove a provider pricing request, its response, or user acceptance. The event names `valuation_requested`, `valuation_completed` and `valuation_accepted` exist in the normalizer, but a real provider-result audit with an isolated Market database and test key was not completed in this release.

Required pricing lineage: server request ID, provider response status and model/version when trustworthy, suggested price and unit, final user price, listing ID, timestamp, and explicit user decision. Failure, timeout and quota must be separate outcomes. Browser-submitted numbers cannot be presented as provider output without server verification. AI cost requires actual provider billing data.

Recommendation requires distinct impression, click, listing view, offer and completed trade IDs with ordered timestamps and valid exposure attribution. Match events must not be silently merged with recommendation events. When no real impression/click denominator exists, CTR and conversion display `UNAVAILABLE`, not 0%.

The recommendation observer now binds viewport exposure and navigation click to one server-issued `recommendation_log.id` in the same authenticated session. The new Metabase question reports only this forward-looking observed pair, with NULL CTR until a real viewport denominator exists. It does not claim that a recommendation caused a later offer or trade. Rows and legacy `clicked` flags recorded before this release retain their old, weaker meaning.

Safe next package: isolated provider fixture for contract tests, then a permitted real provider test using an independent key and non-production database. No Production AI key or Market write-capable service is used for testing here.
