// Amount estimate test: node tests/estimate-ui-test.js
// Loads assets/js/shared.js and assets/js/crowdfunding.js with a small stand-in for the DOM and jQuery (no packages
// needed). Ledger row 5.12: when the exchange rate is unknown (the rate service is down) the form shows no estimate,
// never "≈ 0 SATS", "Infinity" or "NaN"; with a rate it shows the converted amount.
const fs = require('fs');
const path = require('path');
const vm = require('vm');

let failed = 0;
let passed = 0;
const ok = (name, cond, detail) => {
    console.log(`${cond ? 'PASS' : 'FAIL'} ${name}${cond || !detail ? '' : ' -- ' + detail}`);
    if (cond) { passed++; } else { failed++; }
};

const SWAP = 'coinsnap-bitcoin-crowdfunding-swap-crowdfunding';

function run(currency, eurRate) {
    const elements = {};
    const el = (id) => {
        if (!elements[id]) {
            const attrs = {};
            const handlers = {};
            elements[id] = {
                id, value: '', textContent: '', dataset: {}, style: {}, attrs, handlers,
                addEventListener: (t, fn) => { (handlers[t] = handlers[t] || []).push(fn); },
                blur: () => {}, setSelectionRange: () => {},
            };
        }
        return elements[id];
    };
    // The currency select: options with data-rate = sats per unit (as the shortcode prints them), '' when unknown.
    const options = { EUR: { attrs: { 'data-rate': eurRate } }, SATS: { attrs: { 'data-rate': '1' } } };
    el(SWAP).value = currency;
    el(SWAP).dataset.defaultCurrency = currency;
    for (let i = 1; i <= 3; i++) {
        el(`coinsnap-bitcoin-crowdfunding-pay-crowdfunding-snap${i}-primary`).dataset.defaultValue = String(i * 1000);
    }
    el('coinsnap-bitcoin-crowdfunding-amount-crowdfunding');

    const wrap = (node) => ({
        length: node ? 1 : 0,
        append: () => {}, detach: () => wrap({}),
        val: function (v) { if (v === undefined) { return node.value; } node.value = v; return this; },
        attr: function (k, v) { if (v === undefined) { return node.attrs ? node.attrs[k] : undefined; } node.attrs[k] = String(v); return this; },
        on: function (evt, fn) { (node.handlers[evt] = node.handlers[evt] || []).push(fn); return this; },
        trigger: function (evt) { (node.handlers[evt] || []).forEach((fn) => fn()); return this; },
    });
    const $ = (sel) => {
        if (typeof sel === 'function') { return sel($); }
        if (sel && sel.nodeType === 9) { return { ready: (fn) => fn($) }; }
        let m;
        if ((m = /^#([\w-]+) option\[value="(\w+)"\]$/.exec(sel))) { return wrap(options[m[2]]); }
        if ((m = /^#([\w-]+) option:selected$/.exec(sel))) { return wrap(options[el(m[1]).value]); }
        if ((m = /^#([\w-]+)$/.exec(sel))) { return m[1] === 'blur-overlay-outer' ? wrap(null) : wrap(el(m[1])); }
        return wrap({ attrs: {}, handlers: {} });
    };
    const document = { nodeType: 9, getElementById: el, getElementsByClassName: () => [{}], cookie: '' };
    const context = { document, jQuery: $, console, Number, parseFloat, parseInt, addCrowdfundingPopupListener: () => {} };
    context.globalThis = context;
    vm.createContext(context);
    const src = ['shared.js', 'crowdfunding.js'].map((f) => fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', f), 'utf8')).join('\n;\n');
    vm.runInContext(src, context);
    return { el, $ };
}

const bad = (t) => /Infinity|NaN|≈ 0(\s|$)/.test(t);

// SATS campaign, rate service down: the EUR estimate under each preset is empty.
{
    const { el } = run('SATS', '');
    const s1 = el('coinsnap-bitcoin-crowdfunding-pay-crowdfunding-snap1-secondary').textContent;
    ok('[5.12] SATS campaign, no rate: no estimate under the preset amounts', s1 === '', s1);
    ok('[5.12] ... the preset amount itself is still shown', el('coinsnap-bitcoin-crowdfunding-pay-crowdfunding-snap1-primary').textContent === '1000 SATS');
}
// SATS campaign, rate known (1 EUR = 1000 sats): 1000 sats ≈ 1 EUR.
{
    const { el } = run('SATS', '1000');
    const s1 = el('coinsnap-bitcoin-crowdfunding-pay-crowdfunding-snap1-secondary').textContent;
    ok('[5.12] SATS campaign with a rate: "≈ 1 EUR" under 1000 sats (separators applied)', s1 === '≈ 1 EUR', s1);
}
// EUR campaign, rate service down: typing an amount gives no "≈ 0 SATS" or "Infinity".
{
    const { el, $ } = run('EUR', '');
    el('coinsnap-bitcoin-crowdfunding-amount-crowdfunding').value = '5';
    $('#coinsnap-bitcoin-crowdfunding-amount-crowdfunding').trigger('input');
    const s = el('coinsnap-bitcoin-crowdfunding-satoshi-crowdfunding').textContent;
    const presets = [1, 2, 3].map((i) => el(`coinsnap-bitcoin-crowdfunding-pay-crowdfunding-snap${i}-secondary`).textContent);
    ok('[5.12] EUR campaign, no rate: typing 5 EUR shows no estimate', s === '' && !bad(s), s);
    ok('[5.12] ... and no preset shows "≈ 0", Infinity or NaN', presets.every((t) => !bad(t)), presets.join(' | '));
}

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
