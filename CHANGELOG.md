# Changelog

All notable changes to `atlasflow/order-bridge` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.3.0]

### Added

- Optional line-level price-calculator tags. `AppliedDiscountsLineInterface::getAppliedDiscounts()`, an opt-in interface beside `LineItemInterface` (a PHP interface cannot carry a default method, so existing implementers keep working, as with `MultiBuyLineInterface`), and `LineItemDto::$appliedDiscounts` (appended, default null).
- Wire key `orders[].items[].applied_discounts` = `["price_list", "volume_discount"]`, or null: Atlas Core's `PriceOrigin` vocabulary as strings. A line carrying it states that `unit_price` is the catalogue price and `discount` the calculator's discount from it, so Core can write the line as its own order lines write a calculator-priced line. `discount_voucher` joins the calculator's tags when the order's voucher was taken on top; `discount` is then the compound of the two, 100 − (100 − calculator)(100 − voucher) / 100.
- `PayloadValidator` checks a present value: a list (`invalid_applied_discounts`) of tags matching `^[a-z0-9_]{1,32}$` (`invalid_applied_discount`), none named twice (`duplicate_applied_discount`).
- `SchemaVersion::ACCEPTED_SCHEMA_VERSIONS` and `SchemaVersion::accepts()`.

### Changed

- `SCHEMA_VERSION` is `1.5.0`. The validator still accepts `1.4.3`, whose payloads have no `applied_discounts` and parse to null; anything else is `schema_version_mismatch` as before.

## [2.2.0]

### Added

- Optional payment-level gateway link. `GatewayPaymentInterface` (`getGateway()`, `getGatewayReference()`), an opt-in interface beside `PaymentInterface` so existing implementers keep working, and `PaymentDto::$gateway` / `$gatewayReference` (appended, default null).
- Wire keys `orders[].payments[].gateway` (the provider that took the payment, e.g. `"dojo"`) and `orders[].payments[].gateway_reference` (that provider's own id for it), or null. `reference` stays the source system's reference; the gateway reference lets a refund taken on any system go back against the original payment.
- `PayloadValidator` checks present values: `gateway` matches `^[a-z0-9_]{1,32}$` (`invalid_gateway`), `gateway_reference` is a non-empty string of at most 255 characters (`invalid_gateway_reference`) and needs a `gateway` (`gateway_reference_requires_gateway`).

### Notes

- Backward-compatible on the wire, as 2.1.0 was: `SCHEMA_VERSION` stays `1.4.3`.

## [2.1.2]

### Changed

- A refund that nets to exactly zero because it carries a multi-buy `clawback` line may have no payments (`payments_non_empty` no longer applies to it).

## [2.1.1]

### Changed

- A refund that carries a multi-buy `clawback` line may total exactly zero: the paid unit returned pays for the free one the customer keeps. Below zero is still `refund_amounts_positive`.

## [2.1.0]

### Added

- Optional line-level multi-buy marker. `MultiBuyDto` (`offerId`, `group`, `role` of `paid`/`free`/`clawback`, `unitValue` at monetary scale), `LineItemDto::$multiBuy` (appended, defaults to null), and `MultiBuyLineInterface::getMultiBuy()`, an opt-in interface beside `LineItemInterface` so existing implementers keep working.
- Wire key `orders[].items[].multi_buy` = `{"offer_id": "...", "group": "...", "role": "free", "unit_value": "10.0000"}`, or null. A `free` line is the offer's free units at their normal unit price with a 100 % discount, so it nets to zero and keeps its batch and passport. A `clawback` line on a refund charges for free units the customer keeps: a negative unit price, nothing returned.
- `PayloadValidator` checks a present marker: `offer_id` (at most 64) and `group` (at most 128) non-empty strings, a known `role`, `unit_value` a decimal of zero or more; a `free` line carries a 100 % discount (`multi_buy_free_not_free`); a `clawback` line is refund-only (`multi_buy_clawback_refund_only`) at a negative unit price (`multi_buy_clawback_not_negative`).

### Notes

- Backward-compatible on the wire, as the 1.4.0 voucher was: `SCHEMA_VERSION` stays `1.4.3`.

## [2.0.0]

### Changed

- **Breaking (ADR-0037):** `AddressDto::$addressId` is `?string`, a Core UUIDv7, no longer `?int`. `InboundParser` passes `address_id` through unchanged instead of casting it with `(int)`.

### Added

- `PayloadValidator` refuses an `address_id` on `customer.address` or `fulfilment.delivery_address` that is not a UUIDv7 string or null (`invalid_address_id`).

## [1.5.0]

### Added

- `query` is a valid payload trigger: an answer to a client's lookup, Core to client.

## [1.4.1]

### Fixed

- A discount-voucher `percentage` with a trailing newline passed the format check and made `bccomp()` throw `ValueError`; the pattern is now anchored with `\A`/`\z`, so it is reported as `invalid_discount_voucher_percentage`.

## [1.4.0]

### Added

- Optional order-level discount voucher. `OrderInterface::getDiscountVoucher(): ?DiscountVoucherDto` (null when no voucher), `DiscountVoucherDto` (`string $code`, `string $percentage` at `DISCOUNT_SCALE`), and `OrderDto::$discountVoucher` (appended, defaults to null).
- Wire key `orders[].discount_voucher` = `{"code": "...", "percentage": "10.000000"}`, or null. The money still travels as each eligible line's `discount`; the voucher records only which one was used. Line maths and totals are unchanged.
- `PayloadValidator` checks a present voucher: `code` a non-empty string of at most 64 characters, `percentage` a decimal string above 0 and at most 100 with exactly `discount_scale` places.

### Notes

- Backward-compatible on the wire: payloads without the key parse unchanged. `SCHEMA_VERSION` stays `1.4.3`, because the validator requires an exact match and a receiver on a bumped version would be rejected by every older receiver.
- Implementers of `OrderInterface` must add `getDiscountVoucher()` (return null if unused).
- Test fixtures now follow `SchemaVersion::SCHEMA_VERSION` instead of a pinned `1.4.2`.

## [1.4.2] - 2026-04-06

### Changed

- `FulfilmentInterface::getNotes()` now returns `NoteDto[]|null` (an array of `NoteDto` objects) instead of `?string`, aligning with API spec v1.4.2.
- `FulfilmentDto::$notes` updated to `NoteDto[]|null`.
- `OrderDto::$notes` is now a nullable array (`NoteDto[]|null`), consistent with the order-level notes field.
- `OrderSerialiser` serialises fulfilment notes through the shared `serialiseNote()` helper.
- `InboundParser` maps fulfilment notes through the shared `mapNote()` helper.
- `PayloadValidator` validates `fulfilment.notes` as an array of note objects when present.

## [1.4.1]

### Added

- Initial package scaffold.
