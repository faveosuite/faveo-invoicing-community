# razorpay-php

Official PHP SDK for the Razorpay API (Packagist `razorpay/razorpay`, PHP >= 7.3, MIT). HTTP goes through `rmccue/requests`.

## Layout

- `src/Api.php`: entry point and credentials. `$api->order` resolves to `src/Order.php` through `__get`. `Api::VERSION` is the only version string.
- `src/Entity.php`: base class. The URL path comes from the class name (`PaymentLink` becomes `payment_links/`), so the name must match the API path.
- `src/Request.php`, `src/Errors/`, `src/Utility.php`: HTTP layer, error classes, signature checks.
- `Razorpay.php` and `libs/`: entry for installs without composer, with Requests bundled. Keep it working.
- `documents/<entity>.md`: per-entity docs, linked from `README.md`.

## Commands

```bash
composer install
vendor/bin/phpunit
```

Tests call the live API with no mocks. Set `RAZORPAY_API_KEY` and `RAZORPAY_API_SECRET` in the environment or in `tests/.env`. Several tests use fixed ids, so they only pass on the maintainers' test account. CI runs only `tests/CoverageTest.php` on PHP 8.0.

## Add an entity

1. `src/<Name>.php` extending `Entity`. For a v2 endpoint pass `'v2'` as the fourth argument of `request()` (see `src/Webhook.php`).
2. Add the entity name to `getDefinedEntitiesArray()` in `src/Entity.php`, so responses map back to the class.
3. `tests/<Name>Test.php`, and call its methods from `tests/CoverageTest.php`, because CI runs only that file.
4. `documents/<name>.md` and a link in `README.md`.

## Gotchas

- `Request` headers are static. A header added for one call stays on every later call in the process, so remove it afterwards (`Request::removeHeader`, as `Order::create` does).
- `Utility::verifyPaymentSignature` reads the secret from static `Api` state, so it fails when the client was built with an OAuth token.
- Do not define a constant unguarded in `Razorpay.php` or `Deprecated.php`. Hosts such as WordPress define it first and the SDK then fatals.

## Compatibility

Changes must not break existing users. Merchants upgrade on their own schedule, so a release has to be safe to install over the previous one.

- Keep every public method, parameter name, return shape and exception type working as before.
- Add new parameters as optional, with defaults that keep the old behaviour.
- To retire something, deprecate it and keep it working. Do not remove or rename it.
- Do not raise the minimum supported runtime or dependency versions.
- Do not rename entity classes or change what path they map to, and keep the non-composer entry (`Razorpay.php`) working.

## Pull requests

- Branch: `<TICKET>-short-slug` (for example `CEPF-1973-oauth-implementation`), or `bump_version_vX.Y.Z` for a release.
- Title: a plain sentence, with an optional `feat:` or `fix:` prefix.
- A feature or fix PR holds the code, tests and `documents/` only. Leave `CHANGELOG.md` and the version to the release PR.
- A release is its own PR titled `bump version vX.Y.Z`. It changes only `Api::VERSION` and `CHANGELOG.md` (move Unreleased under the new version, Keep a Changelog style). Then tag it and create the GitHub release by hand; Packagist picks up the tag.
- Link the Razorpay API doc page in the description and keep the template's test-case-document table.
