# Agni Sibling Price and Weight Defaults

## Scope

On `/mobile/kelola-produk`, use the selected Shopee Agni product's existing models to fill the price and SKU weight for a new variant or a rejected `add_model` repair. Keep product-parent editing and target-account package repair outside this change.

## Read-only recommendation

Extend the existing public tier-definition GET. Read the selected product and its model list from the pinned Shopee Agni account. Return a price and gram weight recommendation only when every existing model has the same positive whole-IDR price and the same positive weight. Return no recommendation if there are no models, any field is missing or invalid, or the values differ. Do not use a cached product minimum as proof of a uniform model price. The response contains only tier names, variant values, the recommended values and the model count.

The new-add form has an editable required SKU weight. The editor fills it and the initial prices for Agni, Gita and TikTok from a valid recommendation while preserving an operator's later per-account edits. Without a recommendation, the new-add prices and weight require manual entry rather than silently using the cached product minimum. The rejected-model repair form fills its price and weight from that recommendation and labels the source and count. Without a recommendation, keep its saved values and require the operator to review them. Reading defaults must never submit a marketplace mutation.

## Active run amendment

The current run has a rejected `add_model` attempt 1 and a planned, unsent attempt 2. The public `repair-agni` POST also accepts a new price and weight while this run is at `agni_planning` or `agni_mutating`, but only if its source guard is owned by the same run, opening stock is unchanged, the frozen Agni plan and source pin still match, and no attempt for the next `add_model` sequence exists. Hold the run's step lock while amending. Reject ambiguous, verified or already attempted writes. Preserve the original rejected attempt, uploaded image, verified tier and Stock Master row.

An accepted amendment updates the draft's Agni price and SKU weight; Gita and TikTok prices follow only if they still equal the previous Agni price. Reopen the same run at `agni_planning`. The next step rereads Shopee and requires a plan containing only `add_model` before any new POST. Duplicate amendment requests with identical values return the saved run without replaying stock, media or marketplace writes.

## Verification

Use fake Shopee GET responses to test uniform, mixed and invalid sibling values; verify no model POST during default reads. Test active-run amendment with the next attempt absent and with an attempt already present. Test form autofill, manual overrides and the new active-run button. Run affected backend and frontend suites, build and publish the new assets, and verify the page and asset responses before a live run amendment.
