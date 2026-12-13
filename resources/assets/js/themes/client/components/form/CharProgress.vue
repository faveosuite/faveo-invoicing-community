<script setup>
import { computed, toRefs } from "vue";

const props = defineProps({
  selectedVal: { type: String, required: true },
  maxChars: { type: Number, required: true },
});

const { selectedVal, maxChars } = toRefs(props);

const charCount = computed(() => selectedVal.value?.length ?? 0);

const percentage = computed(() => {
  if (maxChars.value <= 0) return 100;
  return Math.min((charCount.value / maxChars.value) * 100, 100);
});

const overlayWidth = computed(() => 100 - percentage.value);

const isOverLimit = computed(() => charCount.value >= maxChars.value);
</script>

<template>

  <!-- Rendered into FormFieldTemplate's #progress slot, i.e. inline on the label
       row — hence the small type and the 6px bar that matches the field rhythm. -->
  <div class="flex flex-1 items-center gap-2">

    <span class="shrink-0 text-[12px] tabular-nums text-[#6a7282]">{{ charCount }} / {{ maxChars }}</span>

    <div class="relative h-1.5 min-w-[80px] flex-1 overflow-hidden rounded-full bg-[#e5e7eb]">

      <!-- Over the recommended length: the whole track turns red -->
      <div v-if="isOverLimit" class="seo-progress-error absolute inset-0 rounded-full"></div>

      <!-- Under it: a fixed red→green gradient, masked from the end by an
           overlay whose width is the REMAINING share. The gradient itself never
           moves, so the colour reached always reflects the same character count. -->
      <template v-else>

        <div class="seo-progress-bar absolute inset-0 rounded-full"></div>

        <!-- the mask must be the TRACK's colour: as a utility it inherits the
             #e5e7eb dark mapping, where a hard-coded light grey stayed bright white -->
        <div class="seo-progress-overlay absolute inset-y-0 end-0 rounded-e-full bg-[#e5e7eb]"
             :style="{ width: overlayWidth + '%' }"></div>
      </template>
    </div>
  </div>
</template>

<style scoped>
.seo-progress-bar {
  background: linear-gradient(
      to right,
      #e33e2b 0%,
      #f06818 18%,
      #fff 19%,
      #fff 19%,
      #f16b17 20%,
      #f1a104 38%,
      #fff 39%,
      #fff 39%,
      #f1a404 40%,
      #d9b507 58%,
      #fff 59%,
      #fff 59%,
      #d4b509 60%,
      #7bb02c 78%,
      #fff 79%,
      #fff 79%,
      #76ae2e 80%,
      #2da24c 100%
  );
}

.seo-progress-error {
  background: linear-gradient(
      to right,
      #e33d2a 0%,
      #e33d2a 18%,
      #fff 19%,
      #fff 19%,
      #e33d2a 20%,
      #e33d2a 38%,
      #fff 39%,
      #fff 39%,
      #e33d2a 40%,
      #e33d2a 58%,
      #fff 59%,
      #fff 59%,
      #e33d2a 60%,
      #e33d2a 78%,
      #fff 79%,
      #fff 79%,
      #e33d2a 80%,
      #e33d2a 100%
  );
}

.seo-progress-overlay {
  transition: width 0.15s ease-out;
}
</style>
