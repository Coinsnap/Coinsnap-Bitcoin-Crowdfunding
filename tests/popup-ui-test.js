// Donation popup behaviour test: node tests/popup-ui-test.js
// Loads assets/js/shared.js and assets/js/popup.js as the browser does, with a small stand-in for the DOM,
// jQuery and fetch (no packages needed), and drives the popup through its buttons. Checks the ledger rows that
// had no test: 5.5 (estimate next to the sats), 5.7 (the popup closes on an invoice error), 5.8 (the amount text
// comes from the translated strings), 5.15 (an unreadable amount-check answer does not leave the button stuck).
const fs = require('fs');
const path = require('path');
const vm = require('vm');

let failed = 0;
let passed = 0;
const ok = (name, cond, detail) => {
    console.log(`${cond ? 'PASS' : 'FAIL'} ${name}${cond || !detail ? '' : ' -- ' + detail}`);
    if (cond) { passed++; } else { failed++; }
};

/* --------------------------------------------------------------------------------- DOM stand-in */
function makeEnv(options) {
    const elements = {};
    const el = (id) => {
        if (!elements[id]) {
            const attrs = {};
            const handlers = {};
            const classes = new Set();
            elements[id] = {
                id, value: '', textContent: '', disabled: false, required: false, dataset: {}, style: { display: '' },
                classList: { add: (c) => classes.add(c), remove: (c) => classes.delete(c), contains: (c) => classes.has(c) },
                setAttribute: (k, v) => { attrs[k] = String(v); }, getAttribute: (k) => (k in attrs ? attrs[k] : null),
                removeAttribute: (k) => { delete attrs[k]; }, hasAttribute: (k) => k in attrs,
                addEventListener: (type, fn) => { (handlers[type] = handlers[type] || []).push(fn); },
                removeEventListener: () => {}, contains: () => false, handlers, attrs, after: [],
                click: function () { return Promise.all((handlers.click || []).map((fn) => fn())); },
                set src(v) { attrs.src = v; }, get src() { return attrs.src || ''; },
            };
        }
        return elements[id];
    };
    const document = {
        cookie: '',
        getElementById: (id) => el(id),
        querySelector: (sel) => el('qs:' + sel),
        addEventListener: () => {},
    };
    const jQuery = (target) => ({
        next: () => ({ length: 0, html: () => {}, remove: () => {} }),
        after: (html) => { if (target && target.after) { target.after.push(html); } },
    });
    const fetchLog = [];
    const fetch = async (url, init) => {
        fetchLog.push({ url, init });
        return options.fetch(url, init);
    };
    const context = {
        document, jQuery, fetch, console, setTimeout: () => 0, URLSearchParams, Promise, Number, parseInt, parseFloat, JSON, Object, String,
        window: { addEventListener: () => {}, location: { reload: () => {} } },
        navigator: { clipboard: { writeText: () => {} } },
        FileReader: function () {}, event: { preventDefault: () => {} },
        coinsnap_bitcoin_crowdfunding_ajax: { ajax_url: 'https://site.test/wp-admin/admin-ajax.php', nonce: 'n1', post: 7 },
        Coinsnap_Bitcoin_Crowdfunding_sharedData: {
            provider: 'coinsnap', invoiceUrl: 'https://site.test/wp-json/coinsnap-bitcoin-crowdfunding/v1/invoice',
            statusUrl: 'https://site.test/wp-json/crowdfunding/v1/check-payment-status/',
            i18n: { paymentError: 'Zahlung nicht gestartet', amountLabel: 'Betrag: %s Sats' },
        },
    };
    context.globalThis = context;
    vm.createContext(context);
    const src = ['shared.js', 'popup.js'].map((f) => fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', f), 'utf8')).join('\n;\n');
    vm.runInContext(src + '\n;globalThis.__api = { addCrowdfundingPopupListener };', context);
    return { el, context, fetchLog, elements };
}
const json = (status, body) => ({ ok: status >= 200 && status < 300, status, json: async () => body });

const P = 'coinsnap-bitcoin-crowdfunding-';
const S = '-crowdfunding';

(async () => {
    /* 5.15: an unreadable amount-check answer (a PHP notice in front of the JSON) re-enables the button. */
    {
        const env = makeEnv({ fetch: async () => ({ ok: true, status: 200, json: async () => { throw new SyntaxError('Unexpected token <'); } }) });
        env.context.__api.addCrowdfundingPopupListener(P, S, 'Bitcoin Crowdfunding');
        env.el(P + 'swap' + S).value = 'SATS';
        env.el(P + 'amount' + S).value = '2100';
        await env.el(P + 'pay' + S).click();
        ok('[5.15] amount check answers something that is not JSON: the Donate button is enabled again', env.el(P + 'pay' + S).disabled === false);
        ok('[5.15] ... and the visitor sees the translated error next to the amount',
            env.el(P + 'amount' + S).classList.contains('error') && env.el(P + 'amount' + S).after.join('').includes('Zahlung nicht gestartet'), env.el(P + 'amount' + S).after.join(''));
    }

    /* 5.7: the server refuses the invoice: the popup closes so the message next to the amount can be read. */
    {
        const env = makeEnv({ fetch: async (url) => (url.includes('/invoice') ? json(400, { code: 'invoice_refused', message: 'The payment provider did not accept this donation: too small' }) : json(200, {})) });
        env.context.__api.addCrowdfundingPopupListener(P, S, 'Bitcoin Crowdfunding');
        env.el('coinsnap-bitcoin-crowdfunding-form').dataset.crowdfundingId = '7';
        env.el(P + 'swap' + S).value = 'SATS';
        env.el(P + 'amount' + S).value = '5';
        env.el(P + 'qr-container' + S).style.display = 'flex';
        env.el(P + 'blur-overlay' + S).style.display = 'flex';
        await env.el(P + 'public-donors-pay' + S).click();
        ok('[5.7] invoice refused: the popup and the overlay are closed', env.el(P + 'qr-container' + S).style.display === 'none' && env.el(P + 'blur-overlay' + S).style.display === 'none');
        ok('[5.7] ... the donor form is reset and the Donate button works again', env.el(P + 'public-donor-popup' + S).style.display === 'flex' && env.el(P + 'pay' + S).disabled === false);
        ok('[5.7, 5.6] ... and the provider\'s reason is shown next to the amount', env.el(P + 'amount' + S).after.join('').includes('too small'));
    }

    /* 5.5 and 5.8: a SATS campaign shows the EUR estimate next to the sats, and the amount text is translated. */
    const invoice = {
        id: 'inv1', amount: 2100, checkoutLink: 'https://pay.test/i/inv1', lightningInvoice: 'lnbc21u1test', onchainAddress: 'bc1qtestaddress',
        bip21: 'bitcoin:bc1qtestaddress?amount=0.000021', qrCodes: { lightningQR: 'data:image/png;base64,TE4=', bip21QR: 'data:image/png;base64,QklQ' }, paymentLink: '',
    };
    const paid = (env) => env.el(P + 'qr-container' + S).style.display = 'none'; // stop the status poll after one answer
    {
        const env = makeEnv({ fetch: async (url) => (url.includes('/invoice') ? json(200, invoice) : json(200, { status: 'pending' })) });
        env.context.__api.addCrowdfundingPopupListener(P, S, 'Bitcoin Crowdfunding');
        env.el('coinsnap-bitcoin-crowdfunding-form').dataset.crowdfundingId = '7';
        env.el(P + 'swap' + S).value = 'SATS';
        env.el(P + 'amount' + S).value = '2100';
        env.el(P + 'satoshi' + S).setAttribute('data-value', '1.05');
        paid(env);
        await env.el(P + 'public-donors-pay' + S).click();
        ok('[5.5] SATS campaign with a known rate: "≈ 1.05 EUR" next to the sats', env.el(P + 'qr-fiat' + S).textContent === '≈ 1.05 EUR' && env.el(P + 'qr-fiat' + S).style.display === 'block', env.el(P + 'qr-fiat' + S).textContent);
        ok('[5.8] the amount line uses the translated text', env.el(P + 'qr-amount' + S).textContent === 'Betrag: 2100 Sats', env.el(P + 'qr-amount' + S).textContent);
        ok('[5.4] the "Open checkout" link points to the checkout page', env.el(P + 'open-checkout' + S).getAttribute('href') === 'https://pay.test/i/inv1');
        ok('[5.3] Lightning invoice present: the wallet link and the QR are the Lightning ones',
            env.el(P + 'pay-in-wallet' + S).getAttribute('href') === 'lightning:lnbc21u1test' && env.el(P + 'qrCode' + S).src === 'data:image/png;base64,TE4=');
    }
    {
        const env = makeEnv({ fetch: async (url) => (url.includes('/invoice') ? json(200, invoice) : json(200, { status: 'pending' })) });
        env.context.__api.addCrowdfundingPopupListener(P, S, 'Bitcoin Crowdfunding');
        env.el('coinsnap-bitcoin-crowdfunding-form').dataset.crowdfundingId = '7';
        env.el(P + 'swap' + S).value = 'SATS';
        env.el(P + 'amount' + S).value = '2100';
        env.el(P + 'satoshi' + S).setAttribute('data-value', ''); // no exchange rate
        paid(env);
        await env.el(P + 'public-donors-pay' + S).click();
        ok('[5.5] without a rate the estimate is hidden (no "≈ NaN" or "≈ 0")', env.el(P + 'qr-fiat' + S).textContent === '' && env.el(P + 'qr-fiat' + S).style.display === 'none', env.el(P + 'qr-fiat' + S).textContent);
    }

    /* Escape where printed: payment details reach href/src only with the expected scheme (coinsnap-core validates
       them on the server but does not escape them). */
    {
        const evil = Object.assign({}, invoice, { checkoutLink: 'javascript:alert(1)', qrCodes: { lightningQR: 'javascript:alert(2)' } });
        const env = makeEnv({ fetch: async (url) => (url.includes('/invoice') ? json(200, evil) : json(200, { status: 'pending' })) });
        env.context.__api.addCrowdfundingPopupListener(P, S, 'Bitcoin Crowdfunding');
        env.el('coinsnap-bitcoin-crowdfunding-form').dataset.crowdfundingId = '7';
        env.el(P + 'swap' + S).value = 'SATS';
        env.el(P + 'amount' + S).value = '2100';
        paid(env);
        await env.el(P + 'public-donors-pay' + S).click();
        ok('[B2, escape where printed] a javascript: checkout link is not put into the page', !env.el(P + 'open-checkout' + S).hasAttribute('href') && env.el(P + 'open-checkout' + S).style.display === 'none');
        ok('[B2, escape where printed] a javascript: QR address is not used as image source', env.el(P + 'qrCode' + S).src === '');
        ok('[B2, escape where printed] the Lightning wallet link is still set', env.el(P + 'pay-in-wallet' + S).getAttribute('href') === 'lightning:lnbc21u1test');
    }

    console.log(`\n${passed} passed, ${failed} failed`);
    process.exit(failed ? 1 : 0);
})();
