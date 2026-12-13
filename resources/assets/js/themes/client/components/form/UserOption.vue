<template>

    <span class="inbox-info">

	    <!-- popper-triggers keeps the card open while the cursor is inside it
	         (otherwise it closes before "View tickets" can be clicked) -->
	    <VDropdown :triggers="['hover']" :popper-triggers="['hover']" :delay="{ show: 200, hide: 150 }" :placement="'right'" :autoHide="autoHide">

        <!-- dropdown-option context (DynamicSelect hoverView): avatar + name on one row -->
        <span v-if="!autoHide" class="flex min-w-0 items-center gap-2">
            <image-element v-if="from.profile_pic" id="dynamic-select-img" :source-url="from.profile_pic"
                                 img-height="20" img-width="20" />

            <!-- full text to the row edge; CSS ellipsis only on real overflow -->
            <span class="truncate">{{ from.name }}</span>
        </span>

		    <router-link v-else class="user_name pop" :to="showUser(from)" data-container="body" data-toggle="popover" data-placement="right"
                target="_blank">

			    <span class="emphasize"> {{ subString(fullName, strLen) }}

			  	    <span>{{ subString(getUserName, strLen) }}</span>
			    </span>
		    </router-link>

		    <template #popper v-if="from">

			    <div class="w-[300px] overflow-hidden rounded-[6px] text-start">

				    <div class="flex items-center gap-3 p-2">

					    <img v-if="hasRealProfilePic" :src="from.profile_pic" class="h-12 w-12 shrink-0 rounded-full border border-[#e5e7eb] object-cover" alt="User Image">

					    <div v-else class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full border border-amber-300 bg-amber-100 text-[16px] font-medium text-[#4a5565]" aria-hidden="true">

						    <template v-if="avatarInitial">{{ avatarInitial }}</template>
						    <mat-icon icon="fas fa-user text-[16px] leading-5" v-else />
					    </div>

					    <div class="flex min-w-0 flex-col gap-1">

						    <span class="truncate text-[16px] font-bold leading-tight text-[#101828]">

							    {{from.first_name != '' ? subString(from.first_name+" "+from.last_name) : subString(from.user_name)}}
						    </span>

						    <router-link :to="showUser(from)" target="_blank" class="text-[13px] leading-4 text-[#3c8dbc] no-underline hover:underline">{{ lang('view_tickets') }}</router-link>
					    </div>
				    </div>

				    <div class="flex flex-col gap-3 border-t border-[#e5e7eb] bg-[#F3F5F6] p-4">

					    <span :title="from.email" class="flex items-center gap-2.5 text-[13px] text-[#364153]">

						    <mat-icon icon="fas fa-envelope w-4 shrink-0 text-center text-[13px] leading-4 text-[#4a5565]" />

						    <span class="truncate">{{from.email ? subString(from.email) : "---"}}</span>
					    </span>

					    <span v-if="from.mobile || from.phone_number" :title="from.mobile" class="flex items-center gap-2.5 text-[13px] text-[#364153]">

						    <mat-icon icon="fas fa-phone w-4 shrink-0 text-center text-[13px] leading-4 text-[#4a5565]" />

						    <span class="truncate">{{from.mobile ? "+"+from.country_code+" "+subString(from.mobile) : "---"}}</span>
					    </span>

					    <span id="org-info" v-if="from?.organizations?.length" class="flex items-center gap-2.5 text-[13px] text-[#364153]">

						    <mat-icon icon="fas fa-sitemap w-4 shrink-0 text-center text-[13px] leading-4 text-[#4a5565]" />

						    <span class="truncate">{{ from.organizations.map(org => org.name).join(', ') }}</span>
					    </span>
				    </div>
			    </div>
		    </template>
	    </VDropdown>

        <span v-if="isUnassigned" class="text-red-500">{{lang('unassigned')}}</span>
	</span>
</template>

<script>
  
    import { boolean,getSubStringValue } from "../../helpers/common";

    export default{
    
        props : {

            from : { type : Object, default : null },

	        strLen : { type : Number, default : 25 },

	        autoHide : { type : Boolean, default : true }
        },

        computed:{
      
            fullName() {

              if (!this.from) {
                return '';
              }

              if (this.autoHide) {
                return `${this.from.first_name} ${this.from.last_name}`;
              }

              return this.from.name;
            },

            getUserName() {

	            return boolean(this.from) && !this.from.first_name && this.from.user_name ? this.from.user_name : '';
            },
      
            isUnassigned() {

	            return !this.fullName && !this.getUserName;
            },

            /* backend substitutes gravatar/contacthead defaults when no picture
               is uploaded — those mean "no real picture" (same as AgentNavbar) */
            hasRealProfilePic() {

	            const pic = this.from?.profile_pic || '';

	            return pic !== '' && !pic.includes('gravatar.com') && !pic.includes('contacthead');
            },

            avatarInitial() {

	            if (!boolean(this.from)) {
	              return '';
	            }

	            const name = this.from.first_name || this.from.name || this.from.user_name || '';

	            return name.trim().charAt(0).toUpperCase();
            }
        },
   
        methods:{

	        subString(value,length = 25){

            // to set the length different for the email and name Data
            if (value?.includes('@')) {
              length = 50;
            }

            return getSubStringValue(value, length);
	        },

	        showUser(x){

	            return boolean(x) ? '/user/'+x.id : '';
	        }
        }
	};
</script>

<style scoped>

	.img-rounder { border: 2px solid #ddd; }

  #dynamic-select-img {
    border: 1px solid transparent;
    width: 18px;
    border-radius: 10px;
    margin-top: -1px;
  }

  /* OLD (bootstrap card) — the id now carries Tailwind colors; this
     id-selector would beat the utility class, so it stays disabled:
  #org-info{
    color: rgba(0,0,0,0.7);
  }
  */
</style>