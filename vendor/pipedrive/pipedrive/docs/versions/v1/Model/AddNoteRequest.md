# # AddNoteRequest

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**content** | **string** | The content of the note in HTML format. Subject to sanitization on the back-end. |
**lead_id** | **string** | The ID of the lead the note will be attached to. This property is required unless one of (&#x60;deal_id/person_id/org_id/project_id/task_id&#x60;) is specified. | [optional]
**deal_id** | **int** | The ID of the deal the note will be attached to. This property is required unless one of (&#x60;lead_id/person_id/org_id/project_id/task_id&#x60;) is specified. | [optional]
**person_id** | **int** | The ID of the person this note will be attached to. This property is required unless one of (&#x60;deal_id/lead_id/org_id/project_id/task_id&#x60;) is specified. | [optional]
**org_id** | **int** | The ID of the organization this note will be attached to. This property is required unless one of (&#x60;deal_id/lead_id/person_id/project_id/task_id&#x60;) is specified. | [optional]
**project_id** | **int** | The ID of the project the note will be attached to. This property is required unless one of (&#x60;deal_id/lead_id/person_id/org_id/task_id&#x60;) is specified. | [optional]
**task_id** | **int** | The ID of the task the note will be attached to. This property is required unless one of (&#x60;deal_id/lead_id/person_id/org_id/project_id&#x60;) is specified. | [optional]
**user_id** | **int** | The ID of the user who will be marked as the author of the note. Only an admin can change the author. | [optional]
**add_time** | **string** | The optional creation date &amp; time of the note in UTC. Can be set in the past or in the future. Format: YYYY-MM-DD HH:MM:SS | [optional]
**pinned_to_lead_flag** | [**NumberBoolean**](NumberBoolean.md) | Whether the note is pinned to the lead. Send the number &#x60;1&#x60; to pin or &#x60;0&#x60; to unpin. The note must be linked to it via &#x60;lead_id&#x60;. | [optional]
**pinned_to_deal_flag** | [**NumberBoolean**](NumberBoolean.md) | Whether the note is pinned to the deal. Send the number &#x60;1&#x60; to pin or &#x60;0&#x60; to unpin. The note must be linked to it via &#x60;deal_id&#x60;. | [optional]
**pinned_to_organization_flag** | [**NumberBoolean**](NumberBoolean.md) | Whether the note is pinned to the organization. Send the number &#x60;1&#x60; to pin or &#x60;0&#x60; to unpin. The note must be linked to it via &#x60;org_id&#x60;. | [optional]
**pinned_to_person_flag** | [**NumberBoolean**](NumberBoolean.md) | Whether the note is pinned to the person. Send the number &#x60;1&#x60; to pin or &#x60;0&#x60; to unpin. The note must be linked to it via &#x60;person_id&#x60;. | [optional]
**pinned_to_project_flag** | [**NumberBoolean**](NumberBoolean.md) | Whether the note is pinned to the project. Send the number &#x60;1&#x60; to pin or &#x60;0&#x60; to unpin. The note must be linked to it via &#x60;project_id&#x60;. | [optional]
**pinned_to_task_flag** | [**NumberBoolean**](NumberBoolean.md) | Whether the note is pinned to the task. Send the number &#x60;1&#x60; to pin or &#x60;0&#x60; to unpin. The note must be linked to it via &#x60;task_id&#x60;. | [optional]

[[Back to Model list]](../README.md#documentation-for-models) [[Back to API list]](../README.md#documentation-for-api-endpoints) [[Back to README]](../README.md)
