# Funnel and cohort validation

The existing operational funnel may use real user/listing/offer/trade tables. It is not a historical visitor funnel. The full Visitor → Signup → Listing View → Offer → Match → Successful Trade conversion is `UNAVAILABLE` until each stage has linked identity, ordered timestamps and real observations. Event coverage or a ratio of unrelated row counts is not conversion.

For every future funnel stage, use one entry cohort and fixed observation window. Numerator: unique eligible cohort identities that reached the next stage after the prior stage and within the window. Denominator: eligible identities at the prior stage, excluding immature cohorts. Drop-off = denominator − numerator. Time-to-step is measured only for linked converters. Track user and session versions separately; do not mix them.

Retention D1/D7/D30: signup cohort by Tehran reporting date, UTC event storage, meaningful authenticated activity in the target day, and only cohorts old enough to have completed that window. Page views alone are not assumed to be meaningful business activity. Instrumentation start limits historical coverage; no earlier events are guessed.

At the prior Production snapshot, real search result impression/click observations were absent. The forward-looking impression-to-click rate remained NULL. Deployed server-counted search and result-position metadata allow an honest forward-looking zero-result share and ranked viewport CTR once real viewport observations exist; neither establishes search-to-offer conversion by itself. A post-release sample found 61 server-counted search rows, without a historical backfill.
