# # PatchDealRequestBody

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**title** | **string** | The title of the deal | [optional]
**owner_id** | **int** | The ID of the user who owns the deal | [optional]
**person_id** | **int** | The ID of the person linked to the deal | [optional]
**org_id** | **int** | The ID of the organization linked to the deal | [optional]
**pipeline_id** | **int** | The ID of the pipeline associated with the deal | [optional]
**stage_id** | **int** | The ID of the deal stage | [optional]
**value** | **float** | The value of the deal | [optional]
**currency** | **string** | The currency associated with the deal | [optional]
**is_deleted** | **bool** | Only used to restore a previously deleted deal. The only accepted value is &#x60;false&#x60;; omit the field otherwise. | [optional]
**is_archived** | **bool** | Whether the deal is archived or not | [optional]
**archive_time** | **string** | The optional date and time of archiving the deal. In RFC3339 format without fractional seconds, e.g. 2025-01-01T10:20:00Z. If omitted and &#x60;is_archived&#x60; is true, it will be set to the current date and time. | [optional]
**status** | **string** | The status of the deal | [optional]
**probability** | **int** | The success probability percentage of the deal. Set it only when deal probability is enabled for the deal&#39;s pipeline (the &#x60;pipeline_id&#x60; in this request, or the deal&#39;s current pipeline); otherwise omit it, and don&#39;t send it as &#x60;null&#x60; either. | [optional]
**lost_reason** | **string** | The reason for losing the deal. Can only be set if deal status is lost. | [optional]
**visible_to** | **int** | The visibility of the deal | [optional]
**close_time** | **string** | The date and time of closing the deal. Can only be set if deal status is won or lost. In RFC3339 format without fractional seconds, e.g. 2025-01-01T10:20:00Z. | [optional]
**won_time** | **string** | The date and time of changing the deal status as won. Can only be set if deal status is won. In RFC3339 format without fractional seconds, e.g. 2025-01-01T10:20:00Z. | [optional]
**lost_time** | **string** | The date and time of changing the deal status as lost. Can only be set if deal status is lost. In RFC3339 format without fractional seconds, e.g. 2025-01-01T10:20:00Z. | [optional]
**expected_close_date** | **\DateTime** | The expected close date of the deal | [optional]
**label_ids** | **int[]** | The IDs of labels assigned to the deal | [optional]
**channel** | **int** | The ID of Marketing channel this deal was created from. Provided value must be one of the channels configured for your company. You can fetch allowed values with &lt;a href&#x3D;\&quot;https://developers.pipedrive.com/docs/api/v1/DealFields#getDealField\&quot; target&#x3D;\&quot;_blank\&quot; rel&#x3D;\&quot;noopener noreferrer\&quot;&gt;GET /v1/dealFields&lt;/a&gt;. | [optional]
**channel_id** | **string** | The optional ID to further distinguish the Marketing channel. | [optional]
**custom_fields** | **array<string,object>** | The custom field values to set, keyed by custom field key. The key is the 40-character hash returned by the entity&#39;s fields endpoint (for example &#x60;GET /api/v2/dealFields&#x60;). Unknown keys are rejected. To clear a value, set it to &#x60;null&#x60;.  The value format depends on the field type. Formats for the common types (&#x60;time&#x60; and &#x60;timerange&#x60; fields aren&#39;t covered here):  - &#x60;varchar&#x60;, &#x60;varchar_auto&#x60; and &#x60;phone&#x60;: a non-empty string of up to 255 characters. - &#x60;text&#x60;: a non-empty string of up to 65,535 characters. - &#x60;double&#x60;: a number, not a numeric string. - &#x60;monetary&#x60;: an object with a numeric &#x60;value&#x60; (required) and an optional &#x60;currency&#x60; code, for example &#x60;{ \&quot;value\&quot;: 1500, \&quot;currency\&quot;: \&quot;USD\&quot; }&#x60;. A plain number is rejected. - &#x60;enum&#x60;: one option ID (an integer), not the option label. - &#x60;set&#x60;: a non-empty array of option IDs (integers), not labels or a comma-separated string. To clear it, send &#x60;null&#x60;, not &#x60;[]&#x60;. - &#x60;address&#x60;: an object with &#x60;value&#x60;, the full address as a string. Optional components such as &#x60;country&#x60; or &#x60;postal_code&#x60; are rejected unless &#x60;value&#x60; is sent too. - &#x60;date&#x60;: a string in &#x60;YYYY-MM-DD&#x60; format. - &#x60;daterange&#x60;: an object &#x60;{ \&quot;value\&quot;: \&quot;YYYY-MM-DD\&quot;, \&quot;until\&quot;: \&quot;YYYY-MM-DD\&quot; }&#x60;. - &#x60;user&#x60;, &#x60;people&#x60; and &#x60;org&#x60;: the integer ID of an existing user, person or organization.  Option IDs are the &#x60;id&#x60; values in the field&#39;s &#x60;options&#x60;, as returned by the fields endpoint. | [optional]

[[Back to Model list]](../README.md#documentation-for-models) [[Back to API list]](../README.md#documentation-for-api-endpoints) [[Back to README]](../README.md)
