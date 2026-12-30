# # PostOrganizationRequestBody

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**name** | **string** | The name of the organization | [optional]
**owner_id** | **int** | The ID of the user who owns the organization | [optional]
**add_time** | **string** | The creation date and time of the organization | [optional]
**visible_to** | **int** | The visibility of the organization | [optional]
**label_ids** | **int[]** | The IDs of labels assigned to the organization | [optional]
**address** | [**\Pipedrive\versions\v2\Model\OrganizationItemAddress**](OrganizationItemAddress.md) |  | [optional]
**website** | **string** | The website of the organization | [optional]
**linkedin** | **string** | The LinkedIn profile URL of the organization | [optional]
**industry** | **int** | The industry the organization belongs to | [optional]
**annual_revenue** | **int** | The annual revenue of the organization | [optional]
**employee_count** | **int** | The number of employees in the organization | [optional]
**custom_fields** | **array<string,object>** | The custom field values to set, keyed by custom field key. The key is the 40-character hash returned by the entity&#39;s fields endpoint (for example &#x60;GET /api/v2/dealFields&#x60;). Unknown keys are rejected. To clear a value, set it to &#x60;null&#x60;.  The value format depends on the field type. Formats for the common types (&#x60;time&#x60; and &#x60;timerange&#x60; fields aren&#39;t covered here):  - &#x60;varchar&#x60;, &#x60;varchar_auto&#x60; and &#x60;phone&#x60;: a non-empty string of up to 255 characters. - &#x60;text&#x60;: a non-empty string of up to 65,535 characters. - &#x60;double&#x60;: a number, not a numeric string. - &#x60;monetary&#x60;: an object with a numeric &#x60;value&#x60; (required) and an optional &#x60;currency&#x60; code, for example &#x60;{ \&quot;value\&quot;: 1500, \&quot;currency\&quot;: \&quot;USD\&quot; }&#x60;. A plain number is rejected. - &#x60;enum&#x60;: one option ID (an integer), not the option label. - &#x60;set&#x60;: a non-empty array of option IDs (integers), not labels or a comma-separated string. To clear it, send &#x60;null&#x60;, not &#x60;[]&#x60;. - &#x60;address&#x60;: an object with &#x60;value&#x60;, the full address as a string. Optional components such as &#x60;country&#x60; or &#x60;postal_code&#x60; are rejected unless &#x60;value&#x60; is sent too. - &#x60;date&#x60;: a string in &#x60;YYYY-MM-DD&#x60; format. - &#x60;daterange&#x60;: an object &#x60;{ \&quot;value\&quot;: \&quot;YYYY-MM-DD\&quot;, \&quot;until\&quot;: \&quot;YYYY-MM-DD\&quot; }&#x60;. - &#x60;user&#x60;, &#x60;people&#x60; and &#x60;org&#x60;: the integer ID of an existing user, person or organization.  Option IDs are the &#x60;id&#x60; values in the field&#39;s &#x60;options&#x60;, as returned by the fields endpoint. | [optional]

[[Back to Model list]](../README.md#documentation-for-models) [[Back to API list]](../README.md#documentation-for-api-endpoints) [[Back to README]](../README.md)
