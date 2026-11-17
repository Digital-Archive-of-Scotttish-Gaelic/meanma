const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const view = fs.readFileSync(path.join(__dirname, '../../views/slip.php'), 'utf8');

function editor() {
  const handlers = new Map();
  const elements = new Map();
  const calls = [];

  function $(key) {
    if (key && typeof key.attr === 'function') return key;
    if (!elements.has(key)) {
      elements.set(key, {
        attrs: {},
        values: {},
        on(_event, selector, handler) {
          if (handler) handlers.set(selector, handler);
          else handlers.set(key, selector);
        },
        attr(name, value) {
          if (value === undefined) return this.attrs[name];
          this.attrs[name] = value;
          return this;
        },
        data(name, value) {
          if (value === undefined) return this.values[name];
          this.values[name] = value;
          return this;
        },
        removeData(name) { delete this.values[name]; },
        val(value) {
          if (value === undefined) return this.value;
          this.value = value;
        },
        prop(_name, value) { this.disabled = value; },
        html(value) { this.rendered = value; },
        text(value) { this.label = value; },
        modal(value) { this.modalAction = value; },
        get length() { return this.exists ? 1 : 0; },
        append(value) { this.rendered = value; },
      });
    }
    return elements.get(key);
  }

  $.ajax = function (request) {
    const pending = {request};
    calls.push(pending);
    return {
      done(callback) { pending.accept = callback; return this; },
      fail(callback) { pending.reject = callback; return this; },
      always(callback) { pending.finish = callback; return this; },
    };
  };

  const document = {};
  for (const [from, to] of [
    ["$('#saveCitation').on('click'", '//add translation'],
    ["$(document).on('click', '.addTranslationLink'", "$(document).on('click', '.editTrans'"],
    ["$('#saveTranslation').on('click'", '//load translation'],
  ]) {
    const body = view.slice(view.indexOf(from), view.indexOf(to, view.indexOf(from)))
      .replace('{\$this->_slip->getId()}', '40');
    vm.runInNewContext(body, {$, document, crypto: globalThis.crypto, canDeleteCitationRecords: false, citationRequestFailed() {},
      CKEDITOR: {instances: {
        preContextString: {getData: () => '<script>untrusted</script>'},
        postContextString: {getData: () => '<strong>formatted</strong>'},
        citationTranslation: {getData: () => '<img src=x onerror=bad()>', setData() {}},
      }}});
  }
  return {$, handlers, calls};
}

test('saving a citation draft explicitly creates it and renders the server context', () => {
  const {$, handlers, calls} = editor();
  $('#citationContext').attrs = {'data-sliptype': 'paper', 'data-citationid': '-1'};
  $('#citationType').value = 'draft';
  const button = {};
  handlers.get('#saveCitation').call(button);

  assert.equal(calls[0].request.data.action, 'createCitation');
  assert.equal(calls[0].request.data.slipId, 40);
  assert.equal('id' in calls[0].request.data, false);
  assert.equal($(button).disabled, true);
  assert.equal($('#citationList').rendered, undefined);
  calls[0].accept({id: 47, type: 'draft', context: {html: '<strong>formatted</strong>'}});
  calls[0].finish();
  assert.match($('#citationList').rendered, /<strong>formatted<\/strong>/);
  assert.doesNotMatch($('#citationList').rendered, /<script>|deleteCitation/);
  assert.equal($(button).disabled, false);
});

test('citation update submits the stored citation and slip and keeps a failed editor open', () => {
  const {$, handlers, calls} = editor();
  $('#citationContext').attrs = {'data-sliptype': 'paper', 'data-citationid': '40'};
  $('#citationType').value = 'sense';
  const button = {};
  handlers.get('#saveCitation').call(button);
  assert.equal(calls[0].request.data.action, 'saveCitation');
  assert.equal(calls[0].request.data.id, '40');
  calls[0].reject({status: 403});
  calls[0].finish();
  assert.equal($('#citationEditModal').modalAction, undefined);
  assert.equal($(button).disabled, false);
});

test('translation update waits for the sanitized server response before rendering', () => {
  const {$, handlers, calls} = editor();
  $('#saveTranslation').attrs = {'data-citationid': '40', 'data-translationid': '41'};
  $('#translationType').value = 'working';
  handlers.get('#saveTranslation').call($('#saveTranslation'));
  assert.equal(calls[0].request.data.action, 'saveTranslation');
  assert.equal($('#trans_41').rendered, undefined);
  calls[0].accept({content: '<em>safe</em>', type: 'working'});
  assert.equal($('#trans_41').rendered, '<em>safe</em>');
  assert.equal($('#transType_41').label, '(working)');
  assert.equal($('#translationEditModal').modalAction, 'hide');
});

test('add translation uses one pending request and retries with the same token', () => {
  const {$, handlers, calls} = editor();
  const link = $('.addTranslationLink');
  link.attrs['data-citationid'] = '40';
  const add = () => handlers.get('.addTranslationLink').call(link, {preventDefault() {}});
  add();
  add();
  assert.equal(calls.length, 1);
  assert.equal(calls[0].request.method, 'POST');
  assert.equal(calls[0].request.url, 'ajax.php?action=createTranslation&citationId=40');
  assert.match(calls[0].request.data.creationToken, /^[a-f0-9]{32}$/);
  calls[0].reject({status: 500});
  calls[0].finish();
  add();
  assert.equal(calls[1].request.data.creationToken, calls[0].request.data.creationToken);
  calls[1].accept({id: 49, type: 'working', content: ''});
  calls[1].finish();
  assert.match($('#transList_40').rendered, /trans_49/);
  assert.equal($('#translationEditModal').modalAction, 'show');
});
