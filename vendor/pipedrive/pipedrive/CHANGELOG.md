# Changelog
All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/)
and this project adheres to [Semantic Versioning](http://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [24.1.1](https://github.com/pipedrive/client-php/compare/24.1.0...24.1.1) (2026-12-17)
### Fixed
- Fixed a grammar typo ("a organization" → "an organization") in the summary and description of `DELETE /api/v2/organizations/{id}` and `PATCH /api/v2/organizations/{id}`, and in the summary of `GET /api/v2/organizations/{id}`

## [24.1.0](https://github.com/pipedrive/client-php/compare/24.0.0...24.1.0) (2026-12-17)
### Changed
- The `custom_fields` description of the `POST` and `PATCH` request bodies of `/api/v2/deals`, `/api/v2/persons`, `/api/v2/organizations` and `/api/v2/activities` now lists the accepted value format per custom field type (for example an array of option IDs for `set`, an object with `value` and `currency` for `monetary`, an object with `value` for `address`, and 255 characters at most for `varchar`) and says unknown keys are rejected. Responses keep the previous description
- The `type` description of the `POST /api/v2/activities` and `PATCH /api/v2/activities/{id}` request bodies now says it must be the case-sensitive `key_string` of an active activity type, and that deactivated types are rejected
- The `value` description of the organization `address` and person `postal_address` objects now says to send `value` with the full address whenever you set an address, because the components are rejected without it. In the `PATCH /api/v2/organizations/{id}` and `PATCH /api/v2/persons/{id}` request bodies it also says that an empty object `{}` clears the address instead, and that the whole address is replaced, so components left out are cleared
- The `probability` description of the `PATCH /api/v2/deals/{id}` request body now says it can only be sent when deal probability is enabled for the deal's pipeline

## [24.0.0](https://github.com/pipedrive/client-php/compare/23.1.0...24.0.0) (2026-12-17)
### Added
- Added the `UpdateOrganizationItemAddress` and `UpdatePersonItemAddress` models for the `address` and `postal_address` fields of the update requests. Their descriptions say to send an empty object `{}` to clear the address.
### Changed
- BREAKING: `UpdateOrganizationRequestBody::address` is now typed `UpdateOrganizationItemAddress` (was `OrganizationItemAddress`), and `UpdatePersonRequestBody::postal_address` is now typed `UpdatePersonItemAddress` (was `PersonItemAddress`). This affects the property types and the `getAddress()`, `setAddress()`, `getPostalAddress()` and `setPostalAddress()` docblocks. The new classes have the same fields as the old ones. Setters have no native type hint, so passing the old classes still runs, but code that type-hints on the old classes or runs static analysis needs updating. Responses and `POST` request bodies are unchanged.

## [23.1.0](https://github.com/pipedrive/client-php/compare/23.0.0...23.1.0) (2026-12-17)
### Added
- Added the `update_user_id` field to the activity object returned by `GET /api/v2/activities`, `GET /api/v2/activities/{id}`, `POST /api/v2/activities` and `PATCH /api/v2/activities/{id}`. It is the ID of the user who last updated the activity and can be `null`.

## [23.0.0](https://github.com/pipedrive/client-php/compare/22.0.1...23.0.0) (2026-12-17)
### Added
- Added the optional `converted` parameter to `LeadsApi::getLeads()` and `LeadsApi::getArchivedLeads()` (and their `WithHttpInfo`, `Async` and `Request` variants), mapped to the `converted` query parameter of `GET /v1/leads` and `GET /v1/leads/archived`, to also return leads that were converted to a deal.
- Added the `deal_id` field with `getDealId()` and `setDealId()` to `LeadResponse` (the deal the lead was converted to, `null` unless converted). It appears in the responses of `GET /v1/leads`, `GET /v1/leads/archived`, `POST /v1/leads`, `GET /v1/leads/{id}` and `PATCH /v1/leads/{id}`.
### Changed
- BREAKING: `converted` is placed before `sort` in the signatures of `LeadsApi::getLeads()` and `LeadsApi::getArchivedLeads()`. Code that passes `$sort` positionally must now pass `$converted` first or use a named argument (`sort: ...`).

## [22.0.1](https://github.com/pipedrive/client-php/compare/22.0.0...22.0.1) (2026-12-17)
### Fixed
- Corrected the `custom_fields` query parameter description on the v2 deals, deal products, activities, persons, organizations and products endpoints. It no longer says that placeholder values such as `x`, `none` or `__none__` are rejected. It now says that only keys of existing custom fields are accepted, that they can be found in the entity's fields endpoint, and that omitting the parameter returns all custom fields. This changes documentation only, with no change to method signatures or behaviour.

## [22.0.0](https://github.com/pipedrive/client-php/compare/21.0.0...22.0.0) (2026-12-17)
### Added
- Added the `STATUS_OPEN`, `STATUS_WON` and `STATUS_LOST` constants and `getStatusAllowableValues()` to `DealPostRequestBody` and `PatchDealRequestBody`.
### Changed
- BREAKING: request values that the API already rejected with a 400 now throw `\InvalidArgumentException` in the SDK, instead of an `ApiException` after the request:
  - `status` of `DealPostRequestBody` and `PatchDealRequestBody` must be `open`, `won` or `lost`; `probability` must be 0-100, `title` 1-255 characters, `lost_reason` at most 255 characters
  - `ActivityRequestBody`: `subject` 1-255 characters, `note` 1-100000, `public_description` at most 10000, `lead_id` exactly 36, `due_time` as `H:MM` or `HH:MM` (hour 0-23), `duration` as `H:MM`; `owner_id`, `deal_id`, `org_id`, `project_id`, `priority` and `outcome` at least 1
  - `org_id` in `PostPersonRequestBody` and `UpdatePersonRequestBody`, and `owner_id` of `ActivitiesApi::getActivities`, at least 1
  - `term` of the v2 search methods needs at least 1 character; `person_id` and `organization_id` of `searchDeals`, `searchLeads` and `searchProjects`, and `organization_id` of `searchPersons`, at least 1
### Fixed
- `ItemSearchApi::searchItemByField` no longer rejects a `term` longer than 100 characters.
- Clarified parameter formats and limits in docblocks and docs (descriptions only):
  - `updated_since` and `updated_until` of the deals, activities, persons, organizations and v1 notes list methods must be RFC3339 without fractional seconds, e.g. `2025-01-01T10:20:00Z`
  - `archive_time`, `close_time`, `won_time` and `lost_time` of the deal request bodies use the same format
  - `custom_fields` must be existing custom field keys; placeholders such as `none` are rejected; omitting it returns all
  - `include_fields` accepts only the listed extra fields
  - `status` of `getDeals` and `getArchivedDeals` lists its allowed values
  - `type`, `due_time` and `duration` of `ActivityRequestBody` state their formats
  - the `pinned_to_*_flag` fields of the v1 note request bodies take the number `1` or `0`

## [21.0.0](https://github.com/pipedrive/client-php/compare/20.3.0...21.0.0) (2026-12-17)
### Added
- Added the Deal product fields v2 API (`DealProductFieldsApi`) to manage the schema of deal products:
  - `GET /api/v2/dealProductFields` and `POST /api/v2/dealProductFields`
  - `GET /api/v2/dealProductFields/{field_code}`, `PATCH /api/v2/dealProductFields/{field_code}` and `DELETE /api/v2/dealProductFields/{field_code}`
  - `POST /api/v2/dealProductFields/{field_code}/options`, `PATCH /api/v2/dealProductFields/{field_code}/options` and `DELETE /api/v2/dealProductFields/{field_code}/options`
- Added the `custom_fields` object to the v2 deal product request bodies (`NewDealProductRequestBody`, `DealProductRequestBody`, `UpdateDealProductRequestBody`) and to the `BaseDealProduct` response model.
- Added the optional `custom_fields` query parameter (max 15 keys) to `DealProductsApi::getDealProducts` and `DealProductsApi::getDealsProducts`.
### Changed
- BREAKING: renamed the v2 model `ProductFieldItemUiVisibility` to `DealProductFieldItemUiVisibility`. `ProductFieldItem::getUiVisibility()` now returns the renamed class.

## [20.3.0](https://github.com/pipedrive/client-php/compare/20.2.0...20.3.0) (2026-12-17)
### Added
- Added the `ProjectReturnedObjectFragment` model (v1) and the `ActivityRequestBodyAttendees` model (v2).
### Changed
- `ActivityRequestBody::attendees` is now typed `ActivityRequestBodyAttendees[]` instead of `ActivityItemAttendees[]` (v2). The properties are identical (`email`, `name`, `status`, `is_organizer`, `person_id`, `user_id`).
- Moved `template_id` to the second position in `ProjectPostObject` (v1). The properties and types are unchanged, only the order in serialized JSON differs.

## [20.2.0](https://github.com/pipedrive/client-php/compare/20.1.0...20.2.0) (2026-12-17)
### Added
- Added `first_name` and `last_name` properties (`getFirstName`, `setFirstName`, `getLastName`, `setLastName`) to `PostPersonRequestBody` and `UpdatePersonRequestBody` for `POST /api/v2/persons` and `PATCH /api/v2/persons/{id}`. They cannot be combined with `name`. On `POST`, send both; one of them can be an empty string. On `PATCH`, you can send just one; the other keeps its current value. Values are saved as given, without automatic name splitting.
### Changed
- `PostPersonRequestBody::name` is now optional because `first_name` and `last_name` can be sent instead. `valid()` and `listInvalidProperties()` no longer report a missing `name` as invalid, and `getName()` is documented as `string|null`.

## [20.1.0](https://github.com/pipedrive/client-php/compare/20.0.0...20.1.0) (2026-12-17)
### Changed
- Changed the type of `probability` from `float` to `int` in the v2 models `Deal`, `DealItem`, `DealPostRequestBody` and `PatchDealRequestBody`. Responses now deserialize `probability` as an integer, and the setter docblocks document `int|null`.

## [20.0.0](https://github.com/pipedrive/client-php/compare/19.4.0...20.0.0) (2026-12-17)
### Added
- Documented activity custom fields in the v2 Activities API:
  - `custom_fields` object on `ActivityRequestBody` (`POST /api/v2/activities`, `PATCH /api/v2/activities/{id}`) and on `ActivityItem` (responses)
  - `custom_fields` and `include_option_labels` query parameters on `getActivities` and `getActivity`
- Added `show_in_activity_types` to `ActivityFieldItemUiVisibility`, with the new model `ActivityFieldItemUiVisibilityShowInActivityTypes` (`show_in_all`, `activity_type_ids`).
- Added `required_on_creation` and `required_on_completion` to `ActivityFieldItem`, with the new models `ActivityFieldItemRequiredOnCreation` and `ActivityFieldItemRequiredOnCompletion` (`required_in_all`, `activity_type_ids`).
### Changed
- BREAKING: `ActivitiesApi::getActivities` (and its `WithHttpInfo`, `Async`, `AsyncWithHttpInfo` and `Request` variants) now takes `$custom_fields` and `$include_option_labels` before `$limit` and `$cursor`. Callers that pass `$limit` or `$cursor` positionally must switch to named arguments or update the argument order.
- BREAKING: `ProductFieldItem::getUiVisibility()` and `setUiVisibility()` now use the new `ProductFieldItemUiVisibility` class instead of `ActivityFieldItemUiVisibility`. The fields are unchanged (`add_visible_flag`, `details_visible_flag`).

## [19.4.0](https://github.com/pipedrive/client-php/compare/19.3.0...19.4.0) (2026-12-16)
### Added
- Added optional PKCE support to the OAuth helpers in `Configuration` (v1 and v2): `getAuthorizationPageUrl()` accepts optional `$state`, `$codeChallenge` and `$codeChallengeMethod` (default `S256`) arguments, and `authorize()` accepts an optional `$codeVerifier` argument that is sent as `code_verifier`.
- Added static helpers `Configuration::generateCodeVerifier()` and `Configuration::generateCodeChallenge()`.
- Added a "Using PKCE" section and `state` validation examples to the OAuth section of the README.
### Changed
- OAuth token requests (`authorize()`, `refreshToken()` and token revocation) now create their HTTP client through a new protected `createOAuthHttpClient()` method, so it can be overridden in subclasses.

## [19.3.0](https://github.com/pipedrive/client-php/compare/19.2.1...19.3.0) (2026-12-16)
### Added
- Documented new `track_open` and `track_click` fields on the Person object (enum: `no_preference_set`, `consent_given`, `consent_declined`). They are returned and accepted only if the company has the "Email tracking consent" setting enabled.
### Changed
- Updated v2 Persons endpoints to include the new fields: `GET /api/v2/persons`, `GET /api/v2/persons/{id}`, `POST /api/v2/persons` and `PATCH /api/v2/persons/{id}`. The `include_fields` query parameter now also accepts `track_open` and `track_click`.
- Added `email_tracking_preference_change` to the possible values of the `items` query parameter of `GET /v1/persons/{id}/flow` and `GET /v1/deals/{id}/flow`, and updated the description of `GET /v1/personFields` (`getPersonFields`) to mention the new fields.

## [19.2.1](https://github.com/pipedrive/client-php/compare/19.2.0...19.2.1) (2026-11-06)
### Fixed
- Corrected the `is_deleted` field in the request body of `PATCH /api/v2/deals/{id}`: it is only used to restore a deleted deal and accepts only `false`
- Removed the `is_deleted` field from the request body of `POST /api/v2/deals`, as it is not applicable when creating a deal
- Documented the maximum length of 100 characters for the `term` query parameter in the search endpoints: `/api/v2/deals/search`, `/api/v2/persons/search`, `/api/v2/organizations/search`, `/api/v2/products/search`, `/api/v2/leads/search`, `/api/v2/projects/search`, `/api/v2/itemSearch`, `/api/v2/itemSearch/field`

## [19.2.0](https://github.com/pipedrive/client-php/compare/19.1.0...19.2.0) (2026-11-06)
### Added
- Added optional `channel` and `channel_id` fields to the request bodies of `POST /api/v2/deals` and `PATCH /api/v2/deals/{id}`
- Added optional `origin_id` field to the request body of `POST /api/v2/deals`

## [19.1.0](https://github.com/pipedrive/client-php/compare/19.0.3...19.1.0) (2026-11-06)
### Added
- Added optional `timezone` parameter to `GET /v1/goals/{id}/results`. Accepts an IANA timezone name (e.g. `America/Sao_Paulo`). Defaults to the timezone of the requesting user. Period boundaries are now evaluated in the specified timezone instead of UTC, making results consistent with the Insights UI.

## [19.0.3](https://github.com/pipedrive/client-php/compare/19.0.2...19.0.3) (2026-11-06)
### Fixed
- Defined the properties of the `prices` array items in product variations (`price`, `cost`, `currency`, `direct_cost`, `notes`, plus `product_variation_id` in responses), which were previously an untyped object:
  - Responses: `GET /api/v2/products/{id}/variations`, `POST /api/v2/products/{id}/variations`, `PATCH /api/v2/products/{id}/variations/{product_variation_id}`
  - Request bodies: `POST /api/v2/products/{id}/variations`, `PATCH /api/v2/products/{id}/variations/{product_variation_id}` (`price` and `currency` are required)
- Changed the type of `archived_flag` from `number` to `integer` (still nullable, `0` or `1`) in `GET /v1/mailbox/mailThreads`, `GET /v1/mailbox/mailThreads/{id}` and `PUT /v1/mailbox/mailThreads/{id}` responses

## [19.0.2](https://github.com/pipedrive/client-php/compare/19.0.1...19.0.2) (2026-11-06)
### Fixed
- Marked fields that can be `null` as `nullable: true` in Mailbox endpoints:
  - `draft`, `from[].linked_person_id`, `from[].linked_person_name` (and the same for `to`, `cc`, `bcc`) in `GET /v1/mailbox/mailMessages/{id}`
  - `template_id`, plus the same `draft` and participant `linked_person_id` / `linked_person_name` fields, in `GET /v1/deals/{id}/mailMessages`, `GET /v1/persons/{id}/mailMessages` and `GET /v1/organizations/{id}/mailMessages`
  - `snippet_sent`, `last_message_received_timestamp`, `archived_flag`, `drafts_parties`, `parties.to[].linked_person_id` and `parties.to[].linked_person_name` (and the same for `parties.from`) in `GET /v1/mailbox/mailThreads`, `GET /v1/mailbox/mailThreads/{id}` and `PUT /v1/mailbox/mailThreads/{id}`
  - `from[].linked_person_id` and `from[].linked_person_name` (and the same for `to`, `cc`, `bcc`) in `GET /v1/mailbox/mailThreads/{id}/mailMessages`
  - `deal_id` and `lead_id` in the `PUT /v1/mailbox/mailThreads/{id}` request body, where `null` unlinks the deal or lead

## [19.0.1](https://github.com/pipedrive/client-php/compare/19.0.0...19.0.1) (2026-10-09)
### Fixed
- Fixed `nullable: true` handling for `BaseNote.deal` (`BaseNoteDealTitle`, returned by `GET /v1/notes`, `POST /v1/notes`, `GET /v1/notes/{id}`, `PUT /v1/notes/{id}`, and `GET /v1/recents`) and for the `person_id` and `org_id` fields (`DealPersonDataWithId`, `DealOrganizationDataWithId`, returned by `GET /v1/deals/archived` and `GET /v1/products/{id}/deals`)
- Fixed v2 product `prices` item schemas (`POST /api/v2/products`, `PATCH /api/v2/products/{id}`, and other v2 product endpoints) — replaced `ProductPriceBase` by explicit named schemas `ProductPrice` (responses) and `ProductPriceRequest` (add/update product request bodies) and removed `ProductPriceBase`; fields, nullability, and required properties (`price`, `currency`) are unchanged

## [19.0.0](https://github.com/pipedrive/client-php/compare/18.1.2...19.0.0) (2026-10-09)
### Fixed
- Fixed the `sort` query parameter on `GET /v1/leads` — removed the restrictive `enum` since custom fields and sort direction are accepted
- Fixed the shared `ids` query parameter used by v2 collection endpoints — array items are now typed as `integer` instead of `string`

## [18.1.2](https://github.com/pipedrive/client-php/compare/18.1.1...18.1.2) (2026-10-06)
### Fixed
- Fixed the `limit` query parameter on `GET /api/v2/deals/search`, `GET /api/v2/itemSearch`, `GET /api/v2/leads/search`, `GET /api/v2/organizations/search`, `GET /api/v2/persons/search`, `GET /api/v2/products/search`, and `GET /api/v2/projects/search` — the maximum value is now documented as 100 (previously 500 on most of them) and added `minimum: 1` and `maximum: 100`
- Add `minimum` and `maximum` to the shared `limit` query parameter used by the other v2 cursor-paginated endpoints

## [18.1.1](https://github.com/pipedrive/client-php/compare/18.1.0...18.1.1) (2026-10-06)
### Fixed
- Fixed type for `status` parameter on `GET /api/v2/deals/search` endpoint

## [18.1.0](https://github.com/pipedrive/client-php/compare/18.0.0...18.1.0) (2026-10-06)
### Added
- Added `archive_reason` field to the Lead schema, returned by `GET /v1/leads`, `GET /v1/leads/{id}`, and `GET /v1/leads/archived` — captures the reason a lead was archived
- Added `archive_reason` to the request body of `PATCH /v1/leads/{id}` — can only be set while archiving a lead in the same request, or on a lead that's already archived; it's automatically cleared when the lead is unarchived, and archiving without it returns a 400 error if a reason is required for the company

## [18.0.0](https://github.com/pipedrive/client-php/compare/17.8.3...18.0.0) (2026-10-06)
### Fixed
- Fixed several comma-separated query parameters that were still typed as `type: string` — changed to `type: array` with `uniqueItems: true`, `style: form`, `explode: false` (integer items unless noted):
  - `ids` on the v1 delete-many endpoints (`DELETE /v1/dealFields`, `DELETE /v1/organizationFields`, `DELETE /v1/personFields`, `DELETE /v1/filters`, `DELETE /v1/productFields`)
  - `exclude` on `GET /v1/activities` (`ActivityExclude`); `ActivityTypeIdsParameter`
  - `items` on v1 activity/flow endpoints (`Items`, string items)
  - `fields`/`include_fields` on `GET /v1/leads/search` (enumerated string items)
  - `status` on `GET /api/v2/deals` (`DealStatus`, enumerated string items)
  - `ids` on `DELETE /api/v2/deals/{id}/products`
  - `fields`/`status`/`include_fields`/`item_types` parameters on `GET /api/v2/deals/search`, `GET /api/v2/itemSearch`, `GET /api/v2/leads/search`, `GET /api/v2/organizations/search`, `GET /api/v2/persons/search`, `GET /api/v2/products/search`, and `GET /api/v2/projects/search`

## [17.8.3](https://github.com/pipedrive/client-php/compare/17.8.2...17.8.3) (2026-09-23)
### Fixed
- Added missing v2 `field_type` enum values `participants` and `attendees` for activity fields (`ActivityFieldItem`, used by `GET /api/v2/activityFields` and `GET /api/v2/activityFields/{field_code}`) and `orgs` for project fields (`ProjectFieldItem`, used by `GET /api/v2/projectFields` and `GET /api/v2/projectFields/{field_code}`) — deserializing a field with one of these types previously threw `InvalidArgumentException`
- Fixed a crash deserializing the option `id` field on v2 field-item options (`ActivityFieldItemOptions`) — typed as `mixed` instead of the unsupported synthetic `OneOfIntegerString` type that OpenAPI Generator 5.3.0 referenced but never generated a class for

## [17.8.2](https://github.com/pipedrive/client-php/compare/17.8.1...17.8.2) (2026-09-18)
### Fixed
- Fixed the SDK sending an empty `Authorization` header alongside API key auth
- Refresh the OAuth access token before the auth check in generated API methods, instead of only when one was already present

## [17.8.1](https://github.com/pipedrive/client-php/compare/17.8.0...17.8.1) (2026-09-17)
### Fixed
- Fixed the comma-separated `include_fields` query parameter across v2 collection/detail endpoints (`GET /api/v2/activities`, `GET /api/v2/activities/{id}`, `GET /api/v2/activityFields`, `GET /api/v2/activityFields/{field_code}`, `GET /api/v2/deals`, `GET /api/v2/deals/{id}`, `GET /api/v2/dealFields`, `GET /api/v2/dealFields/{field_code}`, `GET /api/v2/organizations`, `GET /api/v2/organizations/{id}`, `GET /api/v2/organizationFields`, `GET /api/v2/organizationFields/{field_code}`, `GET /api/v2/persons`, `GET /api/v2/persons/{id}`, `GET /api/v2/personFields`, `GET /api/v2/personFields/{field_code}`, `GET /api/v2/productFields`, and `GET /api/v2/productFields/{field_code}`) that was typed as `type: string` with an enum of comma-joined value combinations despite accepting comma-separated lists — changed to `type: array` of enumerated strings with `uniqueItems: true`, `style: form`, `explode: false`
- Fixed the comma-separated `custom_fields` query parameter on v2 collection/detail endpoints (`GET /api/v2/deals`, `GET /api/v2/deals/archived`, `GET /api/v2/deals/{id}`, `GET /api/v2/organizations`, `GET /api/v2/organizations/{id}`, `GET /api/v2/persons`, `GET /api/v2/persons/{id}`, and `GET /api/v2/products`) and the `ids` query parameter on v2 collection endpoints (`GET /api/v2/activities`, `GET /api/v2/deals`, `GET /api/v2/deals/archived`, `GET /api/v2/organizations`, `GET /api/v2/persons`, and `GET /api/v2/products`) that were typed as `type: string` despite accepting comma-separated lists — changed to `type: array` of strings (`custom_fields` capped at 15 items, `ids` at 100) with `uniqueItems: true`, `style: form`, `explode: false`

## [17.8.0](https://github.com/pipedrive/client-php/compare/17.7.0...17.8.0) (2026-09-17)
### Fixed
- Fixed `has_pic` field type in v1 deal creator schema (`DealNonStrictModeFields`, used by `GET`/`POST /v1/deals` and related endpoints) — changed from `boolean` to `integer` since the API returns `0`/`1`, not `true`/`false`
- Fixed `code` field type in v2 product search results (`GET /api/v2/products/search`) — changed from `integer` to `string` and made nullable to match actual API responses
- Fixed `value` field type in v2 deal search results (`DealSearchItem`, used by `GET /api/v2/deals/search`) — changed from `integer` to `number` and made nullable to match actual API responses
- Marked `data` nullable in `ListProductFilesResponse` (`GET /v1/products/{id}/files`)
- Marked `update_time` nullable in v2 deal, organization, person, and stage schemas (`DealItem`, `OrganizationItem`, `PersonItem`, `StageItem`)
- Marked `next_cursor` nullable in v2 cursor pagination schema, used across all v2 cursor-paginated list endpoints
- Marked several v2 activity fields nullable (`ActivityItem`): `deal_id`, `lead_id`, `person_id`, `org_id`, `project_id`, `due_time`, `duration`, `marked_as_done_time`, `location`, and all `location` address subfields (`country`, `admin_area_level_1`, `admin_area_level_2`, `locality`, `sublocality`, `route`, `street_number`, `subpremise`, `postal_code`)
- Marked v2 `OrganizationItemAddress` and `PersonItemAddress` objects and all their subfields nullable, and marked `PersonItem.picture_id` nullable
- Marked `person` nullable in v2 lead search results (`LeadSearchItem`) and `address` nullable in v2 organization search results (`OrganizationSearchItem`)

## [17.7.0](https://github.com/pipedrive/client-php/compare/17.6.3...17.7.0) (2026-09-17)
### Fixed
- Removed `person_id` from the v2 activity request body (`POST /api/v2/activities`, `PATCH /api/v2/activities/{id}`) — the API has always rejected it as read-only, and the schema advertised it as writable; use `participants: [{ "person_id": 123, "primary": true }]` instead. `org_id` is unaffected.
- Added `required: [name]` to the v2 person create request body (`POST /api/v2/persons`) — a bare call previously reached the API instead of failing client-side.
- Reworded the `im`, `notes`, `birthday`, and `job_title` field descriptions and the `addPerson`/`updatePerson` operation descriptions (which also cover `postal_address`) to disclose that these fields 403 when contact sync isn't enabled, rather than only describing when they're present on read.

## [17.6.3](https://github.com/pipedrive/client-php/compare/17.6.2...17.6.3) (2026-09-17)

## [17.6.2](https://github.com/pipedrive/client-php/compare/17.6.1...17.6.2) (2026-09-17)
### Changed
- Removed `deprecated: true` from LegacyTeams endpoints (`GET`/`POST /v1/legacyTeams`, `GET`/`PUT /v1/legacyTeams/{id}`, `GET`/`POST`/`DELETE /v1/legacyTeams/{id}/users`, `GET /v1/legacyTeams/user/{id}`) and updated the tag description to remove outdated deprecation notice

## [17.6.1](https://github.com/pipedrive/client-php/compare/17.6.0...17.6.1) (2026-09-17)
### Fixed
- Fixed OAuth scopes on six v2 deal sub-resource write operations (`POST /api/v2/deals/{id}/discounts`, `PATCH`/`DELETE /api/v2/deals/{id}/discounts/{discount_id}`, `POST /api/v2/deals/{id}/installments`, `PATCH`/`DELETE /api/v2/deals/{id}/installments/{installment_id}`) that incorrectly listed `deals:read` alongside `deals:full`, copied from their sibling GET operations - these are now `deals:full` only, matching their read-write nature

## [17.6.0](https://github.com/pipedrive/client-php/compare17.5.2...17.6.0) (2026-09-08)
### Added
- Added `outcome` field to v1 activity schema (`ActivityObjectFragment`) and v2 activity schemas (`ActivityItem`, `ActivityRequestBody`) — documents the Activity Outcome value, enabling partner integrations to read and write Outcomes on Activities via the public API

## [17.5.2](https://github.com/pipedrive/client-php/compare17.5.1...17.5.2) (2026-09-08)

### Changed
- Updated Deals, Notes and Stages endpoints to document nullable fields.

## [17.5.1](https://github.com/pipedrive/client-php/compare17.5.0...17.5.1) (2026-08-13)

### Fixed
- Added missing `nova` value to the `UserAccess.app` enum (`GET /v1/users`) — accounts with Nova enabled were returning `"app": "nova"` in `user_access` entries, causing generated SDKs to throw an error during response deserialization
- Added missing `partnership` and `nova` values to the `PermissionSetsItem.app` enum and the `app` query parameter enum (`GET /permissionSets`) — same class of error for accounts with a permission set for those apps

## [17.5.0](https://github.com/pipedrive/client-php/compare17.4.0...17.5.0) (2026-08-13)

### Added
- Added `website`, `linkedin`, `industry`, `annual_revenue`, and `employee_count` as writable fields to v2 organization request body (`POST /api/v2/organizations`, `PATCH /api/v2/organizations/{id}`)
- Added `postal_address`, `notes`, `im`, `birthday`, and `job_title` as writable fields to v2 person request body (`POST /api/v2/persons`, `PATCH /api/v2/persons/{id}`) — these fields don't exist by default and are only created when contact sync is set up for the company
- Updated `POST /api/v2/persons` and `PATCH /api/v2/persons/{id}` descriptions to clarify that the `im`, `postal_address`, `notes`, `birthday`, and `job_title` fields require contact sync to be set up
### Fixed
- Removed `update_time` from `POST /api/v2/organizations` and `POST /api/v2/persons` request body schemas, and removed `add_time`/`update_time` from `PATCH /api/v2/organizations/{id}` and `PATCH /api/v2/persons/{id}` request body schemas — these are server-generated fields that were never meant to be accepted as input
- Added missing example values for `website`, `linkedin`, `industry`, `annual_revenue`, and `employee_count` to the v2 organization response example

## [17.4.0](https://github.com/pipedrive/client-php/compare17.3.1...17.4.0) (2026-08-13)

### Added
- Added `include_body` query parameter to `GET /v1/deals/{id}/mailMessages`, `GET /v1/persons/{id}/mailMessages`, and `GET /v1/organizations/{id}/mailMessages` — pass `1` to include the mail message body content in the response
- Added `body` field to `MailMessageData` schema to expose the mail message body content when `include_body=1` is used

## [17.3.1](https://github.com/pipedrive/client-php/compare17.3.0...17.3.1) (2026-08-13)

### Fixed
- Fixed `option_id` field type in v2 field schemas (`ActivityField`, `DealField`, `OrganizationField`, `PersonField`, `ProductField`, `ProjectField`) — changed from `integer` to `integer | string` to reflect that built-in fields use string IDs
- Removed `description` from the required fields list in `DealField` and `DealFieldItem` schemas, aligning with the rest of the v2 field schemas

## [17.3.0](https://github.com/pipedrive/client-php/compare17.2.1...17.3.0) (2026-04-06)

### Changed
- Bumped minimum PHP version requirement from 8.0 to 8.1

## [17.2.1](https://github.com/pipedrive/client-php/compare17.2.0...17.2.1) (2026-04-06)

### Fixed
- Fixed double-nested response schema in `GET /api/v2/products` — `data` array items were incorrectly typed as a full response wrapper object instead of the product schema
- Added missing fields to v2 product response schema: `add_time`, `update_time`, `description`, and `category` (nullable)
- Added typed properties to `prices` array items in v2 product schema: `product_id`, `price`, `currency`, `cost`, `direct_cost` (nullable), `notes`
- Fixed `BaseProduct.id`, `ProductVariation.id`, and product image `product_id` typed as `number` instead of `integer`
- Documented the `updated_since` query parameter for `GET /api/v2/products` which was supported by the API but absent from the spec
- Fixed `quantity` field type from `integer` to `number` in deal product response schema (`GET /api/v2/deals/{id}/products`) — the API supports decimal values such as `5.5`

## [17.2.0](https://github.com/pipedrive/client-php/compare17.1.0...17.2.0) (2026-04-06)

### Added
- Added `health_status` field to v1 project response schema (`GET /v1/projects`, `GET /v1/projects/{id}`)
- Added `health_status` as a writable field to v2 project request body (`POST /api/v2/projects`, `PATCH /api/v2/projects/{id}`)
### Fixed
- Fixed `health_status` field type from `string` to `integer` in v2 project response schema (`GET /api/v2/projects`, `GET /api/v2/projects/{id}`)

## [17.1.0](https://github.com/pipedrive/client-php/compare17.0.0...17.1.0) (2026-04-06)

### Added
- Added `project_id` parameter to `POST /v1/files` endpoint
- Added `project_id` & `project_name` properties to responses in `/v1/files/*` endpoints

## [17.0.0](https://github.com/pipedrive/client-php/compare16.0.0...17.0.0) (2026-03-06)

### Added
- Added `website`, `linkedin`, `industry`, `annual_revenue`, and `employee_count` fields to v2 organization response schema (`GET /api/v2/organizations`, `GET /api/v2/organizations/{id}`) — all nullable, not included by default
- Added `deal_id`, `person_id`, and `org_id` as optional query filter parameters to `GET /api/v2/projects`
### Changed
- Dropped PHP 7.4 support — minimum required PHP version is now 8.0
### Fixed
- Fixed `deal_ids` query parameter serialization in `GET /api/v2/deals/products` — the array is now correctly encoded as a comma-separated string (e.g. `deal_ids=1,2,3`) to match the expected backend format
- Fixed `BillingStartDate` format from non-standard `'YYYY-MM-DD'` to correct OAS3 `date` format in both v1 and v2 deal product schemas

## [16.0.0](https://github.com/pipedrive/client-php/compare/15.7.0...16.0.0) (2026-05-05)
### Added
- Added projects v2 API
- Added project boards v2 API
- Added project phases v2 API
- Added project tasks v2 API
- Added project search v2 API
- Added project templates v2 API
- Added project fields v2 API
- Added `include_option_labels` parameter for v2 GET deal, person and organization endpoints
- Added `include_labels` parameter to v2 GET deal, person, and organization endpoints
- Added `assignee_ids` field to Tasks endpoints:
  - `GET /v1/tasks`
  - `GET /v1/tasks/{id}`
  - `POST /v1/tasks`
  - `PUT /v1/tasks/{id}`
- Added `task_id` field support to Notes endpoints:
  - `GET /v1/notes` — new `task_id` and `pinned_to_task_flag` query parameters
  - `POST /v1/notes` — new optional `task_id` field in request body
  - `PUT /v1/notes/{id}` — new optional `task_id` field in request body
  - Response schema includes new `task_id`, `task` (with `title`), and `pinned_to_task_flag` fields
### Removed
- Removed deprecated v1 endpoints that have v2 equivalents. See the [deprecation announcement](https://developers.pipedrive.com/changelog/post/deprecation-of-selected-api-v1-endpoints) for details. Please migrate to the corresponding v2 endpoints listed below:
  - `GET /v1/activities` → `GET /api/v2/activities`
  - `GET /v1/activities/collection` → `GET /api/v2/activities`
  - `GET /v1/activities/{id}` → `GET /api/v2/activities/{id}`
  - `POST /v1/activities` → `POST /api/v2/activities`
  - `PUT /v1/activities/{id}` → `PATCH /api/v2/activities/{id}`
  - `DELETE /v1/activities/{id}` → `DELETE /api/v2/activities/{id}`
  - `GET /v1/deals` → `GET /api/v2/deals`
  - `GET /v1/deals/collection` → `GET /api/v2/deals`
  - `GET /v1/deals/{id}` → `GET /api/v2/deals/{id}`
  - `GET /v1/deals/search` → `GET /api/v2/deals/search`
  - `POST /v1/deals` → `POST /api/v2/deals`
  - `PUT /v1/deals/{id}` → `PATCH /api/v2/deals/{id}`
  - `DELETE /v1/deals/{id}` → `DELETE /api/v2/deals/{id}`
  - `GET /v1/deals/{id}/activities` → `GET /api/v2/activities?deal_id={id}`
  - `GET /v1/deals/{id}/persons` → `GET /api/v2/persons?deal_id={id}`
  - `GET /v1/deals/{id}/products` → `GET /api/v2/deals/{id}/products`
  - `POST /v1/deals/{id}/products` → `POST /api/v2/deals/{id}/products`
  - `PUT /v1/deals/{id}/products/{product_attachment_id}` → `PATCH /api/v2/deals/{id}/products/{product_attachment_id}`
  - `DELETE /v1/deals/{id}/products/{product_attachment_id}` → `DELETE /api/v2/deals/{id}/products/{product_attachment_id}`
  - `GET /v1/itemSearch` → `GET /api/v2/itemSearch`
  - `GET /v1/itemSearch/field` → `GET /api/v2/itemSearch/field`
  - `GET /v1/organizations` → `GET /api/v2/organizations`
  - `GET /v1/organizations/collection` → `GET /api/v2/organizations`
  - `GET /v1/organizations/{id}` → `GET /api/v2/organizations/{id}`
  - `GET /v1/organizations/search` → `GET /api/v2/organizations/search`
  - `POST /v1/organizations` → `POST /api/v2/organizations`
  - `PUT /v1/organizations/{id}` → `PATCH /api/v2/organizations/{id}`
  - `DELETE /v1/organizations/{id}` → `DELETE /api/v2/organizations/{id}`
  - `GET /v1/organizations/{id}/deals` → `GET /api/v2/deals?org_id={id}`
  - `GET /v1/organizations/{id}/activities` → `GET /api/v2/activities?org_id={id}`
  - `GET /v1/organizations/{id}/persons` → `GET /api/v2/persons?org_id={id}`
  - `GET /v1/persons` → `GET /api/v2/persons`
  - `GET /v1/persons/collection` → `GET /api/v2/persons`
  - `GET /v1/persons/{id}` → `GET /api/v2/persons/{id}`
  - `GET /v1/persons/search` → `GET /api/v2/persons/search`
  - `POST /v1/persons` → `POST /api/v2/persons`
  - `PUT /v1/persons/{id}` → `PATCH /api/v2/persons/{id}`
  - `DELETE /v1/persons/{id}` → `DELETE /api/v2/persons/{id}`
  - `GET /v1/persons/{id}/deals` → `GET /api/v2/deals?person_id={id}`
  - `GET /v1/persons/{id}/activities` → `GET /api/v2/activities?person_id={id}`
  - `GET /v1/pipelines` → `GET /api/v2/pipelines`
  - `GET /v1/pipelines/{id}` → `GET /api/v2/pipelines/{id}`
  - `POST /v1/pipelines` → `POST /api/v2/pipelines`
  - `PUT /v1/pipelines/{id}` → `PATCH /api/v2/pipelines/{id}`
  - `DELETE /v1/pipelines/{id}` → `DELETE /api/v2/pipelines/{id}`
  - `GET /v1/products` → `GET /api/v2/products`
  - `GET /v1/products/{id}` → `GET /api/v2/products/{id}`
  - `GET /v1/products/search` → `GET /api/v2/products/search`
  - `POST /v1/products` → `POST /api/v2/products`
  - `PUT /v1/products/{id}` → `PATCH /api/v2/products/{id}`
  - `DELETE /v1/products/{id}` → `DELETE /api/v2/products/{id}`
  - `GET /v1/stages` → `GET /api/v2/stages`
  - `GET /v1/stages/{id}` → `GET /api/v2/stages/{id}`
  - `POST /v1/stages` → `POST /api/v2/stages`
  - `PUT /v1/stages/{id}` → `PATCH /api/v2/stages/{id}`
  - `DELETE /v1/stages/{id}` → `DELETE /api/v2/stages/{id}`
### Fixed
- Made `picture_id`, `org_id`, `label`, `last_name`, `cc_email`, `last_incoming_mail_time`, and `last_outgoing_mail_time` nullable in person and organization schemas to match real API behavior

## [15.7.0](https://github.com/pipedrive/client-php/compare/15.6.0...15.7.0) (2026-05-05)
### Changed
- Changed `board_id` and `phase_id` to be optional in `POST /api/v1/projects`

## [15.6.0](https://github.com/pipedrive/client-php/compare/15.5.0...15.6.0) (2026-05-05)
### Added
- Added `source_deal_id` field to Lead schema to track the deal ID when a lead is converted from a deal
- Added `source_lead_id` field to v2 Deal schema to track the lead ID when a lead is converted from a lead

## [15.5.0](https://github.com/pipedrive/client-php/compare/15.4.0...15.5.0) (2026-04-16)

### Added
- Added `include_field_code` query parameter to Filters endpoints:
  - `GET /v1/filters/{id}`
  - `PUT /v1/filters/{id}`
  - `POST /v1/filters`
  - When set to `true`, each condition in the response includes a `field_code` field identifying the field by its code name. The value is `null` if the field code cannot be resolved.

## [15.4.0](https://github.com/pipedrive/client-php/compare/15.3.0...15.4.0) (2026-02-16)

### Fixed
- Fixed `GET /v1/deals/{id}/participants` and `POST /v1/deals/{id}/participants` response schemas to accurately represent the API response structure. Added `DealParticipantItem` schema with proper nesting of `email` and `phone` fields within `person_id` object, replacing incorrect `PersonItem` reference.

## [15.3.0](https://github.com/pipedrive/client-php/compare/15.2.0...15.3.0) (2026-02-06)

### Added
- Added `custom_fields` property to the Person entity request schema in v2 endpoints that will fix types in endpoints:
    - `POST /api/v2/persons`
    - `PATCH /api/v2/persons/{id}`
- Added `custom_fields` property to the Product entity request schema in v2 endpoints that will fix types in endpoints:
    - `POST /api/v2/products`
    - `PATCH /api/v2/products/{id}`

## [15.2.0](https://github.com/pipedrive/client-php/compare/15.1.1...15.2.0) (2026-02-06)

### Fixed
- Fixed incorrect type definitions for `label` fields in v2 Persons API request schema (`PersonRequestBody`). The `label` field for both `phones` and `emails` arrays was incorrectly typed as `boolean` instead of `string`, causing SDK type generation issues. Labels now correctly accept string values like 'work', 'home', 'mobile', and 'other'.

### Changed
- Removed beta labels from v2 lead/deal conversion endpoints:
    - `GET /api/v2/leads/{id}/convert/status/{conversion_id}`
    - `POST /api/v2/leads/{id}/convert`
    - `GET /api/v2/deals/{id}/convert/status/{conversion_id}`
    - `POST /api/v2/deals/{id}/convert`
- Removed beta labels from v2 deal installments endpoints:
    - `GET /api/v2/deals/installments`
    - `POST /api/v2/deals/{id}/installments`
    - `PATCH /api/v2/deals/{id}/installments/{installment_id}`
    - `DELETE /api/v2/deals/{id}/installments/{installment_id}`
- Removed beta labels from v2 product images endpoints:
    - `GET /api/v2/products/{id}/images`
    - `POST /api/v2/products/{id}/images`
    - `PUT /api/v2/products/{id}/images`
    - `DELETE /api/v2/products/{id}/images`

## [15.1.1](https://github.com/pipedrive/client-php/compare/15.1.0...15.1.1) (2026-02-06)

### Added
- Documented three new OAuth2 scopes for field management in v1 README:
  - `deal-fields:full` - Allows applications to create, read, update and delete deal fields
  - `product-fields:full` - Allows applications to create, read, update and delete product fields
  - `contact-fields:full` - Allows applications to create, read, update and delete person and organization fields

## [15.1.0](https://github.com/pipedrive/client-php/compare/15.0.0...15.1.0) (2026-01-27)

### Added
- Added `updated_since` query parameter to `GET /v1/leads` endpoint to filter leads by their `update_time`
- Added `updated_since` query parameter to `GET /v1/notes` endpoint to filter notes by their `update_time`

## [15.0.0](https://github.com/pipedrive/client-php/compare/14.9.0...15.0.0) (2026-01-27)

### Removed
- Removed deprecated bulk delete endpoints:
  - `DELETE /v1/activities`
  - `DELETE /v1/activityTypes`
  - `DELETE /v1/deals`
  - `DELETE /v1/organizations`
  - `DELETE /v1/persons`
  - `DELETE /v1/stages`
Please use the single delete endpoints instead, for example `DELETE /api/v2/activities/{id}`.

## [14.9.0](https://github.com/pipedrive/client-php/compare/14.8.0...14.9.0) (2026-01-27)

### Added
- Added three new visibility flags to `ui_visibility` in organization fields v2 endpoints: `org_detail_visible_flag`, `person_detail_visible_flag`, and `deal_detail_visible_flag`

## [14.8.0](https://github.com/pipedrive/client-php/compare/14.7.1...14.8.0) (2026-01-27)

### Added
- Added `smart_bcc_email` to optional `include_fields` in Persons and Organizations API v2

## [14.7.1](https://github.com/pipedrive/client-php/compare/14.7.0...14.7.1) (2026-01-27)

### Added
- Added `subpremise` field to address structures in API v2 (`ActivityItemLocation`, `OrganizationItemAddress`, `PersonItemPostalAddress`) to support apartment/suite numbers

## [14.7.0](https://github.com/pipedrive/client-php/compare/14.6.1...14.7.0) (2026-01-27)

### Added
- Added `GET /api/v2/persons/{id}/picture` endpoint to retrieve picture information for a specific person, including ID, file size, and URLs for both 128x128 (thumbnail) and 512x512 (full-size) versions of the person's profile picture

## [14.6.1](https://github.com/pipedrive/client-php/compare/14.6.0...14.6.1) (2026-01-27)

### Fixed
- Removed `is_selected` from `/api/v2/pipelines` response, the field was never returned

## [14.6.0](https://github.com/pipedrive/client-php/compare/14.5.0...14.6.0) (2025-12-05)

### Added
- Added three new OAuth2 scopes for field management:
  - `deal-fields:full` - Allows applications to create, read, update and delete deal fields
  - `product-fields:full` - Allows applications to create, read, update and delete product fields
  - `contact-fields:full` - Allows applications to create, read, update and delete person and organization fields

## [14.5.0](https://github.com/pipedrive/client-php/compare/14.4.0...14.5.0) (2025-12-02)

### Added
- Documented the following new v2 endpoints:
  - `GET /api/v2/activityFields`
  - `GET /api/v2/dealFields`
  - `GET /api/v2/organizationFields`
  - `GET /api/v2/personFields`
  - `GET /api/v2/productFields`
  - `GET /api/v2/activityFields/{field_code}`
  - `GET /api/v2/dealFields/{field_code}`
  - `GET /api/v2/organizationFields/{field_code}`
  - `GET /api/v2/personFields/{field_code}`
  - `GET /api/v2/productFields/{field_code}`
  - `POST /api/v2/dealFields`
  - `POST /api/v2/organizationFields`
  - `POST /api/v2/personFields`
  - `POST /api/v2/productFields`
  - `DELETE /api/v2/dealFields/{field_code}`
  - `DELETE /api/v2/organizationFields/{field_code}`
  - `DELETE /api/v2/personFields/{field_code}`
  - `DELETE /api/v2/productFields/{field_code}`
  - `POST /api/v2/dealFields/{field_code}/options`
  - `POST /api/v2/organizationFields/{field_code}/options`
  - `POST /api/v2/personFields/{field_code}/options`
  - `POST /api/v2/productFields/{field_code}/options`
  - `PATCH /api/v2/dealFields/{field_code}/options`
  - `PATCH /api/v2/organizationFields/{field_code}/options`
  - `PATCH /api/v2/personFields/{field_code}/options`
  - `PATCH /api/v2/productFields/{field_code}/options`
  - `DELETE /api/v2/dealFields/{field_code}/options`
  - `DELETE /api/v2/organizationFields/{field_code}/options`
  - `DELETE /api/v2/personFields/{field_code}/options`
  - `DELETE /api/v2/productFields/{field_code}/options`

## [14.4.0](https://github.com/pipedrive/client-php/compare/14.3.3...14.4.0) (2025-11-25)

### Fixed
- API v2 configuration for the host base path: `/api/v2` instead of `/v2`. With this, API v1 configuration also changed from `/v1` to `/api/v1`, but this does not break backward compatibility as both `/api/v1` and `/v1` paths are supported for API v1.

### Added

- Added `POST /products/{id}/duplicate` endpoint for duplicating an existing product
- Added `deal_id` query parameter to the GET `/v2/persons` endpoint
- Added `GET /v1/leadFields` endpoint for fetching all lead fields

## [14.3.3](https://github.com/pipedrive/client-php/compare/14.3.2...14.3.3) (2025-11-18)

### Fixed
- Prepared `nullable: true` to fields that can return null values in schemas for Field and Roles schemas

## [14.3.2](https://github.com/pipedrive/client-php/compare/14.3.1...14.3.2) (2025-11-18)

### Fixed
- Fixed return type for `filesApi.downloadFile` function

## [14.3.1](https://github.com/pipedrive/client-php/compare/14.3.0...14.3.1) (2025-11-18)

### Fixed
- Corrected `FieldResponse` schema to use `GetField` instead of `Field` to ensure GET responses accurately reflect all field types returned by the API

## [14.3.0](https://github.com/pipedrive/client-php/compare/14.2.1...14.3.0) (2025-10-06)

### Added
- Added `is_archived` field in search response schemas for deals and leads

## [14.2.1](https://github.com/pipedrive/client-php/compare/14.2.0...14.2.1) (2025-10-03)

### Fixed
- Fixed PHP SDK v2 Configuration to use correct `/v2` API endpoints after OAuth token refresh instead of defaulting to `/v1`

## [14.2.0](https://github.com/pipedrive/client-php/compare/14.1.0...14.2.0) (2025-10-03)

## [14.1.0](https://github.com/pipedrive/client-php/compare/14.0.0...14.1.0) (2025-10-03)

### Added
-   Added `POST /deals/{id}/products/bulk` endpoint for creating multiple deal products at once (max 100 per request)
-   Added `DELETE /deals/{id}/products` endpoint for deleting multiple deal products at once (max 100 per request)

## [14.0.0](https://github.com/pipedrive/client-php/compare/13.2.5...14.0.0) (2025-10-03)

### Changed
- Removed deprecated `person_name`, `organization_name`, and `email` lead fields from itemSearch endpoints

## [13.2.5](https://github.com/pipedrive/client-php/compare/13.2.3...13.2.5) (2025-10-03)

### Fixed
- Fixed incorrect description for max `limit` parameter in itemSearch v2 endpoint

## [13.2.3](https://github.com/pipedrive/client-php/compare/13.2.2...13.2.3) (2025-10-03)

## [13.2.2](https://github.com/pipedrive/client-php/compare/13.2.1...13.2.2) (2025-09-08)

### Fixed
- Fixed incorrect `custom_fields` schema implementations by using the proper shared definition from `custom-fields.yaml`

## [13.2.1](https://github.com/pipedrive/client-php/compare/13.2.0...13.2.1) (2025-09-08)

### Added
- Documented the `custom_fields` in /v2 api for create organization and update deal

## [13.2.0](https://github.com/pipedrive/client-php/compare/13.1.0...13.2.0) (2025-09-08)

### Added
- Documented the `name` property in the Webhooks API for the following endpoints:
  - `GET /v1/webhooks`
  - `POST /v1/webhooks`

## [13.1.0](https://github.com/pipedrive/client-php/compare/13.0.0...13.1.0) (2025-09-08)

### Added
- Add documentation for product images functionality:
  - `GET` `/api/v2/products/{id}/images` endpoint
  - `POST` `/api/v2/products/{id}/images` endpoint
  - `PUT` `/api/v2/products/{id}/images` endpoint
  - `DELETE` `/api/v2/products/{id}/images` endpoint

## [13.0.0](https://github.com/pipedrive/client-php/compare/12.0.2...13.0.0) (2025-09-08)

### Removed
- Removed all endpoints of the Subscriptions feature
  - GET /v1/subscriptions/{id} 
  - GET /v1/subscriptions/find/{dealId}
  - GET /v1/subscriptions/{id}/payments
  - POST /v1/subscriptions/recurring
  - POST /v1/subscriptions/installment
  - PUT /v1/subscriptions/recurring/{id}
  - PUT /v1/subscriptions/installment/{id}
  - PUT /v1/subscriptions/recurring/{id}/cancel
  - DELETE /v1/subscriptions/{id}

## [12.0.2](https://github.com/pipedrive/client-php/compare/12.0.1...12.0.2) (2025-07-07)

### Added
- Added `custom_fields` type to `deal`, `person`, `organization`, `product` schemas

## [12.0.1](https://github.com/pipedrive/client-php/compare/12.0.0...12.0.1) (2025-06-25)

### Fixed
- Removed not supported `add_time`, `update_time` and `stage_change_time` from `PATCH /v2/deals/:id` request body

## [12.0.0](https://github.com/pipedrive/client-php/compare/11.1.1...12.0.0) (2025-06-17)

### Removed
- Removed `deals_summary` from `GET /v1/stages/:id` and `GET /v1/pipelines/:id`
- Removed `totals_convert_currency` query parameter from `GET /v1/pipelines/:id`
- Removed `everyone` query parameter from `GET /v1/stages/:id`

## [11.1.1](https://github.com/pipedrive/client-php/compare/11.1.0...11.1.1) (2025-06-09)

### Added
- Documented `address` property in the Organization v2 API for add and update endpoints:
  - `POST /v2/organizations`
  - `PATCH /v2/organizations/{id}`

## [11.1.0](https://github.com/pipedrive/client-php/compare/11.0.0...11.1.1) (2025-05-26)
### Fixed
- Fixed the OAuth scopes of Deal to Lead conversion and Lead to Deal conversion endpoints
### Added
- Added `smart_bcc_email` to optional `include_fields` in Deals API v2
- Added `is_archived` to request bodies of POST `deals` endpoints and PUT/PATCH `/deals/:id` endpoints
- Added `archive_time` to request bodies of POST `deals` endpoints

## [11.0.0](https://github.com/pipedrive/client-php/compare/10.0.0...11.0.0) (2025-05-09)

### Changed
- **BREAKING CHANGE.** The API token is sent in the `x-api-token` header instead of `api_token` query parameter.
The API key configuration must be updated as follows:
```php
// previous versions
$config = (new Pipedrive\versions\v1\Configuration())->setApiKey('api_token', 'YOUR_API_KEY');
// starting from this version
$config = (new Pipedrive\versions\v1\Configuration())->setApiKey('x-api-token', 'YOUR_API_KEY');
```

## [10.0.0](https://github.com/pipedrive/client-php/compare/9.0.0...10.0.0) (2025-05-06)

### Fixed
- Fixed the OAuth scope of "Add a follower to a product" endpoint in API v2
### Added
- Added `creator_user_id` to responses of Activities v2 endpoints
- Added `marketing_status` documentation to Persons v2 endpoints
- Added archived deals/leads endpoints:
  - `GET /v1/deals/archived`
  - `GET /v2/deals/archived`
  - `GET /v1/deals/timeline/archived`
  - `GET /v1/deals/summary/archived`
  - `GET /v1/leads/archived`
- Added `is_archived` and `archive_time` properties to deals endpoints response
- Added option to use `sort_by=due_date` sorting for `GET /api/v2/activities`
- Added option to use `done=true/false` quick filter for `GET /api/v2/activities`
- Added `project_id` and `pinned_to_project_flag` query parameter to the GET `/notes` endpoint
- Added `project_id` and `pinned_to_project_flag` request bodies to the POST/PUT `/notes` endpoint
- Added `project_id` and `pinned_to_project_flag` to success responses of GET/POST/PUT
### Changed
- Deprecated `GET /v1/activities` in favor of `GET /api/v2/activities`
- Deprecated `GET /v1/activities/collection` in favor of `GET /api/v2/activities`
- Deprecated `GET /v1/activities/{id}` in favor of `GET /api/v2/activities/{id}`
- Deprecated `POST /v1/activities` in favor of `POST /api/v2/activities`
- Deprecated `PUT /v1/activities/{id}` in favor of `PATCH /api/v2/activities/{id}`
- Deprecated `DELETE /v1/activities/{id}` in favor of `DELETE /api/v2/activities/{id}`
- Deprecated `DELETE /v1/activities` in favor of `DELETE /api/v2/activities/{id}`
- Deprecated `GET /v1/deals` in favor of `GET /api/v2/deals`
- Deprecated `GET /v1/deals/collection` in favor of `GET /api/v2/deals`
- Deprecated `GET /v1/deals/{id}` in favor of `GET /api/v2/deals/{id}`
- Deprecated `GET /v1/deals/search` in favor of `GET /api/v2/deals/search`
- Deprecated `POST /v1/deals` in favor of `POST /api/v2/deals`
- Deprecated `PUT /v1/deals/{id}` in favor of `PATCH /api/v2/deals`
- Deprecated `DELETE /v1/deals/{id}` in favor of `DELETE /api/v2/deals/{id}`
- Deprecated `DELETE /v1/deals` in favor of `DELETE /api/v2/deals/{id}`
- Deprecated `GET /v1/deals/{id}/activities` in favor of `GET /api/v2/activities?deal_id={id}`
- Deprecated `GET /v1/deals/{id}/persons` in favor of `GET /api/v2/persons?deal_id={id}`
- Deprecated `GET /v1/persons` in favor of `GET /api/v2/persons`
- Deprecated `GET /v1/persons/collection` in favor of `GET /api/v2/persons`
- Deprecated `GET /v1/persons/{id}` in favor of `GET /api/v2/persons/{id}`
- Deprecated `GET /v1/persons/search` in favor of `GET /api/v2/persons/search`
- Deprecated `POST /v1/persons` in favor of `POST /api/v2/persons`
- Deprecated `PUT /v1/persons/{id}` in favor of `PATCH /api/v2/persons/{id}`
- Deprecated `DELETE /v1/persons/{id}` in favor of `DELETE /api/v2/persons/{id}`
- Deprecated `DELETE /v1/persons` in favor of `DELETE /api/v2/persons/{id}`
- Deprecated `GET /v1/persons/{id}/deals` in favor of `GET /api/v2/deals?person_id={id}`
- Deprecated `GET /v1/persons/{id}/activities` in favor of `GET /api/v2/activities?person_id={id}`
- Deprecated `GET /v1/organizations` in favor of `GET /api/v2/organizations`
- Deprecated `GET /v1/organizations/collection` in favor of `GET /api/v2/organizations`
- Deprecated `GET /v1/organizations/{id}` in favor of `GET /api/v2/organizations/{id}`
- Deprecated `GET /v1/organizations/search` in favor of `GET /api/v2/organizations/search`
- Deprecated `POST /v1/organizations` in favor of `POST /api/v2/organizations`
- Deprecated `PUT /v1/organizations/{id}` in favor of `PATCH /api/v2/organizations/{id}`
- Deprecated `DELETE /v1/organizations/{id}` in favor of `DELETE /api/v2/organizations/{id}`
- Deprecated `DELETE /v1/organizations` in favor of `DELETE /api/v2/organizations/{id}`
- Deprecated `GET /v1/organizations/{id}/deals` in favor of `GET /api/v2/deals?org_id={id}`
- Deprecated `GET /v1/organizations/{id}/activities` in favor of `GET /api/v2/activities?org_id={id}`
- Deprecated `GET /v1/organizations/{id}/persons` in favor of `GET /api/v2/persons?org_id={id}`
- Deprecated `GET /v1/products` in favor of `GET /api/v2/products`
- Deprecated `GET /v1/products/{id}` in favor of `GET /api/v2/products/{id}`
- Deprecated `GET /v1/products/search` in favor of `GET /api/v2/products/search`
- Deprecated `POST /v1/products` in favor of `POST /api/v2/products`
- Deprecated `PUT /v1/products/{id}` in favor of `PATCH /api/v2/products/{id}`
- Deprecated `DELETE /v1/products/{id}` in favor of `DELETE /api/v2/products/{id}`
- Deprecated `GET /v1/pipelines` in favor of `GET /api/v2/pipelines`
- Deprecated `GET /v1/pipelines/{id}` in favor of `GET /api/v2/pipelines/{id}`
- Deprecated `POST /v1/pipelines` in favor of `POST /api/v2/pipelines`
- Deprecated `PUT /v1/pipelines/{id}` in favor of `PATCH /api/v2/pipelines/{id}`
- Deprecated `DELETE /v1/pipelines/{id}` in favor of `DELETE /api/v2/pipelines/{id}`
- Deprecated `GET /v1/stages` in favor of `GET /api/v2/stages`
- Deprecated `GET /v1/stages/{id}` in favor of `GET /api/v2/stages/{id}`
- Deprecated `POST /v1/stages` in favor of `POST /api/v2/stages`
- Deprecated `PUT /v1/stages/{id}` in favor of `PATCH /api/v2/stages/{id}`
- Deprecated `DELETE /v1/stages/{id}` in favor of `DELETE /api/v2/stages/{id}`
- Deprecated `DELETE /v1/stages` in favor of `DELETE /api/v2/stages/{id}`
- Deprecated `GET /v1/itemSearch` in favor of `GET /api/v2/itemSearch`
- Deprecated `GET /v1/itemSearch/field` in favor of `GET /api/v2/itemSearch/field`
- Updated non archived deals/leads endpoint description to specify that following endpoints do not return archived items:
  - `GET /v1/deals`
  - `GET /v2/deals`
  - `GET /v1/deals/timeline`
  - `GET /v1/deals/summary`
  - `GET /v1/leads`
- Removed deprecated `archived_status` query parameter from leads endpoints

[9.0.0](https://github.com/pipedrive/client-php/compare/8.1.5...9.0.0) (2025-03-31)

### Changed
- Updated `item_price` field data type in products from integer -> number for products and deal products

### Fixed
- Added missing `partnership` value for user access apps list

### Added
- Notice informing the users of the upcoming Subscriptions API deprecation:
  - `GET /v1/subscriptions/{id}`
  - `GET /v1/subscriptions/find/{dealId}`
  - `GET /v1/subscriptions/{id}/payments`
  - `POST /v1/subscriptions/recurring`
  - `POST /v1/subscriptions/installment`
  - `PUT /v1/subscriptions/recurring/{id}`
  - `PUT /v1/subscriptions/installment/{id}`
  - `PUT /v1/subscriptions/recurring/{id}/cancel`
  - `DELETE /v1/subscriptions/{id}`

### Changed
- Updated Webhooks endpoints to v2, including available event_action and event_object properties

### Added
- Added `GET /v2/deals/installments` endpoint to fetch all installments added to a list of deals with cursor pagination
- Added `POST /v2/deals/{id}/installments` endpoint to add an installment to a deal
- Added `PATCH /v2/deals/{id}/installments/{installment_id}` endpoint to edit an installment
- Added `DELETE /v2/deals/{id}/installments/{installment_id}` endpoint to delete an installment

[8.1.5](https://github.com/pipedrive/client-php/compare/8.1.4...8.1.5) (2025-03-17)

### Added
- Added deal_id, person_id, org_id and lead_id quick filters for GET /api/v2/activities endpoint.
- Added AdditionalData to the v2 schemas:
  - deal
  - stage
  - pipeline
  - activity

## [8.1.4](https://github.com/pipedrive/client-php/compare/8.1.3...8.1.4) (2025-03-11)

### Added
-  Added AdditionalData object schema to GetOrganizations and GetPersons data

## [8.1.3](https://github.com/pipedrive/client-php/compare/8.1.2...8.1.3) (2025-03-05)

### Fixed
-  Fixed AdditionalData object schema

## [8.1.2](https://github.com/pipedrive/client-php/compare/8.0.1...8.1.2) (2025-02-10)

### Fixed
- Updated supported enum values for webhook types in the `GET /webhooks` endpoint

## [8.1.0](https://github.com/pipedrive/client-php/compare/8.0.0...8.1.0) (2025-02-06)

### Added

- Added "pipeline_id" query parameter to GET /api/v1/deals/summary endpoint

### Changed

- Updated list of lead label colors to include 'brown', 'dark-gray', 'orange', 'pink'

## [8.0.0](https://github.com/pipedrive/client-php/compare/7.1.0...8.0.0) (2025-01-30)

### Added

- Added compatibility for both API v1 and v2 endpoints. See migration guide for more details
- Add documentation for installments functionality:
  - `POST` `/v1/deals/{id}/products` endpoint
  - `PUT` `/v1/deals/{id}/products/{product_attachment_id}` endpoint
  - `DELETE` `/v1/deals/{id}/products/{product_attachment_id}` endpoint
  - `POST` `/v2/deals/{id}/products` endpoint
  - `PATCH` `/v2/deals/{id}/products/{product_attachment_id}` endpoint
  - `DELETE` `/v2/deals/{id}/products/{product_attachment_id}` endpoint
- Added the field "notes" to product prices in the body and response for v1 and v2
- Added the field "overhead_cost" to the product variation prices in the response for v1
- Added the field "direct_cost" to the product variation prices in the response and body for v2
- Add "custom_fields" query paremeter to GET /api/v2/products

### Changed

- Reduce maximum `limit` query param to 100 for the following endpoints
  - GET v1/files
  - GET v1/deals/{id}/files
  - GET v1/organizations/{id}/files
  - GET v1/persons/{id}/files
  - GET /v1/products/{id}/files

## [7.1.0](https://github.com/pipedrive/client-php/compare/7.0.0...7.1.0) (2024-09-12)

### Added
- Added `notes` field to Prices in:
  - `GET` and `POST` `/v2/products/{productId}/variations` endpoints
  - `PATCH` `/api/v2/products/{productId}/variations/{productVariationId}` endpoint
- Notice informing the users of the upcoming Activity Invites feature deprecation:
  - `POST` and `PUT` `/v1/activities` endpoints

### Fixed
- Fixed response schemas for GET `/v1/<entity>Fields` requests
- Added missing "description" parameter to "Add a product" and "Update a product" endpoints
- Added the missing "label_ids" field to the contacts endpoints.
- Added "filter_id" to GET /api/v2/deals documentation
- Updated default values for "billing_frequency_cycles", "billing_start_date" fields

## [7.0.0](https://github.com/pipedrive/client-php/compare/6.10.1...7.0.0) (2024-09-11)


### BREAKING CHANGE
- Removed request and response fields `duration` and `duration_unit` for all endpoints of deals and products using them

## [6.10.1](https://github.com/pipedrive/client-php/compare/6.10.0...6.10.1) (2024-06-07)

### Removed
- Cleanup unused company settings

## [6.10.0](https://github.com/pipedrive/client-php/compare/6.9.0...6.10.0) (2024-06-07)

### Added
Added `acv`, `mrr`, `arr`, `acv_currency`, `mrr_currency`, and `arr_currency` to the BaseDeal entity and the following endpoints' response:
- `GET`, `POST` `/v1/deals`
- `GET`, `PUT` `/v1/deals/{id}`
- `GET` `/v1/deals/timeline`
- `PUT` `/v1/deals/{id}/merge`
- `POST` `/v1/deals/{id}/duplicate`

## [6.9.0](https://github.com/pipedrive/client-php/compare/6.8.1...6.9.0) (2024-05-30)

### Fixed
- Fixed documentation: property `value` of Lead is nullable.

## [6.8.1](https://github.com/pipedrive/client-php/compare/6.8.0...6.8.1) (2024-05-29)

### Removed
- Removed mention of address autocompletion by Google in Add Activities endpoint and other entities(organization, person, deal) fields.

## [6.8.0](https://github.com/pipedrive/client-php/compare/6.7.0...6.8.0) (2024-05-22)

### Added
- Added `origin`, `origin_id`, `channel` and `channel_id` parameters representing the Source for Lead and Deal entity.

## [6.7.0](https://github.com/pipedrive/client-php/compare/6.6.0...6.7.0) (2024-05-17)

### Added

- Added documentation for new endpoints `/deals/{id}/changelog`, `/persons/{id}/changelog` and `/organizations/{id}/changelog`.
- Added `is_deleted` parameter for `/v1/users/*` responses.
- Added `billing_frequency`, `billing_frequency_cycles` and `billing_start_date` fields to
  - `GET`, `POST` and `PUT` `/v1/deals/{id}/products` endpoints
  - `GET`, `POST` and `PATCH` `/v2/deals/{id}/products` endpoints
  - `GET` `/v2/deals/products` endpoint
- Added `billing_frequency`, `billing_frequency_cycles` fields to
  - `GET`, `POST` and `PUT` `/v1/products` endpoints
  - `GET` `/v1/products/{id}` endpoint
  - `GET`, `POST` and `PATCH` `/v2/products` endpoints
  - `GET` `/v2/products/{id}` endpoints
- Added RawData trait to models to allow access to all response data objects

## [6.6.0](https://github.com/pipedrive/client-php/compare/6.5.1...6.6.0) (2024-04-02)

### Added
- Documentation for new endpoint `/deals/{id}/participantsChangelog`

## [6.5.1](https://github.com/pipedrive/client-php/compare/6.5.0...6.5.1) (2024-04-02)

### Added
- `won_time`, `lost_time` and `close_time` parameters for the `POST /v1/deals` and `PUT /v1/deals/{id}` endpoints

## [6.5.0](https://github.com/pipedrive/client-php/compare/6.4.0...6.5.0) (2024-04-02)

### Added
- Documentation for `/meetings/userProviderLinks` endpoints

## [6.4.0](https://github.com/pipedrive/client-php/compare/6.3.1...6.4.0) (2024-04-02)

### Added
- `lead_id` as an acceptable body parameter for the `POST /v1/callLogs` endpoint

## [6.3.1](https://github.com/pipedrive/client-php/compare/6.3.0...6.3.1) (2024-04-02)

### Fixed
- Mismatches of YAML responses in related_objects of some deal endpoints

## [6.3.0](https://github.com/pipedrive/client-php/compare/6.2.0...6.3.0) (2023-10-16)

- Add `Projects`, `ProjectTemplates` and `Tasks` public routes.

## [6.2.0](https://github.com/pipedrive/client-php/compare/6.1.3...6.2.0) (2023-10-11)

### Added
- Document `label` parameter for the deal, person, org entities.

## [6.1.3](https://github.com/pipedrive/client-php/compare/6.1.2...6.1.3) (2023-10-06)

### Fixed
- Incorrect type of `options` for the `POST and PUT /dealFields, /personFields and /organizationFields` endpoints

## [6.1.2](https://github.com/pipedrive/client-php/compare/6.1.1...6.1.2) (2023-09-12)

### Fixed
- Fixed incorrect response schema for the `GET /deals/{id}/products` endpoint

## [6.1.1](https://github.com/pipedrive/client-php/compare/6.1.0...6.1.1) (2023-09-12)

### Changed
- Added further details on behavior of `end_date` for `PUT /v1/subscriptions/recurring/{id}/cancel`

## [6.1.0](https://github.com/pipedrive/client-php/compare/6.0.0...6.1.0) (2023-09-05)

### Fixed

- Resolved namespace issues in `$openAPITypes` for `ProductAttachmentDetails`, `AddProductAttachmentDetails`, `BaseMailThread`, and `FieldTypeAsString` (#91) models

## [6.0.0](https://github.com/pipedrive/client-php/compare/5.1.0...6.0.0) (2023-08-30)

### Removed

- Removed request and response fields `sum_no_discount` for `GET /deals/{id}/products`, `POST /deals/{id}/products` and `PUT /deals/{id}/products/{product_attachment_id}`

## [5.1.0](https://github.com/pipedrive/client-php/compare/5.0.0...5.1.0) (2023-08-30)

### Fixed
- Fixed incorrect parameter descriptions for the `PUT /deals/{id}` endpoint

## [5.0.0](https://github.com/pipedrive/client-php/compare/5.0.0-beta.1...5.0.0) (2023-08-16)

Release a stable version of 5.0.0 which is a complete rewrite of the client-php.
With version 5 of the SDK, we have moved to an open-source SDK generator called [OpenAPI Generator](https://openapi-generator.tech/).

## [5.0.0-beta.1](https://github.com/pipedrive/client-php/compare/5.0.0-beta.0...5.0.0-beta.1) (2023-07-24)

### Changed
- Added list of searchable custom field types to persons, organizations, products and deals search endpoints descriptions.
- Changed `product_id` body parameter to be optional for Update Deal Product endpoint
- Schemas for `call-logs` as they only included `base-response` without additional properties in the response schema

## [5.0.0-beta.0](https://github.com/pipedrive/client-php/compare/4.0.10...5.0.0-beta.0) (2023-06-14)

### Changed
- Breaking switch to SDK generated with [openapi-generator](https://openapi-generator.tech/)
