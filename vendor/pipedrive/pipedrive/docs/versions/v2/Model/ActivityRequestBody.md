# # ActivityRequestBody

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**subject** | **string** | The subject of the activity | [optional]
**type** | **string** | The type of the activity. Must be the &#x60;key_string&#x60; of an active activity type, matched case-sensitively (key strings are lowercase, for example &#x60;call&#x60; or &#x60;meeting&#x60;), not its display name. Deactivated types (&#x60;active_flag&#x60; is &#x60;false&#x60;) are rejected. Activity types with their &#x60;key_string&#x60; and &#x60;active_flag&#x60; values are returned by &#x60;GET /v1/activityTypes&#x60;. If omitted when adding an activity, &#x60;call&#x60; is used. | [optional]
**owner_id** | **int** | The ID of the user who owns the activity | [optional]
**deal_id** | **int** | The ID of the deal linked to the activity | [optional]
**lead_id** | **string** | The ID of the lead linked to the activity | [optional]
**org_id** | **int** | The ID of the organization linked to the activity | [optional]
**project_id** | **int** | The ID of the project linked to the activity | [optional]
**due_date** | **string** | The due date of the activity | [optional]
**due_time** | **string** | The due time of the activity, in H:MM or HH:MM format (24-hour), for example 09:30. | [optional]
**duration** | **string** | The duration of the activity, in H:MM format, for example 1:30. | [optional]
**busy** | **bool** | Whether the activity marks the assignee as busy or not in their calendar | [optional]
**done** | **bool** | Whether the activity is marked as done or not | [optional]
**location** | [**\Pipedrive\versions\v2\Model\ActivityRequestBodyLocation**](ActivityRequestBodyLocation.md) |  | [optional]
**participants** | [**\Pipedrive\versions\v2\Model\ActivityItemParticipants[]**](ActivityItemParticipants.md) | The participants of the activity. Use this to set the activity&#39;s person — a primary participant (&#x60;primary: true&#x60;) sets &#x60;person_id&#x60; on the activity. | [optional]
**attendees** | [**\Pipedrive\versions\v2\Model\ActivityRequestBodyAttendees[]**](ActivityRequestBodyAttendees.md) | The attendees of the activity | [optional]
**public_description** | **string** | The public description of the activity | [optional]
**priority** | **int** | The priority of the activity. Mappable to a specific string using activityFields API. | [optional]
**outcome** | **int** | The ID of the Outcome for the activity. The available Outcome values depend on the activity type and can be retrieved using the Activity Fields API. Set to &#x60;null&#x60; to clear the Outcome. | [optional]
**note** | **string** | The note of the activity | [optional]
**custom_fields** | **array<string,object>** | The custom field values to set, keyed by custom field key. The key is the 40-character hash returned by the entity&#39;s fields endpoint (for example &#x60;GET /api/v2/dealFields&#x60;). Unknown keys are rejected. To clear a value, set it to &#x60;null&#x60;.  The value format depends on the field type. Formats for the common types (&#x60;time&#x60; and &#x60;timerange&#x60; fields aren&#39;t covered here):  - &#x60;varchar&#x60;, &#x60;varchar_auto&#x60; and &#x60;phone&#x60;: a non-empty string of up to 255 characters. - &#x60;text&#x60;: a non-empty string of up to 65,535 characters. - &#x60;double&#x60;: a number, not a numeric string. - &#x60;monetary&#x60;: an object with a numeric &#x60;value&#x60; (required) and an optional &#x60;currency&#x60; code, for example &#x60;{ \&quot;value\&quot;: 1500, \&quot;currency\&quot;: \&quot;USD\&quot; }&#x60;. A plain number is rejected. - &#x60;enum&#x60;: one option ID (an integer), not the option label. - &#x60;set&#x60;: a non-empty array of option IDs (integers), not labels or a comma-separated string. To clear it, send &#x60;null&#x60;, not &#x60;[]&#x60;. - &#x60;address&#x60;: an object with &#x60;value&#x60;, the full address as a string. Optional components such as &#x60;country&#x60; or &#x60;postal_code&#x60; are rejected unless &#x60;value&#x60; is sent too. - &#x60;date&#x60;: a string in &#x60;YYYY-MM-DD&#x60; format. - &#x60;daterange&#x60;: an object &#x60;{ \&quot;value\&quot;: \&quot;YYYY-MM-DD\&quot;, \&quot;until\&quot;: \&quot;YYYY-MM-DD\&quot; }&#x60;. - &#x60;user&#x60;, &#x60;people&#x60; and &#x60;org&#x60;: the integer ID of an existing user, person or organization.  Option IDs are the &#x60;id&#x60; values in the field&#39;s &#x60;options&#x60;, as returned by the fields endpoint. | [optional]

[[Back to Model list]](../README.md#documentation-for-models) [[Back to API list]](../README.md#documentation-for-api-endpoints) [[Back to README]](../README.md)
