import assert from "node:assert/strict";
import { test } from "node:test";
import { buildSync } from "esbuild";

const bundled = buildSync({
  entryPoints: [new URL("../../resources/js/sparen/newYearIncreases.ts", import.meta.url).pathname],
  bundle: true,
  write: false,
  platform: "node",
  format: "esm",
});
const { isFirstMonthOfYear, newYearIncreases } = await import(
  `data:text/javascript;base64,${Buffer.from(bundled.outputFiles[0].text).toString("base64")}`
);

const insurance = { id: "insurance", name: "Verzekering", group: "Verzekeringen", type: "uitgaven", estimated: 100, actual: 100.95, paidOrReceived: 115.96 };
const salary = { id: "salary", name: "Salaris", group: "Inkomsten", type: "inkomsten", estimated: 4000, actual: 3975.66, paidOrReceived: 4040.66 };
const rent = { id: "rent", name: "Huur", group: "Woning", type: "uitgaven", estimated: 900, actual: 900, paidOrReceived: 900 };
const saving = { id: "buffer", name: "Buffer", group: "Spaargeld", type: "sparen", estimated: 200, actual: 200, paidOrReceived: 250 };

test("only January is the first month of the reporting year", () => {
  assert.equal(isFirstMonthOfYear("jan"), true);
  assert.equal(isFirstMonthOfYear("dec"), false);
});

test("January lists income and expenses booked above the calculated budget", () => {
  const rows = newYearIncreases([insurance, salary, rent, saving], "jan");
  assert.deepEqual(rows.map((row) => row.item.id), ["salary", "insurance"]);
  assert.equal(rows[0].difference, 65);
  assert.equal(rows[1].difference, 15.01);
});

test("other months stay empty even when a booking exceeds the budget", () => {
  assert.deepEqual(newYearIncreases([insurance], "dec"), []);
});
