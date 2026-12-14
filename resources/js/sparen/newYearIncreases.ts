import type { BudgetItem } from "./types";
import { roundMoney } from "./allocations";
import { hasBudget } from "./kpiBreakdown";

export interface NewYearIncrease {
  item: BudgetItem;
  calculated: number;
  booked: number;
  difference: number;
}

/** Januari (15 jan – 14 feb) is de eerste maand van het rapportagejaar. */
export function isFirstMonthOfYear(monthId: string): boolean {
  return monthId === "jan";
}

/**
 * Posten waarvan het geboekte bedrag in januari hoger is dan de berekende begroting.
 * Sparen blijft erbuiten: een hogere inleg is geen jaarlijkse prijsverhoging.
 */
export function newYearIncreases(items: BudgetItem[], monthId: string): NewYearIncrease[] {
  if (!isFirstMonthOfYear(monthId)) {
    return [];
  }

  return items
    .filter((item) => item.type !== "sparen" && hasBudget(item))
    .map((item) => {
      const calculated = roundMoney(item.actual);
      const booked = roundMoney(item.paidOrReceived);

      return {
        item,
        calculated,
        booked,
        difference: roundMoney(booked - calculated),
      };
    })
    .filter((row) => row.difference >= 0.01)
    .sort((a, b) => b.difference - a.difference || a.item.name.localeCompare(b.item.name, "nl"));
}
