import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {
  skipReason, withEditor, tab, setView, treeItems, rowMenu, groupSel, itemSel, groupMenu, keyMenu, fullTree, previewReady, saveAndWait,
  beginDrag, dragItem, shot, readStructure, writeStructure,
} from './harness.mjs';
import { largeVault, readOnlyVault } from './fixtures.mjs';

const skip = skipReason();
const size = { width: 1680, height: 950 };

// ---------- files ----------
// the structure lives in the layer files: read it back from them, and write a document into all of them
const readLayout = readStructure;
const envFiles = (dir) => fs.readdirSync(dir).filter((file) => file.endsWith('.env')).sort();
const named = (document) => document.sections; // the structure document lists real groups only
const writeLayout = writeStructure;

/** {"Billing": [section level keys], "Billing / Gateway": [keys], ...} in document order. */
function placement(document) {
  const out = {};
  const walk = (items, parts) => {
    for (const item of items) {
      if (item.key) (out[parts.join(' / ')] ??= []).push(item.key);
      else {
        const here = [...parts, item.name ?? item.group];
        out[here.join(' / ')] ??= [];
        walk(item.items, here);
      }
    }
  };
  walk(document.sections, []);
  return out;
}

/** The names of all keys in document order. */
const flat = (document) => Object.values(placement(document)).flat();

/** The values of every layer (the entry lines without their comments), to prove that a structure-only save does not change any. */
function entryLines(dir) {
  return Object.fromEntries(fs.readdirSync(dir).filter((file) => file.endsWith('.env')).map((file) => [file, fs.readFileSync(path.join(dir, file), 'utf8').split('\n').filter((line) => /^(#~ )?[A-Z_0-9]+=/.test(line)).sort()]));
}

/** The expected layout after moving keys in front of `before` (or to the end) of a subsection. */
function moved(document, keys, destination, before = null) {
  const copy = structuredClone(document);
  const strip = (items) => {
    for (let i = items.length - 1; i >= 0; i--) {
      if (items[i].key && keys.includes(items[i].key)) items.splice(i, 1);
      else if (items[i].items) strip(items[i].items);
    }
  };
  const find = (items, parts) => {
    const [first, ...rest] = parts;
    const group = items.find((item) => (item.name ?? item.group) === first && item.items);
    return rest.length ? find(group.items, rest) : group;
  };
  const carried = keys.map((key) => ({ key, ...(findKey(document.sections, key)?.description ? { description: findKey(document.sections, key).description } : {}) }));
  strip(copy.sections);
  const group = find(copy.sections, destination.split(' / '));
  const at = before ? group.items.findIndex((item) => item.key === before) : group.items.length;
  group.items.splice(at, 0, ...carried);
  return copy;
}

function findKey(items, key) {
  for (const item of items) {
    if (item.key === key) return item;
    const inner = item.items && findKey(item.items, key);
    if (inner) return inner;
  }
  return null;
}

// ---------- page ----------
const queueNames = (page) => page.$$eval('#queue-list .q-name', (nodes) => nodes.map((n) => n.textContent));
const queueSize = (page) => page.$$eval('#queue-list li:not(.queue-empty)', (nodes) => nodes.length);
const labels = async (page) => (await treeItems(page)).map((i) => i.text);

async function expand(page, ...names) {
  for (const label of names) {
    const selector = await groupSel(page, label);
    if (await page.$eval(selector, (n) => n.getAttribute('aria-expanded')) === 'false') await page.click(selector);
  }
}

async function select(page, ...names) {
  for (const name of names) await page.click(itemSel('key:' + name) + ' .tree-check');
}

const selectedCount = (page) => page.$eval('#selection-status', (n) => n.textContent);

/** Keys in a group of the fully expanded tree, from fullTree(): the items below the group that are deeper than it. */
function below(tree, label) {
  const at = tree.findIndex(([, text]) => text === label);
  const out = [];
  for (let i = at + 1; i < tree.length && tree[i][0] > tree[at][0]; i++) out.push(tree[i][1]);
  return out;
}

async function moveDialog(page, destination, before = null) {
  await page.waitForSelector('#modal[open] select[aria-label="Destination group"]');
  const value = await page.$$eval('select[aria-label="Destination group"] option', (options, label) => options.find((o) => o.textContent === label)?.value, destination);
  assert.ok(value, 'no destination ' + destination);
  await page.select('select[aria-label="Destination group"]', value);
  if (before) {
    const position = await page.$$eval('select[aria-label="Position in group"] option', (options, label) => options.find((o) => o.textContent === label)?.value, 'Before ' + before);
    assert.ok(position, 'no position before ' + before);
    await page.select('select[aria-label="Position in group"]', position);
  }
  await page.click('#modal-body button[type=submit]');
  await page.waitForFunction(() => !document.querySelector('#modal').open);
}

/** Queues a move of the selection through the toolbar. */
async function moveSelected(page, destination, before = null) {
  await page.click('#move-selected');
  await moveDialog(page, destination, before);
}

async function undoEntry(page, index = 0) {
  await page.$$eval('#queue-list li', (items, at) => items[at].querySelector('button').click(), index);
}

async function addDraft(page, name) {
  await page.click('#add-btn');
  await page.type('#add-name', name);
  await page.select('#add-section', '');
  await page.click('#add-form button[type=submit]');
  await page.waitForFunction((n) => document.querySelector(`th.name[data-name="${n}"]`), {}, name);
}

async function setValue(page, name, column, value) {
  await tab(page, 'All');
  await page.click(`td[data-name="${name}"][data-col="${column}"] .val`);
  await page.waitForSelector('input[aria-label^="Value of"]');
  await page.$eval('input[aria-label^="Value of"]', (n) => n.select());
  await page.type('input[aria-label^="Value of"]', value);
  await page.keyboard.press('Enter');
}

async function enterStructure(page) {
  await setView(page, 'structure');
  const tree = await fullTree(page);
  await page.click('#collapse-all');
  return tree;
}

const notice = (page) => page.$eval('#problems .skipped-notice', (n) => n.textContent).catch(() => null);

// ---------- the acceptance scenario ----------
const DIGEST = ['DIGEST_HOST', 'GATEWAY_HOST', 'GATEWAY_PORT', 'BOUNCE_HOST', 'DIGEST_PORT', 'DIGEST_TIMEOUT', 'DIGEST_RETRIES', 'DIGEST_USER', 'DIGEST_REGION'];
const BATCH = ['GATEWAY_HOST', 'GATEWAY_PORT', 'BOUNCE_HOST'];

test('three selected variables from two groups are dragged into a collapsed subsection before a key: one entry, one Undo', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir, requests }) => {
    const initial = readLayout(dir);
    const original = await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Mail', 'Bounce');
    await select(page, ...BATCH);
    assert.equal(await selectedCount(page), '3 selected');
    assert.ok(!(await labels(page)).includes('DIGEST_PORT'), 'Digest starts collapsed');

    // a real mouse drag: Chrome starts it (dragstart, drag image) and puppeteer delivers the pointer events
    const drag = await beginDrag(page, itemSel('key:GATEWAY_HOST'));
    assert.equal(await page.$eval('.drag-label', (n) => n.textContent), '3 variables');
    assert.equal(await page.$$eval('#structure-tree .dragging', (n) => n.length), 3);
    await drag.over(await groupSel(page, 'Digest'));
    assert.equal(await page.$$eval('#structure-tree .drop-into', (n) => n.length), 1);
    await page.waitForFunction(() => document.querySelector('#structure-tree [data-id="key:DIGEST_PORT"]'), { timeout: 3000 }); // opened by the hover
    await drag.over(itemSel('key:DIGEST_PORT'), 0.25);
    assert.equal(await page.$$eval('#structure-tree .drop-line.drop-before', (n) => n.length), 1);
    await shot(page, 'pr2-drop-line');
    await drag.drop(itemSel('key:DIGEST_PORT'), 0.25);

    assert.equal(await page.$$eval('.drag-label, .drop-line, .drop-into, .dragging', (n) => n.length), 0);
    assert.equal(await queueSize(page), 1);
    assert.deepEqual(await queueNames(page), ['Move 3 variables to Mail / Digest']);
    const tree = await fullTree(page);
    assert.deepEqual(below(tree, 'Digest'), DIGEST);
    assert.equal(await selectedCount(page), '3 selected');

    await previewReady(page);
    const summary = await page.$eval('#modal-body .msg-list', (n) => n.textContent);
    assert.equal(summary, 'Move 3 variables → Mail / Digest (before DIGEST_PORT): GATEWAY_HOST (from Billing / Gateway), GATEWAY_PORT (from Billing / Gateway), BOUNCE_HOST (from Mail / Bounce)');
    await shot(page, 'pr2-move-preview');
    await saveAndWait(page);
    assert.deepEqual(requests.save[0].changes.map((c) => c.op), ['layout']);
    assert.deepEqual(Object.keys(requests.save[0].etags).sort(), envFiles(dir)); // the structure goes into every layer: every etag is sent
    const saved = readLayout(dir);
    assert.deepEqual(saved, moved(initial, BATCH, 'Mail / Digest', 'DIGEST_PORT'));
    assert.deepEqual(requests.save[0].changes[0].document, saved);
    assert.deepEqual(placement(saved)['Mail / Digest'], DIGEST);

    assert.equal(await queueSize(page), 0);
    assert.notDeepEqual(original, tree);
  });
  await withEditor(largeVault, size, async ({ page }) => {
    const original = await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Mail', 'Bounce', 'Digest');
    await select(page, ...BATCH);
    await dragItem(page, itemSel('key:GATEWAY_HOST'), itemSel('key:DIGEST_PORT'), 0.25);
    assert.equal(await queueSize(page), 1);
    assert.notDeepEqual(await fullTree(page), original);
    await undoEntry(page);
    assert.equal(await queueSize(page), 0);
    assert.deepEqual(await fullTree(page), original);
  });
});

test('the same task with the keyboard only', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir }) => {
    const initial = readLayout(dir);
    await setView(page, 'structure');
    const active = () => page.evaluate(() => document.activeElement?.dataset?.id ?? null);
    const ancestors = (key) => {
      const out = [];
      const walk = (items, parts) => {
        for (const item of items) {
          if (item.key === key) return parts;
          const found = item.items && walk(item.items, [...parts, item.name ?? item.group]);
          if (found) return found;
        }
        return null;
      };
      out.push(...walk(initial.sections, []));
      return out;
    };
    // walks down with the arrow keys; groups on the way are opened with ArrowRight
    async function walkTo(key) {
      const wanted = ancestors(key);
      for (let step = 0; step < 400; step++) {
        if (await active() === 'key:' + key) return;
        const [label, open] = await page.evaluate(() => {
          const node = document.activeElement;
          return [node.querySelector('.tree-label').textContent, node.getAttribute('aria-expanded')];
        });
        if (open === 'false' && wanted.includes(label)) await page.keyboard.press('ArrowRight');
        else await page.keyboard.press('ArrowDown');
      }
      throw new Error('could not reach ' + key);
    }
    await page.focus('#structure-tree [tabindex="0"]');
    await walkTo('GATEWAY_HOST');
    await page.keyboard.press('Space');
    await walkTo('GATEWAY_PORT');
    // Space on the checkbox of the row: Tab moves from the row into its checkbox
    await page.keyboard.press('Tab');
    assert.equal(await page.evaluate(() => document.activeElement.type), 'checkbox');
    await page.keyboard.press('Space');
    await page.keyboard.down('Shift');
    await page.keyboard.press('Tab');
    await page.keyboard.up('Shift');
    await walkTo('BOUNCE_HOST');
    await page.keyboard.press('Space');
    assert.equal(await selectedCount(page), '3 selected');
    assert.deepEqual(await page.$$eval('#structure-tree [aria-selected=true]', (n) => n.map((x) => x.dataset.id)), BATCH.map((k) => 'key:' + k));

    await page.keyboard.press('m');
    await page.waitForSelector('#modal[open] select[aria-label="Destination group"]');
    assert.equal(await page.$eval('#modal-title', (n) => n.textContent), 'Move 3 variables');
    assert.equal(await page.evaluate(() => document.activeElement.getAttribute('aria-label')), 'Destination group');
    await page.keyboard.type('Mail / Di');
    assert.equal(await page.$eval('select[aria-label="Destination group"]', (n) => n.selectedOptions[0].textContent), 'Mail / Digest');
    await page.keyboard.press('Tab');
    await page.keyboard.type('Before DIGEST_P');
    assert.equal(await page.$eval('select[aria-label="Position in group"]', (n) => n.selectedOptions[0].textContent), 'Before DIGEST_PORT');
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => !document.querySelector('#modal').open);

    assert.deepEqual(await queueNames(page), ['Move 3 variables to Mail / Digest']);
    // the focus is back in the tree, on the first moved variable
    assert.equal(await active(), 'key:GATEWAY_HOST');
    const tree = await fullTree(page);
    assert.deepEqual(below(tree, 'Digest'), DIGEST);
    await previewReady(page);
    await saveAndWait(page);
    assert.deepEqual(readLayout(dir), moved(initial, BATCH, 'Mail / Digest', 'DIGEST_PORT'));
  });
});

test('Move to… from a row menu moves the selection or just that row', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Mail', 'Digest');
    await select(page, 'GATEWAY_HOST', 'GATEWAY_PORT');
    await keyMenu(page, 'GATEWAY_PORT', 'Move to…');
    assert.equal(await page.$eval('#modal-title', (n) => n.textContent), 'Move 2 variables');
    await moveDialog(page, 'Mail / Digest');
    await keyMenu(page, 'DIGEST_USER', 'Move to…');
    assert.equal(await page.$eval('#modal-title', (n) => n.textContent), 'Move DIGEST_USER');
    await moveDialog(page, 'Billing / Gateway', 'GATEWAY_TIMEOUT');
    assert.deepEqual(await queueNames(page), ['Move 2 variables to Mail / Digest', 'Move DIGEST_USER']);
    const tree = await fullTree(page);
    const gateway = below(tree, 'Gateway');
    assert.equal(gateway.indexOf('DIGEST_USER'), gateway.indexOf('GATEWAY_TIMEOUT') - 1);
    assert.deepEqual(below(tree, 'Digest').slice(-2), ['GATEWAY_HOST', 'GATEWAY_PORT']);
  });
});

/** Saves a multi-line field (Enter adds a line, Ctrl+Enter saves). */
async function saveField(page) {
  await page.keyboard.down('Control');
  await page.keyboard.press('Enter');
  await page.keyboard.up('Control');
}

// ---------- undo ----------
test('Undo after a later description edit of a moved key keeps the description', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    const original = await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Mail', 'Bounce');
    await select(page, ...BATCH);
    await moveSelected(page, 'Mail / Digest', 'DIGEST_PORT');
    await expand(page, 'Digest');
    await page.click(itemSel('key:GATEWAY_PORT') + ' button[aria-label="Edit description of GATEWAY_PORT"]');
    await page.$eval('textarea[aria-label="Description of GATEWAY_PORT"]', (n) => n.select());
    await page.type('textarea[aria-label="Description of GATEWAY_PORT"]', 'Port of the payment gateway');
    await saveField(page);
    assert.deepEqual(await queueNames(page), ['Move 3 variables to Mail / Digest', 'Describe GATEWAY_PORT']);

    await undoEntry(page, 0);
    assert.deepEqual(await queueNames(page), ['Describe GATEWAY_PORT']);
    const tree = await fullTree(page);
    assert.deepEqual(tree.map(([level, text]) => [level, text]).filter(([, text]) => !BATCH.includes(text)), original.filter(([, text]) => !BATCH.includes(text)));
    assert.deepEqual(below(tree, 'Gateway').slice(0, 2), ['GATEWAY_HOST', 'GATEWAY_PORT']);
    assert.equal(await page.$eval(itemSel('key:GATEWAY_PORT') + ' .tree-description', (n) => n.textContent), 'Port of the payment gateway');
  });
});

test('Undo of a move keeps a later move that is anchored on a moved key', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Mail', 'Digest');
    await keyMenu(page, 'GATEWAY_HOST', 'Move to…');
    await moveDialog(page, 'Mail / Digest', 'DIGEST_HOST');
    // the second move is placed before the key that the first one moved
    await keyMenu(page, 'GATEWAY_PORT', 'Move to…');
    await moveDialog(page, 'Mail / Digest', 'GATEWAY_HOST');
    let digest = below(await fullTree(page), 'Digest');
    assert.deepEqual(digest.slice(0, 3), ['GATEWAY_PORT', 'GATEWAY_HOST', 'DIGEST_HOST']);
    assert.deepEqual(await queueNames(page), ['Move GATEWAY_HOST', 'Move GATEWAY_PORT']);

    await undoEntry(page, 0);
    assert.deepEqual(await queueNames(page), ['Move GATEWAY_PORT']);
    const tree = await fullTree(page);
    digest = below(tree, 'Digest');
    assert.deepEqual(digest.slice(0, 2), ['GATEWAY_PORT', 'DIGEST_HOST']); // fell back to the next neighbour
    assert.ok(!digest.includes('GATEWAY_HOST'));
    assert.equal(below(tree, 'Gateway')[0], 'GATEWAY_HOST');
  });
});

// ---------- a second session ----------
test('a second session removes the destination: Reload skips the whole batch and says why', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir, requests }) => {
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Mail', 'Bounce');
    await select(page, ...BATCH);
    await moveSelected(page, 'Mail / Digest', 'DIGEST_PORT');

    const document = readLayout(dir);
    document.sections.find((s) => s.name === 'Mail').items = document.sections.find((s) => s.name === 'Mail').items.filter((i) => i.group !== 'Digest');
    writeLayout(dir, document);

    await page.click('#preview-btn');
    await page.waitForFunction(() => document.querySelector('#modal-title').textContent === 'Conflict');
    assert.equal(requests.preview.length, 1);
    await page.click('#modal-reload');
    await page.waitForFunction(() => !document.querySelector('#modal').open && document.querySelector('#problems .skipped-notice'));

    const text = await notice(page);
    assert.match(text, /Move 3 variables to Mail \/ Digest/);
    assert.match(text, /destination "Mail \/ Digest" no longer exists/);
    assert.equal(await queueSize(page), 0, 'the whole batch is gone, not one variable of it');
    assert.equal(await page.$eval('#preview-btn', (n) => n.disabled), true);
    assert.ok(await page.$$eval('.toast', (nodes) => nodes.some((n) => n.textContent.startsWith('Skipped after reload'))));
    // the variables stay where the other session left them
    const tree = await fullTree(page);
    assert.ok(below(tree, 'Gateway').includes('GATEWAY_HOST'));
    assert.ok(below(tree, 'Bounce').includes('BOUNCE_HOST'));
    assert.equal(await page.$eval('#problems', (n) => n.hidden), false);
    await shot(page, 'pr2-skipped-notice');

    // the notice stays until it is dismissed
    await setView(page, 'variables');
    assert.ok(await notice(page));
    await page.click('#problems .skipped-notice button');
    assert.equal(await notice(page), null);
  });
});

test('a variable that another session moved elsewhere skips the batch and names the variable', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir }) => {
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Mail', 'Bounce');
    await select(page, ...BATCH);
    await moveSelected(page, 'Mail / Digest', 'DIGEST_PORT');
    await page.click('#clear-selection');
    await expand(page, 'Digest');
    await select(page, 'GATEWAY_USER');
    await moveSelected(page, 'Mail / Digest', 'DIGEST_HOST'); // a second batch that stays valid
    assert.equal(await queueSize(page), 2);

    writeLayout(dir, moved(readLayout(dir), ['GATEWAY_PORT'], 'Storage / Images'));
    await page.click('#preview-btn');
    await page.waitForFunction(() => document.querySelector('#modal-title').textContent === 'Conflict');
    await page.click('#modal-reload');
    await page.waitForFunction(() => document.querySelector('#problems .skipped-notice'));
    const text = await notice(page);
    assert.match(text, /GATEWAY_PORT: expected in "Billing \/ Gateway", now in "Storage \/ Images"/);
    // the first batch fails as a whole (GATEWAY_HOST and BOUNCE_HOST are not moved either), the second one is unaffected
    assert.equal(await queueSize(page), 1);
    assert.deepEqual(await queueNames(page), ['Move GATEWAY_USER']);
  });
});

test('a conflict caused by an unrelated layout change replays the batch silently', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir, requests }) => {
    const initial = readLayout(dir);
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Mail', 'Bounce');
    await select(page, ...BATCH);
    await moveSelected(page, 'Mail / Digest', 'DIGEST_PORT');

    const other = structuredClone(initial);
    other.sections.find((s) => s.name === 'Search').items[0].items[0].description = 'Edited by somebody else';
    writeLayout(dir, other);
    await page.click('#preview-btn');
    await page.waitForFunction(() => document.querySelector('#modal-title').textContent === 'Conflict');
    await page.click('#modal-reload');
    await page.waitForFunction(() => !document.querySelector('#modal').open);

    assert.equal(await notice(page), null);
    assert.equal(await queueSize(page), 1);
    // the preview of the first attempt is gone: it has to be made again
    assert.equal(await page.$eval('#preview-btn', (n) => n.disabled), false);
    await previewReady(page);
    assert.equal(requests.preview.length, 2);
    assert.notEqual(requests.preview[1].etags['default.env'], requests.preview[0].etags['default.env']);
    await saveAndWait(page);
    const saved = readLayout(dir);
    assert.deepEqual(placement(saved)['Mail / Digest'], DIGEST);
    assert.equal(saved.sections.find((s) => s.name === 'Search').items[0].items[0].description, 'Edited by somebody else');
  });
});

test('another key that moved on disk next to the batch does not break it', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir }) => {
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Mail', 'Bounce');
    await select(page, ...BATCH);
    await moveSelected(page, 'Mail / Digest', 'DIGEST_PORT');

    let other = moved(readLayout(dir), ['DIGEST_USER'], 'Mail / Bounce'); // a neighbour in the destination
    other = moved(other, ['GATEWAY_USER'], 'Billing / Refunds'); // a neighbour in a source
    writeLayout(dir, other);
    await page.click('#preview-btn');
    await page.waitForFunction(() => document.querySelector('#modal-title').textContent === 'Conflict');
    await page.click('#modal-reload');
    await page.waitForFunction(() => !document.querySelector('#modal').open);
    assert.equal(await notice(page), null);
    assert.equal(await queueSize(page), 1);
    await previewReady(page);
    await saveAndWait(page);
    const saved = placement(readLayout(dir));
    assert.deepEqual(saved['Mail / Digest'], ['DIGEST_HOST', ...BATCH, 'DIGEST_PORT', 'DIGEST_TIMEOUT', 'DIGEST_RETRIES', 'DIGEST_REGION']);
    assert.ok(saved['Mail / Bounce'].includes('DIGEST_USER'));
    assert.ok(saved['Billing / Refunds'].includes('GATEWAY_USER'));
  });
});

// ---------- new variables in a batch ----------
test('a draft that is discarded leaves the rest of its batch', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await addDraft(page, 'NEW_A');
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Unassigned');
    await select(page, 'NEW_A', 'GATEWAY_HOST');
    await moveSelected(page, 'Mail / Digest');
    assert.deepEqual(await queueNames(page), ['Move 2 variables to Mail / Digest']);
    assert.ok(below(await fullTree(page), 'Digest').includes('NEW_A'));

    await setView(page, 'variables');
    await tab(page, 'All');
    await rowMenu(page, 'NEW_A', 'Discard draft');
    assert.deepEqual(await queueNames(page), ['Move GATEWAY_HOST']);
    await setView(page, 'structure');
    const tree = await fullTree(page);
    assert.ok(!tree.some(([, text]) => text === 'NEW_A'));
    assert.equal(below(tree, 'Digest').at(-1), 'GATEWAY_HOST');
    assert.equal(await selectedCount(page), '1 selected'); // the discarded draft left the selection
  });
});

test('a batch with two drafts of which one has a value saves only that one and keeps the other queued', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir, requests }) => {
    await addDraft(page, 'NEW_A');
    await addDraft(page, 'NEW_B');
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Unassigned');
    await select(page, 'NEW_A', 'NEW_B', 'GATEWAY_HOST');
    await moveSelected(page, 'Mail / Digest', 'DIGEST_PORT');
    assert.equal(await queueSize(page), 1);
    assert.equal(await page.$eval('#preview-btn', (n) => n.disabled), false); // the defined key is a change of its own

    await setView(page, 'variables');
    await setValue(page, 'NEW_A', 'default', 'on');
    await previewReady(page);
    const body = requests.preview[0];
    assert.deepEqual(body.changes.filter((c) => c.op === 'set').map((c) => c.name), ['NEW_A']);
    const document = body.changes.find((c) => c.op === 'layout').document;
    assert.deepEqual(placement(document)['Mail / Digest'].slice(0, 4), ['DIGEST_HOST', 'GATEWAY_HOST', 'NEW_A', 'DIGEST_PORT']);
    assert.ok(!flat(document).includes('NEW_B'));
    await saveAndWait(page);

    assert.match(fs.readFileSync(path.join(dir, 'default.env'), 'utf8'), /^NEW_A=on$/m);
    assert.ok(!fs.readFileSync(path.join(dir, 'default.env'), 'utf8').includes('NEW_B'));
    assert.deepEqual(placement(readLayout(dir))['Mail / Digest'].slice(0, 4), ['DIGEST_HOST', 'GATEWAY_HOST', 'NEW_A', 'DIGEST_PORT']);
    assert.deepEqual(await queueNames(page), ['Move NEW_B']);
    await setView(page, 'structure');
    assert.ok(below(await fullTree(page), 'Digest').includes('NEW_B'));
    // it is still a draft: nothing of it goes into the next preview
    assert.equal(await page.$eval('#preview-btn', (n) => n.disabled), true);
  });
});

// ---------- saving ----------
test('values and structure are saved together; structure alone changes no value of any layer', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir, requests }) => {
    const initial = readLayout(dir);
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway');
    await select(page, 'GATEWAY_HOST', 'GATEWAY_PORT');
    await moveSelected(page, 'Mail / Digest');
    await setView(page, 'variables');
    await setValue(page, 'GATEWAY_HOST', 'production', 'pay2.example.test');
    await previewReady(page);
    assert.deepEqual(requests.preview[0].changes.map((c) => c.op).sort(), ['layout', 'set']);
    assert.deepEqual(Object.keys(requests.preview[0].etags).sort(), envFiles(dir));
    await saveAndWait(page);
    assert.deepEqual(requests.save[0].changes.map((c) => c.op).sort(), ['layout', 'set']);
    assert.match(fs.readFileSync(path.join(dir, 'production.env'), 'utf8'), /GATEWAY_HOST=pay2\.example\.test/);
    assert.deepEqual(readLayout(dir), moved(initial, ['GATEWAY_HOST', 'GATEWAY_PORT'], 'Mail / Digest'));

    // structure alone
    const files = entryLines(dir);
    await setView(page, 'structure');
    await expand(page, 'Billing', 'Gateway');
    await select(page, 'GATEWAY_TIMEOUT');
    await page.click('#clear-selection'); // clears the selection that is still there from before
    await select(page, 'GATEWAY_TIMEOUT');
    await page.click('#move-selected');
    await moveDialog(page, 'Billing / Refunds');
    await previewReady(page);
    await saveAndWait(page);
    assert.deepEqual(requests.save[1].changes.map((c) => c.op), ['layout']);
    assert.deepEqual(Object.keys(requests.save[1].etags).sort(), envFiles(dir));
    assert.deepEqual(entryLines(dir), files);
    assert.ok(placement(readLayout(dir))['Billing / Refunds'].includes('GATEWAY_TIMEOUT'));
  });
});

test('a destination renamed after the move is saved under its new name', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir }) => {
    const initial = readLayout(dir);
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway');
    await select(page, 'GATEWAY_HOST', 'GATEWAY_PORT');
    await moveSelected(page, 'Mail / Digest', 'DIGEST_PORT');
    await groupMenu(page, 'Digest', 'Rename');
    await page.$eval('input[aria-label="Name of Digest"]', (n) => n.select());
    await page.type('input[aria-label="Name of Digest"]', 'Summary');
    await page.keyboard.press('Enter');
    assert.deepEqual(await queueNames(page), ['Move 2 variables to Mail / Digest', 'Rename Digest']);
    await previewReady(page);
    await saveAndWait(page);
    const saved = readLayout(dir);
    const expected = moved(initial, ['GATEWAY_HOST', 'GATEWAY_PORT'], 'Mail / Digest', 'DIGEST_PORT');
    expected.sections.find((s) => s.name === 'Mail').items.find((i) => i.group === 'Digest').group = 'Summary';
    assert.deepEqual(saved, expected);
  });
});

// ---------- places that do nothing ----------
test('drops that change nothing queue nothing', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway');
    // every drop is a real one (the pointer shows a drop position) and still queues nothing
    const noop = async (from, to, at) => {
      const drag = await beginDrag(page, from);
      await drag.over(to, at);
      assert.equal(await page.$$eval('.drop-line, .drop-into', (n) => n.length), 1, 'a drop position is shown');
      await drag.drop(to, at);
      assert.equal(await queueSize(page), 0, 'drop on ' + to + ' at ' + at);
    };
    // in place: the upper and the lower half of the variable itself
    await noop(itemSel('key:GATEWAY_PORT'), itemSel('key:GATEWAY_PORT'), 0.25);
    await noop(itemSel('key:GATEWAY_PORT'), itemSel('key:GATEWAY_PORT'), 0.75);
    // already the last one of its group: onto the header (= the end) and below itself
    await noop(itemSel('key:GATEWAY_LIMIT'), await groupSel(page, 'Gateway'), 0.5);
    await noop(itemSel('key:GATEWAY_LIMIT'), itemSel('key:GATEWAY_LIMIT'), 0.75);
    // directly before the key that follows it, and directly after the one before it
    await noop(itemSel('key:GATEWAY_PORT'), itemSel('key:GATEWAY_TIMEOUT'), 0.25);
    await noop(itemSel('key:GATEWAY_TIMEOUT'), itemSel('key:GATEWAY_PORT'), 0.75);
    // a contiguous selection dropped before the key that follows it
    await select(page, 'GATEWAY_PORT', 'GATEWAY_TIMEOUT');
    await noop(itemSel('key:GATEWAY_PORT'), itemSel('key:GATEWAY_RETRIES'), 0.25);
    assert.equal(await page.$eval('#queue-panel', (n) => n.hidden), true);
    assert.equal(await page.$eval('#preview-btn', (n) => n.disabled), true);
    // through the dialog as well
    await keyMenu(page, 'GATEWAY_LIMIT', 'Move to…');
    await moveDialog(page, 'Billing / Gateway');
    assert.equal(await queueSize(page), 0);
    // while a real change still queues
    await dragItem(page, itemSel('key:GATEWAY_PORT'), itemSel('key:GATEWAY_RETRIES'), 0.75);
    assert.equal(await queueSize(page), 1);
  });
});

test('dropping before one of the moved variables anchors the batch on the next one that stays', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir }) => {
    const initial = readLayout(dir);
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway');
    await select(page, 'GATEWAY_PORT', 'GATEWAY_RETRIES');
    await dragItem(page, itemSel('key:GATEWAY_PORT'), itemSel('key:GATEWAY_RETRIES'), 0.25);
    assert.equal(await queueSize(page), 1);
    assert.deepEqual(below(await fullTree(page), 'Gateway'), ['GATEWAY_HOST', 'GATEWAY_TIMEOUT', 'GATEWAY_PORT', 'GATEWAY_RETRIES', 'GATEWAY_USER', 'GATEWAY_REGION', 'GATEWAY_MODE', 'GATEWAY_LIMIT']);
    await previewReady(page);
    assert.match(await page.$eval('#modal-body .msg-list', (n) => n.textContent), /\(before GATEWAY_USER\)/);
    await saveAndWait(page);
    assert.deepEqual(readLayout(dir), moved(initial, ['GATEWAY_PORT', 'GATEWAY_RETRIES'], 'Billing / Gateway', 'GATEWAY_USER'));
  });
});

// ---------- drag details ----------
test('a drag that ends without a drop (Escape) cleans up and queues nothing', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Mail');
    await select(page, 'GATEWAY_HOST', 'GATEWAY_PORT');
    const drag = await beginDrag(page, itemSel('key:GATEWAY_HOST'));
    assert.equal(await page.$$eval('.drag-label', (n) => n.length), 1);
    await drag.over(itemSel('key:GATEWAY_USER'), 0.25);
    assert.equal(await page.$$eval('.drop-line', (n) => n.length), 1);
    await drag.over(await groupSel(page, 'Digest')); // arms the hover timer of the collapsed group
    await drag.cancel();
    assert.equal(await page.$$eval('.drag-label, .drop-line, .drop-into, .dragging', (n) => n.length), 0);
    await new Promise((resolve) => setTimeout(resolve, 800)); // the cancelled drag must not open the group afterwards
    assert.equal(await page.$eval(await groupSel(page, 'Digest'), (n) => n.getAttribute('aria-expanded')), 'false');
    assert.equal(await queueSize(page), 0);
    assert.equal(await selectedCount(page), '2 selected');
  });
});

test('a collapsed group opens after 600 ms of hovering, not before and not after leaving', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Mail');
    const digest = await groupSel(page, 'Digest');
    const bounce = await groupSel(page, 'Bounce');
    const open = (selector) => page.$eval(selector, (n) => n.getAttribute('aria-expanded') === 'true');
    const drag = await beginDrag(page, itemSel('key:GATEWAY_HOST'));
    await drag.over(digest);
    await new Promise((resolve) => setTimeout(resolve, 300));
    assert.equal(await open(digest), false);
    await drag.over(bounce); // leaving resets the timer of the first group
    await new Promise((resolve) => setTimeout(resolve, 400));
    assert.equal(await open(await groupSel(page, 'Digest')), false);
    assert.equal(await open(bounce), false);
    await new Promise((resolve) => setTimeout(resolve, 400));
    assert.equal(await open(await groupSel(page, 'Bounce')), true);
    assert.equal(await open(await groupSel(page, 'Digest')), false);
    await drag.cancel();
  });
});

test('the tree scrolls while a drag rests near its edge', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await setView(page, 'structure');
    await page.click('#expand-all');
    // Count the page's own scrollTop writes: headless Chrome also autoscrolls natively during an intercepted drag,
    // so the scroll position alone cannot tell whether the editor scrolls and stops.
    await page.evaluate(() => {
      const tree = document.querySelector('#structure-tree');
      const native = Object.getOwnPropertyDescriptor(Element.prototype, 'scrollTop');
      window.__treeWrites = { down: 0, up: 0 };
      Object.defineProperty(tree, 'scrollTop', { configurable: true, get() { return native.get.call(this); },
        set(value) { window.__treeWrites[value > native.get.call(this) ? 'down' : 'up']++; native.set.call(this, value); } });
    });
    const writes = () => page.evaluate(() => ({ ...window.__treeWrites }));
    const drag = await beginDrag(page, itemSel('key:BILLING_CURRENCY'));
    const box = await page.$eval('#structure-tree', (n) => { const r = n.getBoundingClientRect(); return { x: r.x + 200, bottom: r.bottom, top: r.top }; });
    await drag.moveTo({ x: box.x, y: box.bottom - 10 });
    await page.waitForFunction(() => window.__treeWrites.down > 5, { timeout: 5000 }).catch(() => {});
    assert.ok((await writes()).down > 5, 'the editor scrolls down near the bottom edge');
    await drag.moveTo({ x: box.x, y: box.top + 10 });
    await page.waitForFunction(() => window.__treeWrites.up > 5, { timeout: 5000 }).catch(() => {});
    assert.ok((await writes()).up > 5, 'the editor scrolls up near the top edge');
    await drag.cancel();
    const rest = await writes();
    await new Promise((resolve) => setTimeout(resolve, 300));
    assert.deepEqual(await writes(), rest, 'the editor stops scrolling with the drag');
  });
});

// ---------- groups ----------
test('Move up and Move down reorder groups inside their parent', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir }) => {
    await setView(page, 'structure');
    const sections = async () => (await treeItems(page)).filter((i) => i.level === 1).map((i) => i.text);
    assert.deepEqual((await sections()).slice(0, 3), ['Billing', 'Mail', 'Storage']);
    await groupMenu(page, 'Mail', 'Move up');
    assert.deepEqual((await sections()).slice(0, 3), ['Mail', 'Billing', 'Storage']);
    assert.deepEqual(await queueNames(page), ['Move Mail']);
    await groupMenu(page, 'Billing', 'Move down');
    assert.deepEqual((await sections()).slice(0, 3), ['Mail', 'Storage', 'Billing']);
    // the first group cannot move up, the last one cannot move down
    for (const [label, item, disabled] of [['Mail', 'Move up', true], ['Mail', 'Move down', false], ['Unassigned', null, null]]) {
      if (!item) { assert.equal(await page.$(`${await groupSel(page, label)} .menu-trigger`), null); continue; }
      const state = await page.evaluate((selector, text) => [...document.querySelectorAll(selector + ' .action-popover button')].find((b) => b.textContent === text).disabled, await groupSel(page, label), item);
      assert.equal(state, disabled, label + ' ' + item);
    }
    await expand(page, 'Billing');
    await groupMenu(page, 'Refunds', 'Move up');
    await previewReady(page);
    await saveAndWait(page);
    const saved = readLayout(dir);
    assert.deepEqual(named(saved).map((s) => s.name).slice(0, 3), ['Mail', 'Storage', 'Billing']);
    assert.deepEqual(saved.sections.find((s) => s.name === 'Billing').items.map((i) => i.group ?? i.key), ['BILLING_CURRENCY', 'BILLING_TAX_MODE', 'Gateway', 'Refunds', 'Invoices']);
  });
});

test('group headers are dragged within their parent only', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await setView(page, 'structure');
    await expand(page, 'Billing');
    const level2 = async () => {
      const items = await treeItems(page);
      const start = items.findIndex((i) => i.text === 'Billing');
      const end = items.findIndex((i, at) => at > start && i.level === 1);
      return items.slice(start + 1, end).filter((i) => i.level === 2).map((i) => i.text);
    };
    assert.deepEqual(await level2(), ['BILLING_CURRENCY', 'BILLING_TAX_MODE', 'Gateway', 'Invoices', 'Refunds']);
    await dragItem(page, await groupSel(page, 'Refunds'), await groupSel(page, 'Invoices'), 0.25);
    assert.deepEqual(await level2(), ['BILLING_CURRENCY', 'BILLING_TAX_MODE', 'Gateway', 'Refunds', 'Invoices']);
    assert.deepEqual(await queueNames(page), ['Move Billing / Refunds']);
    // a section can be dropped after another section
    await dragItem(page, await groupSel(page, 'Billing'), await groupSel(page, 'Mail'), 0.75);
    assert.deepEqual((await treeItems(page)).filter((i) => i.level === 1).map((i) => i.text).slice(0, 2), ['Mail', 'Billing']);
    // a subsection over the middle of a section header goes into that section (a move across, see regroup.test.mjs), over its edges it becomes a section
    const drag = await beginDrag(page, await groupSel(page, 'Invoices'));
    await drag.over(await groupSel(page, 'Mail'));
    assert.equal(await page.$$eval('.drop-into', (n) => n.length), 1);
    await drag.over(await groupSel(page, 'Refunds'), 0.75);
    assert.equal(await page.$$eval('.drop-line.drop-after', (n) => n.length), 1);
    await drag.cancel();
    assert.equal(await queueSize(page), 2);
  });
});

test('groups are added, renamed and removed in the Structure view', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page, dir, requests }) => {
    await setView(page, 'structure');
    await expand(page, 'Billing');
    await page.click('#add-section-btn');
    await page.type('input[aria-label="New section name"]', 'Archive');
    await page.keyboard.press('Enter');
    assert.ok((await treeItems(page)).some((i) => i.text === 'Archive' && i.level === 1));
    await groupMenu(page, 'Search', 'Add subsection');
    await page.type('input[aria-label="New subsection of Search"]', 'Fresh');
    await page.keyboard.press('Enter');
    await groupMenu(page, 'Mail', 'Rename');
    await page.$eval('input[aria-label="Name of Mail"]', (n) => n.select());
    await page.type('input[aria-label="Name of Mail"]', 'Messaging');
    await page.keyboard.press('Enter');
    assert.deepEqual(await queueNames(page), ['Create Archive', 'Create Fresh', 'Rename Mail']);
    // only a section can take a subsection, and only an empty group can be removed
    const disabled = (label, text) => groupSel(page, label).then((selector) => page.evaluate((s, t) => [...document.querySelectorAll(s + ' .action-popover button')].find((b) => b.textContent === t)?.disabled ?? null, selector, text));
    assert.equal(await disabled('Gateway', 'Add subsection'), null);
    assert.equal(await disabled('Search', 'Remove empty group'), true);
    assert.equal(await disabled('Archive', 'Remove empty group'), false);
    await previewReady(page);
    await saveAndWait(page);
    const saved = readLayout(dir);
    assert.ok(saved.sections.some((s) => s.name === 'Archive' && s.items.length === 0));
    assert.ok(saved.sections.find((s) => s.name === 'Search').items.some((i) => i.group === 'Fresh'));
    assert.ok(saved.sections.some((s) => s.name === 'Messaging'));
    assert.equal(requests.save.length, 1);

    await groupMenu(page, 'Archive', 'Remove empty group');
    assert.ok(!(await labels(page)).includes('Archive'));
    await previewReady(page);
    await saveAndWait(page);
    assert.ok(!readLayout(dir).sections.some((s) => s.name === 'Archive'));
  });
});

test('a read-only layout has no selection, drag or edit actions in the Structure view', { skip }, async () => {
  await withEditor(readOnlyVault, size, async ({ page }) => {
    await setView(page, 'structure');
    await expand(page, 'Mail');
    assert.ok((await labels(page)).includes('MAIL_FROM'));
    assert.equal(await page.$$eval('#structure-tree .tree-check, #structure-tree .menu-trigger, #structure-tree [draggable=true]', (n) => n.length), 0);
    assert.equal(await page.$eval('#add-section-btn', (n) => n.hidden), true);
    assert.match(await page.$eval('#structure-reason', (n) => n.textContent), /^production\.env: .*several lines/);
    await page.focus(itemSel('key:MAIL_FROM'));
    await page.keyboard.press('Space');
    await page.keyboard.press('m');
    assert.equal(await page.$eval('#modal', (n) => n.open), false);
    assert.equal(await selectedCount(page), '');
    assert.equal(await page.$eval('#clear-selection', (n) => n.hidden), true);
  });
});

test('the Variables view no longer edits groups, but still edits descriptions and moves one variable', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await tab(page, 'Billing');
    assert.equal(await page.$$eval('#grid-wrap [draggable=true], .layout-heading-label, .layout-heading-actions, .layout-drag', (n) => n.length), 0);
    assert.equal(await page.$$eval('#section-tabs [draggable=true]', (n) => n.length), 0);
    assert.equal(await page.$eval('tr.section th .group-label', (n) => n.textContent), 'Billing');
    // the only control of a heading is Add variable
    assert.deepEqual(await page.$$eval('tr.section button, tr.subsection button', (n) => [...new Set(n.map((b) => b.textContent))]), ['Add variable']);
    assert.equal(await page.$$eval('button.group-add', (n) => n.filter((b) => b.textContent === '+').length), 0);
    // descriptions stay editable
    await page.evaluate(() => document.querySelector('td.description button[aria-label="Edit description of GATEWAY_PORT"]').click());
    await page.$eval('textarea[aria-label="Description of GATEWAY_PORT"]', (n) => n.select());
    await page.type('textarea[aria-label="Description of GATEWAY_PORT"]', 'Port');
    await saveField(page);
    assert.deepEqual(await queueNames(page), ['Describe GATEWAY_PORT']);
    // Move to… for one variable
    await rowMenu(page, 'GATEWAY_HOST', 'Move to…');
    assert.equal(await page.$eval('#modal-title', (n) => n.textContent), 'Move GATEWAY_HOST');
    await moveDialog(page, 'Mail / Digest');
    assert.deepEqual(await queueNames(page), ['Describe GATEWAY_PORT', 'Move GATEWAY_HOST']);
  });
});

test('the selection survives find, a view switch and a re-render', { skip }, async () => {
  await withEditor(largeVault, size, async ({ page }) => {
    await enterStructure(page);
    await expand(page, 'Billing', 'Gateway', 'Mail', 'Bounce');
    await select(page, 'GATEWAY_HOST', 'BOUNCE_HOST');
    await page.click('#find-btn');
    await page.type('#find-input', 'digest');
    assert.equal(await selectedCount(page), '2 selected');
    await page.keyboard.press('Escape');
    await setView(page, 'variables');
    await setView(page, 'structure');
    assert.equal(await selectedCount(page), '2 selected');
    assert.deepEqual(await page.$$eval('#structure-tree .tree-check:checked', (n) => n.length), 2);
    await page.click('#collapse-all');
    await page.click('#expand-all');
    assert.equal(await page.$$eval('#structure-tree [aria-selected=true]', (n) => n.length), 2);
    await page.click('#clear-selection');
    assert.equal(await selectedCount(page), '');
    assert.equal(await page.$$eval('#structure-tree .tree-check:checked', (n) => n.length), 0);
  });
});
