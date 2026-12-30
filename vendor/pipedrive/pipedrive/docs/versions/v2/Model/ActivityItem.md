# # ActivityItem

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**id** | **int** | The ID of the activity | [optional]
**subject** | **string** | The subject of the activity | [optional]
**type** | **string** | The type of the activity | [optional]
**owner_id** | **int** | The ID of the user who owns the activity | [optional]
**creator_user_id** | **int** | The ID of the user who created the activity | [optional]
**update_user_id** | **int** | The ID of the user who last updated the activity | [optional]
**is_deleted** | **bool** | Whether the activity is deleted or not | [optional]
**add_time** | **string** | The creation date and time of the activity | [optional]
**update_time** | **string** | The last updated date and time of the activity | [optional]
**deal_id** | **int** | The ID of the deal linked to the activity | [optional]
**lead_id** | **string** | The ID of the lead linked to the activity | [optional]
**person_id** | **int** | The ID of the person linked to the activity | [optional]
**org_id** | **int** | The ID of the organization linked to the activity | [optional]
**project_id** | **int** | The ID of the project linked to the activity | [optional]
**due_date** | **string** | The due date of the activity | [optional]
**due_time** | **string** | The due time of the activity | [optional]
**duration** | **string** | The duration of the activity | [optional]
**busy** | **bool** | Whether the activity marks the assignee as busy or not in their calendar | [optional]
**done** | **bool** | Whether the activity is marked as done or not | [optional]
**marked_as_done_time** | **string** | The date and time when the activity was marked as done | [optional]
**location** | [**\Pipedrive\versions\v2\Model\ActivityItemLocation**](ActivityItemLocation.md) |  | [optional]
**participants** | [**\Pipedrive\versions\v2\Model\ActivityItemParticipants[]**](ActivityItemParticipants.md) | The participants of the activity | [optional]
**attendees** | [**\Pipedrive\versions\v2\Model\ActivityItemAttendees[]**](ActivityItemAttendees.md) | The attendees of the activity | [optional]
**conference_meeting_client** | **string** | The client used for the conference meeting | [optional]
**conference_meeting_url** | **string** | The URL of the conference meeting | [optional]
**conference_meeting_id** | **string** | The ID of the conference meeting | [optional]
**public_description** | **string** | The public description of the activity | [optional]
**priority** | **int** | The priority of the activity. Mappable to a specific string using activityFields API. | [optional]
**outcome** | **int** | The ID of the Outcome for the activity. The available Outcome values depend on the activity type and can be retrieved using the Activity Fields API. | [optional]
**note** | **string** | The note of the activity | [optional]
**custom_fields** | **array<string,object>** | An object where each key represents a custom field. All custom fields are referenced as randomly generated 40-character hashes. To clear a custom field value, set it to &#x60;null&#x60;. For multi-option fields (field type &#x60;set&#x60;), use &#x60;null&#x60; to clear the selection — sending an empty array &#x60;[]&#x60; is not supported and will result in a validation error. | [optional]

[[Back to Model list]](../README.md#documentation-for-models) [[Back to API list]](../README.md#documentation-for-api-endpoints) [[Back to README]](../README.md)
