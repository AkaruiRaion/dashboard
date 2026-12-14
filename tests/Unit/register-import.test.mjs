import { test } from 'node:test';
import assert from 'node:assert/strict';

test('upload progress uses bytes, submission stays locked until the page is restored', async (t) => {
    const form = new EventTarget();
    const file = new EventTarget();
    const controls = [file, { disabled: true }];
    controls.namedItem = () => file;
    form.elements = controls;
    const elements = {};
    form.querySelector = selector => elements[selector] ??= {
        querySelector: form.querySelector, replaceChildren() {},
    };
    file.removeAttribute = () => {};
    const requests = [];
    const redirects = [];
    globalThis.document = {
        querySelectorAll: selector => selector === '[data-register-import]' ? [form] : [],
    };
    globalThis.window = Object.assign(new EventTarget(), {
        location: { assign: url => redirects.push(url) },
    });
    globalThis.XMLHttpRequest = class extends EventTarget {
        upload = new EventTarget();
        open() {}
        setRequestHeader() {}
        send() { requests.push(this); }
    };
    const original = globalThis.FormData;
    globalThis.FormData = class {};
    t.after(() => {
        globalThis.FormData = original;
        delete globalThis.window;
        delete globalThis.document;
        delete globalThis.XMLHttpRequest;
    });
    await import('../../resources/js/register-import.js');

    const submit = () => form.dispatchEvent(new Event('submit', { cancelable: true }));
    submit();
    submit();
    assert.equal(requests.length, 1);
    const [request] = requests;
    assert.equal(file.disabled, true);
    request.upload.dispatchEvent(Object.assign(new Event('progress'), {
        lengthComputable: true, loaded: 3, total: 8,
    }));
    assert.equal(elements.progress.value, 37);
    assert.equal(elements['[data-upload-percent]'].textContent, '37%');
    request.upload.dispatchEvent(new Event('load'));
    assert.equal(elements.progress.hidden, true);
    assert.equal(elements['[data-upload-percent]'].textContent, '');
    assert.equal(elements['[data-upload-spinner]'].hidden, false);
    request.status = 200;
    request.response = { redirect: '/journal?run=9' };
    request.dispatchEvent(new Event('load'));
    submit();
    assert.deepEqual(redirects, ['/journal?run=9']);
    assert.equal(requests.length, 1);
    window.dispatchEvent(new Event('pageshow'));
    assert.equal(file.disabled, false);
    assert.equal(controls[1].disabled, true);
});
