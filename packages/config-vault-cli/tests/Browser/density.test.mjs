import { test } from 'node:test';
import assert from 'node:assert/strict';
import { skipReason, withEditor, tab } from './harness.mjs';
import { densityVault } from './fixtures.mjs';

test('Variables shows at least 25 rows and 6 layer columns at 1680x950', { skip: skipReason() }, async () => {
  await withEditor(densityVault, { width: 1680, height: 950 }, async ({ page }) => {
    await tab(page, 'All');
    const sizes = await page.evaluate(() => {
      const wrap = document.querySelector('#grid-wrap');
      const area = wrap.getBoundingClientRect();
      const head = document.querySelector('#grid thead').getBoundingClientRect();
      const rows = [...document.querySelectorAll('tr')].filter((row) => row.querySelector('th[scope=row]'));
      const cells = [...rows[0].querySelectorAll('td.cell-td')];
      return {
        total: rows.length,
        rows: rows.filter((row) => { const b = row.getBoundingClientRect(); return b.top >= head.bottom && b.bottom <= area.top + wrap.clientHeight; }).length,
        layers: cells.filter((cell) => { const b = cell.getBoundingClientRect(); return b.left >= area.left && b.right <= area.left + wrap.clientWidth + 1; }).length,
      };
    });
    assert.equal(sizes.total, 40);
    assert.ok(sizes.rows >= 25, `fully visible rows: ${sizes.rows}`);
    assert.ok(sizes.layers >= 6, `fully visible layers: ${sizes.layers}`);
  });
});
