import assert from "node:assert/strict";
import { test } from "node:test";
import { buildSync } from "esbuild";

const bundled = buildSync({
  entryPoints: [new URL("../../resources/js/sparen/forecastNavigation.ts", import.meta.url).pathname],
  bundle: true,
  write: false,
  platform: "node",
  format: "esm",
});
const { forecastYearsAfter, appendMonthsThrough, limitToPrimaryOrForecast } = await import(
  `data:text/javascript;base64,${Buffer.from(bundled.outputFiles[0].text).toString("base64")}`
);

const month = (monthId, year) => ({ monthId, year, monthName: monthId, items: [] });

test("an applied forecast asks for each following year through its last month", () => {
  assert.deepEqual(forecastYearsAfter(2026, "2027-12"), [2027]);
  assert.deepEqual(forecastYearsAfter(2026, "2028-04"), [2027, 2028]);
  assert.deepEqual(forecastYearsAfter(2026, "2026-12"), []);
  assert.deepEqual(forecastYearsAfter(2026, null), []);
});

test("only forecast months beyond the current year are appended", () => {
  const current = [month("dec", 2026)];
  const incoming = [month("jan", 2027), month("feb", 2027), month("mrt", 2027)];
  assert.deepEqual(
    appendMonthsThrough(current, incoming, "2027-02").map((entry) => `${entry.year}-${entry.monthId}`),
    ["2026-dec", "2027-jan", "2027-feb"],
  );
});

test("months past a removed forecast are dropped", () => {
  const months = [month("dec", 2026), month("jan", 2027)];
  assert.deepEqual(
    limitToPrimaryOrForecast(months, 2026, null).map((entry) => entry.year),
    [2026],
  );
});
