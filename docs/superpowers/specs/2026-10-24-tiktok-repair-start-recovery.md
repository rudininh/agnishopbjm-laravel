# Clear repair-start rejection and deleted product candidates

The repair modal incorrectly treated a definitive pre-start domain rejection as a lost response. The actual product had a fully deleted cached listing and a separate active listing sharing Agni SKU prefixes. Both live and review GETs confirmed the old listing DELETED; ALL catalog search still includes it.

Exclude cached candidate groups only when every row explicitly reports DELETED and inactive. Retain ambiguous inactive, unknown, mixed-status and explicit mapping evidence. Ordinary fresh source/target relation checks and complete catalog scans remain mandatory. Repair/addition SKU ownership scans ignore only a fresh explicit DELETED foreign product; deactivated/unknown products still guard ownership, and the destination itself remains subject to all checks.

The repair start endpoint returns a bound repair_start_blocked error only for a rolled-back domain failure with no run for that request key. The frontend accepts it only for a start, HTTP409, configured code and exact source/request key. Clear only that disproven pending identity, retain any older run, show its real fixed domain message and provide explicit retry. Unknown transport/HTTP/malformed/unbound failures keep existing GET-first recovery and same-key no-replay behavior. Repair requests have no contextual fields, so explicit same-key retry after reload can safely reconstruct their source/key payload; contextual product-creation requests keep their prior guard.

Validation covers cached candidate status groups, both SKU scans, identity-bound rejection, reload and renderer retry. Actual preparation is checked using GET-only middleware with transaction rollback; do not implicitly perform marketplace edits.

Final validation on 2026-10-24: 360 affected backend tests / 3905 assertions and all 288 frontend tests passed. PHP lint, diff whitespace checks and Vite production build passed. Independent rereview found no remaining P1/P2 issues after adding explicit NULL-activity and retained blocked/rejected-run retry regressions (both observed RED then GREEN).

GET-only transactional preparation selected the active destination and reached catalog scanning; its local run was rolled back and no marketplace edit was submitted. Frontend assets were copied before index.html; the stock hub and referenced JS/CSS returned HTTP200 with matching local/served SHA256 hashes. Unknown activity remains ambiguous, and retained blocked/rejected runs keep exactly one working retry() button.
