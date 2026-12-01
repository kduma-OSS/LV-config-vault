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
    skipped: [], // {name, message}: layout changes dropped by a replay, shown until dismissed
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
    signatures: null, // the signing block of the server (null: signing is off)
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
    const fromSave = paths !== null;
    const changed = previous && JSON.stringify(previous.document) !== JSON.stringify(matrix.layout?.document);
    if (changed && !paths) paths = structurePaths();
    state.matrix = matrix;
    if (matrix.columns.length && !visibleLayers().length) hiddenLayers.delete(matrix.columns[0].id);
    if (!state.tabInitialized) {
      state.tab = projectedLayout().items[0]?.name ?? ALL_SECTIONS;
      state.tabInitialized = true;
    }
    if (changed) {
      if (fromSave) followGroups(paths);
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
    adoptSignatures(json.signatures);
    if (typeof json.revealKey === 'string') state.revealKey = json.revealKey;
    adoptMatrix(json.matrix);
    render();
  }

  // IDs exist only during replay. Existing groups use their original path and
  // new groups use the creating edit's ID, so later edits survive local renames.
  function layoutTree() {
    const tree = { id: 'root', items: structuredClone(state.matrix.layout?.document?.sections || []) };
    // headings are identified by their name in the group, separators by their place in it; new ones by the creating edit
    function identify(node, parent, at = 0) {
      if (node.key) node.id = 'key:' + node.key;
      else if (node.heading !== undefined) node.id = JSON.stringify([parent.id, 'heading', node.heading]);
      else if (node.separator) node.id = JSON.stringify([parent.id, 'separator', at]);
      else node.id = JSON.stringify([parent.id, node.name ?? node.group]);
      (node.items || []).forEach((child, position) => identify(child, node, position));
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

  // ---- layout edits ----
  // Every edit is {kind, ...}. A move edit covers a whole batch: {kind:'move', to, before, chain, moves:[{target, key?, from, position}]}
  // with `moves` in document order. `before` is the first following sibling of the destination that is not moved
  // (null: at the end) and `chain` lists the siblings after it as fallback anchors when it disappears.
  const failure = (code, message, extra = {}) => ({ ok: false, code, message, ...extra });
  const SUCCESS = { ok: true };

  function groupPath(index, id) {
    const parts = [];
    for (let entry = index.get(id); entry?.parent; entry = index.get(entry.parent.id)) parts.unshift(entry.node.name ?? entry.node.group ?? entry.node.heading ?? 'separator');
    return parts.join(' / ');
  }

  // headings and separators are leaves of a group like keys, but they carry no variable
  const markLabel = (node) => node?.heading !== undefined ? 'heading ' + node.heading : node?.separator ? 'separator' : null;
  const isMark = (node) => node?.heading !== undefined || node?.separator === true;
  // what a removal expects to find: the note of a heading, the description of a key or group
  const removalState = (node) => node?.heading !== undefined ? node.note || '' : node?.description || '';

  // A readable label of a node id: keys by name, groups by path ("Section / Subsection"), null as Unassigned.
  function nodeLabel(index, id, labels = null) {
    if (id === null || id === undefined || id === UNASSIGNED) return 'Unassigned';
    if (id === 'root') return 'the top level';
    if (id.startsWith('key:')) return id.slice(4);
    const mark = markLabel(index.get(id)?.node);
    if (mark) return mark;
    return (index.has(id) ? groupPath(index, id) : labels?.[id]) || 'a group that was removed';
  }

  // ---- regroup: a group or heading changes its level ----
  // {kind:'regroup', target, to, before, chain, level, was:{kind, parent, name, note}}: `level` is what the target becomes ('section' at the
  // top level, 'subsection' of the section `to`, 'heading' among the items of `to`), `before` the sibling it lands before (null: at the end).
  const kindOf = (node, tree) => node === tree ? 'root' : node?.name !== undefined ? 'section' : node?.group !== undefined ? 'subsection'
    : node?.heading !== undefined ? 'heading' : node?.separator ? 'separator' : node?.key !== undefined ? 'key' : null;
  const titleOf = (node) => node.name ?? node.group ?? node.heading;
  // true when `node` is `ancestor` or lies inside it
  function within(index, node, ancestor) {
    for (let at = index.get(node.id); at; at = index.get(at.parent?.id)) if (at.node === ancestor) return true;
    return false;
  }
  // a change inside one level (a reorder, a heading moved as it is) is a plain move, every other one a regroup
  const plainMove = (kind, level, parentId, to) => kind === 'separator' || kind === 'key' || (kind === 'section' && level === 'section')
    || (kind === 'subsection' && level === 'subsection' && parentId === to) || (kind === 'heading' && level === 'heading');
  // the run of a heading: the keys right after it, up to the next heading, separator or group
  const runOf = (parent, node) => {
    const run = [];
    for (let at = parent.items.indexOf(node) + 1; parent.items[at]?.key !== undefined; at++) run.push(parent.items[at]);
    return run;
  };
  const variables = (count) => count + (count === 1 ? ' variable' : ' variables');
  // A heading block (a heading with its run, or a group that becomes a heading) may only land where no key follows it, or its
  // heading would take someone else's keys: before a heading, separator or subsection, or at the end of the own items.
  // `moved`: ids that leave `items`; `anchor`: the sibling it would land before (null: at the end). Returns the snapped anchor.
  function snapBlock(items, moved, anchor) {
    const rest = items.filter((n) => !moved.has(n.id));
    let at = anchor ? rest.findIndex((n) => n.id === anchor) : rest.length;
    if (at < 0) return anchor;
    if (!anchor) {
      const sub = rest.findIndex((n) => n.items); // a section's own items come before its subsections
      if (sub >= 0) at = sub;
    }
    while (rest[at]?.key !== undefined) at++;
    return rest[at]?.id ?? null;
  }
  const headingFor = (owner, group) => ({ id: JSON.stringify([owner.id, 'heading', titleOf(group)]), heading: titleOf(group), ...(group.note ? { note: group.note } : {}) });
  // a group's items as one flat run: its own items, then each former subsection as a heading followed by its items
  const flatten = (group, owner) => [...group.items.filter((n) => !n.items), ...group.items.filter((n) => n.items).flatMap((sub) => [headingFor(owner, sub), ...sub.items])];
  const repeatedHeading = (items) => {
    const seen = new Set();
    for (const item of items) {
      if (item.heading === undefined) continue;
      if (seen.has(item.heading)) return item.heading;
      seen.add(item.heading);
    }
    return null;
  };

  function applyRegroup(tree, index, edit, check, label) {
    const { node, parent } = index.get(edit.target) || {};
    if (!node || node === tree) return failure('missing', label(edit.target) + ' no longer exists', { target: edit.target });
    const kind = kindOf(node, tree);
    const title = titleOf(node);
    const extra = { target: edit.target };
    if (!['section', 'subsection', 'heading'].includes(kind)) return failure('invalid', title + ' cannot change its level', extra);
    const was = edit.was;
    if (check && was) {
      if (title !== was.name) return failure('changed', was.name + ' is now named ' + title, extra);
      if (kind !== was.kind) return failure('changed', title + ' is no longer a ' + was.kind, extra);
      if (parent.id !== was.parent) return failure('moved', title + ' is no longer in "' + label(was.parent) + '"', extra);
      if ((node.note || '') !== (was.note || '')) return failure('changed', 'the note of ' + title + ' changed', extra);
    }
    const dest = index.get(edit.to)?.node;
    if (!dest?.items) return failure('destination-missing', 'destination "' + label(edit.to) + '" no longer exists', { target: edit.to });
    if (within(index, dest, node)) return failure('invalid', title + ' cannot be moved into itself', extra);
    const to = kindOf(dest, tree);
    const level = edit.level;
    const fits = level === 'section' ? to === 'root' && kind !== 'section'
      : level === 'subsection' ? to === 'section'
      : level === 'heading' && (to === 'section' || to === 'subsection') && kind !== 'heading';
    if (!fits) return failure('invalid', title + ' can no longer be placed in "' + label(edit.to) + '"', extra);

    // the new shape of the target (nothing is changed yet)
    const run = kind === 'heading' ? runOf(parent, node) : [];
    const { name, group, heading, items, ...rest } = node;
    let made = null;
    let flat = null;
    if (level === 'section') made = { ...rest, id: node.id, name: title, items: kind === 'heading' ? run : items };
    else if (level === 'subsection') {
      made = { ...rest, id: node.id, group: title, items: [] };
      made.items = kind === 'section' ? flatten(node, made) : kind === 'subsection' ? items : run;
    } else flat = [headingFor(dest, node), ...flatten(node, dest)];

    if (level === 'section' && tree.items.some((n) => n !== node && n.name === title)) {
      return failure('duplicate', '"' + title + '" already exists as a section', extra);
    }
    if (level === 'subsection') {
      if (dest.items.some((n) => n !== node && n.group === title)) return failure('duplicate', '"' + title + '" already exists in "' + label(edit.to) + '"', extra);
      const twice = repeatedHeading(made.items);
      if (twice !== null) return failure('duplicate', 'the heading "' + twice + '" would appear twice in "' + label(edit.to) + ' / ' + title + '"', extra);
    }
    if (level === 'heading') {
      const twice = repeatedHeading([...dest.items.filter((n) => n !== node), ...flat]);
      if (twice !== null) return failure('duplicate', 'the heading "' + twice + '" would appear twice in "' + label(edit.to) + '"', { target: edit.to });
    }

    const moving = new Set([node, ...run]);
    const list = level === 'section' ? tree.items : dest.items;
    const rest2 = list.filter((n) => !moving.has(n));
    let anchor = null;
    if (edit.before) {
      if (rest2.some((n) => n.id === edit.before)) anchor = edit.before;
      else if (check) return failure('anchor', 'the position before ' + label(edit.before) + ' in "' + label(edit.to) + '" is gone', { target: edit.before });
      else anchor = (edit.chain || []).find((id) => rest2.some((n) => n.id === id)) ?? null;
    }
    for (const n of moving) parent.items.splice(parent.items.indexOf(n), 1); // in place: `list` may be the very array of the parent
    let offset = anchor ? list.findIndex((n) => n.id === anchor) : list.length;
    if (level === 'subsection') offset = Math.max(offset, list.findLastIndex((n) => !n.items) + 1); // a section's own items come first
    if (level === 'heading') {
      while (list[offset]?.key !== undefined) offset++; // never in the middle of a run: the new heading would take its keys
      const first = list.findIndex((n) => n.items);
      if (first >= 0 && offset > first) offset = first;
    }
    list.splice(offset, 0, ...(level === 'heading' ? flat : [made]));
    return SUCCESS;
  }

  function applyLayout(tree, edit, check = true) {
    const index = indexTree(tree);
    const label = (id) => nodeLabel(index, id, edit.labels);
    const { node, parent } = index.get(edit.target) || {};
    const destination = index.get(edit.to)?.node;
    const field = node?.name !== undefined ? 'name' : node?.heading !== undefined ? 'heading' : 'group';
    const unique = (siblings, name) => !siblings.some((n) => n !== node && (n.name ?? n.group ?? n.heading) === name && (field === 'heading') === (n.heading !== undefined));
    const gone = (id) => failure('missing', label(id) + ' no longer exists', { target: id });
    switch (edit.kind) {
      case 'create':
        if (node) return failure('exists', label(edit.target) + ' already exists', { target: edit.target });
        if (!destination) return failure('destination-missing', 'destination "' + label(edit.to) + '" no longer exists', { target: edit.to });
        if (!unique(destination.items, edit.value)) return failure('duplicate', '"' + edit.value + '" already exists in "' + label(edit.to) + '"', { target: edit.to });
        destination.items.push({ id: edit.target, [destination === tree ? 'name' : 'group']: edit.value, items: [] });
        return SUCCESS;
      case 'add-heading':
      case 'add-separator': {
        if (node) return failure('exists', label(edit.target) + ' already exists', { target: edit.target });
        if (!destination?.items || destination === tree) return failure('destination-missing', 'destination "' + label(edit.to) + '" no longer exists', { target: edit.to });
        const heading = edit.kind === 'add-heading';
        if (heading && destination.items.some((n) => n.heading === edit.value)) return failure('duplicate', 'the heading "' + edit.value + '" already exists in "' + label(edit.to) + '"', { target: edit.to });
        let at = destination.items.length;
        if (edit.before) {
          const found = destination.items.findIndex((n) => n.id === edit.before);
          if (found >= 0) at = found;
          else if (check) return failure('anchor', 'the position before ' + label(edit.before) + ' in "' + label(edit.to) + '" is gone', { target: edit.before });
          else at = (edit.chain || []).map((id) => destination.items.findIndex((n) => n.id === id)).find((i) => i >= 0) ?? at;
        }
        const first = destination.items.findIndex((n) => n.group !== undefined); // a section's own items come before its subsections
        if (first >= 0 && at > first) at = first;
        destination.items.splice(at, 0, heading ? { id: edit.target, heading: edit.value } : { id: edit.target, separator: true });
        return SUCCESS;
      }
      case 'regroup':
        return applyRegroup(tree, index, edit, check, label);
      case 'rename':
        if (!node) return gone(edit.target);
        if (check && node[field] !== edit.was) return failure('changed', edit.was + ' is now named ' + node[field], { target: edit.target });
        if (!unique(parent.items, edit.value)) return failure('duplicate', '"' + edit.value + '" already exists next to ' + edit.was, { target: edit.target });
        node[field] = edit.value;
        return SUCCESS;
      case 'describe':
        if (!node) return gone(edit.target);
        if (check && (node.description || '') !== edit.was) return failure('changed', 'the description of ' + label(edit.target) + ' changed', { key: node.key, target: edit.target });
        if (edit.value) node.description = edit.value; else delete node.description;
        return SUCCESS;
      case 'note':
        if (!(node?.items || isMark(node)) || node === tree || node.separator) return gone(edit.target);
        if (check && (node.note || '') !== edit.was) return failure('changed', 'the note of ' + label(edit.target) + ' changed', { target: edit.target });
        if (edit.value) node.note = edit.value; else delete node.note;
        return SUCCESS;
      case 'sync': // changes nothing in the tree: it only makes the save write the structure into every layer
        return SUCCESS;
      case 'import': // legacy inline comments become shared descriptions: one entry, many keys
        for (const item of edit.items) {
          const key = index.get(item.target)?.node;
          if (!key) return failure('missing', label(item.target) + ' no longer exists', { target: item.target });
          if (check && (key.description || '') !== item.was) return failure('changed', 'the description of ' + label(item.target) + ' changed', { key: key.key, target: item.target });
        }
        for (const item of edit.items) index.get(item.target).node.description = item.value;
        return SUCCESS;
      case 'remove':
        if (!node) return gone(edit.target);
        if (check && parent.id !== edit.from) return failure('moved', label(edit.target) + ' is no longer in "' + label(edit.from) + '"', { target: edit.target });
        if (node.items?.length) return failure('not-empty', label(edit.target) + ' is no longer empty', { target: edit.target });
        if (check && removalState(node) !== edit.was) return failure('changed', 'the description of ' + label(edit.target) + ' changed', { target: edit.target });
        parent.items.splice(parent.items.indexOf(node), 1);
        return SUCCESS;
      case 'move': {
        if (!destination) return failure('destination-missing', 'destination "' + label(edit.to) + '" no longer exists', { target: edit.to });
        const moved = new Set(edit.moves.map((move) => move.target));
        const found = [];
        // phase 1: validate everything, nothing is changed yet
        for (const move of edit.moves) {
          const entry = index.get(move.target);
          const name = move.key ?? label(move.target);
          const extra = { key: move.key, target: move.target };
          if (!move.key && !entry) return failure('missing', name + ' no longer exists', extra);
          if (!move.key && entry.node.items && entry.parent !== destination) return failure('parent', name + ' can only be reordered inside its own group', extra);
          if ((move.key || !entry?.node.items) && destination === tree) return failure('invalid', name + ' cannot be placed outside a section', extra);
          if (entry?.node.heading !== undefined && destination.items.some((n) => n !== entry.node && n.heading === entry.node.heading)) {
            return failure('duplicate', 'the heading "' + entry.node.heading + '" already exists in "' + label(edit.to) + '"', extra);
          }
          if (check && entry?.node.heading !== undefined && move.run) {
            const now = runOf(entry.parent, entry.node).map((n) => n.id);
            const lost = move.run.find((id) => !now.includes(id));
            const gained = now.find((id) => !move.run.includes(id));
            if (lost) return failure('changed', name + ': ' + label(lost) + ' is no longer under it', extra);
            if (gained) return failure('changed', name + ': ' + label(gained) + ' now follows it', extra);
          }
          if (check && (entry?.parent?.id ?? null) !== move.from) {
            return failure('moved', name + ': expected in "' + label(move.from) + '", now in "' + label(entry?.parent?.id ?? null) + '"', extra);
          }
          if (check && move.position && entry?.parent) {
            const position = siblingPosition(entry.parent, entry.node);
            const same = (ids) => ids.filter((id) => !moved.has(id));
            if (same(move.position.before).some((id) => position.after.includes(id)) || same(move.position.after).some((id) => position.before.includes(id))) {
              return failure('position', name + ': its neighbours in "' + label(entry.parent.id) + '" were reordered', extra);
            }
          }
          found.push(entry?.node ?? null);
        }
        const rest = destination.items.filter((n) => !moved.has(n.id));
        const present = (id) => rest.some((n) => n.id === id);
        let anchor = null;
        if (edit.before) {
          if (present(edit.before)) anchor = edit.before;
          else if (check) return failure('anchor', 'the position before ' + label(edit.before) + ' in "' + label(edit.to) + '" is gone', { target: edit.before });
          else anchor = (edit.chain || []).find(present) ?? null;
        }
        // phase 2: detach every node, then place them with one splice
        found.forEach((item, at) => {
          if (item) index.get(edit.moves[at].target).parent.items.splice(index.get(edit.moves[at].target).parent.items.indexOf(item), 1);
        });
        let offset = anchor ? destination.items.findIndex((n) => n.id === anchor) : destination.items.length;
        // a key lands among the section's own keys: never behind a subsection
        if (destination.name !== undefined && destination !== tree && edit.moves.every((move, at) => move.key || (found[at] && !found[at].items))) {
          const first = destination.items.findIndex((n) => n.group !== undefined);
          if (first >= 0 && offset > first) offset = first;
        }
        // and a subsection never lands before them
        if (destination.name !== undefined && destination !== tree && found.every((item) => item?.items)) {
          const lastLeaf = destination.items.findLastIndex((n) => !n.items);
          if (offset <= lastLeaf) offset = lastLeaf + 1;
        }
        destination.items.splice(offset, 0, ...edit.moves.map((move, at) => found[at] ?? { id: move.target, key: move.key }));
        return SUCCESS;
      }
    }
    return failure('unknown', 'unknown change');
  }

  function siblingPosition(parent, node) {
    const at = parent.items.indexOf(node);
    return {
      before: parent.items.slice(0, at).map((sibling) => sibling.id),
      after: parent.items.slice(at + 1).map((sibling) => sibling.id),
    };
  }

  // The structure of a tree without its texts: used to tell that a move changed nothing.
  function signature(tree) {
    const part = (node) => node.items ? [node.id, node.items.map(part)] : node.id;
    return JSON.stringify(part(tree));
  }

  function layoutExpectation(tree, edit) {
    const index = indexTree(tree);
    const { node, parent } = index.get(edit.target) || {};
    const ids = [edit.to, edit.before, edit.target, edit.from, ...(edit.kind === 'regroup' ? [parent?.id] : []), ...(edit.moves || []).flatMap((move) => [move.target, move.from])];
    const labels = { ...edit.labels };
    for (const id of ids) if (id && !id.startsWith('key:') && index.has(id)) labels[id] = nodeLabel(index, id);
    const was = edit.kind === 'rename' ? node?.name ?? node?.group ?? node?.heading : edit.kind === 'note' ? node?.note || '' : edit.kind === 'remove' ? removalState(node) : node?.description || '';
    const expected = { ...edit, labels, was };
    if (edit.kind === 'import') expected.items = edit.items.map((item) => ({ ...item, was: index.get(item.target)?.node.description || '' }));
    if (edit.kind === 'regroup') expected.was = { kind: kindOf(node, tree), parent: parent?.id ?? null, name: node ? titleOf(node) : '', note: node?.note || '' };
    if (edit.kind !== 'move') return expected;
    delete expected.was;
    expected.moves = edit.moves.map((move) => {
      const entry = index.get(move.target);
      const run = entry?.node.heading !== undefined ? { run: runOf(entry.parent, entry.node).map((n) => n.id) } : {};
      return { ...move, ...run, from: entry?.parent?.id ?? null, position: entry?.parent?.id === edit.to ? siblingPosition(entry.parent, entry.node) : null };
    });
    return expected;
  }

  function projectedLayout(changes = state.queue) {
    const tree = layoutTree();
    for (const change of changes) if (change.op === 'layout') applyLayout(tree, change.edit, false);
    return tree;
  }

  // check: after a reload the recorded expectations must still hold, otherwise the whole entry is skipped.
  function replayLayoutAfterChange(check = false) {
    const tree = layoutTree();
    const skipped = [];
    state.queue = state.queue.filter((change) => {
      if (change.op !== 'layout') return true;
      const edit = layoutExpectation(tree, change.edit);
      const result = state.matrix.layout.writable ? applyLayout(tree, check ? change.edit : edit, check) : failure('read-only', 'the layout is read-only');
      if (!result.ok) {
        skipped.push({ name: change.name, message: result.message });
        return false;
      }
      change.edit = edit;
      return true;
    });
    if (skipped.length) {
      state.skipped.push(...skipped);
      for (const { name, message } of skipped) toast((check ? 'Skipped after reload: ' : 'Skipped: ') + name + ' — ' + message, true);
      touched();
    }
    return skipped;
  }

  function layoutDocument(changes) {
    function item(node) {
      const { id, items, ...fields } = node;
      return items ? { ...fields, items: items.map(item) } : fields;
    }
    return { version: 1, sections: projectedLayout(changes).items.map(item) }; // keys in no group stay where they are: the server keeps them unassigned
  }

  // Returns true when queued, 'noop' when a move would change nothing (nothing is queued), false when it cannot apply.
  function layoutEdit(name, edit, redraw = true, tree = projectedLayout(), drafts = []) {
    const expected = layoutExpectation(tree, edit);
    if (!state.matrix.layout.writable) { toast('Cannot apply ' + name + ': the layout is read-only.', true); return false; }
    const before = edit.kind === 'move' ? signature(tree) : null;
    const result = applyLayout(tree, expected);
    if (!result.ok) {
      toast('Cannot apply ' + name + ': ' + result.message, true);
      return false;
    }
    if (before !== null && before === signature(tree)) return 'noop';
    touched();
    const keys = edit.kind === 'move' ? (edit.moves || []).map((move) => move.key).filter(Boolean) : edit.target.startsWith('key:') ? [edit.target.slice(4)] : [];
    if (edit.kind.startsWith('add-') && edit.before?.startsWith('key:')) keys.push(edit.before.slice(4)); // above a draft: it is saved together with that draft
    const entryDrafts = [...new Set([...drafts, ...keys.filter((key) => state.newRows.some((row) => row.name === key))])];
    state.queue.push({ op: 'layout', column: '@layout', id: ++seq, name, edit: expected, drafts: entryDrafts });
    if (redraw) render();
    return true;
  }

  function groupName(raw, what = 'group name') {
    const text = raw?.trim();
    if (!text || text.includes('==') || /[\x00-\x1f\x7f]/.test(text) || new TextEncoder().encode(text).length > 200) {
      if (raw !== null) toast('Enter a single-line ' + what + ' of up to 200 bytes without ==.', true);
      return null;
    }
    return text;
  }

  function createGroup(parent, value, draft = null) {
    if (!value) return null;
    const id = 'new:' + (++seq);
    return layoutEdit('Create ' + value, { kind: 'create', to: parent.id, target: id, value }, !draft, projectedLayout(), draft ? [draft] : []) ? id : null;
  }

  // The one builder of moves: drag, Move to…, Move up/down and the assignment of new variables use it.
  // ids: 'key:NAME' ids (keys of the layout or unassigned ones) or one group id; before: a sibling of the destination or null.
  function moveItems(ids, destinationId, beforeId = null, { name = null, redraw = true } = {}) {
    const tree = projectedLayout();
    const index = indexTree(tree);
    const destination = index.get(destinationId)?.node;
    if (!destination?.items) { toast('Cannot move: the destination no longer exists.', true); return false; }
    const order = new Map([...index.keys()].map((id, at) => [id, at]));
    const rows = allRows();
    const rank = (id) => order.get(id) ?? order.size + rows.findIndex((row) => 'key:' + row.name === id);
    const wanted = [...new Set(ids)].filter((id) => index.has(id) || (id.startsWith('key:') && rows.some((row) => 'key:' + row.name === id)));
    // a heading always moves with its run
    const blocks = wanted.filter((id) => index.get(id)?.node.heading !== undefined);
    const unique = [...new Set([...wanted, ...blocks.flatMap((id) => runOf(index.get(id).parent, index.get(id).node).map((n) => n.id))])];
    unique.sort((a, b) => rank(a) - rank(b));
    if (!unique.length) return false;
    const moved = new Set(unique);
    const rest = destination.items.filter((n) => !moved.has(n.id));
    let anchor = beforeId;
    if (anchor && !destination.items.some((n) => n.id === anchor)) { toast('Cannot move: the position no longer exists.', true); return false; }
    if (anchor && moved.has(anchor)) {
      const at = destination.items.findIndex((n) => n.id === anchor);
      anchor = destination.items.slice(at + 1).find((n) => !moved.has(n.id))?.id ?? null;
    }
    // a key lands among the section's own keys, before its first subsection; a drop on the section header is the end of those keys
    if (destination !== tree && destination.name !== undefined && unique.every((id) => !index.get(id)?.node.items)) {
      const first = rest.find((n) => n.group !== undefined);
      if (first && (anchor === null || destination.items.find((n) => n.id === anchor)?.group !== undefined)) anchor = first.id;
    }
    if (blocks.length) anchor = snapBlock(destination.items, moved, anchor);
    const chain = anchor ? rest.slice(rest.findIndex((n) => n.id === anchor) + 1).map((n) => n.id).slice(0, 8) : [];
    const moves = unique.map((id) => ({ target: id, ...(index.has(id) && !index.get(id).node.key ? {} : { key: id.slice(4) }), from: index.get(id)?.parent?.id ?? null, position: null }));
    const labelOf = (id) => nodeLabel(index, id);
    const title = name ?? (blocks.length === 1
      ? 'Move heading ' + index.get(blocks[0]).node.heading + (unique.length > 1 ? ' (' + variables(unique.length - 1) + ')' : '')
      : 'Move ' + (moves.length === 1 ? moves[0].key ?? labelOf(moves[0].target) : moves.length + ' variables to ' + labelOf(destinationId)));
    const edit = { kind: 'move', to: destinationId, before: anchor, chain, moves, labels: { [destinationId]: labelOf(destinationId) } };
    const result = layoutEdit(title, edit, false);
    if (result === true) {
      if (destination !== tree) for (let up = destination; up && up !== tree; up = index.get(up.id)?.parent) structure.expanded.add(up.id);
      if (redraw) render();
    }
    return result;
  }

  // One regroup entry: the group or heading `id` becomes a section (toId 'root'), a subsection of the section toId or a heading in toId.
  function regroupItem(id, toId, beforeId, level, { redraw = true } = {}) {
    const tree = projectedLayout();
    const index = indexTree(tree);
    const entry = index.get(id);
    const destination = index.get(toId)?.node;
    if (!entry || !destination?.items) { toast('Cannot move: the item or its destination no longer exists.', true); return false; }
    const kind = kindOf(entry.node, tree);
    let anchor = beforeId;
    if (anchor === id) anchor = destination.items[destination.items.indexOf(entry.node) + 1]?.id ?? null;
    if (anchor && !destination.items.some((n) => n.id === anchor)) { toast('Cannot move: the position no longer exists.', true); return false; }
    if (level === 'heading') anchor = snapBlock(destination.items, new Set([id]), anchor);
    const rest = destination.items.filter((n) => n.id !== id);
    const chain = anchor ? rest.slice(rest.findIndex((n) => n.id === anchor) + 1).map((n) => n.id).slice(0, 8) : [];
    const where = nodeLabel(index, toId);
    const title = titleOf(entry.node);
    const name = level === 'section' ? 'Make ' + title + ' a section'
      : level === 'heading' ? 'Make ' + title + ' a heading in ' + where
      : kind === 'subsection' ? 'Move ' + title + ' to ' + where : 'Make ' + title + ' a subsection of ' + where;
    const edit = { kind: 'regroup', target: id, to: toId, before: anchor, chain, level, labels: { [toId]: where } };
    const result = layoutEdit(name, edit, false, tree);
    if (result !== true) return false;
    for (let up = destination; up && up !== tree; up = index.get(up.id)?.parent) structure.expanded.add(up.id);
    const made = level === 'heading' ? JSON.stringify([toId, 'heading', title]) : id;
    if (level !== 'heading') structure.expanded.add(made);
    structure.focus = made;
    if (redraw) render();
    return true;
  }

  // The one entry point of drag, Move to… and the quick actions for a section, subsection or heading.
  function placeItem(id, level, toId, beforeId) {
    const tree = projectedLayout();
    const entry = indexTree(tree).get(id);
    if (!entry) { toast('Cannot move: the item no longer exists.', true); return false; }
    return plainMove(kindOf(entry.node, tree), level, entry.parent?.id, toId) ? moveItems([id], toId, beforeId) : regroupItem(id, toId, beforeId, level);
  }

  function removeItem(node, parent) {
    layoutEdit(node.separator ? 'Remove separator' : 'Remove ' + (markLabel(node) ?? node.key ?? node.name ?? node.group), {
      kind: 'remove', target: node.id, from: parent.id, was: removalState(node),
    });
  }

  // ---- texts: the limits of CommentText on the server (the server stays the judge, this only saves a round trip) ----
  const BANNER_TITLE = /^#{3,}\s+(.+?)\s+#{3,}$/;
  const inlineText = (suffix) => {
    const text = suffix.trimStart().slice(1);
    return (text.startsWith(' ') ? text.slice(1) : text).trimEnd();
  };
  const bannerLike = (line) => [line.trim(), inlineText(line.trim())].some((text) => /^#{3,}$/.test(text) || BANNER_TITLE.test(text));

  // kind: 'note' | 'description' | 'layer note'. Returns a message (never the text itself) or null when the text is fine.
  function textError(raw, kind) {
    const text = normaliseComment(raw);
    if (!text) return null;
    const what = 'A ' + kind;
    if (/[\x00-\x09\x0B-\x1F\x7F]/.test(text)) return what + ' must not contain control characters.';
    if (/[\p{Cf}\u2028\u2029]/u.test(text)) return what + ' must not contain invisible formatting characters.';
    const lines = text.split('\n');
    if (kind === 'layer note' && lines.length > 1) return 'A layer note must fit on one line.';
    if (lines.length > 20) return what + ' can have at most 20 lines.';
    if (Array.from(text).length > 2000) return what + ' can have at most 2000 characters.';
    for (const line of lines) {
      if (Array.from(line).length > 500) return 'A line of a ' + kind + ' can have at most 500 characters.';
      const shown = ('# ' + line).trimEnd();
      if (/^#\s*==\s*([^\s=\-].*?)\s*==\s*$/.test(shown)) return 'A ' + kind + ' line must not look like a section header.';
      if (bannerLike(shown) || bannerLike(line)) return 'A ' + kind + ' line must not look like a banner.';
      if (/^#\s*--\s*([^\s=\-].*?)\s*--\s*$/.test(shown)) return 'A ' + kind + ' line must not look like a subsection header.';
      if (kind === 'description') {
        const assignment = /^\s*# ?(.*)$/s.exec(shown)?.[1];
        const name = assignment === undefined ? null : /^\s*(?:export\s+)?([A-Za-z0-9_.]+)\s*=/.exec(assignment)?.[1];
        if (name && NAME_RE.test(name)) return 'A description line must not look like a commented-out variable (KEY=value).';
      }
    }
    return null;
  }

  function describeRow(row, raw, batch = null) {
    if (raw === null) return;
    const error = textError(raw, 'description');
    if (error) { toast(error, true); return; }
    const text = normaliseComment(raw);
    if (text === (row.description || '')) return;
    layoutEdit('Describe ' + row.name, { kind: 'describe', target: 'key:' + row.name, was: row.description || '', value: text }, !batch, batch || projectedLayout());
  }

  // ---- Markdown subset: paragraphs, **bold**, *italic* / _italic_, `code`, - and 1. lists, [text](url) for web and mail links ----
  // Built from el() and text nodes only: the text of a note can never become markup.
  const LINK_SCHEME = new RegExp('^(https?|mailto):', 'i');
  const INLINE_MD = /\*\*(.+?)\*\*|`([^`]+)`|\[([^\]]+)\]\(((?:[^()\s]|\([^()\s]*\))+)\)|(?<![\w*])\*(?![\s*])([^*]+?)\*(?![\w*])|(?<!\w)_([^_]+?)_(?!\w)/g;

  function inlineMarkdown(text) {
    const nodes = [];
    let at = 0;
    for (const match of text.matchAll(INLINE_MD)) {
      if (match.index > at) nodes.push(text.slice(at, match.index));
      at = match.index + match[0].length;
      if (match[1] !== undefined) nodes.push(el('strong', {}, inlineMarkdown(match[1])));
      else if (match[2] !== undefined) nodes.push(el('code', { text: match[2] }));
      else if (match[3] !== undefined) {
        nodes.push(LINK_SCHEME.test(match[4])
          ? el('a', { href: match[4], rel: 'noreferrer noopener', target: '_blank' }, inlineMarkdown(match[3]))
          : match[0]); // any other scheme stays plain text, as written
      } else nodes.push(el('em', {}, inlineMarkdown(match[5] ?? match[6])));
    }
    if (at < text.length) nodes.push(text.slice(at));
    return nodes;
  }

  function markdown(text) {
    const root = el('div', { class: 'md' });
    let paragraph = [];
    let list = null;
    const endParagraph = () => {
      if (paragraph.length) root.append(el('p', {}, inlineMarkdown(paragraph.join(' '))));
      paragraph = [];
    };
    for (const raw of String(text).split('\n')) {
      const line = raw.trimEnd();
      if (!line.trim()) { endParagraph(); list = null; continue; }
      const bullet = /^\s*[-*]\s+(.*)$/.exec(line);
      const numbered = /^\s*\d+[.)]\s+(.*)$/.exec(line);
      if (bullet || numbered) {
        endParagraph();
        const tag = bullet ? 'ul' : 'ol';
        if (list?.tagName.toLowerCase() !== tag) { list = el(tag); root.append(list); }
        list.append(el('li', {}, inlineMarkdown((bullet ?? numbered)[1])));
      } else if (list && /^\s+\S/.test(line)) {
        list.lastChild.append(' ', ...inlineMarkdown(line.trim()));
      } else {
        list = null;
        paragraph.push(line.trim());
      }
    }
    endParagraph();
    return root;
  }

  // The first line of a note without its list marker, as inline Markdown; `more` when the note goes on.
  function noteSummary(note) {
    const lines = note.split('\n').filter((line) => line.trim());
    const first = (lines[0] ?? '').trim().replace(/^([-*]|\d+[.)])\s+/, '');
    return { nodes: inlineMarkdown(first), more: lines.length > 1 };
  }

  const openNotes = new Set(); // ids of the groups whose note is shown whole (Variables and Structure)

  function toggleNote(id) {
    if (openNotes.has(id)) openNotes.delete(id); else openNotes.add(id);
    render();
    for (const control of document.querySelectorAll('[data-note-toggle]')) {
      if (control.dataset.noteToggle === id && control.getClientRects().length) { control.focus(); return; }
    }
  }

  function noteToggle(id, label) {
    const open = openNotes.has(id);
    return el('button', { type: 'button', class: 'link note-toggle', text: open ? 'less' : 'more', 'data-note-toggle': id,
      'aria-expanded': String(open), 'aria-label': (open ? 'Show less of the note of ' : 'Show more of the note of ') + label, on: { click: () => toggleNote(id) } });
  }

  // The note of a group on one line: muted, with the toggle when there is more.
  function noteLine(id, note, label) {
    const summary = noteSummary(note);
    return [openNotes.has(id) ? null : el('span', { class: 'note-line', title: note }, summary.nodes), summary.more ? noteToggle(id, label) : null];
  }

  let layoutField = null;

  function inlineLayoutField(id, initial, label, commit, className = '') {
    const input = el('input', { type: 'text', value: initial, 'aria-label': label, autocomplete: 'off', class: 'layout-input' });
    const cancel = () => finishLayoutField(id);
    const form = el('form', { class: 'layout-inline ' + className, on: {
      submit: (event) => {
        event.preventDefault();
        if (event.isComposing) return;
        const result = commit(input.value);
        if (result !== false && result !== 'done') finishLayoutField(id);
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

  // A multi-line field (notes, descriptions): Enter adds a line, Ctrl/Cmd+Enter saves, Escape cancels.
  // commit(text) returns a message to show (the field stays open), false (stays open, already reported), 'done' or anything else to finish.
  function textareaLayoutField(id, initial, label, commit, className = '', { minRows = 1, maxRows = 6, hint = '' } = {}) {
    const area = el('textarea', { class: 'layout-input layout-textarea', rows: String(minRows), 'aria-label': label, autocomplete: 'off', spellcheck: 'false' });
    area.value = initial;
    const error = el('p', { class: 'field-error msg-error', role: 'alert', hidden: true });
    const fit = () => { area.rows = Math.min(maxRows, Math.max(minRows, area.value.split('\n').length)); };
    area.addEventListener('input', () => { fit(); error.hidden = true; area.removeAttribute('aria-invalid'); });
    fit();
    const cancel = () => finishLayoutField(id);
    const form = el('form', { class: 'layout-inline layout-textarea-form ' + className, on: {
      submit: (event) => {
        event.preventDefault();
        const result = commit(area.value);
        if (typeof result === 'string' && result !== 'done') {
          error.textContent = result;
          error.hidden = false;
          area.setAttribute('aria-invalid', 'true');
          toast(result, true);
          return;
        }
        if (result !== false && result !== 'done') finishLayoutField(id);
      },
      keydown: (event) => {
        if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); cancel(); }
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && !event.isComposing && event.keyCode !== 229) { event.preventDefault(); form.requestSubmit(); }
      },
    } }, [area, el('button', { type: 'submit', text: 'Save', title: 'Save (Ctrl/Cmd+Enter)', 'aria-label': 'Save ' + label }),
      el('button', { type: 'button', text: 'Cancel', title: 'Cancel (Escape)', on: { click: cancel } }), error, hint ? el('p', { class: 'hint field-hint', text: hint }) : null]);
    if (document.querySelector('#modal').open) queueMicrotask(() => area.focus());
    else focusTarget = area;
    return form;
  }

  function finishLayoutField(id) {
    layoutField = null;
    render();
    for (const control of document.querySelectorAll('[data-layout-field]')) {
      if (control.dataset.layoutField === id && control.getClientRects().length) { control.focus(); return; }
    }
    if (state.view === 'structure') focusItem(structure.focus);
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

  const firstLine = (text) => text.includes('\n') ? text.split('\n')[0] + ' …' : text;

  function descriptionControl(row, text, hint, compact) {
    const className = compact ? 'compact-description' : 'description-text';
    const shown = firstLine(text); // the matrix shows the first line, the tooltip the whole text
    if (!state.matrix.layout?.writable) return el('span', { class: className, text: shown, title: text });
    const id = 'description:' + row.name;
    const compactView = matchMedia('(max-width: 1099px)').matches;
    if (layoutField === id && compact === compactView) {
      return textareaLayoutField(id, row.description || '', 'Description of ' + row.name, (raw) => {
        const error = textError(raw, 'description');
        if (error) return error;
        const value = normaliseComment(raw);
        const tree = projectedLayout();
        if (!indexTree(tree).has('key:' + row.name)) {
          if (!value) return true;
          const selector = document.querySelector('[data-description-destination]');
          let target = selector?.value;
          if (!target) {
            const section = groupName(document.querySelector('[data-description-section]')?.value ?? '');
            if (!section) return false;
            target = createGroup(tree, section, row.isNew ? row.name : null);
          }
          if (!target || !moveItems(['key:' + row.name], target, null, { name: 'Assign ' + row.name, redraw: false })) return false;
        }
        describeRow(row, value);
        return true;
      }, className + ' description-editor');
    }
    return el('button', {
      type: 'button', class: className + ' layout-edit-text' + (hint ? ' hint' : ''),
      'data-layout-field': id, 'aria-label': 'Edit description of ' + row.name, title: text || 'Edit description', text: shown || '+ Description',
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

  function renameGroup(target, raw) {
    const entry = indexTree(projectedLayout()).get(target);
    const heading = entry?.node.heading !== undefined;
    const value = groupName(raw, heading ? 'heading name' : 'group name');
    if (!value || !entry) return false;
    const was = entry.node.name ?? entry.node.group ?? entry.node.heading;
    if (value === was) return true;
    const selected = state.tab === was && !!entry.node.name;
    if (!layoutEdit(heading ? 'Rename heading ' + was : 'Rename ' + was, { kind: 'rename', target, value }, false)) return false;
    if (selected) state.tab = value;
    return true;
  }

  // Move up / Move down: a group changes places with its neighbour inside the same parent.
  function shiftGroup(target, delta) {
    const entry = indexTree(projectedLayout()).get(target);
    if (!entry?.parent) return;
    const { node, parent } = entry;
    const peers = parent.items.filter((n) => n.items); // keys, headings and separators of a section stay before its subsections
    const at = peers.indexOf(node);
    const other = at + delta;
    if (other < 0 || other >= peers.length) return;
    moveItems([target], parent.id, peers[delta < 0 ? other : other + 1]?.id ?? null);
  }

  // names: the variables to move; mark: the id of a heading or separator to move instead (one at a time).
  // The dialog is the keyboard path of drag and drop.
  function openMove(names, close = null, mark = null) {
    const tree = projectedLayout();
    const index = indexTree(tree);
    const ids = mark ? [mark] : names.map((name) => 'key:' + name);
    const groups = layoutGroups(tree);
    const destination = el('select', { 'aria-label': 'Destination group' }, groups.map(({ node, parent }) =>
      el('option', { value: node.id, text: destinationLabel(node, parent) })));
    const parents = new Set(ids.map((id) => index.get(id)?.parent?.id));
    if (parents.size === 1 && [...parents][0]) destination.value = [...parents][0];
    const before = el('select', { 'aria-label': 'Position in group' });
    const markNode = mark ? index.get(mark)?.node : null;
    // a heading moves with its run: only the places where no key follows are offered
    const block = markNode?.heading !== undefined ? new Set([mark, ...runOf(index.get(mark).parent, markNode).map((n) => n.id)]) : null;
    const refresh = () => before.replaceChildren(el('option', { value: '', text: 'At the end' }),
      ...positions(index.get(destination.value)?.node.items || []).filter(([n]) => !ids.includes(n.id) && !(block && (block.has(n.id) || n.key !== undefined))).map(([n, label]) =>
        el('option', { value: n.id, text: 'Before ' + label })));
    refresh();
    destination.addEventListener('change', refresh);
    const single = !mark && names.length === 1 ? names[0] : null;
    function finish() {
      $('modal').close();
      if (close) { close(); return; }
      for (const node of document.querySelectorAll('th.name')) {
        if (node.title === single) { node.querySelector('.menu-trigger')?.focus(); break; }
      }
    }
    const nodes = [];
    if (groups.length) {
      const form = el('form', { class: 'sec-form', on: { keydown: (event) => {
        if (event.key === 'Enter' && event.target.tagName === 'SELECT' && !event.isComposing) { event.preventDefault(); form.requestSubmit(); }
      }, submit: (event) => {
        event.preventDefault();
        const result = moveItems(ids, destination.value, before.value || null);
        if (result === 'noop') toast('Already in that place.');
        if (result) finish();
      } } }, [el('label', {}, ['Destination', destination]), el('label', {}, ['Position', before]),
        el('button', { type: 'submit', text: 'Queue move' })]);
      nodes.push(form);
    } else {
      nodes.push(el('p', { text: 'Create a section before moving ' + (mark ? 'it' : single ?? 'these variables') + '.' }),
        btn('Manage layout', 'Open layout management', () => openLayout()));
    }
    const entry = single && index.get('key:' + single);
    if (entry) nodes.push(btn('Unassign variable', 'Remove ' + single + ' from its group', () => {
      removeItem(entry.node, entry.parent);
      finish();
    }));
    setModal(mark ? 'Move ' + (markLabel(markNode) ?? 'item') : single ? 'Move ' + single : 'Move ' + names.length + ' variables', nodes);
    if (groups.length) destination.focus();
  }

  // The places where a group or heading can go with a new level (the keyboard path of dragging). only: one level, or null for all.
  function regroupOptions(tree, index, id, only = null) {
    const kind = kindOf(index.get(id).node, tree);
    const options = [];
    const add = (level, to, label) => { if (!only || only === level) options.push({ level, to, label }); };
    const outside = (node) => !within(index, node, index.get(id).node);
    add('section', 'root', 'Top level (section)');
    for (const section of tree.items.filter(outside)) {
      add('subsection', section.id, section.name + ' (as subsection)');
      if (kind !== 'heading') add('heading', section.id, section.name + ' (as heading among its own variables)');
      if (kind !== 'heading') for (const sub of section.items.filter((n) => n.items && outside(n))) add('heading', sub.id, section.name + ' / ' + sub.group + ' (as heading)');
    }
    return options;
  }

  // Move to… of a section or subsection, and the quick actions "Make subsection of…" / "Make heading in…" (only = that level).
  function openRegroup(id, only = null, close = null) {
    const tree = projectedLayout();
    const index = indexTree(tree);
    const entry = index.get(id);
    if (!entry) return;
    const title = titleOf(entry.node);
    const options = regroupOptions(tree, index, id, only);
    const destination = el('select', { 'aria-label': 'Destination' }, options.map((option, at) => el('option', { value: String(at), text: option.label })));
    const before = el('select', { 'aria-label': 'Position' });
    const current = () => options[Number(destination.value)];
    const refresh = () => {
      const option = current();
      const list = !option ? [] : option.level === 'section' ? tree.items : index.get(option.to).node.items;
      const places = option?.level === 'heading' ? positions(list).filter(([n]) => isMark(n)) : positions(list).filter(([n]) => option?.level === 'section' ? n.name !== undefined : n.group !== undefined);
      before.replaceChildren(el('option', { value: '', text: 'At the end' }),
        ...places.filter(([n]) => n.id !== id).map(([n, label]) => el('option', { value: n.id, text: 'Before ' + label })));
    };
    // the parent section comes first: the common case of a subsection is a new place next to its siblings
    const home = options.findIndex((option) => option.to === entry.parent.id && option.level === (entry.node.group !== undefined ? 'subsection' : 'section'));
    if (home >= 0) destination.value = String(home);
    refresh();
    destination.addEventListener('change', refresh);
    function finish() {
      $('modal').close();
      if (close) close();
    }
    const heading = only === 'subsection' ? 'Make ' + title + ' a subsection of…' : only === 'heading' ? 'Make ' + title + ' a heading in…' : 'Move ' + title;
    const nodes = options.length
      ? [el('form', { class: 'sec-form', on: { keydown: (event) => {
        if (event.key === 'Enter' && event.target.tagName === 'SELECT' && !event.isComposing) { event.preventDefault(); form.requestSubmit(); }
      }, submit: (event) => {
        event.preventDefault();
        const option = current();
        if (placeItem(id, option.level, option.to, before.value || null) !== false) finish();
      } } }, [el('label', {}, ['Destination', destination]), el('label', {}, ['Position', before]), el('button', { type: 'submit', text: 'Queue move' })])]
      : [el('p', { text: 'There is no place for ' + title + ' to go.' })];
    const form = nodes[0];
    setModal(heading, nodes);
    if (options.length) destination.focus();
  }

  // "Make section": the group or heading ends up at the top level right after the section it came from.
  function makeSection(id) {
    const tree = projectedLayout();
    const index = indexTree(tree);
    let top = index.get(id);
    while (top?.parent && top.parent !== tree) top = index.get(top.parent.id);
    const at = tree.items.indexOf(top?.node);
    return placeItem(id, 'section', 'root', at >= 0 ? tree.items[at + 1]?.id ?? null : null);
  }

  // The places of a group's items with a name each: keys, subsections, headings and (numbered) separators.
  function positions(items) {
    let separators = 0;
    return items.map((n) => [n, n.separator ? 'separator ' + ++separators : n.key ?? n.name ?? n.group ?? markLabel(n)]);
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
      btn('Advanced: layer file headers', 'Manage physical headers per layer', openSections),
    ];
    if (hasCommentedCandidates()) nodes.push(commentedCandidatesButton());
    setModal('Vault layout', nodes);
    title.focus();
  }

  function allRows(changes = state.queue) {
    const rows = state.matrix.rows.map((r) => ({ ...r, isNew: false }));
    for (const r of state.newRows) rows.push({ name: r.name, section: r.section, cells: Object.create(null), isNew: true }); // keyed by column id: `__proto__` is a valid environment name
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
    const error = textError(text, 'layer note');
    if (error) { toast(error, true); return; }
    const pc = pendingCommentFor(col.id, row.name);
    if (text === normaliseComment(baseComment(col, row))) {
      state.editing = null;
      if (pc) undo(pc.id); else render();
      return;
    }
    enqueue({ id: ++seq, op: 'comment', column: col.id, name: row.name, comment: text });
  }

  function queueSet(col, row, value, mode, raw) {
    const comment = normaliseComment(raw);
    const error = textError(comment, 'layer note');
    if (error) { toast(error, true); return; }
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
    state.skipped = [];
    state.editing = null;
    render();
  }

  // A new variable's layout assignment is saved only together with its first value.
  function includedChanges(queue = state.queue) {
    const drafted = new Set(queue.filter((c) => c.op === 'set').map((c) => c.name));
    return withDraftDependencies(queue, (name) => drafted.has(name));
  }

  function discardDraft(name) {
    touched();
    state.newRows = state.newRows.filter((row) => row.name !== name);
    const remaining = new Set(state.newRows.map((row) => row.name));
    const kept = withDraftDependencies(state.queue, (draft) => remaining.has(draft));
    for (const c of state.queue) if (!kept.includes(c)) wipe(c);
    state.queue = kept;
    replayLayoutAfterChange();
    render();
  }

  const moveTitle = (edit, tree) => {
    const first = edit.moves[0];
    return 'Move ' + (edit.moves.length === 1 ? first.key ?? nodeLabel(indexTree(tree), first.target, edit.labels) : edit.moves.length + ' variables to ' + (edit.labels?.[edit.to] ?? 'the group'));
  };

  // The entry without the drafts that fail `keepDraft`, or null when nothing is left of it.
  function withoutDrafts(change, keepDraft) {
    const drafts = change.drafts || [];
    const kept = drafts.filter(keepDraft);
    if (kept.length === drafts.length) return change;
    if (change.edit.kind !== 'move' || !kept.length && !change.edit.moves.some((move) => !drafts.includes(move.key))) return null;
    const moves = change.edit.moves.filter((move) => !drafts.includes(move.key) || kept.includes(move.key));
    const edit = { ...change.edit, moves };
    return { ...change, drafts: kept, edit, name: change.name.startsWith('Move ') ? moveTitle(edit, layoutTree()) : change.name };
  }

  // Keeps the entries whose drafts pass `keepDraft` (batches are reduced to those drafts, defined keys always stay) and the
  // group creations they need.
  function withDraftDependencies(queue, keepDraft) {
    const reduced = queue.map((c) => c.op === 'layout' ? withoutDrafts(c, keepDraft) : c);
    const creators = new Map(queue.flatMap((c, at) => c.op === 'layout' && c.edit.kind === 'create' ? [[c.edit.target, at]] : []));
    const wanted = new Set(reduced.flatMap((c, at) => c ? [at] : []));
    for (const at of wanted) {
      const edit = reduced[at]?.op === 'layout' ? reduced[at].edit : queue[at].op === 'layout' ? queue[at].edit : null;
      if (!edit) continue;
      const ids = edit.kind === 'move' ? [edit.to, edit.before, ...edit.chain, ...edit.moves.flatMap((move) => [move.target, move.from])] : [edit.target, edit.from, edit.to, edit.before];
      for (const id of ids) if (creators.has(id)) wanted.add(creators.get(id));
    }
    return queue.flatMap((c, at) => wanted.has(at) ? [reduced[at] ?? c] : []);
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
    // default.env lists every variable: a new key in another layer gets a placeholder there and the last removal of a key drops it,
    // so the file is touched (and needs its etag) by these changes
    const standard = columnById('default');
    if (standard && changes.some((c) => c.op === 'set' || c.op === 'remove' || c.op === 'remove-disabled')) etags[standard.file] = standard.exists ? standard.etag : null;
    if (included.some((c) => c.op === 'layout')) {
      Object.assign(etags, state.matrix.layout.etags); // the structure is written into every layer file
      changes.push({ op: 'layout', document: layoutDocument(included) });
    }
    return { etags, changes };
  }

  // ---------- rendering ----------
  function render() {
    if (state.dead) return;
    $('vault-dir').textContent = state.vaultDir;
    renderProblems();
    renderSignBanner();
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
    if (layout?.reason) box.append(el('p', { text: layout.reason }));
    if (state.skipped.length) box.append(skippedNotice(true));
    box.hidden = state.problems.length === 0 && !box.childElementCount;
    if (!state.problems.length) return;
    const details = el('details', {}, [
      el('summary', { text: state.problems.length + ' problem' + (state.problems.length === 1 ? '' : 's') + ' reported by the vault check' }),
      el('ul', {}, state.problems.map((p) => el('li', { text: p }))),
    ]);
    box.append(details);
  }

  // Layout changes that a reload could not replay. The notice stays until it is dismissed or the queue is discarded.
  function skippedNotice(dismissable = false) {
    const box = el('div', { class: 'skipped-notice', role: dismissable ? 'alert' : undefined }, [
      el('p', { class: 'skipped-title', text: 'Skipped layout changes (they no longer fit the layout on disk):' }),
      msgList(state.skipped.map(({ name, message }) => name + ' — ' + message), 'msg-error'),
    ]);
    if (dismissable) box.append(el('button', { type: 'button', text: 'Dismiss', 'aria-label': 'Dismiss skipped changes', on: { click: () => { state.skipped = []; render(); } } }));
    return box;
  }

  // One line per batch, e.g. "Move 3 variables → Billing / Gateway (before WEBHOOK_URL): API_URL (from Payments / Stripe), NEW_FLAG (new)".
  function moveSummary(index, edit) {
    const label = (id) => nodeLabel(index, id, edit.labels);
    const place = edit.before ? ' (before ' + label(edit.before) + ')' : ' (at the end)';
    if (!edit.moves[0].key && edit.moves.length > 1) {
      const keys = edit.moves.slice(1).map((move) => move.key);
      return 'Move ' + label(edit.moves[0].target) + ' with ' + variables(keys.length) + ' → ' + label(edit.to) + place + ': ' + keys.join(', ');
    }
    if (!edit.moves[0].key) return 'Move ' + label(edit.moves[0].target) + place;
    const origin = (move) => move.from === null && state.newRows.some((row) => row.name === move.key) ? 'new' : 'from ' + label(move.from);
    if (edit.moves.length === 1) return 'Move ' + edit.moves[0].key + ' (' + origin(edit.moves[0]) + ') → ' + label(edit.to) + place;
    return 'Move ' + edit.moves.length + ' variables → ' + label(edit.to) + place + ': ' + edit.moves.map((move) => move.key + ' (' + origin(move) + ')').join(', ');
  }

  // "Make Billing a subsection of Payments (at the end): its subsections Gateway, Invoices become headings"
  function regroupSummary(tree, edit) {
    const index = indexTree(tree);
    const node = index.get(edit.target)?.node;
    const place = edit.before ? ' (before ' + nodeLabel(index, edit.before, edit.labels) + ')' : ' (at the end)';
    const kind = kindOf(node, tree);
    const subs = (kind === 'section' ? node.items.filter((n) => n.items) : []).map((n) => n.group);
    const detail = edit.level === 'subsection' && subs.length ? ': its subsections ' + subs.join(', ') + ' become headings'
      : edit.level === 'heading' ? ': ' + (kind === 'section' ? 'its variables and subsections (as headings) follow it' : 'its variables follow it')
      : kind === 'heading' ? ': the variables after it become its own' : '';
    return edit.name + place + detail;
  }

  // "Add heading Login → Mail / Delivery (before MAIL_USER)", "Add separator → Mail (at the end)"
  function addSummary(index, edit) {
    const label = (id) => nodeLabel(index, id, edit.labels);
    const place = edit.before ? ' (before ' + label(edit.before) + ')' : ' (at the end)';
    return (edit.kind === 'add-heading' ? 'Add heading ' + edit.value : 'Add separator') + ' → ' + label(edit.to) + place;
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

  /**
   * Polls the job until it ends. onDone runs once the key is unlocked; retry re-requests the action after a failure.
   * opts.title replaces the dialog title; opts.current() says whether this request is still the current one (default: the latest reveal).
   */
  function unlockKey(token, job, env, onDone, retry, opts = {}) {
    stopUnlockPolling();
    unlockState.running = true;
    unlockState.job = job;
    unlockState.env = env;
    if (unlockState.warningEnv !== env) unlockState.warning = ''; // only a retry for the same environment keeps the warning
    showKeyDialog(opts.title || 'Unlocking key for ' + env, 'Waiting for the key command\u2026');
    $('key-cancel').hidden = false;
    $('key-cancel').disabled = false;
    $('key-close').hidden = true;
    const current = opts.current || (() => token === revealInFlight);
    const stale = () => !current() || unlockState.job !== job || !unlockState.running;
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
    let dropped = false;
    if (!skipped.length && entry && state.matrix.layout.writable && window.confirm('Also remove ' + row.name + ' from the layout?')) { removeItem(entry.node, entry.parent); dropped = true; }
    if (skipped.length) toast(row.name + ' is also defined in read-only column(s): ' + skipped.join(', '), true);
    if (!n && !skipped.length && !dropped) toast(row.name + ' is not defined in any column.', true);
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
    const rows = all.filter((row) => (!needle || (row.name + ' ' + (row.description || '')).toLowerCase().includes(needle))
      && (!state.disabledOnly || state.matrix.columns.some((col) => projectedOwn(col, row).disabled))
      && (!state.missingIn || !effectiveDefinition(row, state.missingIn)));
    const groups = projectedLayout().items;
    const unassigned = all.some((row) => row.section === null);
    if (!groups.some((group) => group.name === state.tab) && !(state.tab === null && unassigned)) state.tab = ALL_SECTIONS;
    const tab = filtering ? ALL_SECTIONS : state.tab;
    const tabs = $('section-tabs');
    const matching = (section) => rows.filter((row) => row.section === section);
    const tabGroups = [{ title: 'All', section: ALL_SECTIONS }, ...groups.map((group) => ({ title: group.name, section: group.name }))];
    if (unassigned) tabGroups.push({ title: 'Unassigned', section: null });
    tabs.replaceChildren(...tabGroups.map((group) => {
      const count = group.section === ALL_SECTIONS ? rows.length : matching(group.section).length;
      return el('button', { type: 'button', text: group.title + ' (' + count + ')', 'aria-pressed': String(tab === group.section),
        title: filtering ? 'Clear filters to choose a section' : undefined, disabled: filtering,
        on: { click: () => { state.tab = group.section; renderGrid(); } } });
    }));

    const colspan = cols.length + 2;
    let shown = 0;
    for (const group of groups) {
      if (tab !== ALL_SECTIONS && tab !== group.name) continue;
      const inGroup = matching(group.name);
      if (filtering && !inGroup.length) continue;
      body.append(renderGroupHeader(group.name, 1, colspan, group.id, group.name, filtering, group.note));
      const byKey = new Map(inGroup.map((row) => [row.name, row]));
      let ownKeysEnded = false; // the Add variable field of the section sits after its own keys, before the first subsection
      // a heading or separator is a light row between the keys; a filter hides them with the keys it hides
      const leaves = (items, path) => {
        for (const entry of items) {
          if (entry.key) { if (byKey.has(entry.key)) { body.append(renderRow(byKey.get(entry.key), cols)); shown++; } }
          else if (!filtering && entry.heading !== undefined) body.append(renderHeadingRow(entry, colspan, path));
          else if (!filtering && entry.separator) body.append(el('tr', { class: 'separator-row', 'aria-hidden': 'true' }, [el('td', { colspan })]));
        }
      };
      for (const item of group.items) {
        if (item.group) {
          if (!ownKeysEnded) { appendAddField(body, group.id, group.name, colspan); ownKeysEnded = true; }
          const members = item.items.filter((entry) => byKey.has(entry.key));
          if (!filtering || members.length) body.append(renderGroupHeader(item.group, 2, colspan, item.id, group.name + ' / ' + item.group, filtering, item.note));
          leaves(item.items, group.name + ' / ' + item.group);
          appendAddField(body, item.id, group.name + ' / ' + item.group, colspan);
        } else leaves([item], group.name);
      }
      if (!ownKeysEnded) appendAddField(body, group.id, group.name, colspan);
    }
    if (unassigned && (tab === ALL_SECTIONS || tab === null)) {
      const free = matching(null);
      if (!filtering || free.length) body.append(renderGroupHeader('Unassigned', 1, colspan, UNASSIGNED, 'Unassigned', filtering));
      for (const row of free) { body.append(renderRow(row, cols)); shown++; }
      appendAddField(body, UNASSIGNED, 'Unassigned', colspan);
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

  // Groups are arranged in the Structure view: here a heading is a label plus Add variable (when the layout is writable).
  function renderGroupHeader(title, depth, colspan, id, path, filtering, note = '') {
    const head = el('span', { class: 'group-head' }, [el('span', { class: 'group-label', text: title })]);
    if (!filtering && !state.dead && state.matrix.layout?.writable) {
      const label = 'Add variable to ' + path;
      head.append(el('button', { type: 'button', class: 'link group-add', title: label, 'aria-label': label, text: 'Add variable',
        'data-layout-field': 'add:' + id, on: { click: () => startLayoutField('add:' + id) } }));
    }
    if (note) head.append(...noteLine(id, note, path).filter(Boolean));
    const cell = el('th', { colspan, scope: 'colgroup' }, [head]);
    if (note && openNotes.has(id)) {
      const block = el('div', { class: 'group-note-block' }, [markdown(note)]);
      if (!state.dead && state.matrix.layout?.writable) {
        block.append(btn('Edit note', 'Edit the note of ' + path + ' in the Structure view', () => editNoteInStructure(id), 'Edit note of ' + path));
      }
      cell.append(block);
    }
    return el('tr', { class: depth === 1 ? 'section' : 'subsection' }, [cell]);
  }

  // A heading inside a group: its name in small caps and the first line of its note, on one light row.
  function renderHeadingRow(item, colspan, path) {
    const head = el('span', { class: 'group-head' }, [el('span', { class: 'heading-label', text: item.heading })]);
    if (item.note) head.append(...noteLine(item.id, item.note, path + ' / ' + item.heading).filter(Boolean));
    const cell = el('th', { colspan, scope: 'colgroup' }, [head]);
    if (item.note && openNotes.has(item.id)) {
      const block = el('div', { class: 'group-note-block' }, [markdown(item.note)]);
      if (!state.dead && state.matrix.layout?.writable) {
        block.append(btn('Edit note', 'Edit the note of heading ' + item.heading + ' in the Structure view', () => editNoteInStructure(item.id), 'Edit note of heading ' + item.heading));
      }
      cell.append(block);
    }
    return el('tr', { class: 'heading-row' }, [cell]);
  }

  function editNoteInStructure(id) {
    for (let up = structureModel().byId.get(id)?.parent; up; up = up.parent) structure.expanded.add(up.id);
    structure.focus = id;
    setView('structure');
    startLayoutField('note:' + id);
  }

  // The one-line field of a header's Add variable: a row at the end of the group, where the new key will appear.
  function appendAddField(body, id, path, colspan) {
    if (layoutField !== 'add:' + id || !state.matrix.layout?.writable) return;
    const field = inlineLayoutField(layoutField, '', 'New variable in ' + path, (raw) => {
      const name = raw.trim();
      if (!NAME_RE.test(name)) { toast('Name must match ^[A-Z_][A-Z0-9_]*$', true); return false; }
      if (allRows().some((row) => row.name === name)) { toast(name + ' already exists.', true); return false; }
      layoutField = null;
      if (!createDraftVariable(name, id === UNASSIGNED ? null : id)) { render(); return 'done'; }
      render();
      focusNewRow(name);
      return 'done';
    }, 'group-add-field');
    body.append(el('tr', { class: 'add-row' }, [el('td', { colspan }, [field])]));
  }

  // A new row is a draft: its assignment to the group is saved only together with its first value (includedChanges).
  function createDraftVariable(name, target) {
    state.newRows.push({ name });
    if (target && !moveItems(['key:' + name], target, null, { name: 'Assign ' + name, redraw: false })) {
      state.newRows = state.newRows.filter((row) => row.name !== name);
      return false;
    }
    return true;
  }

  // The first visible editable layer cell of a row; the name cell when there is none.
  function focusNewRow(name) {
    const col = visibleLayers().find((candidate) => candidate.editable);
    const quoted = CSS.escape(name);
    const target = (col && document.querySelector('td.cell-td[data-name="' + quoted + '"][data-col="' + CSS.escape(col.id) + '"] .val'))
      ?? document.querySelector('th.name[data-name="' + quoted + '"]');
    if (!target) return;
    if (target.tagName === 'TH') target.tabIndex = -1;
    target.focus();
    target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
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
      options.push(btn('Move to…', 'Move ' + row.name + ' to another group or position', () => openMove([row.name])));
      options.push(btn('Edit description', 'Edit description of ' + row.name, () => startLayoutField('description:' + row.name)));
    }
    const key = el('span', { class: 'key-name', text: row.name });
    const line = el('div', { class: 'name-line' }, [key]);
    if (options.length) line.append(actionMenu('Actions for ' + row.name, options));
    name.append(line);
    if (state.matrix.columns.some((col) => projectedOwn(col, row).disabled) && !state.matrix.columns.some((col) => projectedOwn(col, row).active)) tr.classList.add('all-disabled');
    const hint = '';
    const description = row.description || '';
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
      if (own.active && !binary) action('Edit layer note', () => startEdit(col, row, 'comment'));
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
    if (comment && comment !== row.description) {
      box.append(el('span', { class: 'comment-toggle', tabindex: '0', title: comment, 'aria-label': 'Layer note: ' + comment, text: '☰' }));
      if ($('show-comments').checked) td.append(el('div', { class: 'cell-comment', text: comment }));
    }
    if (actions.some(Boolean)) box.append(actionMenu('Actions for ' + label, actions));
    return td;
  }

  // optional layer note of the value editors (new variables / cells without an own value): one line
  function commentField(label, onCommit, onCancel) {
    const input = el('input', { type: 'text', class: 'comment-input', maxlength: '500', placeholder: 'layer note (optional)', 'aria-label': 'Layer note for ' + label, autocomplete: 'off', spellcheck: 'false' });
    input.addEventListener('keydown', (e) => {
      if (e.isComposing || e.keyCode === 229) return;
      if (e.key === 'Enter') { e.preventDefault(); onCommit(); }
      else if (e.key === 'Escape') { e.preventDefault(); onCancel(); }
    });
    return input;
  }

  // The layer note: the inline comment of the entry line, one line that belongs to this layer only.
  function commentEditor(col, row, label) {
    const pc = pendingCommentFor(col.id, row.name);
    const input = el('input', { type: 'text', class: 'comment-input', maxlength: '500', placeholder: 'layer note (empty removes it)', 'aria-label': 'Layer note of ' + label, autocomplete: 'off', spellcheck: 'false' });
    input.value = pc ? pc.comment : baseComment(col, row);
    const save = () => queueComment(col, row, input.value);
    const cancel = () => { state.editing = null; render(); };
    input.addEventListener('keydown', (e) => {
      if (e.isComposing || e.keyCode === 229) return;
      if (e.key === 'Enter') { e.preventDefault(); save(); }
      else if (e.key === 'Escape') { e.preventDefault(); cancel(); }
    });
    focusTarget = input;
    return el('div', { class: 'editor', role: 'group', 'aria-label': 'Layer note of ' + label }, [
      input,
      btn('OK', 'Save layer note (Enter)', save, 'Save layer note of ' + label),
      btn('cancel', 'Cancel (Escape)', cancel, 'Cancel editing layer note of ' + label),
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
      const noteError = area ? textError(area.value, 'layer note') : null;
      if (noteError) { toast(noteError, true); return; }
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
    if (change.op === 'comment') return 'layer note';
    if (change.op === 'add-section') return 'add section';
    if (change.op === 'remove-section') return 'remove section';
    if (change.mode === 'secret') return 'set secret';
    return 'set ' + change.mode;
  }

  function renderQueue() {
    const list = $('queue-list');
    const n = includedChanges().length;
    $('queue-panel').hidden = n === 0 && !state.queue.some((change) => !change.drafts?.length);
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
        el('div', {}, [el('span', { class: 'q-name', text: c.name }), ' ', el('span', { class: 'q-col', text: c.op === 'layout' ? '· structure' : '· ' + c.column + ' · ' + describe(c) })]),
      ]);
      if (c.op === 'add-section' || c.op === 'remove-section') what.firstChild.firstChild.textContent = 'section ' + c.name;
      if (c.op === 'comment') {
        what.firstChild.firstChild.textContent = 'layer note of ' + c.name;
        what.firstChild.lastChild.textContent = 'in ' + c.column;
        what.append(el('div', { class: 'q-val', text: c.comment === '' ? '(layer note removed)' : '(layer note changed)' }));
      }
      if (c.op === 'set') {
        what.append(el('div', { class: 'q-val', text: c.mode === 'secret' ? '•••• (new secret)' : (c.value === '' ? '(empty)' : c.value) }));
      }
      return el('li', {}, [what, el('button', { type: 'button', text: 'Undo', 'aria-label': c.op === 'layout' ? 'Undo ' + c.name : 'Undo ' + (c.op === 'comment' ? 'layer note of ' : describe(c) + ' ') + c.name + ' in ' + c.column, on: { click: () => undo(c.id) } })]);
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
    selection: new Set(), // names of the selected variables: survives find, view switches and re-renders
    drift: { open: false }, // the drift / import panel above the tree
  };
  let dnd = null; // the drag in progress
  let lastMatrixFocus = null; // {name, col}: the matrix cell that had the focus last

  // Document order: sections, their keys and subsections as laid out, then Unassigned.
  function structureModel() {
    const rows = new Map(allRows().map((row) => [row.name, row]));
    const nodes = [];
    const byId = new Map();
    const add = (node, parent) => {
      Object.assign(node, { parent, level: parent ? parent.level + 1 : 1, count: 0, path: parent ? parent.path + ' / ' + node.label : node.label });
      nodes.push(node);
      byId.set(node.id, node);
      if (node.kind === 'key') for (let up = parent; up; up = up.parent) up.count++;
      return node;
    };
    const walk = (items, parent) => {
      let run = false; // keys after a heading, up to the next separator, are its run
      for (const item of items) {
        if (item.key) {
          const row = rows.get(item.key);
          if (row) add({ id: item.id, kind: 'key', label: item.key, row, description: row.description || '', run }, parent);
        } else if (item.heading !== undefined) {
          run = true;
          add({ id: item.id, kind: 'heading', label: item.heading, note: item.note || '' }, parent);
        } else if (item.separator) {
          run = false;
          add({ id: item.id, kind: 'separator', label: 'separator' }, parent);
        } else if (item.items) walk(item.items, add({ id: item.id, kind: 'group', label: item.name ?? item.group, note: item.note || '' }, parent));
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

  function pathsOf(tree) {
    const paths = new Map();
    const walk = (node, path) => {
      for (const child of node.items || []) {
        if (!child.items) continue;
        const at = [...path, child.name ?? child.group];
        paths.set(child.id, JSON.stringify(at));
        walk(child, at);
      }
    };
    walk(tree, []);
    return paths;
  }

  const structurePaths = () => pathsOf(projectedLayout());

  // After a save the groups that were created or renamed have path based ids: queued changes that remain follow them by path.
  function followGroups(paths) {
    const byPath = new Map([...pathsOf(layoutTree())].map(([id, path]) => [path, id]));
    const renamed = new Map();
    for (const [id, path] of paths) if (byPath.has(path) && byPath.get(path) !== id) renamed.set(id, byPath.get(path));
    if (!renamed.size) return;
    const follow = (id) => renamed.get(id) ?? id;
    for (const change of state.queue) {
      if (change.op !== 'layout') continue;
      const { edit } = change;
      for (const field of ['target', 'from', 'to', 'before']) if (edit[field]) edit[field] = follow(edit[field]);
      if (edit.chain) edit.chain = edit.chain.map(follow);
      if (edit.was?.parent) edit.was.parent = follow(edit.was.parent);
      for (const move of edit.moves || []) { move.target = follow(move.target); move.from = move.from === null ? null : follow(move.from); }
    }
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
  const matchesFind = (node, needle) => node.kind !== 'separator' && [node.label, node.description, node.note].some((text) => (text || '').toLowerCase().includes(needle));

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

    const writable = state.matrix.layout?.writable === true;
    const index = indexTree(projectedLayout());
    for (const name of structure.selection) if (!model.byId.has('key:' + name)) structure.selection.delete(name);
    // forms for new headings: the group's one at the end of its own items, a key's one above it
    const ownEndOf = new Map();
    for (const node of shown) {
      if (node.kind === 'group' && layoutField === 'heading:' + node.id && writable) {
        ownEndOf.set([...shown].reverse().find((candidate) => candidate.parent === node && candidate.kind !== 'group')?.id ?? node.id, node);
      }
    }
    const headingForm = (target, label, before) => el('div', { class: 'tree-form level-' + (target.level + 1) }, [
      inlineLayoutField(layoutField, '', 'New heading ' + label, (raw) => {
        const name = groupName(raw, 'heading name');
        return !!name && addMark('heading', target.id, name, before, false);
      })]);
    const item = (node) => {
      const group = node.kind === 'group';
      const current = Boolean(needle) && node.id === find.current;
      const editing = layoutField === 'rename:' + node.id || layoutField === 'description:' + node.label;
      const children = node.kind === 'separator' ? [
        el('span', { class: 'tree-label visually-hidden', text: 'separator' }),
        el('span', { class: 'separator-rule short', 'aria-hidden': 'true' }),
        writable ? separatorMenu(node, index) : null,
        el('span', { class: 'separator-rule', 'aria-hidden': 'true' }),
      ] : node.kind === 'heading' ? [
        layoutField === 'rename:' + node.id
          ? inlineLayoutField(layoutField, node.label, 'Name of heading ' + node.label, (raw) => renameGroup(node.id, raw))
          : el('span', { class: 'tree-label heading-label' }, marked(node.label, needle)),
        ...(node.note ? noteLine(node.id, node.note, node.path) : []),
        writable ? noteButton(node) : null,
        writable ? headingMenu(node, index) : null,
        el('span', { class: 'heading-rule', 'aria-hidden': 'true' }),
        node.note && openNotes.has(node.id) ? el('div', { class: 'tree-note-block' }, [markdown(node.note)]) : null,
      ] : group ? [
        el('span', { class: 'tree-chevron', 'aria-hidden': 'true', text: structure.expanded.has(node.id) ? '▾' : '▸' }),
        layoutField === 'rename:' + node.id
          ? inlineLayoutField(layoutField, node.label, 'Name of ' + node.label, (raw) => renameGroup(node.id, raw))
          : el('span', { class: 'tree-label' }, marked(node.label, needle)),
        el('span', { class: 'tree-count', text: node.count + (node.count === 1 ? ' variable' : ' variables') }),
        ...(node.note ? noteLine(node.id, node.note, node.path) : []),
        writable && node.id !== UNASSIGNED ? noteButton(node) : null,
        writable && node.id !== UNASSIGNED ? groupMenu(node, index) : null,
        node.note && openNotes.has(node.id) ? el('div', { class: 'tree-note-block' }, [markdown(node.note)]) : null,
      ] : [
        writable ? el('input', { type: 'checkbox', class: 'tree-check', 'aria-label': 'Select ' + node.label, checked: structure.selection.has(node.label),
          on: { change: (event) => toggleSelection(node.label, event.target.checked) } }) : null,
        el('span', { class: 'key-name tree-label' }, marked(node.label, needle)),
        structureDescription(node, needle),
        writable ? keyMenu(node) : null,
      ];
      const selected = node.kind === 'key' && structure.selection.has(node.label);
      const row = el('div', {
        role: 'treeitem', 'data-id': node.id, 'aria-level': node.level, 'aria-expanded': group ? String(structure.expanded.has(node.id)) : undefined,
        'aria-current': current ? 'true' : undefined, 'aria-selected': writable && node.kind === 'key' ? String(selected) : undefined, tabindex: node.id === structure.focus ? '0' : '-1',
        draggable: writable && !editing && node.id !== UNASSIGNED ? 'true' : undefined,
        class: 'tree-item ' + node.kind + ' level-' + node.level + (node.run ? ' in-run' : '') + (dnd?.ids.includes(node.id) ? ' dragging' : '') + (current ? ' find-current' : '') + (selected ? ' selected' : ''),
      }, children);
      const extra = group && layoutField === 'subsection:' + node.id
        ? el('div', { class: 'tree-form level-' + (node.level + 1) }, [inlineLayoutField(layoutField, '', 'New subsection of ' + node.label, (raw) => !!createGroup(index.get(node.id).node, groupName(raw)))])
        : (group || node.kind === 'heading') && layoutField === 'note:' + node.id && writable ? el('div', { class: 'tree-form level-' + (node.level + (group ? 1 : 0)) }, [noteField(node)]) : null;
      const owner = ownEndOf.get(node.id);
      const added = owner ? headingForm(owner, 'in ' + owner.path, ownEnd(index.get(owner.id).node)) : null;
      const above = node.kind === 'key' && layoutField === 'heading-above:' + node.id && writable ? headingForm(node.parent, 'above ' + node.label, node.id) : null;
      return [above, dnd?.source && dnd.sourceId === node.id ? dnd.source : row, extra, added];
    };
    tree.replaceChildren(...(shown.length ? shown.flatMap(item).filter(Boolean) : [el('p', { class: 'hint tree-empty', text: 'No variables yet. Use Add variable to create one.' })]));
    tree.setAttribute('aria-multiselectable', String(writable));
    tree.scrollTop = top;
    syncSelection();

    renderDriftPanel();
    const layout = state.matrix.layout;
    $('structure-reason').textContent = layout?.writable ? '' : layout?.reason || 'The layout is read-only.';
    const at = matches.findIndex((node) => node.id === find.current);
    $('find-status').textContent = !needle ? '' : matches.length ? (at + 1) + ' of ' + matches.length : 'No matches';
    $('find-prev').disabled = $('find-next').disabled = matches.length === 0;
    $('expand-all').disabled = model.nodes.every((node) => node.kind !== 'group');
    $('add-section-btn').hidden = !writable;
    $('add-section-slot').replaceChildren(...(writable && layoutField === 'add-section'
      ? [inlineLayoutField('add-section', '', 'New section name', (raw) => {
        const id = createGroup(projectedLayout(), groupName(raw));
        if (id) structure.focus = id;
        return !!id;
      })] : []));
    if (hadFocus && !focusTarget) focusItem(structure.focus);
  }

  // ----- drift between layers and legacy inline comments -----
  // The inline comments that every layer repeats identically and that have no description yet: keys of the layout can take them.
  function importCandidates() {
    const index = indexTree(projectedLayout());
    const all = Object.entries(state.matrix.layout?.inlineCandidates || {});
    return {
      all,
      ready: all.filter(([key]) => index.has('key:' + key) && !index.get('key:' + key).node.description),
      loose: all.filter(([key]) => !index.has('key:' + key)),
    };
  }

  function queueSync() {
    if (state.queue.some((change) => change.edit?.kind === 'sync')) return;
    layoutEdit('Synchronise all layers', { kind: 'sync', target: 'root' });
  }

  function queueImport() {
    const { ready } = importCandidates();
    if (!ready.length) return;
    layoutEdit('Import ' + ready.length + (ready.length === 1 ? ' description' : ' descriptions'), {
      kind: 'import', target: 'root', items: ready.map(([key, text]) => ({ target: 'key:' + key, was: '', value: text })),
    });
  }

  function renderDriftPanel() {
    const panel = $('drift-panel');
    const layout = state.matrix.layout;
    const drift = layout?.drift || [];
    const imports = importCandidates();
    panel.hidden = !drift.length && !imports.all.length;
    panel.replaceChildren();
    if (panel.hidden) return;
    const writable = layout?.writable === true;
    const open = structure.drift.open;
    const summary = [];
    if (drift.length) summary.push(drift.length + (drift.length === 1 ? ' difference between layers' : ' differences between layers'));
    if (imports.all.length) summary.push(imports.all.length + ' inline ' + (imports.all.length === 1 ? 'comment' : 'comments') + ' to import');
    const head = el('div', { class: 'drift-head' }, [
      el('button', { type: 'button', class: 'drift-toggle', 'aria-expanded': String(open), 'aria-controls': 'drift-details', text: (open ? '▾ ' : '▸ ') + summary.join(', '),
        on: { click: () => { structure.drift.open = !structure.drift.open; renderDriftPanel(); } } }),
    ]);
    if (writable && drift.length) {
      const queued = state.queue.some((change) => change.edit?.kind === 'sync');
      head.append(el('button', { type: 'button', class: 'drift-sync', text: queued ? 'Synchronisation queued' : 'Synchronise all layers', disabled: queued,
        title: 'Write the structure shown here into every layer file; values stay as they are', on: { click: queueSync } }));
    }
    if (writable && imports.ready.length) {
      const n = imports.ready.length;
      head.append(el('button', { type: 'button', class: 'drift-import', text: n === 1 ? 'Import 1 inline comment as a description' : 'Import ' + n + ' inline comments as descriptions',
        title: 'Move the comment that every layer repeats above its variable and drop the inline copies', on: { click: queueImport } }));
    }
    const details = el('div', { id: 'drift-details', class: 'drift-details', hidden: !open });
    if (drift.length) details.append(el('ul', { class: 'drift-list' }, drift.map((warning) => el('li', { text: warning }))));
    if (imports.all.length) {
      details.append(el('details', { class: 'drift-import-list' }, [
        el('summary', { text: 'Inline comments that every layer repeats (' + imports.all.length + ')' }),
        el('ul', {}, imports.all.map(([key, text]) => el('li', {}, [el('code', { text: key }), ' ' + text]))),
      ]));
      if (imports.loose.length) details.append(el('p', { class: 'hint', text: imports.loose.length + ' of them belong to no group: add those variables to a group first.' }));
    }
    panel.append(head, details);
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
      case 'Enter':
        if (group) setExpanded(node.id, !open);
        break;
      case ' ':
        if (group) setExpanded(node.id, !open);
        else if (node.kind === 'key' && state.matrix.layout?.writable) toggleSelection(node.label);
        break;
      case 'm': case 'M':
        if (!state.matrix.layout?.writable || node.id === UNASSIGNED) return;
        if (group) openRegroup(node.id, null, () => focusItem(structure.focus));
        else if (node.kind === 'key') moveInStructure(structure.selection.size ? selectionNames() : [node.label]);
        else openMove([], () => focusItem(node.id), node.id);
        break;
      case 'ContextMenu':
        item.querySelector('.menu-trigger')?.click();
        break;
      case 'F10':
        if (!event.shiftKey) return;
        item.querySelector('.menu-trigger')?.click();
        break;
      default: return;
    }
    event.preventDefault();
  }

  // ----- selection, row menus and moves in the structure -----
  const selectionNames = () => [...structure.selection];

  function syncSelection() {
    for (const item of $('structure-tree').children) {
      const id = item.dataset.id;
      if (!id?.startsWith('key:')) continue;
      const on = structure.selection.has(id.slice(4));
      item.classList.toggle('selected', on);
      if (item.hasAttribute('aria-selected')) item.setAttribute('aria-selected', String(on));
      const box = item.querySelector('.tree-check');
      if (box) box.checked = on;
    }
    const count = structure.selection.size;
    $('selection-status').textContent = count ? count + ' selected' : '';
    $('clear-selection').hidden = $('move-selected').hidden = count === 0;
  }

  function toggleSelection(name, on = !structure.selection.has(name)) {
    if (!state.matrix.layout?.writable) return;
    if (on) structure.selection.add(name); else structure.selection.delete(name);
    syncSelection();
  }

  function clearSelection() {
    structure.selection.clear();
    syncSelection();
  }

  // Move to… in the structure: the selection, or the one variable when nothing is selected.
  function moveInStructure(names) {
    if (!names.length || !state.matrix.layout?.writable) return;
    openMove(names, () => focusItem('key:' + names[0]));
  }

  function menuOf(label, items) {
    const menu = actionMenu(label, items);
    menu.querySelector('.menu-trigger').tabIndex = -1; // keyboard: the row's own shortcuts (M, Shift+F10)
    return menu;
  }

  function keyMenu(node) {
    const here = () => { structure.focus = node.id; };
    const items = [
      btn('Move to…', 'Move ' + node.label + ' to another group or position', () => {
        here();
        moveInStructure(structure.selection.has(node.label) ? selectionNames() : [node.label]);
      }),
    ];
    if (node.parent.id !== UNASSIGNED) {
      items.push(
        btn('Insert heading above', 'Insert a heading above ' + node.label, () => { here(); startLayoutField('heading-above:' + node.id); }),
        btn('Insert separator above', 'Insert a separator above ' + node.label, () => { here(); addMark('separator', node.parent.id, null, node.id); }),
      );
    }
    return menuOf('Actions for ' + node.label, items);
  }

  // ----- headings and separators -----
  // The place for a new heading or separator at the end of a group's own items: before its first subsection.
  const ownEnd = (group) => group.items.find((n) => n.group !== undefined)?.id ?? null;

  // kind: 'heading' (value: its name) | 'separator'; before: a sibling id, null at the end of the own items, undefined the same.
  function addMark(kind, groupId, value, before = undefined, redraw = true) {
    const tree = projectedLayout();
    const index = indexTree(tree);
    const group = index.get(groupId)?.node;
    if (!group?.items || group === tree) { toast('Cannot add: the group no longer exists.', true); return false; }
    const anchor = before === undefined ? ownEnd(group) : before;
    const chain = anchor ? group.items.slice(group.items.findIndex((n) => n.id === anchor) + 1).map((n) => n.id).slice(0, 8) : [];
    const target = 'new:' + (++seq);
    const edit = { kind: 'add-' + kind, to: groupId, target, before: anchor, chain, labels: { [groupId]: nodeLabel(index, groupId) } };
    if (kind === 'heading') edit.value = value;
    const result = layoutEdit(kind === 'heading' ? 'Add heading ' + value : 'Add separator', edit, false, tree);
    if (result !== true) return false;
    for (let up = index.get(groupId); up && up.node !== tree; up = index.get(up.parent.id)) structure.expanded.add(up.node.id);
    structure.focus = target;
    if (redraw) render();
    return true;
  }

  function headingMenu(node, index) {
    const entry = index.get(node.id);
    if (!entry) return null;
    const here = () => { structure.focus = node.id; };
    return menuOf('Actions for heading ' + node.label, [
      btn('Rename', 'Rename heading ' + node.label, () => { here(); startLayoutField('rename:' + node.id); }),
      btn(node.note ? 'Edit note' : 'Add note', 'Edit the note of heading ' + node.label, () => { here(); startLayoutField('note:' + node.id); }),
      btn('Move to…', 'Move heading ' + node.label + ' to another group or position', () => { here(); openMove([], () => focusItem(node.id), node.id); }),
      btn('Make section', 'Make heading ' + node.label + ' a section with its variables', () => { here(); makeSection(node.id); }),
      btn('Make subsection of…', 'Make heading ' + node.label + ' a subsection with its variables', () => { here(); openRegroup(node.id, 'subsection', () => focusItem(structure.focus)); }),
      btn('Remove heading', 'Remove heading ' + node.label + ' (its variables stay)', () => { here(); removeItem(entry.node, entry.parent); }),
    ]);
  }

  function separatorMenu(node, index) {
    const entry = index.get(node.id);
    if (!entry) return null;
    const here = () => { structure.focus = node.id; };
    return menuOf('Actions for separator in ' + node.parent.path, [
      btn('Move to…', 'Move this separator to another group or position', () => { here(); openMove([], () => focusItem(node.id), node.id); }),
      btn('Remove separator', 'Remove this separator', () => { here(); removeItem(entry.node, entry.parent); }),
    ]);
  }

  // ----- notes -----
  function queueNote(id, raw) {
    const error = textError(raw, 'note');
    if (error) return error;
    const value = normaliseComment(raw);
    const index = indexTree(projectedLayout());
    const entry = index.get(id);
    if (!entry) return 'The group no longer exists.';
    if (value === (entry.node.note || '')) return true;
    return layoutEdit('Note of ' + nodeLabel(index, id) + ' changed', { kind: 'note', target: id, was: entry.node.note || '', value }, false) ? true : false;
  }

  function noteField(node) {
    return textareaLayoutField('note:' + node.id, node.note || '', 'Note of ' + node.path, (raw) => queueNote(node.id, raw), 'note-editor', {
      minRows: 3, maxRows: 12,
      hint: 'Markdown: **bold**, *italic*, `code`, - lists, 1. lists, [text](link). Enter adds a line, Ctrl/Cmd+Enter saves, Escape cancels. Written under the ' + (node.kind === 'heading' ? 'heading' : 'header') + ' in every layer file that has it.',
    });
  }

  function noteButton(node) {
    return el('button', { type: 'button', class: 'link note-edit', text: node.note ? 'Edit note' : 'Add note', 'data-layout-field': 'note:' + node.id,
      title: 'Edit the note of ' + node.path, 'aria-label': 'Edit note of ' + node.path, on: { click: () => { structure.focus = node.id; startLayoutField('note:' + node.id); } } });
  }

  function groupMenu(node, index) {
    const entry = index.get(node.id);
    if (!entry) return null;
    const siblings = entry.parent.items.filter((n) => n.items);
    const at = siblings.indexOf(entry.node);
    const here = () => { structure.focus = node.id; };
    const items = [btn('Rename', 'Rename ' + node.label, () => { here(); startLayoutField('rename:' + node.id); }),
      btn('Edit note', 'Edit the note of ' + node.path, () => { here(); startLayoutField('note:' + node.id); }),
      btn('Add heading', 'Add a heading at the end of the variables of ' + node.path, () => {
        here();
        structure.expanded.add(node.id);
        startLayoutField('heading:' + node.id);
      }),
      btn('Add separator', 'Add a separator at the end of the variables of ' + node.path, () => { here(); addMark('separator', node.id, null); })];
    if (node.level === 1) {
      items.push(btn('Add subsection', 'Add subsection to ' + node.label, () => {
        here();
        structure.expanded.add(node.id);
        startLayoutField('subsection:' + node.id);
      }));
    }
    const after = () => focusItem(structure.focus);
    items.push(btn('Move to…', 'Move ' + node.label + ' to another place, changing its level if needed', () => { here(); openRegroup(node.id, null, after); }));
    if (node.level === 1) items.push(btn('Make subsection of…', 'Make ' + node.label + ' a subsection of another section', () => { here(); openRegroup(node.id, 'subsection', after); }));
    else items.push(btn('Make section', 'Make ' + node.label + ' a section', () => { here(); makeSection(node.id); }));
    items.push(btn('Make heading in…', 'Make ' + node.label + ' a heading in another group', () => { here(); openRegroup(node.id, 'heading', after); }));
    const remove = btn('Remove empty group', 'Remove empty group ' + node.label, () => { here(); removeItem(entry.node, entry.parent); });
    remove.disabled = entry.node.items.length > 0;
    const up = btn('Move up', 'Move ' + node.label + ' up', () => { here(); shiftGroup(node.id, -1); });
    const down = btn('Move down', 'Move ' + node.label + ' down', () => { here(); shiftGroup(node.id, 1); });
    up.disabled = at === 0;
    down.disabled = at === siblings.length - 1;
    return menuOf('Actions for ' + node.label, [...items, remove, up, down]);
  }

  // ----- drag and drop -----
  // Dragging a selected variable drags the whole selection, an unselected one only itself. A group header can only be
  // reordered inside its own parent. The pointer decides: upper half of a row = before it, lower half = after it, a
  // group header = at the end of that group. Escape and every other end of the drag call endDrag().
  const HOVER_EXPAND_MS = 600;

  function startDrag(event) {
    const item = event.target.closest?.('[role="treeitem"]');
    const node = item && structure.shown.find((candidate) => candidate.id === item.dataset.id);
    if (!node || !state.matrix.layout?.writable || node.id === UNASSIGNED) { event.preventDefault(); return; }
    endDrag();
    const group = node.kind === 'group';
    const key = node.kind === 'key';
    const names = !key ? [] : structure.selection.has(node.label) ? selectionNames() : [node.label];
    const index = indexTree(projectedLayout());
    const tree = index.get('root').node;
    const entry = index.get(node.id);
    // a heading is dragged with its run
    const run = node.kind === 'heading' && entry ? runOf(entry.parent, entry.node).map((n) => n.id) : [];
    const text = node.kind === 'heading' ? node.label + (run.length ? ' + ' + variables(run.length) : '')
      : !key ? node.label : names.length === 1 ? names[0] : names.length + ' variables';
    const image = el('div', { class: 'drag-label', text });
    document.body.append(image);
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', text);
    event.dataTransfer.setDragImage(image, 10, 10);
    dnd = { group, kind: key ? 'key' : kindOf(index.get(node.id)?.node, tree), ids: key ? names.map((name) => 'key:' + name) : [node.id, ...run], parent: node.parent?.id ?? 'root', index, image,
      source: item, sourceId: node.id, y: event.clientY, marked: null, hover: null, timer: null, raf: 0, seen: performance.now() };
    item.addEventListener('dragend', endDrag, { once: true });
    for (const id of dnd.ids) treeItem(id)?.classList.add('dragging');
    dnd.raf = requestAnimationFrame(autoScroll);
  }

  // Where would a drop at the pointer go: {item, mode: 'before'|'after'|'into', to, before, level, plain, hint, node} or null.
  // A section, subsection or heading can change its level: the target decides what it becomes (see the README of the editor).
  //   top level line (edge of a section header)            -> a section
  //   section header (middle), line between subsections     -> a subsection
  //   subsection header (middle), a row inside a group      -> a heading at that place
  // `plain` drops only reorder (same level, same parent) or move a heading, a key or a separator as it is.
  function dropTarget(event) {
    const drop = rawDropTarget(event);
    return drop && snapDrop(drop);
  }

  // A heading block, or a group that becomes a heading, lands at a run boundary: the line is drawn where it will land.
  function snapDrop(drop) {
    const kind = dnd.kind;
    const block = (kind === 'heading' && drop.plain) || ((kind === 'section' || kind === 'subsection') && drop.level === 'heading');
    const destination = block && drop.to !== 'root' ? dnd.index.get(drop.to)?.node : null;
    if (!destination?.items) return drop;
    const moved = new Set(dnd.ids);
    let anchor = drop.before;
    if (anchor && moved.has(anchor)) anchor = destination.items.slice(destination.items.findIndex((n) => n.id === anchor) + 1).find((n) => !moved.has(n.id))?.id ?? null;
    const before = snapBlock(destination.items, moved, anchor);
    const last = destination.items.filter((n) => !moved.has(n.id)).at(-1);
    const at = before ? { id: before, mode: 'before' } : last ? { id: last.id, mode: 'after' } : { id: drop.to, mode: 'into' };
    const shown = structure.shown.find((candidate) => candidate.id === at.id);
    const item = treeItem(at.id);
    if (!shown || !item) return { ...drop, before };
    return { ...drop, before, item, node: shown, mode: at.mode };
  }

  function rawDropTarget(event) {
    const item = event.target.closest?.('[role="treeitem"]');
    const node = item && structure.shown.find((candidate) => candidate.id === item.dataset.id);
    if (!node || !dnd || node.id === UNASSIGNED) return null;
    const box = item.getBoundingClientRect();
    const ratio = (event.clientY - box.top) / box.height;
    const entry = dnd.index.get(node.id);
    if (!entry) return null;
    const kind = dnd.kind;
    const source = dnd.index.get(dnd.sourceId).node;
    const structural = kind === 'section' || kind === 'subsection' || kind === 'heading';
    const hints = { section: 'as section', subsection: 'as subsection', heading: 'as heading' };
    const plan = (mode, to, before, level) => {
      const plain = plainMove(kind, level, dnd.parent, to);
      const into = to === 'root' ? null : dnd.index.get(to)?.node;
      return { item, mode, to, before, level, plain, node, hint: plain ? '' : kind === 'subsection' && level === 'subsection' ? 'into ' + titleOf(into) : hints[level] };
    };
    if (structural && within(dnd.index, node, source)) return null;
    if (kind === 'heading' && dnd.ids.includes(node.id)) return null; // the block cannot land inside itself
    const siblings = entry.parent.items;
    const next = siblings[siblings.indexOf(entry.node) + 1] ?? null;
    if (node.kind === 'group') {
      if (!structural) return { item, mode: 'into', to: node.id, before: null, level: null, plain: true, hint: '', node };
      const zone = ratio < 0.3 ? 'before' : ratio > 0.7 ? 'after' : 'into';
      if (entry.node.name !== undefined) { // a section header: the edges are positions among the sections, the middle is "into this section"
        if (zone === 'into') return plan('into', node.id, null, 'subsection');
        return plan(zone, 'root', zone === 'before' ? node.id : next?.id ?? null, 'section');
      }
      if (zone === 'into') return plan('into', node.id, null, 'heading'); // a heading moves as it is into a subsection, a group becomes one
      return plan(zone, entry.parent.id, zone === 'before' ? node.id : next?.id ?? null, 'subsection');
    }
    // a key, heading or separator row inside a group
    const upper = ratio < 0.5;
    if (kind === 'subsection' || kind === 'section') return plan(upper ? 'before' : 'after', entry.parent.id, upper ? node.id : next && !next.items ? next.id : null, 'heading');
    return { item, mode: upper ? 'before' : 'after', to: entry.parent.id, before: upper ? node.id : next?.id ?? null, level: 'heading', plain: true, hint: '', node };
  }

  function clearMark() {
    if (dnd?.marked) {
      dnd.marked.classList.remove('drop-line', 'drop-before', 'drop-after', 'drop-into');
      delete dnd.marked.dataset.dropHint;
    }
    if (dnd) dnd.marked = null;
  }

  function overDrag(event) {
    if (!dnd) return;
    dnd.y = event.clientY;
    const drop = dropTarget(event);
    if (!drop) { clearMark(); clearHover(); return; }
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    if (dnd.marked !== drop.item || !dnd.marked.classList.contains('drop-' + drop.mode)) {
      clearMark();
      dnd.marked = drop.item;
      drop.item.classList.add(drop.mode === 'into' ? 'drop-into' : 'drop-line', 'drop-' + drop.mode);
      if (drop.hint) drop.item.dataset.dropHint = drop.hint;
    }
    // a collapsed group opens after the pointer rested on its header
    if (drop.mode === 'into' && !structure.expanded.has(drop.node.id)) {
      if (dnd.hover !== drop.node.id) {
        clearHover();
        dnd.hover = drop.node.id;
        dnd.timer = setTimeout(() => {
          if (!dnd) return;
          structure.expanded.add(drop.node.id);
          dnd.timer = null;
          dnd.marked = null;
          renderStructure();
        }, HOVER_EXPAND_MS);
      }
    } else clearHover();
  }

  function clearHover() {
    if (!dnd) return;
    clearTimeout(dnd.timer);
    dnd.timer = null;
    dnd.hover = null;
  }

  function leaveDrag(event) {
    if (dnd && !$('structure-tree').contains(event.relatedTarget)) { clearMark(); clearHover(); }
  }

  // The browser repeats dragover every few hundred milliseconds while a drag lasts; without any for a while the drag
  // ended without a dragend reaching us (e.g. its source row was re-rendered), so stop instead of scrolling forever.
  function autoScroll() {
    if (!dnd) return;
    if (performance.now() - dnd.seen > 3000) { endDrag(); return; }
    const tree = $('structure-tree');
    const box = tree.getBoundingClientRect();
    const zone = 56;
    if (dnd.y < box.top + zone) tree.scrollTop -= Math.ceil(Math.min(zone, box.top + zone - dnd.y) / 4);
    else if (dnd.y > box.bottom - zone) tree.scrollTop += Math.ceil(Math.min(zone, dnd.y - (box.bottom - zone)) / 4);
    dnd.raf = requestAnimationFrame(autoScroll);
  }

  function dropDrag(event) {
    if (!dnd) return;
    const drop = dropTarget(event);
    const ids = dnd.ids;
    const source = dnd.sourceId;
    event.preventDefault();
    endDrag();
    if (!drop) return;
    if (drop.plain) moveItems(ids, drop.to, drop.before);
    else regroupItem(source, drop.to, drop.before, drop.level);
  }

  function endDrag() {
    if (!dnd) return;
    const drag = dnd;
    clearMark();
    clearHover();
    cancelAnimationFrame(drag.raf);
    drag.image.remove();
    dnd = null;
    for (const item of $('structure-tree').querySelectorAll('.dragging')) item.classList.remove('dragging');
    drag.source.classList.remove('dragging');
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
      if (!item || event.target.closest('button, input, select, form, textarea, a, .tree-note-block')) return;
      const node = structure.shown.find((candidate) => candidate.id === item.dataset.id);
      if (node?.kind === 'group') setExpanded(node.id, !structure.expanded.has(node.id));
      else if (node) focusItem(node.id);
    });
    tree.addEventListener('keydown', treeKey);
    tree.addEventListener('dragstart', startDrag);
    tree.addEventListener('dragleave', leaveDrag);
    $('structure-wrap').addEventListener('dragover', overDrag);
    // dragend fires on the source row, which a re-render may have replaced: listen on the document as well
    document.addEventListener('dragend', endDrag, true);
    document.addEventListener('dragover', () => { if (dnd) dnd.seen = performance.now(); }, true);
    $('structure-wrap').addEventListener('drop', dropDrag);
    $('clear-selection').addEventListener('click', () => { clearSelection(); focusItem(structure.focus); });
    $('move-selected').addEventListener('click', () => moveInStructure(selectionNames()));
    $('add-section-btn').addEventListener('click', () => startLayoutField('add-section'));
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
    // sent: the variables of every batch that this preview contains (a batch may be reduced to its defined or valued ones)
    const sent = new Map(changes.filter((c) => c.op === 'layout' && c.edit.kind === 'move').map((c) => [c.id, c.edit.moves.map((move) => move.target)]));
    const snap = { payload: payload(changes), rev: state.rev, ids: changes.map((c) => c.id), sent };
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
      summaries.push(change.edit.kind === 'move' ? moveSummary(indexTree(tree), change.edit) : change.edit.kind === 'regroup' ? regroupSummary(tree, { ...change.edit, name: change.name }) : change.edit.kind.startsWith('add-') ? addSummary(indexTree(tree), change.edit) : change.name);
      applyLayout(tree, change.edit, false);
    }
    if (state.skipped.length) nodes.unshift(skippedNotice());
    if (summaries.length) nodes.push(msgList(summaries));
    if (json.files.length) {
      nodes.push(el('p', { class: 'files-summary', text: (json.files.length === 1 ? '1 file changes: ' : json.files.length + ' files change: ') + json.files.map((f) => f.file).join(', ') }));
    }
    for (const f of json.files) {
      nodes.push(el('div', { class: 'diff-file', text: f.file }));
      nodes.push(diffBlock(f.diff));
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
    state.queue = state.queue.flatMap((c) => {
      if (!sent.has(c.id)) return [c];
      // a batch that was only partly sent stays, reduced to the variables that were not part of the preview
      const done = snap.sent.get(c.id);
      const moves = done ? c.edit.moves.filter((move) => !done.includes(move.target)) : [];
      if (!moves.length) return [];
      const edit = { ...c.edit, moves };
      const drafts = (c.drafts || []).filter((name) => moves.some((move) => move.key === name));
      return [{ ...c, edit, drafts, name: c.name.startsWith('Move ') ? moveTitle(edit, layoutTree()) : c.name }];
    });
    state.rev++;
    state.editing = null;
    adoptMatrix(json.matrix, paths);
    adoptSignatures(json.signatures);
    if ($('modal').open) $('modal').close();
    render();
    toast('Saved: ' + (json.saved || []).join(', '));
    guarded(refreshMatrix);
    if (state.signatures && state.signatures.inUse !== false && signAttention().session.length) offerSign('Saved. ' + signAttention().session.join(', ') + (signAttention().session.length === 1 ? ' is' : ' are') + ' now unsigned.');
  }

  async function refreshMatrix() {
    const r = await api('/api/matrix');
    if (r.ok && r.json) {
      state.problems = r.json.problems || [];
      state.csrf = r.json.csrf || state.csrf;
      adoptMatrix(r.json.matrix);
      adoptSignatures(r.json.signatures);
      render();
    }
  }

  // ---------- signing ----------
  let signInFlight = 0;

  function adoptSignatures(block) {
    state.signatures = block && block.enabled === true ? block : null;
  }

  function signAttention() {
    const a = state.signatures && state.signatures.attention ? state.signatures.attention : {};
    return { session: a.session || [], preexisting: a.preexisting || [], untrusted: a.untrusted || [] };
  }

  function signWarnings() {
    return state.signatures && Array.isArray(state.signatures.warnings) ? state.signatures.warnings : [];
  }

  function renderSignBanner() {
    const box = $('sign-banner');
    box.replaceChildren();
    const sig = state.signatures;
    const attention = signAttention();
    const envs = [...attention.session, ...attention.preexisting];
    const warnings = signWarnings();
    box.hidden = !sig || sig.inUse === false || (envs.length === 0 && warnings.length === 0);
    if (box.hidden) return;
    const pending = state.queue.length > 0;
    const items = envs.map((env) => {
      const st = sigState(sig, env) || {};
      const note = attention.preexisting.includes(env) ? ' (not validly signed, and not saved by this editor: review git diff vault/)' : ' (changed by your save)';
      return el('li', {}, [el('strong', { text: env }), ' \u2014 ' + (st.message || 'not signed') + note]);
    });
    const head = envs.length ? [el('strong', { text: 'Unsigned: ' + envs.join(', ') + '. ' })] : [el('strong', { text: 'Signed with an untrusted key. ' })];
    if (!sig.verified) head.push(el('span', { class: 'hint', text: 'unverified \u2014 set VAULT_SIGNING_PUBLIC_KEYS to verify' }));
    const action = !envs.length ? el('span') : sig.canSign
      ? el('button', { type: 'button', class: 'primary', id: 'sign-btn', text: 'Sign', title: pending ? 'Save or discard your pending changes first' : 'Sign the unsigned environments', disabled: pending, on: { click: () => guarded(signFromBanner) } })
      : el('span', { class: 'hint', text: sig.cannotSignReason || 'There is no signing key.' });
    box.append(el('div', { class: 'sign-head' }, [el('span', {}, head), action]), el('ul', { class: 'sign-list' }, [...items, ...warnings.map((w) => el('li', { class: 'msg-error', text: w }))]));
  }

  /** Signs what this editor's saves made unsigned; asks first (the dialog) when something else changed, and always without a local anchor (unverified). */
  async function signFromBanner() {
    if (state.queue.length) return;
    const attention = signAttention();
    if (attention.preexisting.length || !(state.signatures && state.signatures.verified)) { offerSign(''); return; }
    await runSign(attention.session, false, signHashes(state.signatures, attention.session));
  }

  /** The manifest hashes of the rendered state, taken when the user picks: what is signed is what was on screen then, not what a background refresh fetched since. */
  function signHashes(sig, envs) {
    const expected = Object.create(null); // `__proto__` is a valid environment name: on a plain object the assignment would set the prototype and the key would never be sent
    for (const env of envs) expected[env] = sigState(sig, env) ? sigState(sig, env).sha256 : null;
    return expected;
  }

  /** The signing state of an environment: an own property only (never what Object.prototype has under that name). */
  function sigState(sig, env) {
    return sig && sig.envs && Object.hasOwn(sig.envs, env) ? sig.envs[env] : null;
  }

  /** The selection dialog: this session's environments are ticked, the pre-existing ones need an explicit tick. */
  function offerSign(intro) {
    const sig = state.signatures;
    const attention = signAttention();
    const envs = [...attention.session, ...attention.preexisting];
    if (!sig || !envs.length) return;
    $('sign-title').textContent = 'Sign the manifests';
    const nodes = [];
    if (intro) nodes.push(el('p', { text: intro }));
    const go = $('sign-go');
    go.hidden = !sig.canSign;
    if (!sig.canSign) nodes.push(el('p', { class: 'msg-error', text: sig.cannotSignReason || 'There is no signing key.' }));
    const shown = signHashes(sig, envs); // captured when the dialog opens: a change after that is a 409, not a new hash
    const boxes = [];
    const update = () => { go.disabled = !boxes.some((b) => b.checked); };
    if (sig.canSign) {
      for (const env of envs) {
        const pre = attention.preexisting.includes(env);
        // without a local anchor nothing is ticked for you: review `git diff vault/`, then tick
        const box = el('input', { type: 'checkbox', value: env, checked: !pre && sig.verified });
        box.addEventListener('change', update);
        boxes.push(box);
        nodes.push(el('label', { class: 'sign-choice' }, [box, ' ' + env + (pre ? ' (not validly signed, not saved by this editor)' : '')]));
      }
      if (attention.preexisting.length) {
        nodes.push(el('p', { class: 'hint', text: 'Environments marked "not saved by this editor" changed some other way (a pull, another editor, never signed): review `git diff vault/` before you vouch for them.' }));
      }
      if (!sig.verified) nodes.push(el('p', { class: 'hint', text: 'Unverified: VAULT_SIGNING_PUBLIC_KEYS is not set here, so nothing proves what changed. Review `git diff vault/`, tick the environments you checked, then sign.' }));
    }
    $('sign-body').replaceChildren(...nodes);
    update();
    go.onclick = () => {
      const chosen = boxes.filter((b) => b.checked).map((b) => b.value);
      if (!chosen.length) return;
      $('sign-dialog').close();
      guarded(() => runSign(chosen, !sig.verified || chosen.some((e) => attention.preexisting.includes(e) || attention.untrusted.includes(e)), Object.fromEntries(chosen.map((e) => [e, shown[e]]))));
    };
    if (!$('sign-dialog').open) $('sign-dialog').showModal();
  }

  async function runSign(envs, confirmReview, expected) {
    const sig = state.signatures;
    if (!sig || !envs.length) return;
    if (state.queue.length) { toast('Save or discard your pending changes first.', true); return; }
    if (!state.revealKey) { toast('Restart the editor to sign.', true); return; }
    expected = expected || signHashes(sig, envs);
    const token = ++signInFlight;
    closeKeyDialog();
    await requestSign(token, envs, expected, confirmReview);
  }

  async function requestSign(token, envs, expected, confirmReview) {
    const retry = () => guarded(() => { if (token === signInFlight) return requestSign(token, envs, expected, confirmReview); });
    const res = await api('/api/sign', { envs, expected, confirmReview, pending: state.queue.length > 0 }, { headers: { 'X-Vault-Reveal': state.revealKey }, soft403: true });
    if (token !== signInFlight) return;
    const { status, ok, json } = res;
    if (status === 403) { toast('Reveal key rejected. Restart the editor.', true); return; }
    if (status === 202 && json && json.job) {
      unlockKey(token, json.job, json.env || 'signing.key', retry, retry, { title: 'Unlocking the signing key', current: () => token === signInFlight });
      return;
    }
    if (status === 409 && json && json.error === 'key_busy') {
      showKeyDialog('Key unavailable', '');
      showKeyError(['Another key (' + (json.env || '?') + ') is being unlocked right now. Finish or cancel that first, then sign again.'], [], { retry });
      return;
    }
    if (status === 409) {
      const done = json && Array.isArray(json.signed) && json.signed.length ? ' Already signed: ' + json.signed.join(', ') + (json.commit ? ' \u2014 ' + json.commit : '') + '.' : '';
      toast('The vault changed since you last looked. It was reloaded: review it and sign again.' + done, true);
      await refreshMatrix();
      return;
    }
    if (status === 422) {
      const messages = json && Array.isArray(json.messages) && json.messages.length ? json.messages.map(String) : ['Cannot sign.'];
      showKeyDialog('Cannot sign', '');
      showKeyError(messages, []);
      return;
    }
    if (!ok || !json || !Array.isArray(json.signed)) { toast('Signing failed.', true); return; }
    // a full refresh: never adopt hashes of environments that were not signed (a later Sign would vouch for content the grid never showed)
    await refreshMatrix();
    toast('Signed ' + json.signed.join(', ') + ' as ' + String(json.kid || '').slice(0, 8) + ' \u2014 ' + (json.commit || '') + (json.warning ? ' \u2014 Warning: ' + json.warning : ''), !!json.warning);
  }

  async function reload() {
    clearSnapshot();
    await load();
    $('modal').close();
    toast('Reloaded from disk. Preview your changes again.');
  }

  async function quit() {
    if (state.queue.length && !window.confirm('You have ' + state.queue.length + ' unsaved change(s). Quit anyway?')) return;
    const unsigned = state.signatures && state.signatures.inUse !== false ? signAttention().session : [];
    if (unsigned.length && !window.confirm(unsigned.join(', ') + (unsigned.length === 1 ? ' is' : ' are') + ' unsigned since your save; quit anyway?')) return;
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

    if (!createDraftVariable(name, target)) return;

    state.tab = allRows().find((row) => row.name === name)?.section ?? null;
    state.filter = '';
    state.missingIn = '';
    state.disabledOnly = false;
    $('filter').value = '';
    $('disabled-filter').checked = false;
    $('add-dialog').close();
    if (state.view !== 'variables') setView('variables', false);
    else render();
    focusNewRow(name);
  }

  // The group the global Add variable starts with: the current tab's section, or in Structure the group of the focused row.
  function defaultAddTarget() {
    const tree = projectedLayout();
    if (state.view === 'variables') return tree.items.find((group) => group.name === state.tab)?.id ?? null;
    const id = structure.focus;
    if (!id || id === UNASSIGNED) return null;
    const entry = indexTree(tree).get(id);
    if (!entry) return null;
    const group = entry.node.items ? entry.node : entry.parent;
    return group && group !== tree ? group.id : null;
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
      openAddVariable(defaultAddTarget());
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
    $('sign-later').addEventListener('click', () => $('sign-dialog').close());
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
