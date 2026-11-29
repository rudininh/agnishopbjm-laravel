# TikTok repair verification recovery

Existing approved flow remains explicit: repair following Agni, verify both TikTok versions, then continue addition. The reported repair was accepted and both live/review matched its 15 retained variants; expired local credentials prevented later status checks, whose generic error hid the cause. Official STB token pull followed by readback recovered it without a marketplace edit.

Keep every attempted repair immutable and readback-only. Expose UTC verification time and bounded outcome/count evidence for successful, pending, mismatched and unavailable checks; failures before readback must replace stale evidence. Introduce a typed expired-token exception at the shared transport expiry guard and map it to fixed repair/addition guidance, without exposing credentials or raw response text.

The modal uses its existing verification display and offers Perbarui Token dan Periksa Status only after typed expiry evidence for a checkable, known-target run. It invokes the existing official token pull, requires explicit success, then checks the same run once under the existing busy lock. Failed/malformed token pulls never start status checks or product writes; unmount stops continuation. Ordinary status checks and stored-status recovery never automatically pull tokens, create a new run or replay edits. Verified repair still requires explicit addition continuation.

Use RED/GREEN regressions for expiry classification, failed/readback evidence, refresh failure/concurrency/unmount and verified continuation. Run affected backend/frontend suites, independent review, build and publish assets first/index last, then verify HTTP hashes and the reported saved status. Do not resume the full catalog.
