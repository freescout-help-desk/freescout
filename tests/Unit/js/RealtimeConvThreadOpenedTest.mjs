import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';

const mainJsPath = path.resolve('freescout/public/js/main.js');
const mainJsSource = fs.readFileSync(mainJsPath, 'utf8');

/**
 * Minimal DOM/jQuery test harness for testing polycastInit() and saveThreadEdit()
 * from public/js/main.js without external npm dependencies.
 */
function createDomHarness({ conversationId = '42', hasEditedMeta = false, hasOpenedMeta = false } = {}) {
    class FakeElement {
        constructor(tag, attrs = {}, children = []) {
            this.tag = tag;
            this.attrs = { ...attrs };
            this.classes = new Set((attrs.class || '').split(/\s+/).filter(Boolean));
            this.children = [];
            this.parent = null;
            this.htmlContent = attrs.html || '';
            this.valContent = attrs.val || '';
            this.shown = true;
            for (const child of children) {
                this.append(child);
            }
        }
        append(child) {
            child.parent = this;
            this.children.push(child);
            return this;
        }
        after(newSibling) {
            if (!this.parent) return this;
            const idx = this.parent.children.indexOf(this);
            newSibling.parent = this.parent;
            this.parent.children.splice(idx + 1, 0, newSibling);
            return this;
        }
        remove() {
            if (!this.parent) return this;
            const idx = this.parent.children.indexOf(this);
            if (idx !== -1) {
                this.parent.children.splice(idx, 1);
            }
            this.parent = null;
            return this;
        }
        matches(selector) {
            const parts = selector.trim().split(/\s+/);
            const last = parts[parts.length - 1];
            const clean = last.replace(/:first$/, '');
            if (clean.startsWith('#')) {
                return this.attrs.id === clean.slice(1);
            }
            if (clean.startsWith('.')) {
                return this.classes.has(clean.slice(1));
            }
            return this.tag === clean;
        }
        findAll(selector) {
            const tokens = selector.trim().split(/\s+/);
            const firstOnly = tokens[tokens.length - 1].endsWith(':first');
            const normalizedTokens = tokens.map(t => t.replace(/:first$/, ''));

            const matchChain = (node, idx) => {
                if (!node.matches(normalizedTokens[idx])) return false;
                if (idx === 0) return true;
                let p = node.parent;
                while (p) {
                    if (p.matches(normalizedTokens[idx - 1])) {
                        if (matchChain(p, idx - 1)) return true;
                    }
                    p = p.parent;
                }
                return false;
            };

            const results = [];
            const walk = (node) => {
                for (const child of node.children) {
                    if (matchChain(child, normalizedTokens.length - 1)) {
                        results.push(child);
                    }
                    walk(child);
                }
            };
            walk(this);
            return firstOnly ? results.slice(0, 1) : results;
        }
    }

    function wrap(elements) {
        const list = Array.isArray(elements) ? elements : (elements ? [elements] : []);
        const api = {
            elements: list,
            length: list.length,
            find(sel) {
                const found = [];
                for (const el of list) {
                    found.push(...el.findAll(sel));
                }
                return wrap(found);
            },
            parents(sel) {
                const clean = sel.replace(/:first$/, '');
                const found = [];
                for (const el of list) {
                    let p = el.parent;
                    while (p) {
                        if (p.matches(clean)) {
                            found.push(p);
                            if (sel.endsWith(':first')) break;
                        }
                        p = p.parent;
                    }
                }
                return wrap(found);
            },
            children() {
                return wrap(list.flatMap(el => el.children));
            },
            after(other) {
                const target = other.elements ? other.elements[0] : other;
                if (list[0] && target) list[0].after(target);
                return api;
            },
            append(other) {
                const target = other.elements ? other.elements[0] : other;
                if (list[0] && target) list[0].append(target);
                return api;
            },
            remove() {
                for (const el of [...list]) el.remove();
                return api;
            },
            html(val) {
                if (val === undefined) return list[0]?.htmlContent ?? '';
                if (list[0]) list[0].htmlContent = val;
                return api;
            },
            val() {
                return list[0]?.valContent ?? '';
            },
            attr(name) {
                return list[0]?.attrs[name];
            },
            button() { return api; },
            show() {
                for (const el of list) el.shown = true;
                return api;
            },
            fadeIn() { return api; },
            fadeOut() { return api; },
        };
        return api;
    }

    const threadContent = new FakeElement('div', { class: 'thread-content', html: '<p>Original</p>' });
    const bodyChildren = [threadContent];
    if (hasEditedMeta) {
        bodyChildren.push(new FakeElement('div', { class: 'thread-meta thread-meta-edited' }));
    }
    if (hasOpenedMeta) {
        bodyChildren.push(new FakeElement('div', { class: 'thread-meta thread-meta-opened' }, [
            new FakeElement('i', { class: 'glyphicon glyphicon-eye-open' }),
        ]));
    }
    const threadAttachments = new FakeElement('div', { class: 'thread-attachments' });
    bodyChildren.push(threadAttachments);

    const threadBody = new FakeElement('div', { class: 'thread-body' }, bodyChildren);
    const threadMessage = new FakeElement('div', { class: 'thread-message' }, [threadBody]);
    const saveButton = new FakeElement('button', { class: 'thread-save-btn' });
    const editor = new FakeElement('textarea', { class: 'thread-editor', val: '<p>Updated</p>' });
    const editorContainer = new FakeElement('div', { class: 'thread-editor-container' }, [editor, saveButton]);
    const threadEl = new FakeElement('div', { id: 'thread-101', class: 'thread', 'data-thread_id': '101' }, [
        threadMessage,
        editorContainer,
    ]);
    const root = new FakeElement('div', { id: 'root' }, [threadEl]);

    const handlers = {};
    const flashed = [];
    let ajaxCallback = null;

    const $ = (input) => {
        if (input instanceof FakeElement) return wrap(input);
        if (typeof input === 'string' && input.trim().startsWith('<')) {
            const hasEdited = input.includes('thread-meta-edited');
            const hasOpened = input.includes('thread-meta-opened');
            const cls = ['thread-meta'];
            if (hasEdited) cls.push('thread-meta-edited');
            if (hasOpened) cls.push('thread-meta-opened');
            const children = [];
            if (input.includes('glyphicon-eye-open')) {
                children.push(new FakeElement('i', { class: 'glyphicon glyphicon-eye-open' }));
            }
            return wrap(new FakeElement('div', { class: cls.join(' '), html: input }, children));
        }
        return wrap(root.findAll(input));
    };

    const poly = {
        on() { return poly; },
        connect() { return poly; },
        subscribe() {
            return {
                on(eventName, fn) {
                    handlers[eventName] = fn;
                },
            };
        },
    };

    const context = {
        $,
        poly,
        Polycast: function() { return poly; },
        poly_data_closures: [],
        Vars: { public_url: '' },
        getCsrfToken: () => 'token',
        getGlobalAttr(name) {
            if (name === 'conversation_id') return conversationId;
            if (name === 'auth_user_id') return '1';
            if (name === 'mailbox_id') return null;
            return null;
        },
        flashElement(el) {
            flashed.push(el);
        },
        fsAjax(data, url, cb) {
            ajaxCallback = cb;
        },
        laroute: { route: () => '/conversation/ajax' },
        loaderHide() {},
        showAjaxError() {},
        initTooltip() {},
        isChatMode: () => false,
        isConvListVisible: () => false,
        convIsChat: () => false,
        convGetUserId: () => 1,
        convGetStatus: () => 1,
        playAudioNotification() {},
        Lang: { get: (k) => k },
        console,
        setTimeout,
    };

    // Extract polycastInit and saveThreadEdit + cancelThreadEdit from main.js.
    const polyStart = mainJsSource.indexOf('function polycastInit()');
    const polyEnd = mainJsSource.indexOf('\nfunction ', polyStart + 1);
    const editStart = mainJsSource.indexOf('function cancelThreadEdit(');
    const editEnd = mainJsSource.indexOf('// Show original thread', editStart);

    const slice = mainJsSource.slice(polyStart, polyEnd) + '\n' + mainJsSource.slice(editStart, editEnd);
    vm.runInNewContext(slice, context);
    context.polycastInit();

    return {
        handlers,
        flashed,
        threadBody,
        threadContent,
        saveButton,
        triggerSaveEdit() {
            context.saveThreadEdit(saveButton);
            ajaxCallback({ status: 'success', body: '<p>Updated</p>' });
        },
    };
}

test('RealtimeConvThreadOpened inserts indicator once in the right position and flashes it', () => {
    const harness = createDomHarness({ conversationId: '42', hasEditedMeta: true });
    const handler = harness.handlers['App\\Events\\RealtimeConvThreadOpened'];
    assert.equal(typeof handler, 'function');

    const html = "<div class='thread-meta thread-meta-opened'><i class=\"glyphicon glyphicon-eye-open\"></i> Customer viewed just now</div>";

    // Mismatched conversation ID is ignored.
    handler({ conversation_id: 99, thread_id: 101, thread_opened_html: html });
    assert.equal(harness.threadBody.findAll('.thread-meta-opened').length, 0);

    // Valid event inserts after .thread-meta-edited and before .thread-attachments.
    handler({ conversation_id: 42, thread_id: 101, thread_opened_html: html });
    assert.equal(harness.threadBody.findAll('.thread-meta-opened').length, 1);
    assert.equal(harness.flashed.length, 1);

    const classOrder = harness.threadBody.children.map(c => [...c.classes].join(' '));
    assert.deepEqual(classOrder, [
        'thread-content',
        'thread-meta thread-meta-edited',
        'thread-meta thread-meta-opened',
        'thread-attachments',
    ]);

    // Repeated event does not insert a duplicate.
    handler({ conversation_id: 42, thread_id: 101, thread_opened_html: html });
    assert.equal(harness.threadBody.findAll('.thread-meta-opened').length, 1);
    assert.equal(harness.flashed.length, 1);
});

test('RealtimeConvThreadOpened inserts after .thread-content when not edited', () => {
    const harness = createDomHarness({ conversationId: '42', hasEditedMeta: false });
    const handler = harness.handlers['App\\Events\\RealtimeConvThreadOpened'];

    const html = "<div class='thread-meta thread-meta-opened'><i class=\"glyphicon glyphicon-eye-open\"></i> Customer viewed just now</div>";
    handler({ conversation_id: 42, thread_id: 101, thread_opened_html: html });

    const classOrder = harness.threadBody.children.map(c => [...c.classes].join(' '));
    assert.deepEqual(classOrder, [
        'thread-content',
        'thread-meta thread-meta-opened',
        'thread-attachments',
    ]);
});

test('saveThreadEdit removes only .thread-meta-edited and preserves .thread-meta-opened', () => {
    const harness = createDomHarness({ conversationId: '42', hasEditedMeta: true, hasOpenedMeta: true });
    harness.triggerSaveEdit();

    assert.equal(harness.threadContent.htmlContent, '<p>Updated</p>');
    assert.equal(harness.threadBody.findAll('.thread-meta-edited').length, 0);
    assert.equal(harness.threadBody.findAll('.thread-meta-opened').length, 1);
});
