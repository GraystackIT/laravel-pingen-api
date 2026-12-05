# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [Unreleased]

## [0.2.1] - 2026-12-05

### Fixed
- Webhooks reach the right letter again. Pingen sends the letter as the event's
  `relationships.letter` or `relationships.deliverable` and its status inside the `included`
  letter, not on the event itself; the controller read neither, so every letter event was
  dispatched without a letter id and status changes such as "sent" were never recorded.

## [0.2.0] - 2026-12-03

### Added
- A recipient address given through the API. `LetterDraft` takes a `Recipient` (address lines and an
  ISO country code) and an `AddressPlacement`: `Place` prints it into the empty window of the file,
  `CoverPage` puts a cover page with it in front. Pingen accepts the address only after it has
  inspected the file, so `send()` creates the letter as a draft and queues `ApplyLetterAddress`,
  which waits for the inspection, applies the address, waits for the second inspection, and
  submits the letter if `autoSend` asked for it. `LetterAddressApplied` and `LetterAddressFailed`
  report the outcome; a failure leaves the letter an unsubmitted draft. Configured under
  `pingen.address_job` and `pingen.defaults.address_placement`. Verified end to end against the
  staging API.
- `LetterService::placeAddress()`, `addCoverPage()` and `applyAddress()` for doing those steps by
  hand.
- `LetterStatus` covers every status Pingen's API specification lists, including `fixing`,
  `submitted`, `printing`, `delivered` and `undeliverable`, which all read as `Unknown` before.
  New helpers `isPending()` and `isFailed()`.

### Changed
- **Breaking:** `LetterStatus::Draft`, `Sending` and `Failed` are gone; Pingen has no such statuses.
  `isDraft()` now means `valid` or `action_required`, `needsAttention()` includes
  `awaiting_credits`, and `isFinal()` includes `delivered`, `undeliverable`, `cancelled_expired`,
  `expired`, `rejected` and `unprintable`.
- Webhook deliveries with `rejected` or `unprintable` fire `LetterFailed`, and `cancelled_expired`
  fires `LetterCancelled`.

### Removed
- **Breaking:** the `metaData` arguments of `LetterDraft`, `LetterDraft::fromPath()`,
  `LetterService::send()`, `CreateLetterRequest` and `SendLetterRequest`, and `Letter::$metaData`.
  Pingen's `meta_data` is a fixed recipient/sender structure, not free storage: the documented use
  — `['invoice_id' => …]` — was refused with a 400 and the letter was not created. It is also never
  returned, so `Letter::$metaData` was always empty.


## [0.1.0] - 2026-12-03

### Added
- First implementation: OAuth2 `client_credentials` authentication with a cached access token,
  the three-call letter flow (request an upload slot, PUT the PDF, create the letter), letter
  management (list, read, edit, submit, cancel, delete, download, price calculation), letter
  events, webhook management, the inbound webhook endpoint with signature verification and a
  replay guard, and optional database storage of letters and webhook deliveries.

- `PingenService::send()` and `LetterService::uploadAndCreate()` take an optional idempotency key,
  sent as the `Idempotency-Key` header on letter creation. Creating a letter is the one call here
  that cannot be safely repeated: a retry after a response that never arrived posts a second
  physical letter while the first is already being printed, and no guard on the caller's side can
  see across that gap. Pingen answers a repeat of the key with the letter it created the first
  time; verified against the staging API, where two creates under one key returned one letter id.
- `pingen:webhooks` lists the registered webhooks, or points them all at an endpoint. The listing
  says per row whether the key a webhook was registered with still matches the configured one,
  comparing it rather than printing it. Both failures it makes visible are otherwise silent: a
  webhook aimed at a host that no longer answers, and one registered under a key the application
  no longer holds, produce no deliveries, no errors and nothing in any log.
- The inbound endpoint logs a delivery it verified and claimed but could do nothing with. It still
  answers 200, which from the provider side is indistinguishable from a delivery that was handled.

### Fixed
- The README registered a webhook for an `eventCategory` of `letters`, which the API refuses with a
  422. The valid categories are now named.

### Changed
- Requires PHP 8.3 or newer (was 8.2) and Laravel 12 or 13. Laravel 10 and 11 are no longer
  supported.
- README restructured to match the other GraystackIT API packages.
