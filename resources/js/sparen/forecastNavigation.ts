import type { MonthlyBudget } from "./types";
import { MONTH_ID_TO_NUMBER } from "./month";

export function budgetMonthKey(month: Pick<MonthlyBudget, "monthId" | "year">): string {
  return `${month.year}-${MONTH_ID_TO_NUMBER[month.monthId] ?? "01"}`;
}

export function sortBudgetMonths(months: MonthlyBudget[]): MonthlyBudget[] {
  return [...months].sort((left, right) => budgetMonthKey(left).localeCompare(budgetMonthKey(right)));
}

export function replaceBudgetYears(current: MonthlyBudget[], incoming: MonthlyBudget[]): MonthlyBudget[] {
  const years = new Set(incoming.map((month) => month.year));

  return sortBudgetMonths([...current.filter((month) => !years.has(month.year)), ...incoming]);
}

/** Extra jaren lopen tot en met de laatste maand van een doorgevoerde prognose. */
export function forecastYearsAfter(primaryYear: number, throughMonth: string | null): number[] {
  if (!throughMonth) {
    return [];
  }

  const throughYear = Number(throughMonth.slice(0, 4));
  const years: number[] = [];
  for (let year = primaryYear + 1; year <= throughYear; year++) {
    years.push(year);
  }

  return years;
}

export function appendMonthsThrough(
  current: MonthlyBudget[],
  incoming: MonthlyBudget[],
  throughMonth: string,
): MonthlyBudget[] {
  return replaceBudgetYears(
    current,
    incoming.filter((month) => budgetMonthKey(month) <= throughMonth),
  );
}

export function limitToPrimaryOrForecast(
  months: MonthlyBudget[],
  primaryYear: number,
  throughMonth: string | null,
): MonthlyBudget[] {
  if (!throughMonth) {
    return months.filter((month) => month.year <= primaryYear);
  }

  return months.filter((month) => month.year <= primaryYear || budgetMonthKey(month) <= throughMonth);
}
