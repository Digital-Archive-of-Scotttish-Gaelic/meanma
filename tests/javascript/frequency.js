const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const view = fs.readFileSync(path.join(__dirname, '../../views/frequency.php'), 'utf8');
const script = view.slice(view.lastIndexOf('<script>') + '<script>'.length, view.lastIndexOf('</script>'));
const xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

function browser() {
    const elements = new Map();
    const requests = [];
    const exports = [];
    const downloads = [];
    const defaults = {
        '#frequencyType': 'lemma', '#frequencyPos': '', '#frequencyMin': '1',
        '#frequencyMax': '', '#frequencyOrder': 'desc', '#frequencyLimit': '50',
    };

    function $region(selector) {
        if (!elements.has(selector)) {
            elements.set(selector, {value: defaults[selector], events: {}, properties: {}, text: '', visible: true});
        }
        return elements.get(selector);
    }

    function $(selector) {
        if (typeof selector === 'function') {
            selector();
            return;
        }
        const regions = (typeof selector === 'string' && !selector.startsWith('<')
            ? selector.split(/,\s*/)
            : [selector]).map($region);
        const api = {
            val(value) {
                if (value === undefined) return regions[0].value;
                regions.forEach(region => { region.value = value; });
                return api;
            },
            on(events, selectorOrHandler) {
                for (const event of events.split(' ')) {
                    regions.forEach(region => { region.events[event] = selectorOrHandler; });
                }
                return api;
            },
            prop(name, value) {
                regions.forEach(region => { region.properties[name] = value; });
                return api;
            },
            text(value) {
                regions.forEach(region => { region.text = value; });
                return api;
            },
            hide() {
                regions.forEach(region => { region.visible = false; });
                return api;
            },
            show() {
                regions.forEach(region => { region.visible = true; });
                return api;
            },
            empty() { return api.text(''); },
            append() { return api; },
            toggleClass() { return api; },
        };
        return api;
    }

    $.ajax = options => {
        const request = {
            params: Object.fromEntries(new URL(options.url, 'http://meanma.test/').searchParams),
            aborted: false,
            abort() {
                this.aborted = true;
                options.error({}, 'abort');
                options.complete();
            },
            respond(body) {
                options.success(body);
                options.complete();
            },
            fail(body) {
                options.error({responseJSON: body}, 'error');
                options.complete();
            },
        };
        requests.push(request);
        return request;
    };

    class TestURL extends URL {}
    TestURL.createObjectURL = () => 'blob:local-workbook';
    TestURL.revokeObjectURL = () => {};
    const document = {
        createElement() {
            return {
                click() { downloads.push({href: this.href, filename: this.download}); },
                remove() {},
            };
        },
        body: {append() {}},
    };
    const context = vm.createContext({
        $, document, URL: TestURL, URLSearchParams, TypeError, setTimeout: run => run(),
        fetch(url) {
            const params = Object.fromEntries(new URL(url, 'http://meanma.test/').searchParams);
            return new Promise(resolve => exports.push({params, resolve}));
        },
    });
    vm.runInContext(script, context, {filename: 'views/frequency.php'});
    return {
        requests, exports, downloads,
        set(selector, value) { $region(selector).value = value; },
        text(selector) { return $region(selector).text; },
        disabled() { return $region('#frequencyExport').properties.disabled; },
        trigger(selector, event) { return $region(selector).events[event]({preventDefault() {}}); },
    };
}

function response(type = 'lemma', start = 1) {
    return {type, total: 738, start, rows: [{term: 'facal', frequency: 8}]};
}

function applyLemmaFilters(app) {
    app.set('#frequencyPos', 'n');
    app.set('#frequencyMin', '8');
    app.set('#frequencyMax', '8');
    app.set('#frequencyOrder', 'asc');
    app.trigger('#frequencyFilters', 'submit');
}

test('pagination continues to use applied filters while edits are pending', () => {
    const app = browser();
    applyLemmaFilters(app);
    assert.equal(app.requests[0].aborted, true);
    app.requests[1].respond(response());
    assert.deepEqual(app.requests[1].params, {
        action: 'getFrequencies', type: 'lemma', pos: 'n', min: '8', max: '8', order: 'asc', start: '1', limit: '50',
    });
    assert.equal(app.disabled(), false);
    app.set('#frequencyMax', '9');
    app.trigger('#frequencyMax', 'input');
    assert.equal(app.disabled(), true);
    app.trigger('#frequencyNext', 'click');
    assert.equal(app.requests[2].params.start, '51');
    assert.equal(app.requests[2].params.max, '8');
    app.requests[2].respond(response('lemma', 51));
    assert.match(app.text('#frequencyPageNumber'), /Page 2/);
});

test('stale list responses cannot replace the latest type and filters', () => {
    const app = browser();
    applyLemmaFilters(app);
    app.set('#frequencyType', 'word-form');
    app.trigger('#frequencyType', 'change');
    app.requests[2].respond(response('word-form'));
    app.requests[1].respond(response());
    assert.equal(app.text('#frequencyTypeHeading'), 'Word form');
    assert.equal(app.disabled(), false);
});

test('invalid range and failed AJAX response show actionable errors', () => {
    const app = browser();
    app.requests[0].respond(response());
    app.set('#frequencyMax', '7');
    app.set('#frequencyMin', '8');
    app.trigger('#frequencyFilters', 'submit');
    assert.equal(app.requests.length, 1);
    assert.match(app.text('#frequencyError'), /Maximum frequency/);
    assert.equal(app.disabled(), true);
    applyLemmaFilters(app);
    app.requests[1].fail({error: 'The frequency request timed out.'});
    assert.equal(app.text('#frequencyError'), 'The frequency request timed out.');
    assert.equal(app.disabled(), true);
});

test('Excel sends the applied filters once and downloads the response filename', async () => {
    const app = browser();
    applyLemmaFilters(app);
    app.requests[1].respond(response());
    const first = app.trigger('#frequencyExport', 'click');
    await app.trigger('#frequencyExport', 'click');
    assert.equal(app.exports.length, 1);
    assert.equal(app.disabled(), true);
    assert.match(app.text('#frequencyExportStatus'), /Preparing/);
    assert.deepEqual(app.exports[0].params, {
        m: 'frequency', a: 'export', type: 'lemma', pos: 'n', min: '8', max: '8', order: 'asc',
    });
    app.exports[0].resolve({
        ok: true, redirected: false, status: 200,
        headers: new Headers({
            'Content-Type': xlsx,
            'Content-Disposition': 'attachment; filename="meanma-lemma-frequency-2026-11-17.xlsx"',
        }),
        blob: async () => new Blob(['workbook']),
    });
    await first;
    assert.deepEqual(app.downloads, [{
        href: 'blob:local-workbook', filename: 'meanma-lemma-frequency-2026-11-17.xlsx',
    }]);
    assert.equal(app.text('#frequencyExportStatus'), 'Excel download started.');
    assert.equal(app.disabled(), false);
});

test('failed export keeps the current result visible and allows retry', async () => {
    const app = browser();
    app.requests[0].respond(response());
    const download = app.trigger('#frequencyExport', 'click');
    app.exports[0].resolve({
        ok: false, status: 504, redirected: false,
        headers: new Headers({'Content-Type': 'text/plain; charset=utf-8'}),
        text: async () => 'The Excel export timed out. Narrow the filters and try again.',
    });
    await download;
    assert.equal(app.downloads.length, 0);
    assert.match(app.text('#frequencyExportStatus'), /Narrow the filters/);
    assert.match(app.text('#frequencyResultSummary'), /738 lemmas/);
    assert.equal(app.disabled(), false);
});

test('a sign-in redirect is shown as session expiry without downloading HTML', async () => {
    const app = browser();
    app.requests[0].respond(response());
    const download = app.trigger('#frequencyExport', 'click');
    app.exports[0].resolve({ok: true, status: 200, redirected: true});
    await download;
    assert.match(app.text('#frequencyExportStatus'), /session has expired/);
    assert.equal(app.downloads.length, 0);
});
