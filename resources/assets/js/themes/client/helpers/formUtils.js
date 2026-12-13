import { boolean } from './common'

/**
 * This object will contains API endpints for fetching form-field json in edit scenario
 */
const FORM_FIELD_FETCH_APIS_FOR_EDIT = {
  ticket: 'api/agent/edit-mode-ticket-details/',
  requester: '/user/edit/api/',
  organisation: '/organisation/edit/api/',
  recur: '/api/ticket/recur/',
  template : '/api/ticket/ticket-template/edit/'
}

/**
 * 
 * @param {String} category 
 * @param {Number} id 
 * 
 * Will pick API endpoint form FORM_FIELD_FETCH_APIS_FOR_EDIT on the basis of category and append the id to it
 * @returns {String} API endpoint
 */
export const getApiForFetchingFormFields = (category, id) => FORM_FIELD_FETCH_APIS_FOR_EDIT[category] + id


/**
 *
 * @param { String | Number | Array } value
 * @param { Array } options
 *
 * @param isDefault
 * @param type
 * @returns the form-field value compatible with the corresponding form-field-type component
 */
export const getFormFieldValue = (value, options, isDefault, type = '', id = "", from="") => {

  if(from === 'automator' && type === 'htmltextarea') return value ? value.replace(/<\/?p>/g, '') : value;

  if (type === 'file') return convertBase64ToFileObject(value);

  if (type === 'mobile' && value && value.includes(" ")) {
    return value.split(' ')[1];
  }

  if(type === 'tinymce_attachment') {

    // the edit form sends the saved planning as {description, attachment}; before that the value was only ever an
    // attachment list, so the saved text was dropped and the field opened empty (and saving then deleted it)
    if (value && !Array.isArray(value) && typeof value === 'object' && 'description' in value) {

      return {description: value.description ?? '', attachment: convertBase64ToFileObject(value.attachment)};
    }

    return {description: '', attachment: convertBase64ToFileObject(value)};
  }

  // If value is of type Array i.e., field type is multipleselect, we have to return all matching option-objects
  if (Array.isArray(value)) {

    if (isDefault && id != 'reassignable') return value;
      
    else return options.filter(option => value.includes(option.label));

  // If options.length is 0 or options is falsy, return the value as it is.
  } else if (!boolean(options)) return (value ? value : '');

  // In rest of the case find the item from the options by its label, falling back to id match
  // (id fallback handles numeric values saved after the label→id submission fix)
  return options.find((item) => item.label === value) ?? options.find((item) => item.id == value);
}

/**
 * 
 * @param {String} category 
 * 
 * @returns {String} unique
 * 
 * something unique for createing form instance
 * It's not a best way to get unique value, We can use some other logic or package for this
 */
export const getFormUniqueKey = (category = 'form') => {
  return category + '__' + Date.now()
}


/**
 * 
 * @param {String} id DOM element ID 
 * 
 * This will find the ID in the DOM tree and scroll to that position
 */
export const scrollToErrorBlock = (id) => {
  if (!boolean(id)) return;

  setTimeout(() => {
    let elementById = document.getElementById(id)
    if(elementById) {
      elementById.scrollIntoView({ behavior: 'smooth', block: 'end' })
    } else {

      // excluding selectors whose display is none
      let errorBlock = document.querySelectorAll('.error-block:not([style*="display: none"])')[0]
      errorBlock && errorBlock.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
  }, 1)
}


/**
 * 
 * @param {Object} reference vuejs $ref object
 * 
 * @returns {Promise}
 * 
 * Promise will get resolved by either TRUE or FALSE telling whether the form is valid or not
 */
export const validateFormData = async (reference) => {
  const { errors, valid } = await reference.validate();
  if (!valid) {
    const firstInvalidField = Object.entries(errors).find((item) => item[1].length > 0);
    scrollToErrorBlock(firstInvalidField[0]);
    console.debug(firstInvalidField[0] + ' is not valid!');
  }

  return valid;
}


/**
 * 
 * @param {Any} value 
 * @param {Boolean} isDefault 
 * @param {String} optionLabel 
 * 
 * This will return value which we have to send to backend for submitting the form
 */
export const getValueToSubmit = (value, isDefault, optionLabel = 'label', id='', appendValue="", element_type=null) => {

  if (value === undefined) return;

  if (element_type === 'tinymce_attachment') {
    const fieldId = String(id ?? '').replace('planning_field_', '').replace('custom_', '') || value?.__formFieldId;
    return {
      ...(value?.description && { [`custom_${fieldId}`]: value.description }),
      ...(value?.attachment  && { [`planning_file_${fieldId}`]: value.attachment }),
    };
  }

  if(element_type === 'htmltextarea') return value ? '<p>'+value.replace(/<\/?p>/g, '')+'</p>' : value;

  if (value instanceof Date || value instanceof File ) return value;

  else if (Array.isArray(value) && value[0] instanceof File) return value;

  else if (Array.isArray(value) && typeof value[0] !== 'object') return value;


  /*
     todo: should be removed once attachment module is rewritten
     NOTE FROM AVINASH: this is a jugaad to get servicedesk attachment to work. This must be removed once
     attachment module is rewritten. Kachra Ahead, be careful
     for servicedesk attachments, its possible that first item is an integer (attachment id) and rest is Files (fresh upload)
     so adding this jugaad to check if anything is a file object, return that
   */
  else if (Array.isArray(value)) return (value.map((val) => {
    if(val instanceof File){
      return val;
    }
    return isDefault && id != 'reassignable' ? val.id : val[optionLabel]
  }));

  // clean version. Should be uncommented once attachmemt module is rewritten
  // else if (Array.isArray(value)) return (value.map((val) => isDefault ? val.id : val[optionLabel]));

  else if (typeof value === 'object' && value !== null) return (isDefault && !value.custom_form_api ? value.id : value[optionLabel]);

  else if(appendValue && value) return appendValue + ' ' + value
  return value;
}

export const convertMapToSubmitableData = (map) => {

  let result = {};

  if (boolean(map) && map.size > 0) {
    for (let [key, value] of map) {

      if (Array.isArray(value) && value.length) {
        value.forEach((item, index) => {

          /*
             todo: should be removed once attachment module is rewritten
             NOTE FROM AVINASH: this is a jugaad to get servicedesk attachment to work. This must be removed once
             attachment module is rewritten. Kachra Ahead, be careful
             when unique is attachment
             servicedesk backend expect attachment_ids as id of the attachments but attachments in case of fresh attachment
             so putting check if attachment is a file object, we keep key as attachments else attachment_ids
           */
          // ============================== Kachra code ahead ===============================================
          if(key === 'attachments' || key === 'attachment'){
            // not modifying original key to avoid unexpected behaviour
            let newKey = item instanceof File ? key : 'attachment_ids';
            result[`${newKey}[${index}]`] = item;
            return;
          }
          // ============================== Kachra code end =================================================

          result[`${key}[${index}]`] = item;
        })
      } else if (key === 'asset_image') {
        result['asset_image_id'] = value;
      }else {

          result[key] = (value == '0' || boolean(value)) ? value : "";
      }
    }
  }
  
  return result;
}

function convertBase64ToFileObject(data) {

  if (!boolean(data)) return [];

  let fileArray = [];

  let files = Array.isArray(data) ? data : [data];

  for(let i = 0; i < files.length; i++) {

    // todo: should be removed once attachment module is rewritten
    // this is a jugaad written for servicedesk asset and organisation logo to work.
    // either rewrite and segregate the attachment module or do not touch it
    // Insha'allah boys played well
    if(files[i].id){
      fileArray.push(files[i]);
      continue;
    }

    if(Object.prototype.hasOwnProperty.call(files[i], 'file') && Object.prototype.hasOwnProperty.call(files[i], 'filename')) {
        let mime = files[i]['file'].match(/:(.*?);/)[1];
        fetch(files[i]['file']).then(res => res.blob()).then(blob => {
          fileArray.push(new File([blob], files[i]['filename'], {type: mime}));
      })
    }
  }
  return fileArray;
}

