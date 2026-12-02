(() => {
  'use strict';

  class AuthError extends Error {}

  const $ = (id) => document.getElementById(id);
  function takePageKey() {
    const meta = document.querySelector('meta[name="vault-page"]');
    const key = meta?.content;
    meta?.remove();
    return key;
  }

  const pageKey = takePageKey();
  const NAME_RE = /^[A-Z_][A-Z0-9_]*$/;
  const NO_SECTION = '';
  const ALL_SECTIONS = Symbol('all sections');

  const state = {
    csrf: '',
    vaultDir: '',
    matrix: { columns: [], sections: [], rows: [] },
    problems: [],
    queue: [],
    newRows: [], // {name, section}
    editing: null, // {col, name, kind: 'plain'|'secret'|'comment'}
    view: 'variables', // 'variables' | 'structure'
    filter: '',
    tab: ALL_SECTIONS,
    tabInitialized: false,
    disabledOnly: false,
    missingIn: '',
    reveal: false,
    revealKey: null,
    revealed: null, // {at, col, name, value, timer}
    dead: false,
    busy: false,
    saveBlocked: false,
    rev: 0, // bumped by every change of the queue
    snapshot: null, // {payload, rev}: exactly what the shown preview was made from; Save sends this
  };
  let seq = 0;
  let focusTarget = null;

  // ---------- helpers ----------
  function el(tag, props = {}, children = []) {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(props)) {
      if (value === undefined || value === null || value === false) continue;
      if (key === 'class') node.className = value;
      else if (key === 'text') node.textContent = value;
      else if (key === 'on') for (const [ev, fn] of Object.entries(value)) node.addEventListener(ev, fn);
      else node.setAttribute(key, value === true ? '' : String(value));
    }
    for (const child of [].concat(children)) {
      if (child === null || child === undefined || child === false) continue;
      node.append(child);
    }
    return node;
  }

  function svgLock() {
    return el('span', { class: 'lock', 'aria-label': 'encrypted', role: 'img', text: '🔒' });
  }

  function fpClass(fp) {
    let h = 0;
    for (let i = 0; i < fp.length; i++) h = (h * 31 + fp.charCodeAt(i)) >>> 0;
    return 'fp-' + (h % 8);
  }

  function fpBadge(fp, extra) {
    if (!fp) return null;
    return el('span', { class: 'badge ' + fpClass(fp), title: 'Fingerprint ' + fp + (extra ? ' ' + extra : ''), text: String(fp).slice(0, 6) });
  }

  function toast(message, error = false) {
    const node = el('div', { class: 'toast' + (error ? ' error' : ''), text: message });
    $('toasts').append(node);
    setTimeout(() => node.remove(), error ? 7000 : 4000);
  }

  function lock(message) {
    state.dead = true;
    hideReveal(false);
    $('overlay-msg').textContent = message;
    $('overlay').hidden = false;
    const dlg = $('modal');
    if (dlg.open) dlg.close();
    closeKeyDialog();
    if ($('add-dialog').open) $('add-dialog').close();
    for (const control of document.querySelectorAll('button, input, select, textarea')) control.disabled = true;
  }

  async function apiRequest(path, body, extra = {}) {
    const init = { credentials: 'same-origin', headers: { 'X-Vault-Page': pageKey } };
    if (body !== undefined) {
      init.method = 'POST';
      init.headers['Content-Type'] = 'application/json';
      init.headers['X-Vault-CSRF'] = state.csrf;
      Object.assign(init.headers, extra.headers || {});
      init.body = JSON.stringify(body);
    }
    const res = await fetch(path, init);
    if (res.status === 401 || (res.status === 403 && !extra.soft403)) {
      lock('Session expired or invalid. Start the editor again and open the new URL.');
      throw new AuthError('auth');
    }
    return res;
  }

  async function exportCsv() {
    const res = await apiRequest('/api/export.csv');
    if (!res.ok) { toast('Could not export CSV.', true); return; }
    const url = URL.createObjectURL(await res.blob());
    const link = el('a', { href: url, download: 'vault.csv' });
    link.click();
    // Allow the browser to finish opening the download before releasing the blob.
    setTimeout(() => URL.revokeObjectURL(url), 60_000);
  }

  async function api(path, body, extra) {
    const res = await apiRequest(path, body, extra);
    let json = null;
    try { json = await res.json(); } catch { json = null; }
    return { status: res.status, ok: res.ok, json };
  }

  async function guarded(fn) {
    try {
      await fn();
    } catch (error) {
      if (!(error instanceof AuthError)) toast('Request failed. Is the editor still running?', true);
    }
  }

  // ---------- data ----------
  function columnById(id) { return state.matrix.columns.find((c) => c.id === id); }

  function colLabel(col) {
    if (col.id === 'default') return 'default';
    return col.variant ? col.env + ' · ' + col.variant : col.env;
  }

  // paths: group id -> name path before the change (a save passes the paths of the queue it just sent)
  function adoptMatrix(matrix, paths = null) {
    const previous = state.matrix.layout;
    const changed = previous && (previous.etag !== matrix.layout?.etag ||
      JSON.stringify(previous.document) !== JSON.stringify(matrix.layout?.document));
    if (changed && !paths) paths = structurePaths();
    state.matrix = matrix;
    if (matrix.columns.length && !visibleLayers().length) hiddenLayers.delete(matrix.columns[0].id);
    if (!state.tabInitialized) {
      state.tab = projectedLayout().items[0]?.name ?? ALL_SECTIONS;
      state.tabInitialized = true;
    }
    if (changed) {
      replayLayoutAfterChange(true);
      translateStructure(paths);
    }
    const known = new Set(matrix.rows.map((r) => r.name));
    state.newRows = state.newRows.filter((r) => !known.has(r.name));
  }

  async function load() {
    const { ok, json } = await api('/api/matrix');
    if (!ok || !json) { toast('Could not load the vault.', true); return; }
    state.csrf = json.csrf;
    startPinging(json.idleSeconds);
    state.vaultDir = json.vault && json.vault.directory ? json.vault.directory : '';
    state.problems = json.problems || [];
    state.reveal = json.reveal === true;
    if (typeof json.revealKey === 'string') state.revealKey = json.revealKey;
    adoptMatrix(json.matrix);
    render();
  }

  // IDs exist only during replay. Existing groups use their original path and
  // new groups use the creating edit's ID, so later edits survive local renames.
  function layoutTree() {
    const tree = { id: 'root', items: structuredClone(state.matrix.layout?.document?.sections || []) };
    function identify(node, parent) {
      node.id = node.key ? 'key:' + node.key : JSON.stringify([parent.id, node.name ?? node.group]);
      for (const child of node.items || []) identify(child, node);
    }
    tree.items.forEach((node) => identify(node, tree));
    return tree;
  }

  function indexTree(tree) {
    const index = new Map();
    function visit(node, parent) {
      index.set(node.id, { node, parent });
      for (const child of node.items || []) visit(child, node);
    }
    visit(tree, null);
    return index;
  }

  function applyLayout(tree, edit, check = true) {
    const index = indexTree(tree);
    const { node, parent } = index.get(edit.target) || {};
    const destination = index.get(edit.to)?.node;
    const field = node?.name !== undefined ? 'name' : 'group';
    const unique = (siblings, name) => !siblings.some((n) => n !== node && (n.name ?? n.group) === name);
    switch (edit.kind) {
      case 'create':
        if (node || !destination || !unique(destination.items, edit.value)) return false;
        destination.items.push({ id: edit.target, [destination === tree ? 'name' : 'group']: edit.value, items: [] });
        return true;
      case 'rename':
        if (!node || (check && node[field] !== edit.was) || !unique(parent.items, edit.value)) return false;
        node[field] = edit.value;
        return true;
      case 'describe':
        if (!node || (check && (node.description || '') !== edit.was)) return false;
        if (edit.value) node.description = edit.value; else delete node.description;
        return true;
      case 'remove':
        if (!node || (check && parent.id !== edit.from) || node.items?.length || (check && (node.description || '') !== edit.was)) return false;
        parent.items.splice(parent.items.indexOf(node), 1);
        return true;
      case 'move': {
        if ((!node && !edit.key) || (!edit.key && parent !== destination) || destination === tree && edit.key ||
            (check && (parent?.id ?? null) !== edit.from) || !destination ||
            (edit.before && !destination.items.some((n) => n !== node && n.id === edit.before))) return false;
        if (check && edit.position && parent) {
          const position = siblingPosition(parent, node);
          if (edit.position.before.some((id) => position.after.includes(id)) ||
              edit.position.after.some((id) => position.before.includes(id))) return false;
        }
        if (parent) parent.items.splice(parent.items.indexOf(node), 1);
        const offset = edit.before ? destination.items.findIndex((n) => n.id === edit.before) : destination.items.length;
        destination.items.splice(offset, 0, node || { id: edit.target, key: edit.key });
        return true;
      }
    }
    return false;
  }

  function siblingPosition(parent, node) {
    const at = parent.items.indexOf(node);
    return {
      before: parent.items.slice(0, at).map((sibling) => sibling.id),
      after: parent.items.slice(at + 1).map((sibling) => sibling.id),
    };
  }

  function layoutExpectation(tree, edit) {
    const { node, parent } = indexTree(tree).get(edit.target) || {};
    return {
      ...edit,
      from: parent?.id ?? null,
      was: edit.kind === 'rename' ? node?.name ?? node?.group : node?.description || '',
      position: edit.kind === 'move' && parent?.id === edit.to ? siblingPosition(parent, node) : null,
    };
  }

  function projectedLayout(changes = state.queue) {
    const tree = layoutTree();
    for (const change of changes) if (change.op === 'layout') applyLayout(tree, change.edit, false);
    return tree;
  }

  function replayLayoutAfterChange(check = false) {
    const tree = layoutTree();
    const skipped = [];
    state.queue = state.queue.filter((change) => {
      if (change.op !== 'layout') return true;
      const edit = layoutExpectation(tree, change.edit);
      if (!state.matrix.layout.writable || !applyLayout(tree, check ? change.edit : edit, check)) {
        skipped.push(change.name);
        return false;
      }
      change.edit = edit;
      return true;
    });
    if (skipped.length) {
      for (const name of skipped) toast('Skipped layout change: ' + name, true);
      touched();
    }
    return skipped;
  }

  function layoutDocument(changes) {
    function item(node) {
      const { id, items, ...fields } = node;
      return items ? { ...fields, items: items.map(item) } : fields;
    }
    return { version: 1, sections: projectedLayout(changes).items.map(item) };
  }

  function layoutEdit(name, edit, redraw = true, tree = projectedLayout(), draft = null) {
    const expected = layoutExpectation(tree, edit);
    if (!state.matrix.layout.writable || !applyLayout(tree, expected)) {
      toast('Cannot apply ' + name, true);
      return false;
    }
    touched();
    const key = edit.target.startsWith('key:') ? edit.target.slice(4) : null;
    if (key && state.newRows.some((row) => row.name === key)) draft = key;
    state.queue.push({ op: 'layout', column: 'layout.json', id: ++seq, name, edit: expected, draft });
    if (redraw) render();
    return true;
  }

  function groupName(raw) {
    const text = raw?.trim();
    if (!text || text.includes('==') || /[\x00-\x1f\x7f]/.test(text) || new TextEncoder().encode(text).length > 200) {
      if (raw !== null) toast('Enter a single-line group name of up to 200 bytes without ==.', true);
      return null;
    }
    return text;
  }

  function createGroup(parent, value, draft = null) {
    if (!value) return null;
    const id = 'new:' + (++seq);
    return layoutEdit('Create ' + value, { kind: 'create', to: parent.id, target: id, value }, !draft, projectedLayout(), draft) ? id : null;
  }

  function moveItem(node, parent, destination, before = null) {
    const edit = { kind: 'move', target: node.id, key: node.key, from: parent?.id ?? null, to: destination.id, before };
    return layoutEdit('Move ' + (node.key ?? node.name ?? node.group), edit);
  }

  function removeItem(node, parent) {
    layoutEdit('Remove ' + (node.key ?? node.name ?? node.group), {
      kind: 'remove', target: node.id, from: parent.id, was: node.description || '',
    });
  }

  function validDescription(value) {
    return Array.from(value).length <= 500 && !/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u.test(value) && !/^ *== *.+? *== *$/.test(value);
  }

  function describeRow(row, raw, batch = null) {
    if (raw === null) return;
    if (!validDescription(raw)) {
      toast('Descriptions must fit on one line of up to 500 characters.', true);
      return;
    }
    if (raw === (row.description || '')) return;
    layoutEdit('Describe ' + row.name, { kind: 'describe', target: 'key:' + row.name, was: row.description || '', value: raw }, !batch, batch || projectedLayout());
  }

  let layoutField = null;
  let layoutDrag = null;

  function inlineLayoutField(id, initial, label, commit, className = '') {
    const input = el('input', { type: 'text', value: initial, 'aria-label': label, autocomplete: 'off', class: 'layout-input' });
    const cancel = () => finishLayoutField(id);
    const form = el('form', { class: 'layout-inline ' + className, on: {
      submit: (event) => {
        event.preventDefault();
        if (event.isComposing) return;
        if (commit(input.value) !== false) finishLayoutField(id);
      },
      keydown: (event) => {
        if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); cancel(); }
        if (event.key === 'Enter' && (event.isComposing || event.keyCode === 229)) event.preventDefault();
      },
    } }, [input, el('button', { type: 'submit', text: 'Save', 'aria-label': 'Save ' + label }), el('button', { type: 'button', text: 'Cancel', on: { click: cancel } })]);
    if (document.querySelector('#modal').open) queueMicrotask(() => input.focus());
    else focusTarget = input;
    return form;
  }

  function finishLayoutField(id) {
    layoutField = null;
    render();
    for (const control of document.querySelectorAll('[data-layout-field]')) {
      if (control.dataset.layoutField === id && control.getClientRects().length) { control.focus(); break; }
    }
  }

  function startLayoutField(id) {
    layoutField = id;
    state.editing = null;
    render();
  }

  function layoutGroups(tree) {
    return [...indexTree(tree).values()].filter(({ node }) => node.items && node !== tree);
  }

  function destinationLabel(node, parent) {
    return node.name ?? (parent.name + ' / ' + node.group);
  }

  function descriptionControl(row, text, hint, compact) {
    const className = compact ? 'compact-description' : 'description-text';
    if (!state.matrix.layout?.writable) return el('span', { class: className, text, title: text });
    const id = 'description:' + row.name;
    const compactView = matchMedia('(max-width: 1099px)').matches;
    if (layoutField === id && compact === compactView) {
      return inlineLayoutField(id, row.description || '', 'Description of ' + row.name, (raw) => {
        if (!validDescription(raw)) {
          toast('Enter a valid single-line description of up to 500 characters.', true);
          return false;
        }
        const tree = projectedLayout();
        if (!indexTree(tree).has('key:' + row.name)) {
          if (!raw) return true;
          const selector = document.querySelector('[data-description-destination]');
          let target = selector?.value;
          if (!target) {
            const section = groupName(document.querySelector('[data-description-section]')?.value ?? '');
            if (!section) return false;
            target = createGroup(tree, section, row.isNew ? row.name : null);
          }
          if (!target || !layoutEdit('Assign ' + row.name, { kind: 'move', target: 'key:' + row.name, key: row.name, to: target }, false)) return false;
        }
        describeRow(row, raw);
        return true;
      }, className + ' description-editor');
    }
    return el('button', {
      type: 'button', class: className + ' layout-edit-text' + (hint ? ' hint' : ''),
      'data-layout-field': id, 'aria-label': 'Edit description of ' + row.name, title: text || 'Edit description', text: text || '+ Description',
      on: { click: () => startLayoutField(id) },
    });
  }

  function appendDescriptionDestination(control, row) {
    if (!control.classList.contains('description-editor') || row.section) return;
    const groups = layoutGroups(projectedLayout());
    const nodes = groups.length
      ? [el('select', { 'data-description-destination': '', 'aria-label': 'Assign to group' }, groups.map(({ node, parent }) =>
          el('option', { value: node.id, text: destinationLabel(node, parent) }))) ]
      : [el('input', { type: 'text', 'data-description-section': '', placeholder: 'New section name', 'aria-label': 'Section name' })];
    control.insertBefore(nodes[0], control.children[1]);
  }

  function groupHeadingLabel(title, target) {
    if (!state.matrix.layout?.writable || !target) return el('span', { text: title });
    const id = 'rename:' + target;
    if (layoutField !== id) return el('button', { type: 'button', class: 'layout-edit-text layout-heading-label',
      'data-layout-field': id, text: title, title: 'Rename ' + title, 'aria-label': 'Rename ' + title,
      on: { click: () => startLayoutField(id) } });
    return inlineLayoutField(id, title, 'Name of ' + title, (raw) => renameGroup(target, raw));
  }

  function renameGroup(target, raw) {
    const value = groupName(raw);
    const entry = indexTree(projectedLayout()).get(target);
    if (!value || !entry) return false;
    const was = entry.node.name ?? entry.node.group;
    if (value === was) return true;
    const selected = state.tab === was && !!entry.node.name;
    if (!layoutEdit('Rename ' + was, { kind: 'rename', target, value }, false)) return false;
    if (selected) state.tab = value;
    return true;
  }

  function shiftGroup(target, delta) {
    const entry = indexTree(projectedLayout()).get(target);
    if (!entry?.parent) return;
    const { node, parent } = entry;
    const at = parent.items.indexOf(node);
    const other = at + delta;
    if (other < 0 || other >= parent.items.length) return;
    moveItem(node, parent, parent, parent.items[delta < 0 ? other : other + 1]?.id ?? null);
  }

  function groupHeadingActions(title, target, depth) {
    if (!state.matrix.layout?.writable || !target) return [];
    const entry = indexTree(projectedLayout()).get(target);
    if (!entry) return [];
    const actions = [];
    if (depth === 1) {
      const id = 'subsection:' + target;
      if (layoutField === id) {
        actions.push(inlineLayoutField(id, '', 'New subsection of ' + title, (raw) => !!createGroup(entry.node, groupName(raw))));
      } else {
        actions.push(btn('+ Subsection', 'Add subsection to ' + title, () => startLayoutField(id)));
      }
    }
    if (!entry.node.items.length) actions.push(btn('Remove empty group', 'Remove empty group ' + title, () => removeItem(entry.node, entry.parent)));
    if (entry.parent.items.length > 1) {
      const earlier = btn('←', 'Move ' + title + ' earlier', () => shiftGroup(target, -1));
      const later = btn('→', 'Move ' + title + ' later', () => shiftGroup(target, 1));
      earlier.disabled = entry.parent.items[0] === entry.node;
      later.disabled = entry.parent.items.at(-1) === entry.node;
      actions.push(earlier, later);
    }
    return actions;
  }

  function dragSource(element, kind, id) {
    if (!state.matrix.layout?.writable || !id) return;
    element.draggable = true;
    element.classList.add('layout-drag');
    element.addEventListener('dragstart', (event) => {
      layoutDrag = { kind, id };
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('text/plain', id);
    });
    element.addEventListener('dragend', () => { layoutDrag = null; });
  }

  function dropLayoutTarget(element, target, before = null, sectionTab = false) {
    if (!state.matrix.layout?.writable || !target) return;
    const compatible = () => layoutDrag && layoutDrag.id !== target && layoutDrag.id !== before &&
      (layoutDrag.kind === 'key' || sectionTab && layoutDrag.kind === 'section');
    element.addEventListener('dragover', (event) => {
      if (!compatible()) return;
      event.preventDefault();
      event.dataTransfer.dropEffect = 'move';
      element.classList.add('layout-drop');
    });
    element.addEventListener('dragleave', (event) => {
      if (!element.contains(event.relatedTarget)) element.classList.remove('layout-drop');
    });
    element.addEventListener('drop', (event) => {
      element.classList.remove('layout-drop');
      if (!compatible()) return;
      event.preventDefault();
      event.stopPropagation();
      const { kind, id } = layoutDrag;
      layoutDrag = null;
      const tree = projectedLayout();
      const index = indexTree(tree);
      const entry = index.get(id);
      if (kind === 'section') {
        const bounds = element.getBoundingClientRect();
        const targetIndex = tree.items.findIndex((item) => item.id === target);
        const after = event.clientX > bounds.left + bounds.width / 2;
        const anchor = after ? tree.items[targetIndex + 1]?.id ?? null : target;
        if (entry && anchor !== id) moveItem(entry.node, entry.parent, tree, anchor);
      } else {
        const destination = index.get(target)?.node;
        if (destination) moveItem(entry?.node || { id, key: id.slice(4) }, entry?.parent, destination, before);
      }
    });
  }

  function openMove(row) {
    const tree = projectedLayout();
    const index = indexTree(tree);
    const entry = index.get('key:' + row.name);
    const groups = layoutGroups(tree);
    const destination = el('select', { 'aria-label': 'Destination group' }, groups.map(({ node, parent }) =>
      el('option', { value: node.id, text: destinationLabel(node, parent) })));
    if (entry) destination.value = entry.parent.id;
    const before = el('select', { 'aria-label': 'Position in group' });
    const refresh = () => before.replaceChildren(el('option', { value: '', text: 'At the end' }),
      ...(index.get(destination.value)?.node.items || []).filter((n) => n !== entry?.node).map((n) =>
        el('option', { value: n.id, text: 'Before ' + (n.key ?? n.group) })));
    refresh();
    destination.addEventListener('change', refresh);
    function finish() {
      $('modal').close();
      for (const node of document.querySelectorAll('th.name')) {
        if (node.title === row.name) { node.querySelector('.menu-trigger')?.focus(); break; }
      }
    }
    const nodes = [];
    if (groups.length) {
      const form = el('form', { class: 'sec-form', on: { submit: (event) => {
        event.preventDefault();
        const group = index.get(destination.value)?.node;
        if (group && moveItem(entry?.node || { id: 'key:' + row.name, key: row.name }, entry?.parent, group, before.value || null)) finish();
      } } }, [el('label', {}, ['Destination', destination]), el('label', {}, ['Position', before]),
        el('button', { type: 'submit', text: 'Queue move' })]);
      nodes.push(form);
    } else {
      nodes.push(el('p', { text: 'Create a section before moving this variable.' }),
        btn('Manage layout', 'Open layout management', () => openLayout()));
    }
    if (entry) nodes.push(btn('Unassign variable', 'Remove ' + row.name + ' from its group', () => {
      removeItem(entry.node, entry.parent);
      finish();
    }));
    setModal('Move ' + row.name, nodes);
    if (groups.length) destination.focus();
  }

  function openLayout() {
    if (!state.matrix.layout?.writable) {
      openSections();
      return;
    }
    const title = el('input', { type: 'text', autocomplete: 'off', 'aria-label': 'New section name' });
    const add = el('form', { class: 'sec-form', on: { submit: (event) => {
      event.preventDefault();
      const value = groupName(title.value);
      if (createGroup(projectedLayout(), value)) {
        state.tab = value;
        $('modal').close();
        render();
      }
    } } }, [el('label', {}, ['Section name', title]), el('button', { type: 'submit', text: 'Add section' })]);
    const nodes = [
      add,
      btn('Copy comments to empty descriptions', 'Copy comments that fit on one line', () => {
        const draft = projectedLayout();
        let skipped = 0;
        for (const row of allRows()) {
          if (!row.section || row.description || !row.descriptionHint) continue;
          if (validDescription(row.descriptionHint)) describeRow(row, row.descriptionHint, draft);
          else skipped++;
        }
        if (skipped) toast('Skipped ' + skipped + ' comment(s) that are invalid as descriptions.', true);
        render();
      }),
      btn('Advanced: layer file headers', 'Manage physical headers per layer', openSections),
    ];
    if (hasCommentedCandidates()) nodes.push(commentedCandidatesButton());
    setModal('Vault layout', nodes);
    title.focus();
  }

  function allRows(changes = state.queue) {
    const rows = state.matrix.rows.map((r) => ({ ...r, isNew: false }));
    for (const r of state.newRows) rows.push({ name: r.name, section: r.section, cells: {}, isNew: true });
    const lookup = new Map(rows.map((r) => [r.name, r]));
    const ordered = [];
    const treeIndex = indexTree(projectedLayout(changes));
    for (const { node, parent } of treeIndex.values()) {
      const r = lookup.get(node.key);
      if (!r) continue;
      const section = parent.name ?? treeIndex.get(parent.id).parent.name;
      ordered.push({ ...r, section, subsection: parent.group || null, description: node.description || '' });
      lookup.delete(r.name);
    }
    return [...lookup.values()].map((r) => ({ ...r, section: null, subsection: null, description: '' })).concat(ordered);
  }

  // ---------- queue ----------
  function wipe(change) {
    if (change && change.mode === 'secret') change.value = '';
  }

  function clearSnapshot() {
    if (state.snapshot) for (const c of state.snapshot.payload.changes) wipe(c);
    state.snapshot = null;
  }

  // every change of the queue invalidates the preview: what Save would send must be what the user saw
  function touched() {
    state.rev++;
    clearSnapshot();
    if (!$('modal-save').hidden && $('modal').open) $('modal').close();
  }
  const activeChange = (op) => ['set', 'remove', 'disable', 'enable'].includes(op);
  const parkedChange = (op) => ['remove-disabled', 'convert-commented'].includes(op);
  const sameCell = (c, col, name) => c.column === col && c.name === name && c.op !== 'layout';
  const valueAction = (op) => activeChange(op) || parkedChange(op);

  function pendingFor(col, name) {
    return state.queue.find((c) => activeChange(c.op) && sameCell(c, col, name)) || null;
  }

  const pendingCommentFor = (col, name) => state.queue.find((c) => c.op === 'comment' && c.column === col && c.name === name) || null;

  function commentOf(cell) { return cell && typeof cell.comment === 'string' ? cell.comment : ''; }

  // the stored own comment of a cell (what a pending comment is compared with)
  function baseComment(col, row) {
    const cell = row.cells[col.id];
    if (pendingFor(col.id, row.name)?.op === 'enable') return commentOf(cell?.disabled);
    return cell && (cell.state === 'plain' || cell.state === 'encrypted') ? commentOf(cell) : '';
  }

  function definedHere(colId, name) {
    const row = state.matrix.rows.find((r) => r.name === name);
    const cell = row && row.cells[colId];
    return !!cell && (cell.state === 'plain' || cell.state === 'encrypted');
  }

  // a comment needs a variable in the same layer: drop the pending comment when its variable goes away
  function dropComment(col, name) {
    const i = state.queue.findIndex((c) => c.op === 'comment' && c.column === col && c.name === name);
    if (i >= 0) state.queue.splice(i, 1);
  }

  function incompatible(first, second) {
    if (first === second || (activeChange(first) && activeChange(second)) || (parkedChange(first) && parkedChange(second))) return true;
    return (first === 'enable' || first === 'disable') && parkedChange(second) ||
      (second === 'enable' || second === 'disable') && parkedChange(first);
  }

  function replaceCellChange(change) {
    const { column, name, op } = change;
    if (op === 'remove' || op === 'disable') dropComment(column, name);
    state.queue = state.queue.filter((old) => {
      if (!sameCell(old, column, name) || !incompatible(old.op, op)) return true;
      wipe(old);
      return false;
    });
    state.queue.push(change);
  }

  function enqueue(change) {
    touched();
    replaceCellChange(change);
    state.editing = null;
    render();
  }

  function projectedOwn(col, row) {
    const cell = row.cells[col.id];
    const pending = pendingFor(col.id, row.name);
    const parked = state.queue.find((c) => sameCell(c, col.id, row.name) && parkedChange(c.op));
    const baseActive = cell?.state === 'plain' || cell?.state === 'encrypted';
    const active = pending ? ['set', 'enable'].includes(pending.op) : baseActive;
    const disabled = parked ? parked.op === 'convert-commented' :
      pending?.op === 'disable' || (pending?.op !== 'enable' && !!cell?.disabled);
    return { active, baseActive, disabled, pending, parked };
  }

  // same as CommentText::normalise on the server
  function normaliseComment(text) {
    if (text === null || text === undefined) return '';
    return text.replace(/\r\n/g, '\n').replace(/\t/g, ' ').split('\n').map((l) => l.replace(/\s+$/, '')).join('\n').trim();
  }

  function queueComment(col, row, raw) {
    const text = normaliseComment(raw);
    const pc = pendingCommentFor(col.id, row.name);
    if (text === normaliseComment(baseComment(col, row))) {
      state.editing = null;
      if (pc) undo(pc.id); else render();
      return;
    }
    enqueue({ id: ++seq, op: 'comment', column: col.id, name: row.name, comment: text });
  }

  function queueSet(col, row, value, mode, comment) {
    enqueue({ id: ++seq, op: 'set', column: col.id, name: row.name, value, mode });
    if (comment) enqueue({ id: ++seq, op: 'comment', column: col.id, name: row.name, comment });
  }

  function undo(id) {
    touched();
    const i = state.queue.findIndex((c) => c.id === id);
    if (i >= 0) {
      const gone = state.queue[i];
      wipe(gone);
      state.queue.splice(i, 1);
      if (gone.op === 'layout') replayLayoutAfterChange();
      if ((gone.op === 'set' || gone.op === 'enable') && !definedHere(gone.column, gone.name)) dropComment(gone.column, gone.name);
    }
    render();
  }

  function discardAll() {
    touched();
    for (const c of state.queue) wipe(c);
    state.queue.length = 0;
    state.newRows.length = 0;
    state.editing = null;
    render();
  }

  function includedChanges(queue = state.queue) {
    const drafted = new Set(queue.filter((c) => c.op === 'set').map((c) => c.name));
    return withDraftDependencies(queue, (c) => !c.draft || drafted.has(c.draft));
  }

  function discardDraft(name) {
    touched();
    state.newRows = state.newRows.filter((row) => row.name !== name);
    const remaining = new Set(state.newRows.map((row) => row.name));
    const kept = withDraftDependencies(state.queue, (c) => !c.draft || remaining.has(c.draft));
    for (const c of state.queue) if (!kept.includes(c)) wipe(c);
    state.queue = kept;
    replayLayoutAfterChange();
    render();
  }

  function withDraftDependencies(queue, shouldKeep) {
    const selected = new Set(queue.filter(shouldKeep));
    const creators = new Map(queue.filter((c) => c.op === 'layout' && c.edit.kind === 'create').map((c) => [c.edit.target, c]));
    for (const c of selected) {
      if (c.op !== 'layout') continue;
      for (const id of [c.edit.target, c.edit.from, c.edit.to, c.edit.before]) {
        if (creators.has(id)) selected.add(creators.get(id));
      }
    }
    return queue.filter((c) => selected.has(c));
  }

  function orderedLayerChanges(changes, rows) {
    const layer = changes.filter((c) => c.op !== 'layout');
    const existing = [], added = [], comments = [];
    for (const change of layer) {
      if (change.op === 'comment') comments.push(change);
      else if (change.op === 'set' && !definedHere(change.column, change.name)) added.push(change);
      else existing.push(change);
    }
    const order = new Map(rows.map((row, index) => [row.name, index]));
    added.sort((a, b) => order.get(a.name) - order.get(b.name));
    return [...existing, ...added, ...comments];
  }

  function payload(included = includedChanges()) {
    const columns = new Set(included.map((c) => c.column));
    const etags = {};
    for (const id of columns) {
      const col = columnById(id);
      if (col) etags[col.file] = col.exists ? col.etag : null;
    }
    const rows = allRows(included);
    const activeByColumn = new Map();
    const sectionsByColumn = new Map();
    const changes = orderedLayerChanges(included, rows).map((c) => {
      if (!activeByColumn.has(c.column)) {
        activeByColumn.set(c.column, new Set(rows.filter((r) => definedHere(c.column, r.name)).map((r) => r.name)));
        sectionsByColumn.set(c.column, new Set(columnById(c.column)?.sections?.map((section) => section.name)));
      }
      const active = activeByColumn.get(c.column);
      const sections = sectionsByColumn.get(c.column);
      const out = { op: c.op, column: c.column, name: c.name };
      if (c.op === 'add-section') {
        sections.add(c.name);
        if (c.before) out.before = c.before;
      }
      if (c.op === 'remove-section') sections.delete(c.name);
      if (c.op === 'comment') out.comment = c.comment;
      if (c.op === 'set') {
        out.value = c.value;
        out.mode = c.mode;
        if (!active.has(c.name)) {
          const at = rows.findIndex((row) => row.name === c.name);
          const previous = rows.slice(0, at).reverse().find((row) => NAME_RE.test(row.name) && active.has(row.name));
          if (previous) out.after = previous.name;
          else if (sections.has(rows[at]?.section)) out.section = rows[at].section;
        }
      }
      if (c.op === 'set' || c.op === 'enable') active.add(c.name);
      if (c.op === 'remove' || c.op === 'disable') active.delete(c.name);
      return out;
    });
    if (included.some((c) => c.op === 'layout')) {
      etags['layout.json'] = state.matrix.layout.etag;
      changes.push({ op: 'layout', document: layoutDocument(included) });
    }
    return { etags, changes };
  }

  // ---------- rendering ----------
  function render() {
    if (state.dead) return;
    $('vault-dir').textContent = state.vaultDir;
    renderProblems();
    if (state.view === 'structure') renderStructure();
    else renderGrid();
    renderQueue();
    renderSectionSelect();
    renderMissingSelect();
    renderRevealNote();
    if (focusTarget) {
      const target = focusTarget;
      focusTarget = null;
      target.focus();
      if (target.select) target.select();
    }
  }

  function renderProblems() {
    const box = $('problems');
    box.replaceChildren();
    const layout = state.matrix.layout;
    const index = indexTree(projectedLayout());
    const stale = (layout?.stale || []).filter((key) => index.has('key:' + key));
    if (layout?.reason) box.append(el('p', { text: layout.reason }));
    if (stale.length) {
      box.append(el('p', {}, ['Layout entries without definitions: ' + stale.join(', '), layout.writable && btn('Clean up', 'Remove stale entries', () => {
        for (const key of stale) {
          const entry = indexTree(projectedLayout()).get('key:' + key);
          if (entry) removeItem(entry.node, entry.parent);
        }
      })]));
    }
    box.hidden = state.problems.length === 0 && !box.childElementCount;
    if (!state.problems.length) return;
    const details = el('details', {}, [
      el('summary', { text: state.problems.length + ' problem' + (state.problems.length === 1 ? '' : 's') + ' reported by the vault check' }),
      el('ul', {}, state.problems.map((p) => el('li', { text: p }))),
    ]);
    box.append(details);
  }

  function renderSectionSelect() {
    const select = $('add-section');
    const current = select.value;
    const groups = [];
    if (state.matrix.layout?.writable) {
      for (const section of projectedLayout().items) {
        groups.push(el('option', { value: 'g:' + section.id, text: section.name }));
        for (const group of section.items.filter((entry) => entry.group)) {
          groups.push(el('option', { value: 'g:' + group.id, text: section.name + ' / ' + group.group }));
        }
      }
      groups.push(el('option', { value: '__new', text: 'New section…' }));
    }
    select.replaceChildren(el('option', { value: NO_SECTION, text: 'Unassigned' }), ...groups);
    if ([...select.options].some((option) => option.value === current)) select.value = current;
    toggleNewSectionName();
  }

  function toggleNewSectionName() {
    const create = $('add-section').value === '__new';
    const field = $('add-section-name');
    field.hidden = !create;
    field.required = create;
    $('add-section-label').hidden = !create;
  }

  function renderMissingSelect() {
    const select = $('missing-filter');
    const current = state.missingIn;
    select.replaceChildren(
      el('option', { value: '', text: 'Missing in: any' }),
      ...state.matrix.columns.map((c) => el('option', { value: c.id, text: 'Missing in ' + colLabel(c) })),
    );
    select.value = state.matrix.columns.some((c) => c.id === current) ? current : '';
    state.missingIn = select.value;
  }

  function renderRevealNote() {
    const note = $('reveal-note');
    note.hidden = !(state.reveal && !state.revealKey);
    note.textContent = 'Restart the editor to reveal secrets.';
  }

  // ---------- reveal (the plaintext lives only in state.revealed and in one read-only element) ----------
  let ownReveal = false;

  function hideReveal(redraw = true) {
    const r = state.revealed;
    if (!r) return;
    state.revealed = null; // first: removing a focused node fires blur synchronously
    clearTimeout(r.timer);
    const node = r.node;
    r.node = null;
    r.value = '';
    if (node) { node.textContent = ''; if (node.isConnected) node.remove(); }
    if (redraw && !state.dead) render();
  }

  let revealInFlight = 0;
  let revealWaitTimer = null;

  function setRevealWait(on) {
    const n = $('reveal-wait');
    if (!n) return;
    n.textContent = on ? 'Waiting for the private key\u2026' : '';
    n.hidden = !on;
  }

  // ---------- key unlock dialog ----------
  // The server runs the key command in the background; this dialog polls it and shows its progress and errors.
  // answeredId: the last prompt this page answered (never rendered again while polling); shownId: the prompt whose form is on screen.
  const unlockState = { running: false, job: null, timer: null, answeredId: null, shownId: null, sawPrompt: false, dismissed: false, env: null, warning: '', warningEnv: null };

  function stopUnlockPolling() {
    clearTimeout(unlockState.timer);
    unlockState.timer = null;
    unlockState.running = false;
  }

  /** The last-attempt / tries-left warning for a PIN (kept visible while the next PIN is typed). */
  function pinWarning(triesLeft, locked) {
    if (locked) return 'The PIN is locked. Unblock the device (PUK) before trying again.';
    if (typeof triesLeft !== 'number') return '';
    if (triesLeft <= 1) return 'Warning: ' + triesLeft + ' PIN attempt left. Another wrong PIN will block the device.';
    return triesLeft + ' PIN attempts left.';
  }

  function closeKeyDialog() {
    unlockState.warning = '';
    unlockState.warningEnv = null;
    stopUnlockPolling();
    const dlg = $('key-dialog');
    if (dlg && dlg.open) dlg.close();
  }

  function cancelUnlock() {
    const job = unlockState.job;
    const wasRunning = unlockState.running;
    closeKeyDialog();
    if (wasRunning && job) guarded(() => api('/api/key/cancel', { job }, { headers: { 'X-Vault-Reveal': state.revealKey }, soft403: true }));
  }

  /** Best effort: stops the key command of a job we gave up on, so its environment is not blocked until the command times out. */
  function abandonJob(job) {
    if (job) Promise.resolve().then(() => api('/api/key/cancel', { job }, { headers: { 'X-Vault-Reveal': state.revealKey }, soft403: true })).catch(() => {});
  }

  function showKeyDialog(title, status) {
    $('key-title').textContent = title;
    $('key-status').textContent = status || '';
    $('key-hint').hidden = true;
    $('key-log').textContent = '';
    $('key-log').hidden = true;
    $('key-input').replaceChildren();
    unlockState.answeredId = null;
    unlockState.shownId = null;
    unlockState.sawPrompt = false;
    unlockState.dismissed = false;
    $('key-error').hidden = true;
    $('key-retry').hidden = true;
    $('key-cancel').hidden = true;
    $('key-close').hidden = true;
    if (!$('key-dialog').open) $('key-dialog').showModal();
  }

  /** Shows messages (every one of them) and optional detail lines; retry is offered unless locked. */
  function showKeyError(messages, detail, opts) {
    const o = opts || {};
    stopUnlockPolling();
    $('key-status').textContent = '';
    $('key-hint').hidden = true;
    $('key-cancel').hidden = true;
    $('key-input').replaceChildren();
    unlockState.shownId = null;
    const box = $('key-error');
    box.hidden = false;
    $('key-error-messages').replaceChildren(...messages.map((m) => el('p', { text: m })));
    $('key-error-detail').replaceChildren(...(detail || []).map((line) => el('li', { text: line })));
    const warning = $('key-warning');
    warning.textContent = '';
    warning.textContent = pinWarning(o.triesLeft, o.locked);
    unlockState.warning = warning.textContent; // stays on screen when the next PIN is asked (retry)
    unlockState.warningEnv = unlockState.env;
    warning.hidden = warning.textContent === '';
    $('key-retry').hidden = !o.retry || !!o.locked;
    $('key-close').hidden = false;
    $('key-retry').onclick = () => { if (o.retry) o.retry(); };
  }

  /** Sends the answer to the outstanding prompt. The typed value is cleared from the page before the request leaves. */
  async function answerKeyPrompt(job, prompt, answer, controls) {
    unlockState.answeredId = prompt.id;
    for (const c of controls) c.disabled = true;
    let res;
    try {
      res = await api('/api/key/answer', Object.assign({ job, prompt: prompt.id }, answer), { headers: { 'X-Vault-Reveal': state.revealKey }, soft403: true });
    } catch (error) {
      if (unlockState.job === job && unlockState.running) {
        unlockState.answeredId = null; // shown again by the next poll
        unlockState.shownId = null;
        toast('The answer could not be sent.', true);
      }
      return;
    }
    if (unlockState.job !== job || !unlockState.running) return;
    if (res.status === 403) { closeKeyDialog(); toast('Reveal key rejected. Restart the editor.', true); return; }
    if (res.status !== 204 && res.status !== 409) {
      unlockState.answeredId = null;
      unlockState.shownId = null;
      toast('The answer was rejected.', true);
      return;
    }
    $('key-input').replaceChildren();
    unlockState.shownId = null;
  }

  /** Shows the question of the key command (once per prompt id: polling must not wipe what is being typed). */
  function renderKeyPrompt(job, prompt) {
    const box = $('key-input');
    if (!prompt || prompt.id === unlockState.answeredId) {
      if (unlockState.shownId !== null) { box.replaceChildren(); unlockState.shownId = null; }
      return;
    }
    if (unlockState.shownId === prompt.id) return;
    unlockState.shownId = prompt.id;
    const text = el('p', { class: 'key-prompt-text', text: prompt.text || '' });
    const warning = unlockState.warning ? el('p', { class: 'key-warning', text: unlockState.warning }) : null;
    if (prompt.kind === 'confirm') {
      const yes = el('button', { type: 'button', class: 'primary', text: prompt.yes || 'Yes' });
      const no = prompt.no ? el('button', { type: 'button', text: prompt.no }) : null;
      const controls = [yes, no].filter(Boolean);
      yes.addEventListener('click', () => answerKeyPrompt(job, prompt, { confirm: true }, controls));
      if (no) no.addEventListener('click', () => answerKeyPrompt(job, prompt, { confirm: false }, controls));
      box.replaceChildren(...[warning, text, el('div', { class: 'key-prompt-actions' }, [yes, no])].filter(Boolean));
      yes.focus();
      return;
    }
    const secret = prompt.kind === 'secret';
    const input = el('input', {
      type: secret ? 'password' : 'text',
      class: 'key-prompt-input',
      autocomplete: 'off',
      autocapitalize: 'off',
      spellcheck: 'false',
      'aria-label': secret ? 'Secret requested by the key command' : 'Answer to the key command',
      'data-lpignore': 'true',
      'data-1p-ignore': 'true',
    });
    const submit = el('button', { type: 'submit', class: 'primary', text: 'Submit' });
    const terminal = el('button', { type: 'button', text: 'Use terminal' });
    const controls = [input, submit, terminal];
    const form = el('form', { class: 'key-prompt-form' }, [input, el('div', { class: 'key-prompt-actions' }, [submit, terminal])]);
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      if (input.disabled || (secret && input.value === '')) return;
      const value = input.value;
      input.value = '';
      answerKeyPrompt(job, prompt, { value }, controls);
    });
    terminal.addEventListener('click', () => {
      input.value = '';
      unlockState.dismissed = true;
      $('key-hint').hidden = false;
      answerKeyPrompt(job, prompt, { dismiss: true }, controls);
    });
    box.replaceChildren(...[warning, text, form].filter(Boolean));
    input.focus();
  }

  function renderKeyStatus(s, job) {
    const log = Array.isArray(s.log) ? s.log : [];
    const prompt = s.prompt && typeof s.prompt === 'object' ? s.prompt : null;
    if (prompt) unlockState.sawPrompt = true;
    $('key-log').textContent = log.join('\n');
    $('key-log').hidden = log.length === 0;
    for (const line of log) { // a plugin that reports the tries left and asks again within the same job
      const m = /(\d+) tr(?:y|ies) remaining/.exec(String(line));
      if (m) unlockState.warning = pinWarning(parseInt(m[1], 10), false);
    }
    renderKeyPrompt(job, prompt);
    if (prompt && prompt.id !== unlockState.answeredId) $('key-status').textContent = 'The key command needs your input.';
    else if (s.status === 'waiting-device') $('key-status').textContent = 'Waiting for the YubiKey \u2014 touch it if it is blinking.';
    else $('key-status').textContent = 'Waiting for the key command\u2026 (' + (s.elapsed | 0) + 's of ' + (s.timeout | 0) + 's)';
    $('key-hint').hidden = !(unlockState.dismissed || (!unlockState.sawPrompt && (s.elapsed | 0) >= 3 && log.length === 0));
  }

  /** Polls the job until it ends. onDone runs once the key is unlocked; retry re-requests the reveal after a failure. */
  function unlockKey(token, job, env, onDone, retry) {
    stopUnlockPolling();
    unlockState.running = true;
    unlockState.job = job;
    unlockState.env = env;
    if (unlockState.warningEnv !== env) unlockState.warning = ''; // only a retry for the same environment keeps the warning
    showKeyDialog('Unlocking key for ' + env, 'Waiting for the key command\u2026');
    $('key-cancel').hidden = false;
    $('key-cancel').disabled = false;
    $('key-close').hidden = true;
    const stale = () => token !== revealInFlight || unlockState.job !== job || !unlockState.running;
    const poll = async () => {
      let res;
      try {
        res = await api('/api/key/status', { job }, { headers: { 'X-Vault-Reveal': state.revealKey }, soft403: true });
      } catch (error) {
        if (!stale()) { showKeyError(['Lost contact with the editor.'], [], { retry }); abandonJob(job); }
        return;
      }
      if (stale()) return;
      const { status, json } = res;
      if (status === 403) { closeKeyDialog(); toast('Reveal key rejected. Restart the editor.', true); abandonJob(job); return; }
      if (status !== 200 || !json) { showKeyError(['The key command is no longer known to the editor.'], [], { retry }); abandonJob(job); return; }
      if (json.state === 'running') {
        renderKeyStatus(json, job);
        unlockState.timer = setTimeout(poll, 400);
      } else if (json.state === 'done') {
        closeKeyDialog();
        onDone();
      } else if (json.state === 'cancelled') {
        closeKeyDialog();
      } else {
        const err = json.error || {};
        const log = Array.isArray(json.log) ? json.log : [];
        showKeyError([err.message || 'The key command failed.'], (err.detail && err.detail.length ? err.detail : log), { retry, triesLeft: err.triesLeft, locked: err.locked });
      }
    };
    poll();
  }

  async function revealCell(at, originCol, name) {
    const token = ++revealInFlight;
    hideReveal();
    closeKeyDialog();
    if (!state.revealKey) { toast('Restart the editor to reveal secrets.', true); return; }
    await requestReveal(token, at, originCol, name);
  }

  async function requestReveal(token, at, originCol, name) {
    const retry = () => guarded(() => { if (token === revealInFlight) return requestReveal(token, at, originCol, name); });
    clearTimeout(revealWaitTimer);
    revealWaitTimer = setTimeout(() => { if (token === revealInFlight) setRevealWait(true); }, 400);
    let res;
    try {
      res = await api('/api/reveal', { column: originCol, name, ...(at.startsWith('disabled:') ? { disabled: true } : {}) }, { headers: { 'X-Vault-Reveal': state.revealKey }, soft403: true });
    } finally {
      if (token === revealInFlight) { clearTimeout(revealWaitTimer); setRevealWait(false); }
    }
    const { status, ok, json } = res;
    if (token !== revealInFlight) { if (json) json.value = ''; return; } // a newer request superseded this one
    if (status === 403) { toast('Reveal key rejected. Restart the editor.', true); return; }
    if (status === 202 && json && json.job) {
      unlockKey(token, json.job, json.env || originCol, () => { retry(); }, retry);
      return;
    }
    if (status === 409 && json && json.error === 'key_busy') {
      showKeyDialog('Key unavailable', '');
      showKeyError(['The key of environment "' + (json.env || '?') + '" is being unlocked right now. Finish or cancel that first, then try again.'], [], { retry });
      return;
    }
    if (status === 422) {
      const messages = json && Array.isArray(json.messages) && json.messages.length ? json.messages.map(String) : [(json && json.message) || 'Cannot reveal this value.'];
      showKeyDialog('Cannot reveal this value', '');
      showKeyError(messages, []);
      return;
    }
    if (!ok || !json || typeof json.value !== 'string') { toast('Reveal failed.', true); return; }
    hideReveal(false);
    if (json.notUtf8) toast('This value has bytes that are not valid UTF-8 (shown as \uFFFD); use export for the exact value.', true);
    const entry = { at, col: originCol, name, value: json.value, node: null, timer: null };
    entry.timer = setTimeout(() => hideReveal(), 15000);
    state.revealed = entry;
    json.value = '';
    focusTarget = null;
    ownReveal = true;
    render();
  }

  function revealedNode(at, col, name) {
    const r = state.revealed;
    if (!r || r.at !== at || r.col !== col || r.name !== name) return null;
    const node = el('span', { class: 'revealed', tabindex: '0', role: 'textbox', 'aria-readonly': 'true', 'aria-label': 'Revealed value of ' + name + ' (hides after 15 seconds)' });
    node.textContent = r.value;
    node.addEventListener('blur', () => { if (state.revealed && state.revealed.node === node) hideReveal(); });
    node.addEventListener('keydown', (e) => { if (e.key === 'Escape') hideReveal(); });
    r.node = node;
    focusTarget = node;
    return node;
  }

  function revealButton(at, originCol, name, label) {
    if (!state.reveal || !state.revealKey) return null;
    return btn('reveal', 'Reveal the secret for 15 seconds', () => guarded(() => revealCell(at, originCol, name)), 'Reveal ' + label);
  }

  function removeEverywhere(row) {
    touched();
    const skipped = [];
    let n = 0;
    for (const col of state.matrix.columns) {
      const cell = row.cells[col.id];
      const { active, baseActive, disabled } = projectedOwn(col, row);
      if (!active && !baseActive && !disabled && !cell?.disabled) continue;
      if (!col.editable || !NAME_RE.test(row.name) || (baseActive && cell.binary)) {
        skipped.push(colLabel(col));
        continue;
      }
      state.queue = state.queue.filter((change) => {
        if (!sameCell(change, col.id, row.name) || !(valueAction(change.op) || change.op === 'comment')) return true;
        wipe(change);
        return false;
      });
      if (baseActive) replaceCellChange({ id: ++seq, op: 'remove', column: col.id, name: row.name });
      if (cell?.disabled) replaceCellChange({ id: ++seq, op: 'remove-disabled', column: col.id, name: row.name });
      n++;
    }
    const entry = indexTree(projectedLayout()).get('key:' + row.name);
    if (!skipped.length && entry && state.matrix.layout.writable && window.confirm('Also remove ' + row.name + ' from the layout?')) removeItem(entry.node, entry.parent);
    if (skipped.length) toast(row.name + ' is also defined in read-only column(s): ' + skipped.join(', '), true);
    if (!n && !skipped.length) toast(row.name + ' is not defined in any column.', true);
    render();
  }

  const hasCommentedCandidates = () => state.matrix.columns.some((col) => col.editable && col.commentedCandidates?.length);
  const commentedCandidatesButton = () => el('button', { type: 'button', text: 'Convert a commented definition…', on: { click: openCommentedCandidates } });

  function openSections() {
    const editable = state.matrix.columns.filter((c) => c.editable);
    const colSelect = (label) => el('select', { 'aria-label': label }, editable.map((c) => el('option', { value: c.id, text: colLabel(c) + ' (' + c.file + ')' })));
    const colById = (id) => state.matrix.columns.find((c) => c.id === id);
    // Sections of one column's file, plus the ones queued for it; removable = no row of that column uses it.
    const sectionsOf = (id) => {
      const col = colById(id);
      const list = [];
      const add = (x) => { if (x && !list.includes(x)) list.push(x); };
      for (const x of (col && col.sections) || []) add(x.name);
      for (const c of state.queue) if (c.op === 'add-section' && c.column === id) add(c.name);
      return list;
    };
    // Entries left in a section of one column's file after the queued changes (queued sets of new keys count, queued removes do not).
    const remaining = (id, section) => {
      const col = colById(id);
      const info = ((col && col.sections) || []).find((x) => x.name === section);
      const keys = info ? info.keys || [] : [];
      const n = info ? info.entries : 0;
      const removed = new Set();
      const added = new Set();
      for (const c of payload().changes) {
        if (c.column !== id) continue;
        if (c.op === 'remove' && keys.includes(c.name)) removed.add(c.name);
        else if (c.op === 'set' && c.section === section && !keys.includes(c.name)) added.add(c.name);
      }
      return n - removed.size + added.size;
    };
    const used = (id, section) => remaining(id, section) > 0;
    const fill = (select, items, first) => {
      select.replaceChildren(...(first ? [first] : []), ...items);
    };
    const addCol = colSelect('Column of the new section');
    const addName = el('input', { type: 'text', 'aria-label': 'New section name', placeholder: 'Section name', autocomplete: 'off' });
    const before = el('select', { 'aria-label': 'Place the new section before' });
    const refreshBefore = () => fill(before, sectionsOf(addCol.value).map((x) => el('option', { value: x, text: 'before ' + x })), el('option', { value: '', text: 'at the end' }));
    addCol.addEventListener('change', refreshBefore);
    refreshBefore();
    const addForm = el('form', { class: 'sec-form', autocomplete: 'off', on: { submit: (e) => {
      e.preventDefault();
      const name = addName.value.trim();
      if (!name) { toast('Enter a section name.', true); return; }
      const change = { id: ++seq, op: 'add-section', column: addCol.value, name };
      if (before.value) change.before = before.value;
      enqueue(change);
      $('modal').close();
    } } }, [addCol, addName, before, el('button', { type: 'submit', text: 'Queue add section' })]);

    const rmCol = colSelect('Column of the section to remove');
    const rmName = el('select', { 'aria-label': 'Section to remove' });
    const refreshRm = () => {
      const empty = sectionsOf(rmCol.value).filter((x) => !used(rmCol.value, x));
      fill(rmName, empty.map((x) => el('option', { value: x, text: x })));
    };
    rmCol.addEventListener('change', refreshRm);
    refreshRm();
    const rmForm = el('form', { class: 'sec-form', on: { submit: (e) => {
      e.preventDefault();
      if (!rmName.value) { toast('This column has no empty section to remove.', true); return; }
      enqueue({ id: ++seq, op: 'remove-section', column: rmCol.value, name: rmName.value });
      $('modal').close();
    } } }, [rmCol, rmName, el('button', { type: 'submit', text: 'Queue remove section' })]);

    setModal('Sections', [
      el('h3', { text: 'Add a section' }), addForm,
      el('h3', { text: 'Remove an empty section' }),
      el('p', { class: 'hint', text: 'Sections are per column file; only a section without variables in that file can be removed (the server rejects others).' }),
      rmForm,
      ...(hasCommentedCandidates() ? [commentedCandidatesButton()] : []),
    ]);
    addName.focus();
  }

  // Hidden layers and collapsed environments are view preferences for this page.
  const hiddenLayers = new Set();
  const collapsedEnvironments = new Set();

  function visibleLayers() {
    return state.matrix.columns.filter((col) => !hiddenLayers.has(col.id) &&
      (!col.variant || !collapsedEnvironments.has(col.env)));
  }

  function toggleVariants(env) {
    const base = state.matrix.columns.find((c) => c.env === env && !c.variant);
    if (collapsedEnvironments.has(env)) collapsedEnvironments.delete(env);
    else {
      collapsedEnvironments.add(env);
      if (base) hiddenLayers.delete(base.id);
    }
    renderGrid();
    document.getElementById('variants-' + env)?.focus();
  }

  function openColumns() {
    const boxes = state.matrix.columns.map((c) => {
      const box = el('input', { type: 'checkbox', checked: !hiddenLayers.has(c.id) });
      box.addEventListener('change', () => {
        if (box.checked) {
          hiddenLayers.delete(c.id);
          if (c.variant) collapsedEnvironments.delete(c.env);
        } else {
          hiddenLayers.add(c.id);
          if (!visibleLayers().length) {
            hiddenLayers.delete(c.id);
            box.checked = true;
            toast('Keep at least one layer visible.');
          }
        }
        renderGrid();
      });
      return el('label', { class: 'layer-choice' }, [box, c.file]);
    });
    setModal('Visible layers', boxes);
  }

  function columnHead(cols) {
    const upper = el('tr', { class: 'environment-head' }, [
      el('th', { rowspan: 2, scope: 'col', class: 'description', text: 'Description' }),
      el('th', { rowspan: 2, scope: 'col', class: 'name', text: 'Variable' }),
    ]);
    const lower = el('tr', { class: 'layer-head' });
    const envs = new Map();
    for (const col of cols) {
      const key = col.env;
      if (!envs.has(key)) envs.set(key, []);
      envs.get(key).push(col);
    }
    for (const [env, members] of envs) {
      if (env === null) {
        const col = members[0];
        upper.append(el('th', { rowspan: 2, scope: 'col', title: col.reason || col.file,
          text: 'Default' + (!col.editable ? ' · read-only' : !col.exists ? ' · new' : '') }));
        continue;
      }
      const variants = state.matrix.columns.some((c) => c.env === env && c.variant);
      const group = el('th', { scope: 'colgroup', colspan: members.length });
      if (variants) {
        const collapsed = collapsedEnvironments.has(env);
        group.append(el('button', { id: 'variants-' + env, type: 'button', class: 'env-toggle', text: env + (collapsed ? ' ▸' : ' ▾'),
          'aria-expanded': String(!collapsed), 'aria-label': (collapsed ? 'Expand ' : 'Collapse ') + env + ' variants', on: { click: () => toggleVariants(env) } }));
      } else group.textContent = env;
      upper.append(group);
      for (const col of members) {
        lower.append(el('th', { scope: 'col', title: col.reason || col.file, text: (col.variant || 'Base') + (!col.editable ? ' · read-only' : !col.exists ? ' · new' : '') }));
      }
    }
    return el('thead', {}, [upper, lower]);
  }
  function renderGrid() {
    if (ownReveal) ownReveal = false;
    else hideReveal(false);
    const table = $('grid');
    const cols = visibleLayers();
    const body = el('tbody');
    const needle = state.filter.trim().toLowerCase();
    const filtering = Boolean(needle || state.missingIn || state.disabledOnly);
    const all = allRows();
    const rows = all.filter((row) => (!needle || (row.name + ' ' + (row.description || row.descriptionHint || '')).toLowerCase().includes(needle))
      && (!state.disabledOnly || state.matrix.columns.some((col) => projectedOwn(col, row).disabled))
      && (!state.missingIn || !effectiveDefinition(row, state.missingIn)));
    const groups = projectedLayout().items;
    const unassigned = all.some((row) => row.section === null);
    if (!groups.some((group) => group.name === state.tab) && !(state.tab === null && unassigned)) state.tab = ALL_SECTIONS;
    const tab = filtering ? ALL_SECTIONS : state.tab;
    const tabs = $('section-tabs');
    const matching = (section) => rows.filter((row) => row.section === section);
    const tabGroups = [{ title: 'All', section: ALL_SECTIONS }, ...groups.map((group) => ({ title: group.name, section: group.name, target: group.id }))];
    if (unassigned) tabGroups.push({ title: 'Unassigned', section: null });
    tabs.replaceChildren(...tabGroups.map((group) => {
      const count = group.section === ALL_SECTIONS ? rows.length : matching(group.section).length;
      const button = el('button', { type: 'button', text: group.title + ' (' + count + ')', 'aria-pressed': String(tab === group.section),
        title: filtering ? 'Clear filters to choose a section' : undefined, disabled: filtering,
        on: { click: () => { state.tab = group.section; renderGrid(); } } });
      if (!filtering && group.target) {
        dragSource(button, 'section', group.target);
        dropLayoutTarget(button, group.target, null, true);
      }
      return button;
    }));

    const colspan = cols.length + 2;
    let shown = 0;
    for (const group of groups) {
      if (tab !== ALL_SECTIONS && tab !== group.name) continue;
      const inGroup = matching(group.name);
      if (filtering && !inGroup.length) continue;
      body.append(renderGroupHeader(group.name, 1, group.id, colspan));
      const byKey = new Map(inGroup.map((row) => [row.name, row]));
      for (const item of group.items) {
        if (item.key) {
          if (byKey.has(item.key)) { body.append(renderRow(byKey.get(item.key), cols)); shown++; }
        } else if (item.group) {
          const members = item.items.map((entry) => byKey.get(entry.key)).filter(Boolean);
          if (!filtering || members.length) body.append(renderGroupHeader(item.group, 2, item.id, colspan));
          for (const row of members) { body.append(renderRow(row, cols)); shown++; }
          if (!filtering) appendGroupAction(body.lastElementChild, item.id, item.group);
        }
      }
      if (!filtering) appendGroupAction(body.lastElementChild, group.id, group.name);
    }
    if (unassigned && (tab === ALL_SECTIONS || tab === null)) {
      const free = matching(null);
      if (!filtering || free.length) body.append(renderGroupHeader('Unassigned', 1, null, colspan));
      for (const row of free) { body.append(renderRow(row, cols)); shown++; }
      if (!filtering) appendGroupAction(body.lastElementChild, null, 'Unassigned');
    }
    if (!shown && (filtering || !all.length)) {
      body.append(el('tr', {}, [el('td', { colspan, class: 'hint', text: filtering && all.length ? 'No variables match the filters.' : 'No variables yet. Use Add variable to create one.' })]));
    }
    table.replaceChildren(columnHead(cols), body);
  }

  function effectiveDefinition(row, columnId) {
    const column = columnById(columnId);
    if (!column) return false;
    return [column, column.variant ? columnById(column.env) : null, column.env ? columnById('default') : null]
      .some((col) => col && projectedOwn(col, row).active);
  }

  function renderGroupHeader(title, depth, target, colspan) {
    return el('tr', { class: depth === 1 ? 'section' : 'subsection' },
      [el('th', { colspan, scope: 'colgroup' }, [el('span', { class: 'group-label' }, [
        groupHeadingLabel(title, target),
        el('span', { class: 'layout-heading-actions' }, groupHeadingActions(title, target, depth)),
      ])])]);
  }

  function appendGroupAction(row, target, label) {
    const cell = row.querySelector('.name-line') || row.querySelector('th');
    let controls = cell.querySelector('.group-add-actions');
    if (!controls) {
      controls = el('span', { class: 'group-add-actions' });
      cell.append(controls);
    }
    const title = 'Add variable to ' + label;
    const add = el('button', { type: 'button', class: 'link group-add', title, 'aria-label': title, text: '+',
      on: { click: () => openAddVariable(target) } });
    if (target && state.matrix.layout?.writable) {
      add.classList.add('layout-end-target');
      add.title = title + ' or drop a variable at the end';
      dropLayoutTarget(add, target);
    }
    controls.append(add);
  }

  function parkingOp(col, row) {
    const cell = row.cells[col.id];
    const { active, baseActive, disabled, pending, parked } = projectedOwn(col, row);
    if (pending?.op === 'disable') return 'enable';
    if (pending?.op === 'enable') return 'disable';
    if (active && baseActive && !disabled && !cell?.disabled && !cell?.binary) return 'disable';
    if (!active && !baseActive && disabled && cell?.disabled && !parked) return 'enable';
    return null;
  }

  function layerAction(op, col, row) {
    const { pending, parked } = projectedOwn(col, row);
    if (op === 'enable' && pending?.op === 'disable' || op === 'disable' && pending?.op === 'enable') {
      undo(pending.id);
    } else if (op === 'remove-disabled' && parked?.op === 'convert-commented') {
      undo(parked.id);
    } else {
      enqueue({ id: ++seq, op, column: col.id, name: row.name });
    }
  }

  function openCommentedCandidates() {
    const columns = state.matrix.columns.filter((col) => col.editable && col.commentedCandidates?.length);
    const col = el('select', { 'aria-label': 'Layer of commented definition' }, columns.map((column) =>
      el('option', { value: column.id, text: colLabel(column) + ' (' + column.file + ')' })));
    const key = el('select', { 'aria-label': 'Commented variable' });
    const submit = el('button', { type: 'submit', text: 'Queue conversion' });
    const refresh = () => {
      const column = columnById(col.value);
      const candidates = (column?.commentedCandidates || []).filter((name) => {
        const row = allRows().find((candidate) => candidate.name === name) || { name, cells: {} };
        return !projectedOwn(column, row).disabled && !row.cells[column.id]?.disabled;
      });
      key.replaceChildren(...candidates.map((name) => el('option', { value: name, text: name })));
      submit.disabled = !candidates.length;
    };
    col.addEventListener('change', refresh);
    refresh();
    const form = el('form', { class: 'sec-form', on: { submit: (event) => {
      event.preventDefault();
      if (!key.value) return;
      const row = allRows().find((candidate) => candidate.name === key.value) || { name: key.value, cells: {} };
      layerAction('convert-commented', columnById(col.value), row);
      $('modal').close();
    } } }, [col, key, submit]);
    setModal('Convert a commented definition', [form]);
    col.focus();
  }

  function renderRow(row, cols) {
    const tr = el('tr');
    const name = el('th', { scope: 'row', class: 'name' + (row.subsection ? ' subsection-member' : '') + (row.isNew ? ' is-new' : ''), title: row.name, 'data-name': row.name });
    const options = [];
    if (row.isNew && !state.queue.some((c) => c.op === 'set' && c.name === row.name)) {
      options.push(el('button', {
        class: 'link rm-new', type: 'button', text: 'Discard draft', title: 'Remove this new row', 'aria-label': 'Remove new row ' + row.name,
        on: { click: () => discardDraft(row.name) },
      }));
    }
    if (!row.isNew) {
      options.push(el('button', {
        class: 'link rm-all', type: 'button', text: 'Remove everywhere', title: 'Remove this variable from every column', 'aria-label': 'Remove variable ' + row.name + ' everywhere',
        on: { click: () => removeEverywhere(row) },
      }));
    }
    for (const op of ['enable', 'disable']) {
      const targets = state.matrix.columns.filter((c) => c.editable && NAME_RE.test(row.name) && parkingOp(c, row) === op);
      if (targets.length) options.push(btn(op + ' everywhere', op + ' in every applicable layer', () => {
        for (const col of targets) layerAction(op, col, row);
      }));
    }
    options.push(btn('Show in structure', 'Show ' + row.name + ' in the Structure view', () => showInStructure(row)));
    if (state.matrix.layout?.writable) {
      options.push(btn('Move to…', 'Move ' + row.name + ' to another group or position', () => openMove(row)));
      options.push(btn('Edit description', 'Edit description of ' + row.name, () => startLayoutField('description:' + row.name)));
      if (row.section && row.descriptionHint) options.push(btn('Copy cell comment', 'Copy cell comment to description', () => describeRow(row, row.descriptionHint)));
    }
    const key = el('span', { class: 'key-name', text: row.name });
    const keyId = 'key:' + row.name;
    dragSource(key, 'key', keyId);
    const target = indexTree(projectedLayout()).get(keyId)?.parent?.id;
    if (target) dropLayoutTarget(tr, target, keyId);
    const line = el('div', { class: 'name-line' }, [key]);
    if (options.length) line.append(actionMenu('Actions for ' + row.name, options));
    name.append(line);
    if (state.matrix.columns.some((col) => projectedOwn(col, row).disabled) && !state.matrix.columns.some((col) => projectedOwn(col, row).active)) tr.classList.add('all-disabled');
    const hint = row.descriptionHint && !row.description ? row.descriptionHint + ' (from ' + (columnById(row.descriptionHintColumn)?.file || row.descriptionHintColumn) + ')' : '';
    const description = row.description || hint || '';
    const compact = descriptionControl(row, description, hint, true);
    const full = descriptionControl(row, description, hint, false);
    appendDescriptionDestination(compact, row);
    appendDescriptionDestination(full, row);
    name.append(compact);
    tr.append(el('td', { class: 'description' + (hint ? ' hint' : ''), title: description }, [full]), name);
    for (const col of cols) tr.append(renderCell(col, row));
    return tr;
  }

  function startEdit(col, row, kind) {
    state.editing = { col: col.id, name: row.name, kind };
    render();
  }

  function btn(text, title, fn, label) {
    return el('button', { class: 'link', type: 'button', text, title, 'aria-label': label || title, on: { click: fn } });
  }

  const isEditing = (col, row) => !!state.editing && state.editing.col === col.id && state.editing.name === row.name;

  let menuSequence = 0;

  function actionMenu(label, children, text = '⋯') {
    const id = 'actions-' + ++menuSequence;
    const trigger = el('button', { type: 'button', class: 'menu-trigger', text, title: label,
      'aria-label': label, 'aria-expanded': 'false', popovertarget: id });
    const panel = el('div', { id, popover: 'auto', class: 'action-popover', role: 'group', 'aria-label': label }, children);
    panel.addEventListener('toggle', () => {
      const open = panel.matches(':popover-open');
      trigger.setAttribute('aria-expanded', String(open));
      if (open) panel.querySelector('button:not(:disabled), input, select')?.focus();
    });
    panel.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        panel.hidePopover();
        trigger.focus();
      }
    });
    panel.addEventListener('click', (event) => {
      if (event.target.closest('button') && panel.matches(':popover-open')) panel.hidePopover();
    }, true);
    return el('span', { class: 'action-menu' }, [trigger, panel]);
  }
  function renderCell(col, row) {
    const cell = row.cells[col.id] || { state: 'missing' };
    const own = projectedOwn(col, row);
    const pend = own.pending;
    const pc = pendingCommentFor(col.id, row.name);
    const label = row.name + ' in ' + colLabel(col);
    const canEdit = col.editable && NAME_RE.test(row.name) && !state.dead;
    const inherited = !pend && cell.state === 'inherited';
    const origin = inherited ? row.cells[cell.inheritedFrom] : cell;
    const source = inherited ? 'Inherited from ' + (columnById(cell.inheritedFrom)?.file || cell.inheritedFrom) : '';
    const td = el('td', { class: 'cell-td' + (!canEdit ? ' readonly' : '') + (inherited ? ' inherited' : ''), 'data-name': row.name, 'data-col': col.id });
    const box = el('div', { class: 'cell' });
    td.append(box);
    if (isEditing(col, row)) {
      const kind = state.editing.kind;
      box.append(kind === 'comment' ? commentEditor(col, row, label) :
        kind === 'secret' ? secretEditor(col, row, cell, label) : plainEditor(col, row, cell, label));
      return td;
    }
    const actions = [];
    const action = (title, fn) => actions.push(btn(title, title + ' · ' + label, fn));
    const editValue = () => startEdit(col, row, 'plain');
    const secret = pend ? pend.mode === 'secret' || (pend.op === 'enable' && cell.disabled?.encrypted) : origin?.state === 'encrypted';
    const binary = pend?.op === 'enable' ? cell.disabled?.binary : origin?.binary;
    const display = pend?.op === 'disable' ? 'Disabled' : pend?.op === 'remove' ? 'Removed' :
      secret ? '🔒 ' + (pend?.mode === 'secret' ? 'New secret' : (pend ? cell.disabled?.kid : origin?.kid) || 'Encrypted') :
      binary ? '(not UTF-8)' : (pend?.op === 'enable' ? cell.disabled?.value : pend?.value ?? origin?.value) ?? '—';
    const override = inherited ? 'Override' : own.active ? 'Edit value' : 'Add value';
    const title = [source, display].filter(Boolean).join(' · ');
    const valueKind = secret && !inherited ? 'secret' : 'plain';
    const value = el(canEdit && !binary ? 'button' : 'span', { class: 'val' + (canEdit ? '' : ' static'), title,
      tabindex: '0', 'aria-label': [override + ' ' + label, source, display].filter(Boolean).join(', '), text: display || '(empty)' });
    if (value.tagName === 'BUTTON') value.addEventListener('click', () => startEdit(col, row, valueKind));
    box.append(value);
    if (source) box.append(el('span', { class: 'source-tooltip', role: 'tooltip', text: source }));
    if (secret && !pend) {
      const fp = fpBadge(origin?.fingerprint, '(of the ciphertext)');
      if (fp) box.append(fp);
      const from = inherited ? cell.inheritedFrom : col.id;
      const shown = revealedNode(col.id, from, row.name);
      if (shown) box.append(shown);
      else actions.push(revealButton(col.id, from, row.name, label));
    }
    if (own.disabled) {
      box.append(el('span', { class: 'parked-tag', title: 'Disabled definition in this layer', text: '#~' }));
      if (cell.disabled) {
        const parked = cell.disabled;
        actions.push(el('p', { text: 'Disabled: ' + (parked.encrypted ? '🔒 ' + parked.kid : parked.binary ? '(not UTF-8)' : parked.value || '(empty)') }));
        if (parked.comment) actions.push(el('p', { text: parked.comment }));
        if (parked.encrypted) {
          actions.push(fpBadge(parked.fingerprint));
          const at = 'disabled:' + col.id;
          const shown = revealedNode(at, col.id, row.name);
          if (shown) box.append(shown);
          else actions.push(revealButton(at, col.id, row.name, label + ' (disabled)'));
        }
      }
    }
    if ((pend?.mode === 'expression' || (!pend && origin?.expression))) box.append(el('span', { class: 'badge expr', text: 'expr' }));
    if (canEdit) {
      if (!binary) action(override, editValue);
      if (col.id !== 'default' && !binary) action(own.active ? 'Replace with a secret' : 'Add secret', () => startEdit(col, row, 'secret'));
      if (own.active && !binary) action('Edit comment', () => startEdit(col, row, 'comment'));
      if (!binary) action('Set null', () => queueSet(col, row, 'null', 'literal'));
      for (const op of [parkingOp(col, row), own.disabled && pend?.op !== 'disable' && 'remove-disabled', own.baseActive && pend?.op !== 'remove' && !cell.binary && 'remove'].filter(Boolean)) {
        action(({ enable: 'Enable definition', disable: 'Disable definition', 'remove-disabled': 'Remove disabled definition', remove: 'Remove from layer' })[op], () => layerAction(op, col, row));
      }
    }
    for (const change of [pend, own.parked, pc].filter(Boolean)) {
      td.classList.add('pending');
      action('Undo ' + change.op, () => undo(change.id));
    }
    if (td.classList.contains('pending')) box.append(el('span', { class: 'badge pend', text: 'Δ', title: 'Pending change' }));
    const comment = pc ? pc.comment : own.active && !inherited ? commentOf(cell) : '';
    if (comment && comment !== (row.description || row.descriptionHint)) {
      box.append(el('span', { class: 'comment-toggle', tabindex: '0', title: comment, 'aria-label': 'Comment: ' + comment, text: '☰' }));
      if ($('show-comments').checked) td.append(el('div', { class: 'cell-comment', text: comment }));
    }
    if (actions.some(Boolean)) box.append(actionMenu('Actions for ' + label, actions));
    return td;
  }

  // optional comment field of the value editors (new variables / cells without an own value)
  function commentField(label, onCommit, onCancel) {
    const area = el('textarea', { class: 'comment-input', rows: '2', maxlength: '2000', placeholder: 'comment (optional)', 'aria-label': 'Comment for ' + label, spellcheck: 'false' });
    area.addEventListener('keydown', (e) => {
      if (e.isComposing || e.keyCode === 229) return;
      if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); onCommit(); }
      else if (e.key === 'Escape') { e.preventDefault(); onCancel(); }
    });
    return area;
  }

  function commentEditor(col, row, label) {
    const pc = pendingCommentFor(col.id, row.name);
    const area = el('textarea', { class: 'comment-input', rows: '3', maxlength: '2000', placeholder: 'comment (empty removes it)', 'aria-label': 'Comment of ' + label, spellcheck: 'false' });
    area.value = pc ? pc.comment : baseComment(col, row);
    const save = () => queueComment(col, row, area.value);
    const cancel = () => { state.editing = null; render(); };
    area.addEventListener('keydown', (e) => {
      if (e.isComposing || e.keyCode === 229) return;
      if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); save(); }
      else if (e.key === 'Escape') { e.preventDefault(); cancel(); }
    });
    focusTarget = area;
    return el('div', { class: 'editor', role: 'group', 'aria-label': 'Comment of ' + label }, [
      area,
      btn('OK', 'Save comment (Ctrl/Cmd+Enter)', save, 'Save comment of ' + label),
      btn('cancel', 'Cancel (Escape)', cancel, 'Cancel editing comment of ' + label),
    ]);
  }

  function plainEditor(col, row, cell, label) {
    const origin = cell.state === 'inherited' && cell.inheritedFrom && row.cells[cell.inheritedFrom] && row.cells[cell.inheritedFrom].state === 'plain' ? row.cells[cell.inheritedFrom] : null;
    const pending = pendingFor(col.id, row.name);
    const initial = pending?.op === 'set' ? pending.mode === 'secret' ? '' : pending.value :
      pending?.op === 'enable' ? cell.disabled?.value ?? '' :
      cell.state === 'plain' ? cell.value ?? '' : origin?.value ?? '';
    const input = el('input', { type: 'text', 'aria-label': 'Value of ' + label, autocomplete: 'off', spellcheck: 'false' });
    input.value = initial;
    const exprBox = el('input', { type: 'checkbox', 'aria-label': 'Treat the value of ' + label + ' as an expression' });
    exprBox.checked = pending ? pending.mode === 'expression' : cell.state === 'plain' ? !!cell.expression : !!origin?.expression;
    const exprLabel = el('label', { title: 'Expression: ${VAR} references are resolved at load time' }, [exprBox, 'expression']);
    const syncExpr = () => { exprLabel.hidden = !input.value.includes('${'); };
    syncExpr();
    input.addEventListener('input', syncExpr);
    const cancel = () => { state.editing = null; render(); };
    const withComment = cell.state !== 'plain';
    let area = null;
    const save = () => {
      const value = input.value;
      const mode = exprBox.checked && value.includes('${') ? 'expression' : 'literal';
      if (!pending && cell.state === 'plain' && value === (cell.value ?? '') && mode === (cell.expression ? 'expression' : 'literal')) { state.editing = null; render(); return; }
      queueSet(col, row, value, mode, area ? area.value : '');
    };
    if (withComment) area = commentField(label, save, cancel);
    input.addEventListener('keydown', (e) => {
      if (e.isComposing || e.keyCode === 229) return;
      if (e.key === 'Enter') { e.preventDefault(); save(); }
      else if (e.key === 'Escape') { e.preventDefault(); cancel(); }
    });
    focusTarget = input;
    return el('div', { class: 'editor' }, [input, exprLabel, btn('save', 'Save (Enter)', save, 'Save value of ' + label), btn('cancel', 'Cancel (Escape)', cancel, 'Cancel editing ' + label), area]);
  }

  // Secrets are masked with CSS text-security on a one-line <textarea>: Safari treats any <input> with
  // text-security as a password field ("Strong Password", "Save Password?"), while no browser or password
  // manager we know of treats a textarea as one. Where text-security is unsupported, fall back to type=password.
  const textSecurity = typeof CSS !== 'undefined' && typeof CSS.supports === 'function' && CSS.supports('-webkit-text-security', 'disc');

  function secretEditor(col, row, cell, label) {
    const rnd = Math.random().toString(36).slice(2, 10);
    const common = {
      class: 'secret-input',
      name: 'vault-secret-' + rnd,
      autocomplete: 'off',
      autocorrect: 'off',
      autocapitalize: 'off',
      spellcheck: 'false',
      'data-1p-ignore': '',
      'data-lpignore': 'true',
      'data-bwignore': '',
      'data-form-type': 'other',
      'aria-label': 'New secret value for ' + label,
      placeholder: 'secret value',
      'data-gramm': 'false',
      'data-gramm_editor': 'false',
      'data-enable-grammarly': 'false',
      writingsuggestions: 'false',
      enterkeyhint: 'done',
    };
    const input = textSecurity ? el('textarea', { ...common, rows: '1', wrap: 'off', 'aria-multiline': 'false' }) : el('input', { ...common, type: 'password' });
    // a one-line textarea: drop line breaks (e.g. a multi-line paste), keeping the caret in place
    const stripBreaks = (notify) => {
      if (!/[\r\n]/.test(input.value)) return false;
      const caret = input.selectionStart;
      const removed = (input.value.slice(0, caret).match(/[\r\n]+/g) || []).join('').length;
      input.value = input.value.replace(/[\r\n]+/g, '');
      input.setSelectionRange(caret - removed, caret - removed);
      if (notify) toast('Line breaks were removed from the secret value.');
      return true;
    };
    input.addEventListener('input', (e) => {
      if (e.isComposing) return;
      stripBreaks(e.inputType === 'insertFromPaste' || e.inputType === 'insertFromDrop');
    });
    // a line break committed by composition gets no further non-composing input event in Chrome
    input.addEventListener('compositionend', () => { stripBreaks(false); });
    let masked = true;
    const toggle = el('button', { type: 'button', class: 'secret-toggle', text: '👁', title: 'Show the secret value', 'aria-label': 'Show secret value', 'aria-pressed': 'false' });
    toggle.addEventListener('click', () => {
      masked = !masked;
      if (textSecurity) input.classList.toggle('unmasked', !masked);
      else input.type = masked ? 'password' : 'text';
      toggle.setAttribute('aria-pressed', masked ? 'false' : 'true');
      toggle.title = masked ? 'Show the secret value' : 'Hide the secret value';
      toggle.setAttribute('aria-label', masked ? 'Show secret value' : 'Hide secret value');
      input.focus();
    });
    const cancel = () => { input.value = ''; state.editing = null; render(); };
    let area = null;
    const save = () => {
      const value = input.value.replace(/[\r\n]+/g, '');
      if (value === '') { toast('A secret cannot be empty.', true); return; }
      input.value = '';
      queueSet(col, row, value, 'secret', area ? area.value : '');
    };
    if (cell.state !== 'plain' && cell.state !== 'encrypted') area = commentField(label, save, cancel);
    input.addEventListener('keydown', (e) => {
      if (e.isComposing || e.keyCode === 229) return;
      if (e.key === 'Enter') { e.preventDefault(); save(); }
      else if (e.key === 'Escape') { e.preventDefault(); cancel(); }
    });
    focusTarget = input;
    // a plain div, not a form: nothing here can look like a login form or be submitted
    return el('div', { class: 'editor', role: 'group', 'aria-label': 'New secret for ' + label }, [el('span', { text: '🔒' }), input, toggle, btn('save', 'Save (Enter)', save, 'Save secret for ' + label), btn('cancel', 'Cancel (Escape)', cancel, 'Cancel editing ' + label), area]);
  }

  function describe(change) {
    if (['disable', 'enable', 'remove-disabled', 'convert-commented'].includes(change.op)) return change.op;
    if (change.op === 'remove') return 'remove';
    if (change.op === 'layout') return 'edit layout';
    if (change.op === 'comment') return 'comment';
    if (change.op === 'add-section') return 'add section';
    if (change.op === 'remove-section') return 'remove section';
    if (change.mode === 'secret') return 'set secret';
    return 'set ' + change.mode;
  }

  function renderQueue() {
    const list = $('queue-list');
    const n = includedChanges().length;
    $('queue-panel').hidden = n === 0 && !state.queue.some((change) => !change.draft);
    $('count').textContent = String(n);
    $('queue-count').textContent = String(n);
    $('preview-btn').disabled = n === 0 || state.dead || state.busy;
    $('discard-btn').disabled = state.queue.length === 0 && state.newRows.length === 0 || state.dead;
    if (!state.queue.length) {
      list.replaceChildren(el('li', { class: 'queue-empty', text: 'No pending changes.' }));
      return;
    }
    list.replaceChildren(...state.queue.map((c) => {
      const what = el('div', { class: 'what' }, [
        el('div', {}, [el('span', { class: 'q-name', text: c.name }), ' ', el('span', { class: 'q-col', text: '· ' + c.column + ' · ' + describe(c) })]),
      ]);
      if (c.op === 'add-section' || c.op === 'remove-section') what.firstChild.firstChild.textContent = 'section ' + c.name;
      if (c.op === 'comment') {
        what.firstChild.firstChild.textContent = 'comment on ' + c.name;
        what.firstChild.lastChild.textContent = 'in ' + c.column;
        what.append(el('div', { class: 'q-val', text: c.comment === '' ? '(comment removed)' : '(comment changed)' }));
      }
      if (c.op === 'set') {
        what.append(el('div', { class: 'q-val', text: c.mode === 'secret' ? '•••• (new secret)' : (c.value === '' ? '(empty)' : c.value) }));
      }
      return el('li', {}, [what, el('button', { type: 'button', text: 'Undo', 'aria-label': 'Undo ' + (c.op === 'comment' ? 'comment on ' : describe(c) + ' ') + c.name + ' in ' + c.column, on: { click: () => undo(c.id) } })]);
    }));
  }

  // ---------- structure view ----------
  // Expansion, focus and find are view preferences for the page's lifetime (like hiddenLayers).
  const UNASSIGNED = 'unassigned';
  const structure = {
    expanded: new Set(), // group ids; first visit: everything collapsed
    focus: null, // id of the tree item that holds the roving tabindex
    position: null, // {name, col, section, scrollTop, scrollLeft} of the matrix when it was left
    shown: [], // the visible nodes of the last render, in order
    find: { open: false, query: '', current: null },
  };
  let lastMatrixFocus = null; // {name, col}: the matrix cell that had the focus last

  // Document order: sections, their keys and subsections as laid out, then Unassigned.
  function structureModel() {
    const rows = new Map(allRows().map((row) => [row.name, row]));
    const nodes = [];
    const byId = new Map();
    const add = (node, parent) => {
      Object.assign(node, { parent, level: parent ? parent.level + 1 : 1, count: 0 });
      nodes.push(node);
      byId.set(node.id, node);
      if (node.kind === 'key') for (let up = parent; up; up = up.parent) up.count++;
      return node;
    };
    const walk = (items, parent) => {
      for (const item of items) {
        if (item.key) {
          const row = rows.get(item.key);
          if (row) add({ id: item.id, kind: 'key', label: item.key, row, description: row.description || '' }, parent);
        } else walk(item.items, add({ id: item.id, kind: 'group', label: item.name ?? item.group }, parent));
      }
    };
    walk(projectedLayout().items, null);
    const free = [...rows.values()].filter((row) => row.section === null);
    if (free.length) {
      const group = add({ id: UNASSIGNED, kind: 'group', label: 'Unassigned' }, null);
      for (const row of free) add({ id: 'key:' + row.name, kind: 'key', label: row.name, row, description: row.description || '' }, group);
    }
    return { nodes, byId };
  }

  function structurePaths() {
    const paths = new Map();
    const walk = (node, path) => {
      for (const child of node.items || []) {
        if (!child.items) continue;
        const at = [...path, child.name ?? child.group];
        paths.set(child.id, JSON.stringify(at));
        walk(child, at);
      }
    };
    walk(projectedLayout(), []);
    return paths;
  }

  // Group ids are path based: after a save renamed or created groups get new ids, so follow them by name path.
  function translateStructure(paths) {
    const ids = new Map([...structurePaths()].map(([id, path]) => [path, id]));
    const follow = (id) => {
      const path = paths.get(id);
      return path === undefined ? id : ids.get(path) ?? null;
    };
    structure.expanded = new Set([...structure.expanded].map(follow).filter(Boolean));
    structure.focus = follow(structure.focus);
    structure.find.current = follow(structure.find.current);
  }

  const isShown = (node) => {
    for (let up = node.parent; up; up = up.parent) if (!structure.expanded.has(up.id)) return false;
    return true;
  };
  const findNeedle = () => structure.find.open ? structure.find.query.trim().toLowerCase() : '';
  const matchesFind = (node, needle) => node.label.toLowerCase().includes(needle) || (node.description || '').toLowerCase().includes(needle);

  function marked(text, needle) {
    if (!needle) return [text];
    const lower = text.toLowerCase();
    const parts = [];
    let at = 0;
    for (let i = lower.indexOf(needle); i >= 0; i = lower.indexOf(needle, at)) {
      parts.push(text.slice(at, i), el('mark', { text: text.slice(i, i + needle.length) }));
      at = i + needle.length;
    }
    parts.push(text.slice(at));
    return parts;
  }

  function structureDescription(node, needle) {
    const row = node.row;
    const id = 'description:' + row.name;
    if (!state.matrix.layout?.writable) return el('span', { class: 'tree-description', title: node.description }, marked(node.description, needle));
    if (layoutField === id) {
      const control = descriptionControl(row, node.description, '', matchMedia('(max-width: 1099px)').matches);
      appendDescriptionDestination(control, row);
      return control;
    }
    return el('button', {
      type: 'button', class: 'tree-description layout-edit-text' + (node.description ? '' : ' hint'), 'data-layout-field': id,
      'aria-label': 'Edit description of ' + row.name, title: node.description || 'Edit description', on: { click: () => startLayoutField(id) },
    }, node.description ? marked(node.description, needle) : ['+ Description']);
  }

  function renderStructure() {
    const tree = $('structure-tree');
    const hadFocus = tree.contains(document.activeElement);
    const top = tree.scrollTop;
    const model = structureModel();
    for (const id of structure.expanded) if (!model.byId.has(id)) structure.expanded.delete(id);
    const find = structure.find;
    const needle = findNeedle();
    const matches = needle ? model.nodes.filter((node) => matchesFind(node, needle)) : [];
    if (needle && !matches.some((node) => node.id === find.current)) find.current = matches[0]?.id ?? null;
    const shown = model.nodes.filter(isShown);
    structure.shown = shown;
    let focus = model.byId.get(structure.focus);
    while (focus && !isShown(focus)) focus = focus.parent;
    structure.focus = (focus ?? shown[0])?.id ?? null;

    const item = (node) => {
      const group = node.kind === 'group';
      const current = Boolean(needle) && node.id === find.current;
      return el('div', {
        role: 'treeitem', 'data-id': node.id, 'aria-level': node.level, 'aria-expanded': group ? String(structure.expanded.has(node.id)) : undefined,
        'aria-current': current ? 'true' : undefined, tabindex: node.id === structure.focus ? '0' : '-1',
        class: 'tree-item ' + node.kind + ' level-' + node.level + (current ? ' find-current' : ''),
      }, group ? [
        el('span', { class: 'tree-chevron', 'aria-hidden': 'true', text: structure.expanded.has(node.id) ? '▾' : '▸' }),
        el('span', { class: 'tree-label' }, marked(node.label, needle)),
        el('span', { class: 'tree-count', text: node.count + (node.count === 1 ? ' variable' : ' variables') }),
      ] : [
        el('span', { class: 'key-name tree-label' }, marked(node.label, needle)),
        structureDescription(node, needle),
      ]);
    };
    tree.replaceChildren(...(shown.length ? shown.map(item) : [el('p', { class: 'hint tree-empty', text: 'No variables yet. Use Add variable to create one.' })]));
    tree.scrollTop = top;

    const layout = state.matrix.layout;
    $('structure-reason').textContent = layout?.writable ? '' : layout?.reason || 'The layout is read-only.';
    const at = matches.findIndex((node) => node.id === find.current);
    $('find-status').textContent = !needle ? '' : matches.length ? (at + 1) + ' of ' + matches.length : 'No matches';
    $('find-prev').disabled = $('find-next').disabled = matches.length === 0;
    $('expand-all').disabled = model.nodes.every((node) => node.kind === 'key');
    if (hadFocus && !focusTarget) focusItem(structure.focus);
  }

  const treeItem = (id) => [...$('structure-tree').children].find((child) => child.dataset.id === id);

  function setRoving(id) {
    structure.focus = id;
    for (const child of $('structure-tree').children) if (child.dataset.id) child.tabIndex = child.dataset.id === id ? 0 : -1;
  }

  function focusItem(id, block = 'nearest') {
    const item = id && treeItem(id);
    if (!item) return;
    setRoving(id);
    item.focus({ preventScroll: true });
    item.scrollIntoView({ block });
  }

  function setExpanded(id, open) {
    if (open) structure.expanded.add(id); else structure.expanded.delete(id);
    structure.focus = id;
    renderStructure();
    focusItem(id);
  }

  function expandAll(open) {
    structure.expanded = open ? new Set(structureModel().nodes.filter((node) => node.kind === 'group').map((node) => node.id)) : new Set();
    renderStructure();
  }

  function treeKey(event) {
    const item = event.target;
    if (item.getAttribute?.('role') !== 'treeitem' || event.altKey || event.ctrlKey || event.metaKey) return;
    const shown = structure.shown;
    const at = shown.findIndex((node) => node.id === item.dataset.id);
    const node = shown[at];
    if (!node) return;
    const go = (target) => { if (target) focusItem(target.id); };
    const group = node.kind === 'group';
    const open = structure.expanded.has(node.id);
    switch (event.key) {
      case 'ArrowDown': go(shown[at + 1]); break;
      case 'ArrowUp': go(shown[at - 1]); break;
      case 'Home': go(shown[0]); break;
      case 'End': go(shown.at(-1)); break;
      case 'ArrowRight':
        if (group && !open) setExpanded(node.id, true);
        else if (group && shown[at + 1]?.parent === node) go(shown[at + 1]);
        break;
      case 'ArrowLeft':
        if (group && open) setExpanded(node.id, false);
        else go(node.parent);
        break;
      case 'Enter': case ' ':
        if (group) setExpanded(node.id, !open);
        break;
      default: return;
    }
    event.preventDefault();
  }

  // ----- find in structure -----
  function syncFind() {
    $('find-box').hidden = !structure.find.open;
    $('find-btn').setAttribute('aria-expanded', String(structure.find.open));
  }

  function openFind() {
    const find = structure.find;
    find.open = true;
    syncFind();
    $('find-input').value = find.query;
    $('find-input').focus();
    $('find-input').select();
    find.current = null;
    if (find.query.trim()) findStep(1); else renderStructure();
  }

  function closeFind() {
    const find = structure.find;
    const current = find.current;
    find.open = false;
    find.current = null;
    if (current) structure.focus = current;
    syncFind();
    renderStructure();
    focusItem(structure.focus);
  }

  // delta: +1 next, -1 previous (wraps around); the current match and its ancestors are shown
  function findStep(delta) {
    const needle = findNeedle();
    if (!needle) return;
    const model = structureModel();
    const matches = model.nodes.filter((node) => matchesFind(node, needle));
    const at = matches.findIndex((node) => node.id === structure.find.current);
    const next = matches[at < 0 ? (delta > 0 ? 0 : matches.length - 1) : (at + delta + matches.length) % matches.length];
    structure.find.current = next?.id ?? null;
    if (next) {
      for (let up = next.parent; up; up = up.parent) structure.expanded.add(up.id);
      structure.focus = next.id;
    }
    renderStructure();
    $('structure-tree').querySelector('.find-current')?.scrollIntoView({ block: 'nearest' });
  }

  // ----- switching views -----
  function syncView() {
    const inStructure = state.view === 'structure';
    $('grid-wrap').hidden = inStructure;
    $('structure-wrap').hidden = !inStructure;
    for (const id of ['filters', 'show-comments-label', 'section-tabs']) $(id).hidden = inStructure;
    $('view-variables').setAttribute('aria-pressed', String(!inStructure));
    $('view-structure').setAttribute('aria-pressed', String(inStructure));
  }

  function recordMatrixPosition() {
    const wrap = $('grid-wrap');
    const name = lastMatrixFocus?.name ?? null;
    structure.position = {
      name, col: lastMatrixFocus?.col ?? null, section: allRows().find((row) => row.name === name)?.section,
      scrollTop: wrap.scrollTop, scrollLeft: wrap.scrollLeft,
    };
  }

  function restoreMatrixPosition(position, recentre) {
    const wrap = $('grid-wrap');
    wrap.scrollTop = position.scrollTop;
    wrap.scrollLeft = position.scrollLeft;
    const hosts = position.name ? [...$('grid').querySelectorAll('[data-name]')].filter((node) => node.dataset.name === position.name) : [];
    const host = hosts.find((node) => node.dataset.col === position.col) ?? hosts.find((node) => node.tagName === 'TH');
    if (!host) return;
    if (host.tagName === 'TH') host.tabIndex = -1;
    (host.querySelector('.val, input, textarea, button, [tabindex]') ?? host).focus({ preventScroll: true });
    const box = host.getBoundingClientRect();
    const area = wrap.getBoundingClientRect();
    if (recentre || box.bottom < area.top || box.top > area.bottom) host.scrollIntoView({ block: 'center', inline: 'nearest' });
  }

  function setView(mode, restore = true) {
    if (state.dead || state.view === mode) return;
    let recentre = false;
    if (state.view === 'variables') {
      recordMatrixPosition();
      hideReveal(false);
    } else if (restore && structure.position?.name) {
      // the variable may have been moved to a section that the current tab hides
      const position = structure.position;
      const row = allRows().find((candidate) => candidate.name === position.name);
      if (row && state.tab !== ALL_SECTIONS && state.tab !== row.section) state.tab = row.section;
      recentre = !!row && position.section !== row.section;
    }
    state.view = mode;
    syncView();
    render();
    if (mode === 'structure') focusItem(structure.focus);
    else if (restore && structure.position) restoreMatrixPosition(structure.position, recentre);
  }

  function showInStructure(row) {
    const id = 'key:' + row.name;
    const same = lastMatrixFocus?.name === row.name;
    lastMatrixFocus = { name: row.name, col: (same && lastMatrixFocus.col) || visibleLayers()[0]?.id || null };
    for (let up = structureModel().byId.get(id)?.parent; up; up = up.parent) structure.expanded.add(up.id);
    structure.focus = id;
    setView('structure');
    focusItem(id, 'center');
  }

  function wireStructure() {
    const tree = $('structure-tree');
    const find = $('find-input');
    $('view-variables').addEventListener('click', () => setView('variables'));
    $('view-structure').addEventListener('click', () => setView('structure'));
    $('grid-wrap').addEventListener('focusin', (event) => {
      const host = event.target.closest?.('[data-name]');
      if (!host) return;
      const name = host.dataset.name;
      lastMatrixFocus = { name, col: host.dataset.col ?? (lastMatrixFocus?.name === name ? lastMatrixFocus.col : null) };
    });
    tree.addEventListener('focusin', (event) => {
      const id = event.target.closest?.('[role="treeitem"]')?.dataset.id;
      if (id) setRoving(id);
    });
    tree.addEventListener('click', (event) => {
      const item = event.target.closest('[role="treeitem"]');
      if (!item || event.target.closest('button, input, select, form')) return;
      const node = structure.shown.find((candidate) => candidate.id === item.dataset.id);
      if (node?.kind === 'group') setExpanded(node.id, !structure.expanded.has(node.id));
      else if (node) focusItem(node.id);
    });
    tree.addEventListener('keydown', treeKey);
    $('expand-all').addEventListener('click', () => expandAll(true));
    $('collapse-all').addEventListener('click', () => expandAll(false));
    $('find-btn').addEventListener('click', () => { if (structure.find.open) find.focus(); else openFind(); });
    $('find-next').addEventListener('click', () => findStep(1));
    $('find-prev').addEventListener('click', () => findStep(-1));
    $('find-close').addEventListener('click', closeFind);
    find.addEventListener('input', () => {
      structure.find.query = find.value;
      structure.find.current = null;
      if (find.value.trim()) findStep(1); else renderStructure();
    });
    find.addEventListener('keydown', (event) => {
      if (event.isComposing || event.keyCode === 229) return;
      if (event.key === 'Enter') { event.preventDefault(); findStep(event.shiftKey ? -1 : 1); }
      else if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); closeFind(); }
    });
  }

  // ---------- modal ----------
  function setModal(title, nodes, { save = false, reload = false } = {}) {
    $('modal-title').textContent = title;
    $('modal-body').replaceChildren(...nodes);
    $('modal-save').hidden = !save;
    $('modal-reload').hidden = !reload;
    $('modal-save').disabled = state.busy;
    state.saveBlocked = false;
    if (!$('modal').open) $('modal').showModal();
  }

  function msgList(items, cls) {
    return el('ul', { class: 'msg-list ' + (cls || '') }, items.map((m) => el('li', { text: m })));
  }

  function diffBlock(text) {
    const block = el('div', { class: 'diff' });
    for (const line of String(text).split('\n')) {
      let cls = '';
      if (line.startsWith('+++') || line.startsWith('---')) cls = 'meta';
      else if (line.startsWith('@@')) cls = 'hunk';
      else if (line.startsWith('+')) cls = 'add';
      else if (line.startsWith('-')) cls = 'del';
      block.append(el('div', { class: cls, text: line === '' ? ' ' : line }));
    }
    return block;
  }

  // one request at a time: a second click would reuse the old etags and end in a bogus conflict
  async function exclusive(fn) {
    if (state.busy) return;
    state.busy = true;
    $('preview-btn').disabled = true;
    $('modal-save').disabled = true;
    try {
      await fn();
    } finally {
      state.busy = false;
      if (!state.dead) {
        $('preview-btn').disabled = includedChanges().length === 0;
        $('modal-save').disabled = state.saveBlocked;
      }
    }
  }

  async function preview() {
    const changes = includedChanges();
    if (!changes.length) return;
    const snap = { payload: payload(changes), rev: state.rev, ids: changes.map((c) => c.id) };
    const { status, ok, json } = await api('/api/preview', snap.payload);
    if (state.rev !== snap.rev) {
      for (const c of snap.payload.changes) wipe(c);
      toast('The changes were modified while previewing. Preview again.', true);
      return;
    }
    if (status === 409) return conflict(json);
    if (status === 422) return invalid(json);
    if (!ok || !json) { toast('Preview failed.', true); return; }
    state.snapshot = snap;
    const nodes = [];
    const fresh = json.newProblems || [];
    const existing = (json.problems || []).filter((p) => !fresh.includes(p));
    if (fresh.length) {
      nodes.push(el('h3', { class: 'msg-error', text: 'These changes introduce problems, saving is disabled' }), msgList(fresh, 'msg-error'));
    }
    if (!json.files.length) nodes.push(el('p', { text: 'No file would change.' }));
    const tree = layoutTree();
    const summaries = [];
    for (const change of changes.filter((c) => c.edit)) {
      const edit = change.edit;
      const index = indexTree(tree);
      const path = (node) => node && node !== tree ? [path(index.get(node.id)?.parent), node.name || node.group].filter(Boolean).join(' / ') : '';
      const source = path(index.get(edit.target)?.parent) || 'Unassigned';
      const destination = path(index.get(edit.to)?.node);
      summaries.push(edit.kind === 'move' && edit.key ? edit.key + ': ' + source + ' → ' + destination : change.name);
      applyLayout(tree, edit, false);
    }
    for (const f of json.files) {
      nodes.push(el('div', { class: 'diff-file', text: f.file }));
      if (f.file.split('/').pop() === 'layout.json') {
        nodes.push(msgList(summaries), el('details', { class: 'layout-diff' }, [el('summary', { text: 'Show layout.json diff' }), diffBlock(f.diff)]));
      } else nodes.push(diffBlock(f.diff));
    }
    if (existing.length) {
      nodes.push(el('h3', { class: 'hint', text: 'Existing problems (not caused by these changes)' }), msgList(existing, 'hint'));
    }
    setModal('Preview of ' + changes.length + ' change' + (changes.length === 1 ? '' : 's'), nodes, { save: true });
    state.saveBlocked = fresh.length > 0;
    $('modal-save').disabled = true; // enabled again by exclusive()
  }

  function conflict(json) {
    const files = json && json.files ? json.files.join(', ') : '';
    setModal('Conflict', [
      el('p', { class: 'msg-error', text: 'Files changed on disk: ' + files }),
      el('p', { text: 'Reload to pick up the new content. Your pending changes are kept; preview them again afterwards.' }),
    ], { reload: true });
  }

  function invalid(json) {
    const messages = json && json.messages && json.messages.length ? json.messages : ['The changes were rejected.'];
    setModal('Cannot apply the changes', [msgList(messages, 'msg-error')]);
  }

  async function save() {
    const snap = state.snapshot;
    if (!snap || snap.rev !== state.rev) {
      setModal('Preview again', [el('p', { class: 'msg-error', text: 'The changes were modified after the preview; preview again.' })]);
      return;
    }
    const { status, ok, json } = await api('/api/save', snap.payload);
    if (status === 409) return conflict(json);
    if (status === 422) return invalid(json);
    if (!ok || !json) { setModal('Save failed', [el('p', { class: 'msg-error', text: 'The server could not save the changes.' })]); return; }
    // only the changes that were sent are done; whatever was queued while the request was in flight stays
    const paths = structurePaths();
    clearSnapshot();
    const sent = new Set(snap.ids);
    for (const c of state.queue) if (sent.has(c.id)) wipe(c);
    state.queue = state.queue.filter((c) => !sent.has(c.id));
    state.rev++;
    state.editing = null;
    adoptMatrix(json.matrix, paths);
    if ($('modal').open) $('modal').close();
    render();
    toast('Saved: ' + (json.saved || []).join(', '));
    guarded(async () => {
      const r = await api('/api/matrix');
      if (r.ok && r.json) { state.problems = r.json.problems || []; state.csrf = r.json.csrf || state.csrf; adoptMatrix(r.json.matrix); render(); }
    });
  }

  async function reload() {
    clearSnapshot();
    await load();
    $('modal').close();
    toast('Reloaded from disk. Preview your changes again.');
  }

  async function quit() {
    if (state.queue.length && !window.confirm('You have ' + state.queue.length + ' unsaved change(s). Quit anyway?')) return;
    const { ok } = await api('/api/quit', {});
    if (!ok) { toast('Could not stop the editor.', true); return; }
    clearSnapshot();
    for (const c of state.queue) wipe(c);
    state.queue.length = 0;
    lock('Editor stopped, you can close this tab.');
  }

  // ---------- keep-alive ----------
  // the server stops after a while without requests: keep it alive while changes are queued
  let pingTimer = null;
  function startPinging(idleSeconds) {
    const seconds = Math.min(60, Math.max(5, (Number(idleSeconds) || 900) / 3));
    if (pingTimer !== null) clearInterval(pingTimer);
    pingTimer = setInterval(() => { ping(); }, seconds * 1000);
  }

  async function ping() {
    if (state.dead || !state.queue.length || document.visibilityState !== 'visible') return;
    const warning = $('ping-warning');
    try {
      const { ok } = await api('/api/ping');
      warning.hidden = ok;
    } catch (error) {
      if (!(error instanceof AuthError)) warning.hidden = false;
    }
  }

  // ---------- wiring ----------
  function openAddVariable(target = null) {
    const dialog = $('add-dialog');
    if (state.dead || dialog.open) return;
    renderSectionSelect();
    const select = $('add-section');
    const choice = target === null ? NO_SECTION : 'g:' + target;
    if ([...select.options].some((option) => option.value === choice)) select.value = choice;
    else select.value = NO_SECTION;
    $('add-name').value = '';
    $('add-section-name').value = '';
    toggleNewSectionName();
    dialog.showModal();
    $('add-name').focus();
  }

  function addVariable(event) {
    event.preventDefault();
    const name = $('add-name').value.trim();
    if (!NAME_RE.test(name)) { toast('Name must match ^[A-Z_][A-Z0-9_]*$', true); return; }
    if (allRows().some((row) => row.name === name)) { toast(name + ' already exists.', true); return; }
    const choice = $('add-section').value;
    const tree = projectedLayout();
    let target = choice.startsWith('g:') ? choice.slice(2) : null;
    if (choice === '__new') {
      const title = groupName($('add-section-name').value);
      if (!title) return;
      target = tree.items.find((node) => node.name === title)?.id ?? createGroup(tree, title, name);
      if (!target) return;
    }

    state.newRows.push({ name });
    if (target && !layoutEdit('Assign ' + name, { kind: 'move', target: 'key:' + name, key: name, to: target }, false)) {
      state.newRows = state.newRows.filter((row) => row.name !== name);
      return;
    }

    state.tab = allRows().find((row) => row.name === name)?.section ?? null;
    state.filter = '';
    state.missingIn = '';
    state.disabledOnly = false;
    $('filter').value = '';
    $('disabled-filter').checked = false;
    $('add-dialog').close();
    if (state.view !== 'variables') setView('variables', false);
    else render();
    const row = [...$('grid').querySelectorAll('th.name')].find((cell) => cell.title === name);
    row?.setAttribute('tabindex', '-1');
    row?.focus();
  }

  function init() {
    if (!pageKey) {
      lock('This page was reloaded or opened again and lost its access. Start the editor again and open the new URL.');
      return;
    }
    window.addEventListener('beforeunload', (event) => {
      if (!state.dead && state.queue.length > 0) event.preventDefault();
    });
    $('vault-menu').replaceChildren(actionMenu('Vault menu', [
      btn('Layout…', 'Manage vault layout', () => state.matrix.layout?.writable ? openLayout() : openSections()),
      btn('Visible layers…', 'Choose visible layers', openColumns),
      btn('Export CSV', 'Export CSV', () => guarded(exportCsv)),
      btn('Quit', 'Quit editor', () => guarded(quit)),
    ], 'Menu'));
    wireStructure();
    $('add-btn').addEventListener('click', () => {
      const current = projectedLayout().items.find((group) => group.name === state.tab);
      openAddVariable(current?.id ?? null);
    });
    $('add-cancel').addEventListener('click', () => $('add-dialog').close());
    $('missing-filter').addEventListener('change', (e) => { state.missingIn = e.target.value; renderGrid(); });
    $('show-comments').addEventListener('change', renderGrid);
    $('disabled-filter').addEventListener('change', (event) => { state.disabledOnly = event.target.checked; renderGrid(); });
    document.addEventListener('visibilitychange', () => { if (document.hidden) hideReveal(); });
    $('filter').addEventListener('input', (e) => { state.filter = e.target.value; renderGrid(); });
    $('add-form').addEventListener('submit', addVariable);
    $('add-section').addEventListener('change', toggleNewSectionName);
    $('preview-btn').addEventListener('click', () => guarded(() => exclusive(preview)));
    $('discard-btn').addEventListener('click', discardAll);
    $('modal').addEventListener('close', clearSnapshot);
    $('modal-save').addEventListener('click', () => guarded(() => exclusive(save)));
    $('modal-reload').addEventListener('click', () => guarded(reload));
    $('modal-close').addEventListener('click', () => $('modal').close());
    $('key-cancel').addEventListener('click', cancelUnlock);
    $('key-close').addEventListener('click', closeKeyDialog);
    $('key-dialog').addEventListener('close', () => { if (unlockState.running) cancelUnlock(); });
    document.addEventListener('visibilitychange', () => { ping(); });
    startPinging(null);
    guarded(load);
  }

  // the start URL carries the one-time token: drop it from the address bar and the history
  if (location.search !== '') history.replaceState(null, '', '/');
  init();
})();
