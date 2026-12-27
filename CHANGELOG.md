== Changelog ==

## [1.4.4] - 2026-12-26

### Security
- Stored-card updates require the saved token to belong to the current customer and order; invalid or foreign tokens are rejected before creating any CHIP purchase, report row, or subscription plan.
- Card-update callbacks require a matching non-empty brand ID and strict order-ID validation; redirect URLs now use `Url::link(..., true)` so the gateway receives a literal `&`, and callbacks/redirects are bound to the order and payment method.
- Paid, success, cancel, and failure paths share a per-order lock; lock acquisition is checked and released explicitly, paid/processing/complete/`chip_report` paid orders are protected, and cancel/failure only proceed after the gateway confirms the purchase is in an allowed unpaid state.
- `cancel_redirect()` calls `POST /purchases/{id}/cancel/` for open pre-payment statuses (`created`, `sent`, `viewed`, `error`, `overdue`) and cancels the local order only when the gateway reports `cancelled`; final-failure statuses use the local cancel path.
- `purchaseIsFinalFailure()` matches CHIP's actual final statuses (`error`, `expired`, `blocked`, `cancelled`); non-final statuses no longer cancel orders, and refund/chargeback states are surfaced with appropriate history/status and redirected to failure rather than success.

### Fixed
- `partially_refunded` no longer resets the order to status 0 when the paid callback never landed; `chargeback_reversed` maps to paid, and partially refunded orders get a history entry without being marked fully refunded.
- Removed the unused unscoped `getTokenByChipTokenId()` model helper across the 1.5–4.0 builds.

## [1.4.3] - 2026-12-16

### Security
- Gateway API requests now verify the TLS certificate of the remote host (`CURLOPT_SSL_VERIFYPEER` enabled and `CURLOPT_SSL_VERIFYHOST` pinned to 2).

## [1.4.2] - 2026-10-13

### Fixed
- **OpenCart 4.0.0.0 and 4.0.1.1 could not be paid through CHIP at all.** Rendering the payment form raised `TypeError: Cannot access offset of type string on string`, and the CHIP form never rendered. Core keeps the chosen method in the session in two different shapes depending on the build: `4.0.0.0`/`4.0.1.1` store the **bare code string** (`$session->data['payment_method'] = $request->post['payment_method']`), while `4.0.2.0` and later — and the separate `4.1` repository — store the **option array** carrying `code` and `name` (`= ['option'][$payment[1]]`). `index()` read `['code']` and `['name']` straight off whichever shape arrived, which is a PHP 8 fatal on the string form. It now reads both, using the module's own `payment_method` language string for the title when the session holds only a code. **No behaviour change on 4.0.2.0 and later**, where the array path is untouched. Only `index()` was affected: the other reads of the same session key are already behind `is_array` guards at lines 50 and 295.
- **Correction to how this defect was first described (1.4.2 release).** The notes originally said the customer saw **HTTP 500**. Measured on a live 4.0.0.0 store, that is wrong: core's `set_exception_handler` (`system/framework.php:73`) catches every `Throwable`, so the status depends on the store's `error_display` setting and is never a 500 —
  - `error_display` **off** (how a live store runs): `header('Location: ' . error_page)` + `exit()` → **HTTP 302 to `error.html`**, empty body. The customer is bounced to the error page and the CHIP form is never served.
  - `error_display` **on**: the TypeError is echoed into the page → **HTTP 200**.

  The consequence for the merchant is unchanged and still total — the store cannot be paid through CHIP — but the symptom is a bounce to the error page, not a 500. Verified end-to-end on a live 4.0.0.0 store through core's own checkout, with the pre-fix controller as the negative control: **12/12** checks after, and both pre-fix cells reproduce the failure (302 + `error.html` with display off; 200 + TypeError with display on).
- **The 4.0.2.x side is measured too.** "No behaviour change on 4.0.2.0 and later" is a claim about the *other* session shape, so it cannot be inferred from the 4.0.0.0 run. Measured on a live **4.0.2.3** store (PHP 8.2.34), module 1.4.2 installed through core's marketplace installer and byte-verified: `oc_session` holds `payment_method` as the **option array** (`{"code": "chip.chip", "name": "Credit / Debit Card"}`), `checkout/confirm` answers **HTTP 200**, the CHIP form renders, and the offset TypeError is absent — **8/8** checks, 0 fail. Note this build differs in two ways a test must respect: the route separator is `.` (not `|`), and core wants the **qualified** code `chip.chip` saved where 4.0.0.0/4.0.1.1 accept the bare `chip`.

## [1.4.1] - 2026-09-30


### Fixed
- Corrected the code comments shipped in 1.4.0. They explained the HTTP 200 as the malformed status line being **discarded by PHP**, which is not what happens: measured on PHP 7.4.33 and 8.2.34, `header('HTTP/1.1/1.1 403 Forbidden')` is **repaired** by PHP into a correct 403, and a guard that builds that line but `return`s rather than `exit`s was already answering correctly. The status is lost only when `addHeader()` is followed by `exit()`, because `Response::addHeader()` merely queues the header and `Response::output()` is what sends it. The 1.4.0 fixes are unchanged — they send the status directly, which is correct either way — but the comments now state the mechanism that was actually measured. Comments and docblocks only; no behaviour change. Applies to 1.5, 2.0, 2.2, 2.3, 3.0 and 4.0.

## [1.4.0] - 2026-09-30

### Fixed
- The dead-token check was still unreachable on 2.2, 2.3 and 3.0: the 1.3.0 fix was inert there. Those versions wrap every model in a `Proxy` whose per-method closures each hold their **own** model instance, created by `Loader::model()`, so the object that performs a charge is never the object that answers `getLastErrorCode()`. Threading the charged instance through the failure path was not enough, because it was still the proxy and the code it read was always `''`. `$last_error_code` is now a **static** property, which every instance shares, so the code survives the hop. It is cleared at the start of each API call, so it can never be stale. A revoked card now suspends the subscription on the FIRST failure instead of spending the whole 1/3/5-day ladder - measured on a live 3.0.3.8 store: one charge and `status=suspended` where it was three charges and `status=active`.
- The cron and callback guards answered **HTTP 200** on 1.5, 2.0, 2.3, 3.0 and 4.0. Two faults in one line: `addHeader($this->request->server['SERVER_PROTOCOL'] . '/1.1 401 Unauthorized')` builds `HTTP/1.1/1.1 401 Unauthorized` (SERVER_PROTOCOL already IS `HTTP/1.1`), which PHP discards; and `Response::addHeader()` only *queues* a header - `Response::output()` flushes it, and the following `exit()` never reaches it. A forged callback and an unauthenticated cron hit therefore both answered 200, telling the gateway the delivery had succeeded. Both sites now send the status directly (the shape 2.2 already used), so a forged signature answers 401 and a wrong cron token answers 403. The charge was always refused; the status is what a monitor, WAF or the gateway reads. Measured before and after on live stores - 3.0.3.8 and 4.0.0.0 and 4.0.1.1: a forged callback was **200 before, 401 after**, while a correctly signed callback still returns 200. Note the 4.0 **cron** guard was already correct (`SERVER_PROTOCOL . ' 403 Forbidden'`, a space) and still answers 403 - only the callback site was affected there.
- On 3.0 a dead token suspended the subscription but never moved the order to the configured failed status. The 3.0 controller read `chip_failed_order_status_id` while every other 3.0 setting - and the admin form - use the `payment_chip_` prefix, so the lookup returned nothing and `addOrderHistory()` received an empty status. It now reads `payment_chip_failed_order_status_id`.
- Corrected the note on the 1.3.0 dead-token fix, which claimed to apply to 1.5 - 2.3. That change was inert on 2.2, 2.3 and 3.0 for the reason above.

## [1.3.0] - 2026-09-30

### Fixed
- A recovered subscription was never billed again. `rearmDate()` returned an empty schedule, so a plan that came back `active` after a recovery payment kept `date_next = 0000-00-00 00:00:00` and was never selected by the renewal cron again. The helper now receives the loaded model and computes the next date.
- The renewal cron could charge a customer twice for one billing period. The due list was read before the per-subscription lock was taken, so two overlapping runs both saw the same row as due and both billed it. The row is re-read once the lock is held and the charge proceeds only if it is still due.
- A dead card no longer walks the whole dunning ladder. `failSubscription()` read the gateway error code from a payment-model instance that had already been replaced, so the check for `invalid_recurring_token` was unreachable on 2.2. The charging instance is now threaded through the failure path. Applies to 1.5 - 2.3.
- The webhook public key was never normalised on 2.2 and below. Saving it replaced a newline with a newline, so the backslash-n sequences the gateway returns were stored verbatim and every callback signature check failed silently.
- The cron and callback guards emitted a malformed status line on 2.2 and below (`HTTP/1.1/1.1 ...`), which PHP discards.

### Added
- Renewal cron token endpoint on 4.0: `index.php?route=extension/chip/cron/chip&token=<cron_token>`. OpenCart 4.0.x core never calls a payment extension's cron controller, so without this a 4.0.x subscription never renews. The token is generated when the settings page is first opened and compared with `hash_equals()`; a missing or wrong token is refused before any charging code runs.

### Changed
- On 4.0, direct HTTP calls to `extension/chip/cron/chip` are now refused. Renewals run through the token endpoint (or core's internal call).
- The 4.0 settings page shows the tokenised renewal URL instead of core's `cron/cron`, which does nothing on 4.0.x.

## [1.2.0] - 2026-09-29

### Added
- Recurring product / subscription support for OpenCart 1.5, 2.0, 2.2, 2.3, 3.0 and 4.0, matching the feature set already shipped for 4.1. Subscriptions are tracked in the module's own `chip_subscription` table and renewed by a scheduled job.
- Dunning: a failed renewal is retried after 1, 3 and 5 days, measured from the original due date, and the subscription is suspended after the fourth attempt. A suspended subscription keeps the stored card so it can be recovered.
- Claim-before-charge ordering, so a cron that runs twice in one window cannot charge a customer twice.
- Cron endpoint `index.php?route=extension/payment/chip/cron&token=<cron_token>`. The token is generated at install and compared with `hash_equals()`; a missing, wrong or unconfigured token is refused before any charging code runs.
- Trial-aware billing: while trial cycles remain the charge is the trial price and the cycle steps by the trial schedule.
- `refunded_order_status_id` setting on 4.0 (it already existed on 4.1).
- Stored-card account controller on 4.0 and below.

### Changed
- A dead or revoked card suspends the subscription at once instead of spending the whole retry ladder on a charge that can never succeed. The gateway documents `invalid_recurring_token` as "do not retry, re-prompt the buyer for a new card".
- A suspended subscription can be recovered. Previously the reactivation path only restored `status`, leaving `date_next` at zero, so the subscription read as active on every screen and was never billed again.
- A charge still settling at the acquirer (`pending_charge`) no longer counts as a failure. It is neither retried nor suspended, and the cycle is not consumed.
- Removed the `send_receipt` parameter and the refund webhook, and made the order-history receipt link plain text, matching 4.1.
- Removed dead card-type code that no template rendered.

### Fixed
- The renewal retry ladder compounded its offsets, landing on D+1, D+4 and D+9 instead of D+1, D+3 and D+5.
- A successful recovery permanently shifted the next billing date.
- The failure path re-loaded the payment model, and OpenCart's `Loader::model()` always constructs a new instance — so the gateway error code recorded by the charge was discarded before it was read, making the dead-card check unreachable.
- Undefined whitelist label on the 2.0, 2.2 and 2.3 settings page.
- Fatal error calling `ModelCheckoutOrder::update()` on OpenCart 2.0, which replaced it with `addOrderHistory()`.

## [1.1.0] - 2026-08-24

### Changed
- Clarified the OpenCart 4.0 compatibility range in the README.

## [1.0.0]

### Added
- Initial release: CHIP payment gateway for OpenCart 1.5 through 4.0.
