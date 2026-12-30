# # UpdateOrganizationItemAddress

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**value** | **string** | The full address of the organization. Send &#x60;value&#x60; with the full address whenever you set an address (to clear it, send an empty object &#x60;{}&#x60; instead); the components are optional, but they are rejected when &#x60;value&#x60; is missing or &#x60;null&#x60;. The whole address is replaced, so any component left out is cleared. | [optional]
**country** | **string** | Country of the organization | [optional]
**admin_area_level_1** | **string** | Admin area level 1 (e.g. state) of the organization | [optional]
**admin_area_level_2** | **string** | Admin area level 2 (e.g. county) of the organization | [optional]
**locality** | **string** | Locality (e.g. city) of the organization | [optional]
**sublocality** | **string** | Sublocality (e.g. neighborhood) of the organization | [optional]
**route** | **string** | Route (e.g. street) of the organization | [optional]
**street_number** | **string** | Street number of the organization | [optional]
**subpremise** | **string** | Subpremise (e.g. apartment/suite number) of the organization | [optional]
**postal_code** | **string** | Postal code of the organization | [optional]

[[Back to Model list]](../README.md#documentation-for-models) [[Back to API list]](../README.md#documentation-for-api-endpoints) [[Back to README]](../README.md)
