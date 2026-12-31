// Unit tests for assets/panel.js (node --test): list requests and the restore dialog, with minimal
// stand-ins for the DOM, UIkit and YOOtheme's HTTP client.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SOURCE = readFileSync(new URL('../../modules/layoutsync/assets/panel.js', import.meta.url), 'utf8');
const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

class Node {
    constructor(tag) {
        Object.assign(this, { tag, attrs: {}, children: [], listeners: {}, textContent: '' });
    }
    setAttribute(key, value) { this.attrs[key] = value; }
    removeAttribute(key) { delete this.attrs[key]; }
    toggleAttribute(key, on) { on ? (this.attrs[key] = '') : delete this.attrs[key]; }
    hasAttribute(key) { return key in this.attrs; }
    append(...nodes) { nodes.forEach((n) => n instanceof Node && (n.parent = this)); this.children.push(...nodes); }
    replaceChildren(...nodes) { this.children = []; this.append(...nodes); }
    remove() { this.parent.children = this.parent.children.filter((n) => n !== this); }
    addEventListener(name, fn) { (this.listeners[name] ??= []).push(fn); }
    all() { return this.children.flatMap((n) => (n instanceof Node ? [n, ...n.all()] : [])); }
    querySelector(selector) { return this.all().find((n) => selector.slice(1, -1) in n.attrs) ?? null; }
    fire(name, event = {}) { (this.listeners[name] ?? []).forEach((fn) => fn({ target: this, preventDefault() {}, ...event })); }
}

function load() {
    const requests = [];
    const body = new Node('body');
    const modal = {
        open: false,
        listed: false, // on UIkit's list of open dialogs
        hides: 0,
        destroyed: 0,
        show() { this.open = this.listed = true; },
        // Like UIkit: a cancelled `beforehide` keeps the dialog open.
        hide() {
            let cancelled = false;
            body.children[0].fire('beforehide', { preventDefault: () => (cancelled = true) });
            if (cancelled) return;
            if (++this.hides > 20) throw new RangeError('the dialog hides itself again and again');
            this.open = false;
            // In the customizer the plugin's listener runs before UIkit's own, which takes the dialog off the list.
            body.children[0].fire('hidden');
            this.listed = false;
        },
        // Like UIkit: a dialog that is still on the list is hidden first.
        $destroy(remove) {
            if (this.listed) this.hide();
            this.destroyed++;
            if (remove) body.children[0].remove();
        },
    };
    const window = {
        $fields: { FieldText: {} },
        UIkit: { modal: () => modal, util: { on: (node, name, fn) => node.addEventListener(name, fn) } },
        yootheme: {
            http: (route) => ({
                post: (data) => ({
                    json: (then) => new Promise((resolve, reject) => requests.push({ route, data, resolve, reject })).then(then),
                }),
            }),
        },
    };
    // The keyboard: one element has the focus. It starts on the button that opens the dialog, which is in the page.
    const focusable = (node) => Object.assign(node, { focus() { document.activeElement = node; } });
    const opener = focusable(Object.assign(new Node('button'), { isConnected: true }));
    const document = { createElement: (tag) => focusable(new Node(tag)), body, activeElement: opener };
    const context = { window, console, queueMicrotask, document };
    vm.createContext(context);
    vm.runInContext(SOURCE, context);
    const field = window.$fields.FieldLayoutSyncHistory;
    const panel = { ...field.data(), ...field.methods, $t: (text) => text, $set: (object, key, value) => (object[key] = value) };
    return { ctx: context, panel, requests, modal, body, document, opener, focusable };
}

const group = (id, ...ids) => ({ id, author: 1, authorName: 'Ana', events: ids.map((n) => ({ id: n })) });
const ids = (groups) => groups.map((g) => `${g.id}:${g.events.map((e) => e.id).join(',')}`).join(' ');

test('a page of saves joins split halves and drops repeated events', () => {
    const { ctx } = load();
    assert.equal(ids(ctx.mergeGroups([group('a', 9, 8)], [group('a', 7), group('b', 6)])), 'a:9,8,7 b:6');
    assert.equal(ids(ctx.mergeGroups([group('a', 9), group('b', 8, 7)], [group('b', 8, 7), group('c', 6)])), 'a:9 b:8,7 c:6');
});

test('a slow answer for an older filter does not replace the newer list', async () => {
    const { panel, requests } = load();
    panel.setFilter({ kind: 'page' });
    panel.setFilter({ kind: 'library' });
    requests[1].resolve({ groups: [group('new', 2)], more: false, next: 1, wiped: null });
    await tick();
    requests[0].resolve({ groups: [group('old', 1)], more: true, next: 1, wiped: null });
    await tick();
    assert.equal(ids(panel.groups), 'new:2');
    assert.equal(panel.more, false);
    assert.equal(panel.loading, false);
});

test('a failed older request shows no error and does not stop the spinner of the newer one', async () => {
    const { panel, requests } = load();
    panel.setFilter({ kind: 'page' });
    panel.setFilter({ kind: 'library' });
    requests[0].reject(new Error('gone'));
    await tick();
    assert.equal(panel.error, '');
    assert.equal(panel.loading, true);
});

async function openDialog() {
    const env = load();
    env.panel.openRestore({ id: 5, side: 'after', kind: 'library', item: 'x', name: 'Hero' });
    env.requests[0].resolve({ changes: [{ op: 'changed', label: 'name', before: 'a', after: 'b' }], total: 1 });
    await tick();
    env.confirm = env.body.querySelector('[data-layout-sync-confirm]');
    env.dialog = env.body.children[0];
    env.cancel = env.dialog.all().find((n) => n.textContent === 'Cancel');
    env.preview = env.body.querySelector('[data-layout-sync-preview]');
    // A key pressed in the dialog: tells whether the dialog kept it from the browser.
    env.press = (key, shiftKey = false) => {
        let kept = false;
        env.dialog.fire('keydown', { key, shiftKey, preventDefault: () => (kept = true) });
        return kept;
    };
    return env;
}

test('the restore dialog cannot be closed while the restore runs, then reports it', async () => {
    const { panel, requests, modal, confirm } = await openDialog();
    confirm.fire('click');
    assert.ok('disabled' in confirm.attrs);
    modal.hide();
    assert.equal(modal.open, true);
    requests[1].resolve({});
    await tick();
    assert.equal(modal.open, false);
    assert.equal(panel.restored, 'Library: Hero');
});

test('after a failed restore the dialog can be closed or retried', async () => {
    const { body, requests, modal, confirm } = await openDialog();
    confirm.fire('click');
    requests[1].reject(new Error('No connection'));
    await tick();
    assert.equal(body.querySelector('[data-layout-sync-failed]').textContent, 'No connection');
    assert.ok(!('disabled' in confirm.attrs));
    confirm.fire('click');
    assert.equal(requests[2].route, 'layout-sync/restore');
    assert.equal(body.querySelector('[data-layout-sync-failed]'), null);
    requests[2].reject(new Error('Again'));
    await tick();
    modal.hide();
    assert.equal(modal.open, false);
});

test('a closed restore dialog is hidden once, and removed only after UIkit has finished hiding it', async () => {
    const { body, modal } = await openDialog();
    modal.hide();
    assert.equal(modal.destroyed, 0);
    await tick();
    assert.equal(modal.hides, 1);
    assert.equal(modal.destroyed, 1);
    assert.equal(body.children.length, 0);
});

test('a screen reader says the title of the restore dialog as its name', async () => {
    const { dialog } = await openDialog();
    const box = dialog.all().find((n) => n.attrs.class.includes('uk-modal-dialog')); // UIkit gives this one the role
    const title = dialog.all().find((n) => n.tag === 'h2');
    assert.equal(title.textContent, 'Restore: Library: Hero');
    assert.ok(title.attrs.id);
    assert.equal(box.attrs['aria-labelledby'], title.attrs.id);
});

test('Tab and Shift+Tab go round inside the restore dialog', async () => {
    const { dialog, document, press, preview, cancel, confirm } = await openDialog();
    dialog.focus(); // where UIkit puts the focus when the dialog opens
    const walk = (keys) => keys.map((back) => (assert.equal(press('Tab', back), true), document.activeElement));
    assert.deepEqual(walk([false, false, false, false]), [preview, cancel, confirm, preview]);
    assert.deepEqual(walk([true, true]), [confirm, cancel]);
    dialog.focus();
    assert.deepEqual(walk([true]), [confirm]);
    assert.equal(press('Escape'), false); // every other key stays the browser's and UIkit's
    assert.equal(document.activeElement, confirm);
});

test('Tab skips a button that is switched off, and stays on the dialog when both are', async () => {
    const { dialog, document, press, preview, cancel, confirm } = await openDialog();
    confirm.setAttribute('disabled', '');
    preview.remove(); // as long as the preview is not there
    cancel.focus();
    press('Tab');
    assert.equal(document.activeElement, cancel);
    cancel.setAttribute('disabled', '');
    press('Tab', true);
    assert.equal(document.activeElement, dialog);
});

test('the keyboard stays in the dialog while the restore runs, and is back on the button after a failure', async () => {
    const { dialog, document, requests, confirm } = await openDialog();
    confirm.focus();
    confirm.fire('click');
    assert.equal(document.activeElement, dialog);
    requests[1].reject(new Error('No connection'));
    await tick();
    assert.equal(document.activeElement, confirm);
});

test('after a failure the focus is left alone when the person has moved it meanwhile', async () => {
    const { document, requests, confirm, opener } = await openDialog();
    confirm.fire('click');
    opener.focus();
    requests[1].reject(new Error('No connection'));
    await tick();
    assert.equal(document.activeElement, opener);
});

test('a closed restore dialog gives the focus back to the button that opened it', async () => {
    const { dialog, document, modal, opener } = await openDialog();
    dialog.focus();
    modal.hide();
    await tick();
    assert.equal(document.activeElement, opener);
});

test('when that button is no longer in the list, the focus goes to the top of the panel', async () => {
    const { dialog, document, modal, opener, panel, focusable } = await openDialog();
    const filter = focusable(new Node('select'));
    panel.$el = { querySelector: (selector) => (selector === 'select' ? filter : null) };
    // openRestore ran before $el was there: open it again, as the panel does.
    modal.hide();
    await tick();
    panel.openRestore({ id: 6, side: 'after', kind: 'library', item: 'x', name: 'Hero' });
    opener.isConnected = false;
    dialog.focus();
    modal.hide();
    await tick();
    assert.equal(document.activeElement, filter);
});

test('a long preview can take the focus, so the arrow keys scroll it, and it has a name', async () => {
    const { preview } = await openDialog();
    assert.equal(preview.attrs.tabindex, '0');
    assert.equal(preview.attrs['aria-label'], 'Changes');
});

test('each number field of the settings is tied to its label', () => {
    const { panel } = load();
    panel.settings = { keep: 50, days: 90, clipboard: true, guard: true, delete_on_uninstall: false, can_manage: true };
    const h = (tag, data, children) => ({ tag, data, children: [children].flat() });
    const fields = panel.renderSettings(h).children.filter((row) => row?.children?.[1]?.data?.attrs?.type === 'number');
    assert.equal(fields.length, 2);
    for (const [label, input] of fields.map((row) => row.children)) {
        assert.equal(label.tag, 'label');
        assert.ok(input.data.attrs.id);
        assert.equal(label.data.attrs.for, input.data.attrs.id);
    }
    assert.notEqual(fields[0].children[1].data.attrs.id, fields[1].children[1].data.attrs.id);
});

test('an entry without a person says so, instead of blaming the system', () => {
    const { panel } = load();
    assert.equal(panel.authorName('Ana'), 'Ana');
    assert.equal(panel.authorName(''), 'Unknown user');
});
