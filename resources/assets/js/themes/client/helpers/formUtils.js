import { boolean } from './common'

export const convertMapToSubmitableData = (map) => {

  let result = {};

  if (boolean(map) && map.size > 0) {
    for (let [key, value] of map) {

      if (Array.isArray(value) && value.length) {
        value.forEach((item, index) => {

          /*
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
