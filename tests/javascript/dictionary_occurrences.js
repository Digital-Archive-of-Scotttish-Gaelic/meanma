const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const vm = require('node:vm');

function fixture(selectedOrder) {
    const html = execFileSync(process.env.PHP_BINARY || 'php', [
        path.join(__dirname, 'render_dictionary_occurrences.php'), selectedOrder
    ], {encoding: 'utf8'});
    const scriptStart = html.indexOf('    function template(data, params)');
    const scriptEnd = html.indexOf('</script>', scriptStart);
    assert.ok(scriptStart >= 0 && scriptEnd > scriptStart);
    const script = html.slice(scriptStart, scriptEnd);
    assert.ok(!script.includes('.sort('), 'occurrence pages must not be sorted in the browser');
    const elements = new Map();
    const requests = [];
    const metadata = [];
    const document = {};

    function element(selector) {
        if (!elements.has(selector)) {
            elements.set(selector, {
                handlers: {}, attributes: {}, markup: '', visible: true,
                on(event, handler) { this.handlers[event] = handler; return this; },
                attr(name, value) {
                    if (value === undefined) return this.attributes[name];
                    this.attributes[name] = value; return this;
                },
                find(child) { return element(selector + ' ' + child); },
                show() { this.visible = true; return this; },
                hide() { this.visible = false; return this; },
                html(value) { if (value === undefined) return this.markup; this.markup = value; return this; },
                text(value) { this.markup = value; return this; },
                empty() { this.markup = ''; return this; },
                val() { return this.value; },
                pagination(configuration) {
                    this.pager = configuration;
                    configuration.callback([], {pageNumber: 1});
                    return this;
                }
            });
        }
        return elements.get(selector);
    }
    function jquery(value) {
        if (typeof value === 'function') return value();
        if (value === document) return element('document');
        return typeof value === 'string' ? element(value) : value;
    }
    jquery.each = (rows, callback) => rows.forEach((row, index) => callback(index, row));
    jquery.getJSON = (url, success) => {
        requests.push({url: new URL(url, 'http://meanma.test/'), success});
        return {fail() { return this; }};
    };
    jquery.ajax = options => metadata.push(options);
    vm.runInNewContext(script, {$: jquery, document, console});
    const link = element('link');
    link.attributes = {
        'data-formnum': '1', 'data-action': 'show', 'data-word-form': 'craoibhe',
        'data-head-form': 'craobh', 'data-pos': 'n', 'data-count': '524'
    };
    const click = () => element('.loadDictResults').handlers.click.call(link, {preventDefault() {}});
    const page = number => element('#pag-1').pager.callback([], {pageNumber: number});
    const rows = [
        {id: '_185_d9', textid: '185', match: 'craoibhe', lemma: 'craobh', pos: 'n'},
        {id: '_1_d2', textid: '1', match: 'craoibhe', lemma: 'craobh', pos: 'n'}
    ];
    function complete(request) {
        request.success({count: 2, total: 524, rows});
        const callback = metadata.at(-1);
        assert.ok(callback, 'a page-only metadata lookup is made');
        assert.deepEqual(JSON.parse(callback.data), {tids: ['185', '1'], wids: ['_185_d9', '_1_d2']});
        callback.success({textMeta: [{tid: '1'}, {tid: '185'}], slipMeta: []});
    }
    return {element, requests, metadata, click, page, complete};
}

let checks = 0;
for (const selected of ['', 'chronological', 'native', 'invalid']) {
    const mode = selected === 'native' ? 'native' : 'chronological';
    const test = fixture(selected);
    assert.equal(test.requests.length, 0, 'unexpanded groups do not fetch occurrences');
    checks++;
    test.click();
    const first = test.requests.at(-1);
    assert.equal(first.url.searchParams.get('order'), mode);
    assert.equal(first.url.searchParams.get('start'), '1');
    assert.equal(first.url.searchParams.get('limit'), '10');
    assert.equal(first.url.searchParams.get('head-form'), 'craobh');
    assert.equal(first.url.searchParams.get('pos'), 'n');
    assert.equal(first.url.searchParams.get('q'), 'craoibhe');
    assert.equal(first.url.searchParams.get('text'), '_1,_2');
    checks++;
    test.complete(first);
    const markup = test.element('#form-1').markup;
    assert.ok(markup.indexOf('_185_d9') < markup.indexOf('_1_d2'), 'metadata enrichment preserves server row order');
    assert.ok(test.element('#dict-summary-1').markup.includes('524'));
    checks++;
    test.page(2);
    const second = test.requests.at(-1);
    assert.equal(second.url.searchParams.get('order'), mode);
    assert.equal(second.url.searchParams.get('start'), '11');
    checks++;
    const beforeHide = test.requests.length;
    test.click();
    test.click();
    assert.equal(test.requests.length, beforeHide, 'hide/show retains the loaded group and current page');
    checks++;
    test.element('document').handlers['dictionary-order-changed']();
    const reset = test.requests.at(-1);
    assert.equal(reset.url.searchParams.get('start'), '1');
    assert.equal(reset.url.searchParams.get('order'), mode, 'lexical group sorting does not override occurrence mode');
    checks++;
    const beforeStale = test.metadata.length;
    second.success({count: 1, rows: [{id: 'stale'}]});
    assert.equal(test.metadata.length, beforeStale, 'an old page response cannot overwrite the reset page');
    checks++;
    const selector = test.element('size-selector');
    selector.attributes = {'data-formnum': '1'};
    selector.value = '25';
    test.element('.dict-page-size').handlers.change.call(selector);
    assert.equal(test.requests.at(-1).url.searchParams.get('start'), '1');
    assert.equal(test.requests.at(-1).url.searchParams.get('limit'), '25');
    assert.equal(test.requests.at(-1).url.searchParams.get('order'), mode);
    checks++;
    const previousMarkup = test.element('#form-1').markup;
    reset.success({count: 2, rows: [{id: 'stale'}]});
    assert.equal(test.element('#form-1').markup, previousMarkup);
    checks++;
    test.requests.at(-1).success({count: 1, rows: [{id: '_3_d1', textid: '3', match: 'craoibhe'}]});
    const staleMetadata = test.metadata.at(-1);
    test.page(2);
    staleMetadata.success({textMeta: [{tid: '3'}], slipMeta: []});
    assert.equal(test.element('#form-1').markup, previousMarkup, 'old metadata cannot replace a newer page');
    checks++;
}
console.log(`Dictionary occurrence JavaScript checks passed: ${checks}`);
