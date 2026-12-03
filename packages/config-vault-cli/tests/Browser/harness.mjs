// Shared helpers of the browser tests: a real `config-vault edit` server plus headless Chrome (puppeteer-core).
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { renderLayer } from './fixtures.mjs';

export const cliDir = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const CHROME_CANDIDATES = [
  process.env.CHROME_PATH,
  '/usr/bin/google-chrome',
  '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
].filter(Boolean);

export const chromePath = CHROME_CANDIDATES.find((candidate) => fs.existsSync(candidate)) ?? null;

/** A reason to skip the browser tests, or false when everything needed is there. In CI a missing tool is an error. */
export function skipReason() {
  let reason = false;
  if (!chromePath) reason = 'Google Chrome not found (set CHROME_PATH)';
  else if (!process.env.EDITOR_BINARY && !fs.existsSync(path.join(cliDir, 'vendor/autoload.php'))) {
    reason = 'packages/config-vault-cli/vendor is missing (run composer install there)';
  }
  if (reason && process.env.CI) throw new Error('Browser tests cannot run in CI: ' + reason);
  return reason;
}

export function tempDir(prefix = 'vault-editor-') {
  return fs.mkdtempSync(path.join(os.tmpdir(), prefix));
}

/** Starts `config-vault edit` on a random port and resolves with the one-time URL. */
export async function startEditor(vaultDir) {
  const args = ['edit', '--vault-dir=' + vaultDir, '--port=0'];
  const [command, full] = process.env.EDITOR_BINARY
    ? [process.env.EDITOR_BINARY, args]
    : [process.env.PHP || 'php', [path.join(cliDir, 'config-vault'), ...args]];
  const child = spawn(command, full, { cwd: cliDir, stdio: ['ignore', 'pipe', 'pipe'] });
  let output = '';
  const url = await new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('editor did not print its URL:\n' + output)), 20_000);
    const onData = (chunk) => {
      output += chunk;
      const found = output.match(/http:\/\/127\.0\.0\.1:\d+\/\?token=[\w-]+/);
      if (found) { clearTimeout(timer); resolve(found[0]); }
    };
    child.stdout.on('data', onData);
    child.stderr.on('data', onData);
    child.once('exit', () => { clearTimeout(timer); reject(new Error('editor ended early:\n' + output)); });
  });
  return { url, stop: () => child.kill() };
}

/**
 * Starts an editor on the vault and opens it in Chrome.
 * `requests.preview` / `requests.save` collect the JSON bodies posted to /api/preview and /api/save.
 */
export async function openEditor(vaultDir, { width = 1680, height = 950 } = {}) {
  const { default: puppeteer } = await import('puppeteer-core');
  const server = await startEditor(vaultDir);
  let browser;
  try {
    browser = await puppeteer.launch({ executablePath: chromePath, args: ['--no-sandbox'] });
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    const requests = { preview: [], save: [] };
    page.on('request', (request) => {
      const kind = { '/api/preview': 'preview', '/api/save': 'save' }[new URL(request.url()).pathname];
      if (kind && request.method() === 'POST') requests[kind].push(JSON.parse(request.postData()));
    });
    await page.setViewport({ width, height });
    await page.goto(server.url);
    await page.waitForSelector('th.name[scope=row]');
    return {
      page, requests, errors,
      close: async () => { await browser.close(); server.stop(); },
    };
  } catch (error) {
    await browser?.close();
    server.stop();
    throw error;
  }
}

/** Runs body with an open editor and always cleans up (browser, server, vault directory). */
export async function withEditor(makeVault, options, body) {
  const dir = tempDir();
  makeVault(dir);
  const editor = await openEditor(dir, options);
  try {
    await body({ ...editor, dir });
    if (editor.errors.length) throw new Error('page errors: ' + editor.errors.join('; '));
  } finally {
    await editor.close();
    fs.rmSync(dir, { recursive: true, force: true });
  }
}

// ---------- page helpers ----------
export async function tab(page, title) {
  await page.evaluate((wanted) => {
    [...document.querySelectorAll('#section-tabs button')].find((b) => b.textContent.startsWith(wanted)).click();
  }, title);
}

export async function setView(page, name) {
  await page.click(name === 'structure' ? '#view-structure' : '#view-variables');
  await page.waitForFunction((n) => document.querySelector(n === 'structure' ? '#structure-wrap' : '#grid-wrap').hidden === false, {}, name);
}

/** Visible tree items in order: {id, level, text, expanded}. */
export function treeItems(page) {
  return page.$$eval('#structure-tree [role=treeitem]', (nodes) => nodes.map((n) => ({
    id: n.dataset.id,
    level: Number(n.getAttribute('aria-level')),
    text: n.querySelector('.tree-label').textContent,
    expanded: n.hasAttribute('aria-expanded') ? n.getAttribute('aria-expanded') === 'true' : null,
  })));
}

/** Clicks an item of a row's action menu in the matrix. */
export async function rowMenu(page, name, itemText) {
  await page.click(`th.name[data-name="${name}"] .menu-trigger`);
  await page.waitForFunction((n) => !!document.querySelector(`th.name[data-name="${n}"] .action-popover:popover-open`), {}, name);
  await page.evaluate((n, text) => {
    const button = [...document.querySelectorAll(`th.name[data-name="${n}"] .action-popover button`)].find((b) => b.textContent === text);
    button.click();
  }, name, itemText);
}

export function activeCell(page) {
  return page.evaluate(() => {
    const td = document.activeElement?.closest('td[data-name]');
    return td ? { name: td.dataset.name, col: td.dataset.col } : null;
  });
}

/** Opens the Visible layers dialog and hides the layer of this file. */
export async function hideLayer(page, file) {
  await page.click('#vault-menu .menu-trigger');
  await page.evaluate(() => [...document.querySelectorAll('#vault-menu .action-popover button')].find((b) => b.textContent === 'Visible layers…').click());
  await page.evaluate((f) => {
    const label = [...document.querySelectorAll('#modal-body label.layer-choice')].find((l) => l.textContent === f);
    label.querySelector('input').click();
  }, file);
  await page.click('#modal-close');
}

// ---------- Structure helpers ----------
export const groupItemId = (page, label) => page.evaluate((text) =>
  [...document.querySelectorAll('#structure-tree [role=treeitem].group')].find((n) => n.querySelector('.tree-label').textContent === text)?.dataset.id ?? null, label);

/** A selector for the tree item with this data-id (group ids are JSON and contain quotes). */
export const itemSel = (id) => `#structure-tree [role=treeitem][data-id="${id.replaceAll('\\', '\\\\').replaceAll('"', '\\"')}"]`;

/** The selector of a group row by its label. */
export async function groupSel(page, label) {
  const id = await groupItemId(page, label);
  if (!id) throw new Error('no group ' + label + ' in the tree');
  return itemSel(id);
}

async function rowAction(page, selector, itemText) {
  await page.evaluate((sel) => document.querySelector(sel + ' .menu-trigger').click(), selector);
  await page.waitForFunction(() => !!document.querySelector('#structure-tree .action-popover:popover-open'));
  await page.evaluate((text) => {
    [...document.querySelectorAll('#structure-tree .action-popover:popover-open button')].find((b) => b.textContent === text).click();
  }, itemText);
}

/** Clicks an item of the actions menu of a group row in the Structure view. */
export async function groupMenu(page, label, itemText) {
  await rowAction(page, await groupSel(page, label), itemText);
}

/** The selector of a heading row by its label. */
export async function headingSel(page, label) {
  const id = await page.evaluate((text) => [...document.querySelectorAll('#structure-tree [role=treeitem].heading')]
    .find((n) => n.querySelector('.tree-label').textContent === text)?.dataset.id ?? null, label);
  if (!id) throw new Error('no heading ' + label + ' in the tree');
  return itemSel(id);
}

/** The selector of the n-th (0-based) separator row of the visible tree. */
export async function separatorSel(page, n = 0) {
  const id = await page.evaluate((at) => [...document.querySelectorAll('#structure-tree [role=treeitem].separator')][at]?.dataset.id ?? null, n);
  if (!id) throw new Error('no separator ' + n + ' in the tree');
  return itemSel(id);
}

/** Clicks an item of the actions menu of the row with this selector (a heading or separator, see headingSel / separatorSel). */
export const markMenu = (page, selector, itemText) => rowAction(page, selector, itemText);

/** Clicks an item of the actions menu of a key row in the Structure view. */
export async function keyMenu(page, name, itemText) {
  await rowAction(page, itemSel('key:' + name), itemText);
}

/** Expands every group, then returns the visible labels with their level, e.g. [[1, 'Billing'], [2, 'Gateway'], ...]. */
export async function fullTree(page) {
  await page.click('#expand-all');
  return (await treeItems(page)).map((i) => [i.level, i.text]);
}

/** Waits for the Preview modal with a Save button that can be used. */
export async function previewReady(page) {
  await page.click('#preview-btn');
  await page.waitForFunction(() => document.querySelector('#modal').open && !document.querySelector('#modal-save').hidden && !document.querySelector('#modal-save').disabled);
}

export async function saveAndWait(page) {
  await page.evaluate(() => document.querySelectorAll('.toast').forEach((n) => n.remove()));
  await page.click('#modal-save');
  await page.waitForFunction(() => [...document.querySelectorAll('.toast')].some((t) => t.textContent.startsWith('Saved')));
}

/** The point inside a visible element, `at` being the vertical fraction (0 top edge, 1 bottom edge) of its box. */
export async function pointIn(page, selector, at = 0.5, dx = 140) {
  const box = await page.$eval(selector, (n) => {
    n.scrollIntoView({ block: 'nearest' });
    const r = n.getBoundingClientRect();
    return { x: r.x, y: r.y, width: r.width, height: r.height };
  });
  return { x: box.x + Math.min(dx, box.width / 2), y: box.y + box.height * at };
}

/**
 * A real drag of a tree row: the mouse is pressed on the row, Chrome starts the drag (dragstart with the page's own
 * handler, drag image and data) and puppeteer's drag interception then delivers dragenter / dragover / drop at the
 * given points. Headless Chrome has no native drag loop, so Escape cannot be sent: `cancel()` ends the drag with a
 * dragend, which is what the browser dispatches after Escape.
 */
export async function beginDrag(page, fromSelector) {
  await page.setDragInterception(true);
  const start = await pointIn(page, fromSelector + ' .tree-label', 0.5, 6);
  const data = await page.mouse.drag(start, { x: start.x + 12, y: start.y + 12 });
  const move = async (selector, at, type) => {
    const point = await pointIn(page, selector, at);
    if (type === 'enter') await page.mouse.dragEnter(point, data);
    await page.mouse.dragOver(point, data);
    return point;
  };
  return {
    data,
    /** Moves the pointer to a page point (for example near the edge of the tree). */
    async moveTo(point) {
      await page.mouse.dragEnter(point, data);
      await page.mouse.dragOver(point, data);
    },
    /** Moves over the row; at < 0.5 is the upper half. */
    over: (selector, at = 0.5) => move(selector, at, 'enter'),
    async drop(selector, at = 0.5) {
      const point = await move(selector, at, 'enter');
      await page.mouse.drop(point, data);
      await page.mouse.up();
    },
    async cancel() {
      // End the intercepted drag in Chrome too (dragCancel, as after Escape): otherwise its native edge autoscroll
      // keeps running. Then fire the dragend the page would get.
      const client = await page.createCDPSession();
      await client.send('Input.dispatchDragEvent', { type: 'dragCancel', x: start.x, y: start.y, data }).catch(() => {});
      await client.detach();
      await page.evaluate((from) => document.querySelector(from)?.dispatchEvent(new DragEvent('dragend', { bubbles: true })), fromSelector);
      await page.mouse.up();
    },
  };
}

/** Drops the row (or the whole selection when the row is selected) on a target row: at 0.25 before it, 0.75 after it, a group = its end. */
export async function dragItem(page, fromSelector, toSelector, at = 0.5) {
  const drag = await beginDrag(page, fromSelector);
  await drag.drop(toSelector, at);
}

/** Saves a screenshot when EDITOR_SCREENSHOTS names a directory (used to document the feature, not by the checks). */
export async function shot(page, name) {
  if (process.env.EDITOR_SCREENSHOTS) await page.screenshot({ path: path.join(process.env.EDITOR_SCREENSHOTS, name + '.png') });
}

// ---------- the structure in the layer files ----------
const FULL = /^#{10,}$/;
const TITLE = /^#{3,}\s+(.+?)\s+#{3,}$/;
const ENTRY = /^(#~ )?([A-Za-z0-9_.]+)=(.*)$/;

/** The layer files of a vault in layer order: default.env, then every environment with its variants (sorted by name). */
function layerFiles(dir) {
  const files = fs.readdirSync(dir).filter((file) => file.endsWith('.env') && file !== 'default.env').sort();
  return [...(fs.existsSync(path.join(dir, 'default.env')) ? ['default.env'] : []), ...files];
}

/** One layer file: its groups (section, subsection, note) and entries (key, description, value, disabled) in file order. */
function parseLayer(text) {
  const lines = text.split('\n');
  if (lines.at(-1) === '') lines.pop();
  const groups = [{ section: null, subsection: null, note: null, entries: [] }];
  let comments = [];
  let afterHeader = false;
  for (let i = 0; i < lines.length; i++) {
    const line = lines[i];
    if (FULL.test(line) || (TITLE.test(line) && !FULL.test(line) && FULL.test(lines[i - 1] ?? '') && FULL.test(lines[i + 1] ?? ''))) {
      let start = i;
      while (FULL.test(lines[i + 1] ?? '') || (TITLE.test(lines[i + 1] ?? '') && !FULL.test(lines[i + 1]))) i++;
      const block = lines.slice(start, i + 1);
      const at = block.findIndex((l) => !FULL.test(l));
      if (at < 0) continue;
      const above = at;
      const title = block[at].match(TITLE)[1];
      comments = [];
      const section = above >= 2;
      const previous = groups.findLast((g) => g.section !== null);
      groups.push({ section: section ? title : previous.section, subsection: section ? null : title, note: null, entries: [] });
      afterHeader = true;
      continue;
    }
    const entry = line.match(ENTRY);
    if (entry) {
      groups.at(-1).entries.push({ key: entry[2], description: comments.length ? comments.join('\n') : null, value: entry[3], disabled: !!entry[1] });
      comments = [];
      afterHeader = false;
      continue;
    }
    if (line.startsWith('#')) {
      comments.push(line.replace(/^# ?/, '').trimEnd());
      continue;
    }
    if (line === '' && afterHeader && comments.length) groups.at(-1).note = comments.join('\n');
    if (line === '') afterHeader = false;
    comments = [];
  }
  return groups;
}

const mergeInto = (canonical, sequence) => {
  let previous = null;
  for (const item of sequence) {
    if (!canonical.includes(item)) canonical.splice(previous === null ? 0 : canonical.indexOf(previous) + 1, 0, item);
    previous = item;
  }
};

/** The merged structure of the layer files as a layout document (what the editor's matrix carries): Unassigned first, then the sections. */
function mergeStructure(dir) {
  const id = (g) => (g.section === null ? '' : g.subsection === null ? 'S:' + g.section : 'U:' + g.section + '\0' + g.subsection);
  const sections = [];
  const subsections = {};
  const keys = {};
  const home = {};
  const info = {};
  const layers = layerFiles(dir).map((file) => parseLayer(fs.readFileSync(path.join(dir, file), 'utf8')));
  for (const groups of layers) {
    mergeInto(sections, groups.filter((g) => g.section !== null && g.subsection === null).map((g) => g.section));
    for (const section of new Set(groups.map((g) => g.section).filter(Boolean))) {
      subsections[section] ??= [];
      mergeInto(subsections[section], groups.filter((g) => g.section === section && g.subsection !== null).map((g) => g.subsection));
    }
    for (const g of groups) {
      if (g.section !== null) info[id(g)] ??= { note: g.note };
      for (const entry of g.entries) home[entry.key] ??= id(g);
    }
  }
  for (const groups of layers) {
    const byGroup = {};
    for (const g of groups) for (const entry of g.entries) (byGroup[home[entry.key]] ??= []).push(entry.key);
    for (const [group, sequence] of Object.entries(byGroup)) mergeInto((keys[group] ??= []), sequence);
  }
  const descriptions = {};
  for (const groups of layers) for (const g of groups) for (const entry of g.entries) if (entry.description && !descriptions[entry.key]) descriptions[entry.key] = entry.description;
  const items = (group) => (keys[group] ?? []).map((key) => descriptions[key] ? { key, description: descriptions[key] } : { key });
  const out = [];
  for (const name of sections) {
    const entry = { name, ...(info['S:' + name]?.note ? { note: info['S:' + name].note } : {}) };
    const children = items('S:' + name);
    for (const sub of subsections[name] ?? []) {
      children.push({ group: sub, ...(info['U:' + name + '\0' + sub]?.note ? { note: info['U:' + name + '\0' + sub].note } : {}), items: items('U:' + name + '\0' + sub) });
    }
    out.push({ ...entry, items: children });
  }
  return { document: { version: 1, sections: out }, unassigned: items('') };
}

/** The merged structure of the layer files as a layout document (what the editor's matrix carries); keys in no group are not listed. */
export const readStructure = (dir) => mergeStructure(dir).document;

/** The keys that belong to no group, with their descriptions, in canonical order. */
export const readUnassigned = (dir) => mergeStructure(dir).unassigned;

/** Writes a layout document into every layer file, keeping the values and parked definitions of each layer (like a structure save). */
export function writeStructure(dir, document) {
  const files = layerFiles(dir);
  const values = files.map((file) => {
    const map = {};
    for (const g of parseLayer(fs.readFileSync(path.join(dir, file), 'utf8'))) for (const e of g.entries) map[e.key] = e.disabled ? { value: e.value, disabled: true } : e.value;
    return map;
  });
  const listed = new Set(document.sections.flatMap((section) => section.items.flatMap((item) => item.key ? [item.key] : item.items.map((child) => child.key))));
  const unassigned = mergeStructure(dir).unassigned.filter((item) => !listed.has(item.key)); // whatever the document does not list stays unassigned
  const sections = document.sections;
  files.forEach((file, at) => fs.writeFileSync(path.join(dir, file), renderLayer(sections, unassigned, values[at], file === 'default.env')));
}
