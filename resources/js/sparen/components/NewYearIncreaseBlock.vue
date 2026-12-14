<script setup lang="ts">
import { computed } from "vue";
import { TrendingUp } from "lucide-vue-next";
import type { BudgetItem, MonthlyBudget } from "../types";
import { formatReportingPeriodShort, reportingPeriodForMonth } from "../month";
import { newYearIncreases } from "../newYearIncreases";

const props = defineProps<{
  month: MonthlyBudget;
}>();

const emit = defineEmits<{
  adjust: [item: BudgetItem];
}>();

const rows = computed(() => newYearIncreases(props.month.items, props.month.monthId));
const periodLabel = computed(() => {
  if (props.month.periodStart && props.month.periodEnd) {
    return formatReportingPeriodShort({
      start: props.month.periodStart,
      end: props.month.periodEnd,
    });
  }

  return formatReportingPeriodShort(reportingPeriodForMonth(props.month));
});

function euro(amount: number) {
  return amount.toLocaleString("nl-NL", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
</script>

<template>
  <section
    v-if="rows.length > 0"
    class="bg-amber-950/40 border border-amber-700/50 rounded-2xl p-4"
    aria-label="Posten hoger dan berekend"
  >
    <div class="flex items-start gap-3">
      <div
        class="w-10 h-10 rounded-xl bg-amber-500/15 border border-amber-500/30 flex items-center justify-center text-amber-300 shrink-0"
      >
        <TrendingUp class="w-5 h-5" />
      </div>
      <div class="min-w-0 flex-1">
        <h2 class="text-sm font-bold text-amber-200">Hoger dan berekend · {{ periodLabel }}</h2>
        <p class="text-xs text-amber-200/80 mt-0.5">
          In de eerste maand van het jaar is het geboekte bedrag hoger dan de begroting. Pas de post
          aan voor de rest van het jaar.
        </p>
      </div>
    </div>
    <ul class="mt-3 space-y-2">
      <li
        v-for="row in rows"
        :key="row.item.id"
        class="flex flex-col gap-2 rounded-xl border border-amber-800/50 bg-slate-950/40 px-3 py-2 sm:flex-row sm:items-center"
      >
        <div class="min-w-0 flex-1">
          <p class="truncate text-sm font-semibold text-white">{{ row.item.name }}</p>
          <p class="text-[11px] text-slate-400">{{ row.item.group }}</p>
        </div>
        <dl class="grid grid-cols-3 gap-3 text-[11px] font-mono sm:shrink-0">
          <div>
            <dt class="text-slate-500">Berekend</dt>
            <dd class="text-slate-200">€ {{ euro(row.calculated) }}</dd>
          </div>
          <div>
            <dt class="text-slate-500">Geboekt</dt>
            <dd class="text-amber-200">€ {{ euro(row.booked) }}</dd>
          </div>
          <div>
            <dt class="text-slate-500">Verschil</dt>
            <dd class="text-amber-300">+€ {{ euro(row.difference) }}</dd>
          </div>
        </dl>
        <button
          type="button"
          class="shrink-0 rounded-lg border border-amber-600/50 bg-amber-500/15 px-3 py-1.5 text-xs font-semibold text-amber-100 hover:bg-amber-500/25"
          @click="emit('adjust', row.item)"
        >
          Aanpassen
        </button>
      </li>
    </ul>
  </section>
</template>
