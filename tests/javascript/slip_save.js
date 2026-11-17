const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = readFileSync(path.join(__dirname, '../../js/main.js'), 'utf8');

function editor(options = {}) {
    const elements = new Map();
    const ready = [];
    const requests = [];
    const timers = [];
    const document = {};
    const window = {
        location: {href: 'http://meanma.test/index.php?m=collection&a=edit'},
        MEANMA_MUTATION_ACTIONS: ['saveSlip'],
        opener: options.opener,
        CKEDITOR: options.ckeditor,
    };
    let prefilter;

    function element(key) {
        if (!elements.has(key)) {
            elements.set(key, {
                events: {}, attributes: {}, properties: {}, classes: new Set(),
                on(event, handler) {
                    this.events[event] = handler;
                    return this;
                },
                ajaxError() { return this; },
                tooltip() {
                    if (options.widgetsFail) throw new Error('widget failed');
                    return this;
                },
                attr(name) { return this.attributes[name]; },
                prop(name, value) {
                    if (arguments.length === 1) return this.properties[name];
                    this.properties[name] = value;
                    return this;
                },
                val() { return this.value; },
                text(message) {
                    if (!arguments.length) return this.message;
                    this.message = message;
                    return this;
                },
                html() {
                    return this.message.replace(/[&<>]/g, character => ({'&': '&amp;', '<': '&lt;', '>': '&gt;'}[character]));
                },
                addClass(name) { this.classes.add(name); return this; },
                removeClass(names) {
                    for (const name of names.split(' ')) this.classes.delete(name);
                    return this;
                },
            });
        }
        return elements.get(key);
    }

    function jquery(selector) {
        if (typeof selector === 'function') {
            ready.push(selector);
            return;
        }
        return selector?.events ? selector : element(selector);
    }
    jquery.ajaxPrefilter = callback => { prefilter = callback; };
    jquery.ajax = request => {
        const callbacks = {
            done(callback) { this.success = callback; return this; },
            fail(callback) { this.failure = callback; return this; }
        };
        // Match jQuery's serialization before prefilters run.
        request.data = new URLSearchParams(request.data).toString();
        prefilter(request);
        requests.push({callbacks, request, data: new URLSearchParams(request.data)});
        return callbacks;
    };

    const values = {
        '#slipEditId': options.id ?? '42',
        '#slipEditFilename': options.text === '268' ? '268.xml' : '268-1.xml',
        '#slipEditWid': '_268-1_d42',
        '#textId': options.text ?? '268-1',
        '#reference': 'textarea reference',
        '#slipNotes': 'textarea notes',
        '#wordClass': 'noun',
        '#wordform': 'facal',
        '#posNumber': 'plural',
    };
    for (const [selector, value] of Object.entries(values)) {
        element(selector).value = value;
        element(selector).prop('defaultValue', value);
    }
    if (options.notes !== undefined) element('#slipNotes').value = options.notes;
    const context = element('#citationContext');
    context.attributes['data-sliptype'] = options.type ?? 'corpus';
    context.attributes['data-entryid'] = '7';
    element('meta[name="csrf-token"]').attributes.content = options.csrf ?? 'fixture-csrf';
    vm.runInNewContext(script, {
        jQuery: jquery, $: jquery, document, window, URL, URLSearchParams,
        setTimeout: callback => timers.push(callback),
    });
    for (const initialise of ready) {
        try { initialise(); }
        catch (error) {
            if (!options.widgetsFail || error.message !== 'widget failed') throw error;
        }
    }

    const button = element('#savedClose');
    function click() {
        let prevented = false;
        button.events.click.call(button, {preventDefault() { prevented = true; }});
        assert.equal(prevented, true);
    }
    return {click, button, feedback: element('#slipSaveStatus'), requests, timers};
}

test('save click works without CKEditor or Bootstrap widgets and submits the exact child ID only once', () => {
    const page = editor({widgetsFail: true});
    page.click();
    page.click();
    assert.equal(page.requests.length, 1);
    assert.equal(page.feedback.text(), 'Saving…');
    const {request, data, callbacks} = page.requests[0];
    assert.equal(request.method, 'POST');
    assert.equal(data.get('_csrf'), 'fixture-csrf');
    assert.equal(data.get('auto_id'), '42');
    assert.equal(data.get('text_id'), '268-1');
    assert.equal(data.get('reference'), 'textarea reference');
    assert.equal(data.get('notes'), 'textarea notes');
    assert.equal(data.get('number'), 'plural');
    callbacks.success('success');
    assert.equal(page.feedback.text(), 'Slip saved.');
    assert.equal(page.button.prop('disabled'), false);
});

test('ready editors supply their content, and numeric corpus slips keep their ID', () => {
    const page = editor({text: '268', ckeditor: {instances: {
        reference: {status: 'ready', getData: () => '<em>reference</em>'},
        slipNotes: {status: 'loading', getData() { throw new Error('not ready'); }}
    }}});
    page.click();
    const {data} = page.requests[0];
    assert.equal(data.get('text_id'), '268');
    assert.equal(data.get('reference'), '<em>reference</em>');
    assert.equal(data.get('notes'), 'textarea notes');
});

test('textarea edits are escaped when the rich editor is unavailable', () => {
    const page = editor({notes: '<img src=x onerror=alert(1)> & text'});
    page.click();
    assert.equal(page.requests[0].data.get('notes'), '&lt;img src=x onerror=alert(1)&gt; &amp; text');
});

test('missing slip ID is visible and cannot create a duplicate', () => {
    const page = editor({id: '', type: 'paper'});
    page.click();
    assert.equal(page.requests.length, 0);
    assert.match(page.feedback.text(), /no slip ID/);
});

test('an editor exception leaves the page available and issues no save', () => {
    const page = editor({ckeditor: {instances: {
        slipNotes: {status: 'ready', getData() { throw new Error('editor failed'); }}
    }}});
    page.click();
    assert.equal(page.requests.length, 0);
    assert.equal(page.button.prop('disabled'), false);
    assert.match(page.feedback.text(), /could not read the reference or notes/);
});

test('application validation errors are visible and enable retry', () => {
    const page = editor({text: '268-01'});
    page.click();
    const {data, callbacks} = page.requests[0];
    assert.equal(data.get('text_id'), '268-01');
    callbacks.failure({status: 400, responseJSON: {error: 'Invalid corpus text identifier.'}});
    assert.equal(page.feedback.text(), 'Invalid corpus text identifier.');
    assert.equal(page.button.prop('disabled'), false);
});

test('authentication, CSRF and connection failures show actionable messages', () => {
    for (const [failure, expected] of [
        [{status: 401}, /session has ended/],
        [{status: 403, responseJSON: {error: 'invalid_csrf_token'}}, /could not be verified/],
        [{status: 0}, /connection was interrupted/],
        [{status: 500}, /HTTP 500/],
    ]) {
        const page = editor({csrf: ''});
        page.click();
        assert.equal(page.requests[0].data.get('_csrf'), '');
        page.requests[0].callbacks.failure(failure);
        assert.match(page.feedback.text(), expected);
        assert.equal(page.button.prop('disabled'), false);
    }
});

test('unexpected success response never claims that the slip saved', () => {
    const page = editor();
    page.click();
    page.requests[0].callbacks.success('<html>login page</html>');
    assert.match(page.feedback.text(), /could not confirm the save/);
    assert.equal(page.button.prop('disabled'), false);
});

test('the paper-slip confirmation remains visible when the opener cannot be reloaded', () => {
    const page = editor({
        type: 'paper',
        opener: {get location() { throw new DOMException('Cross-origin opener', 'SecurityError'); }}
    });
    page.click();
    const {data, callbacks} = page.requests[0];
    assert.equal(data.get('slipType'), 'paper');
    assert.equal(data.get('auto_id'), '42');
    callbacks.success('success');
    assert.equal(page.feedback.text(), 'Slip saved.');
    assert.equal(page.timers.length, 0);
    assert.equal(page.button.prop('disabled'), false);
});

test('normal popup keeps confirmation visible and prevents a repeat before closing', () => {
    let reloads = 0;
    const page = editor({opener: {location: {reload() { reloads++; }}}});
    page.click();
    page.requests[0].callbacks.success('success');
    assert.equal(page.feedback.text(), 'Slip saved.');
    assert.equal(reloads, 1);
    assert.equal(page.timers.length, 1);
    page.click();
    assert.equal(page.requests.length, 1);
});
