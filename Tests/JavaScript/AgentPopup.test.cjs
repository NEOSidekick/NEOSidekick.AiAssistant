const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const source = readFileSync(path.join(__dirname, '../../Resources/Public/Agent.js'), 'utf8');

function openConsent({opener = {}, consent = true, width = 1440, height = 1200} = {}) {
    const calls = [];
    const window = {
        opener,
        innerWidth: 520, outerWidth: 536,
        innerHeight: 760, outerHeight: 848,
        screen: {availWidth: width, availHeight: height},
        addEventListener: (event, callback) => { assert.equal(event, 'load'); callback(); },
        resizeTo: (...size) => calls.push(size),
    };
    vm.runInNewContext(source, {window, document: {querySelector: () => consent ? {} : null}});
    return calls;
}

test('requests a 500 by 950 viewport including browser chrome', () => {
    assert.deepEqual(openConsent(), [[516, 1038]]);
});

test('keeps the popup inside a smaller available screen', () => {
    assert.deepEqual(openConsent({width: 480, height: 800}), [[480, 800]]);
});

test('does not resize a regular tab or a completion page', () => {
    assert.deepEqual(openConsent({opener: null}), []);
    assert.deepEqual(openConsent({consent: false}), []);
});

test('leaves sizing to the browser if screen geometry is unavailable', () => {
    assert.deepEqual(openConsent({width: 0, height: 0}), []);
});
