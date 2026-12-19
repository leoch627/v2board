/*
 * Node harness for public/assets/ext/{user,admin}/40-auth.js fetch hooks (no browser needed).
 * Run: node tests/js/auth-hooks.js   (exit code 0 = pass). Used by tests/Feature/Auth/AuthJsTest.php.
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');
const root = path.resolve(__dirname, '../..');

function Node() {}
Object.defineProperties(Node.prototype, {
    textContent: { set(v) { this._text = v; this.children = []; }, get() { return this._text; } },
    innerHTML: { set(v) { this.children = []; } },
    className: { set(v) { this.attrs.class = v; }, get() { return this.attrs.class || ''; } }
});

function fakeDom() {
    function el(tag) {
        return Object.assign(Object.create(Node.prototype), {
            tagName: String(tag).toUpperCase(), children: [], style: {}, attrs: {}, listeners: {}, _text: '',
            appendChild(c) { this.children.push(c); c.parentNode = this; return c; },
            removeChild(c) { this.children = this.children.filter(x => x !== c); c.parentNode = null; },
            setAttribute(k, v) { this.attrs[k] = v; }, getAttribute(k) { return this.attrs[k]; },
            addEventListener(t, fn) { (this.listeners[t] = this.listeners[t] || []).push(fn); },
            querySelector(sel) { return find(this, sel); }, querySelectorAll() { return []; },
            focus() {}, remove() {}, click() {},
        }, {});
    }
    function find(node, sel) {
        for (const c of node.children || []) {
            if (!c || typeof c !== 'object') continue;
            if (sel.startsWith('.') && (c.attrs && (c.attrs.class || '').split(' ').includes(sel.slice(1)))) return c;
            const r = find(c, sel);
            if (r) return r;
        }
        return null;
    }
    const body = el('body');
    const head = el('head');
    const document = {
        readyState: 'complete', body, head,
        createElement: el, createTextNode: t => ({ text: t }),
        getElementById: () => null, querySelector: sel => find(body, sel), addEventListener() {}
    };
    return { document, body, head };
}

function load(mode, publicConfig, fetchImpl) {
    const dom = fakeDom();
    const calls = [];
    const window = {
        V2ExtConfig: { mode, apiBase: mode === 'admin' ? '/api/v1/secret' : '/api/v1', publicConfig },
        localStorage: { getItem: () => '' },
        location: { hash: '', reload() {} },
        fetch: (url, init) => { calls.push({ url, init }); return Promise.resolve(fetchImpl(url, init || {})); },
        confirm: () => true
    };
    const ctx = {
        window, document: dom.document, Response, Headers, URLSearchParams, FormData, Promise, JSON, Object, Array, String,
        Node, setTimeout: (fn) => { fn(); return 0; }, clearTimeout() {}, setInterval() { return 0; },
        console, navigator: {}, Blob, URL
    };
    ctx.window.window = ctx.window;
    vm.createContext(ctx);
    // the modules use globals through `window.` and bare names; expose window props as globals
    for (const f of ['public/assets/ext/ext-core.js', 'public/assets/ext/' + mode + '/40-auth.js']) {
        vm.runInContext('with (window) {' + fs.readFileSync(path.join(root, f), 'utf8') + '\n}', ctx, { filename: f });
    }
    return { window, calls, dom };
}

function json(status, body) {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

const noCaptcha = { captcha: { provider: 'turnstile', site_key: null, scenes: {}, bundle: false } };

async function testLoginChallenge(mode) {
    const authData = { token: 't', is_admin: mode === 'admin' ? 1 : 0, auth_data: 'jwt' };
    let verifyBody = null;
    const env = load(mode, noCaptcha, (url, init) => {
        if (/passport\/auth\/login/.test(url)) return json(400, { message: '需要两步验证', data: { two_factor_required: true, challenge: 'c'.repeat(48) } });
        if (/2fa\/verify/.test(url)) {
            verifyBody = new URLSearchParams(init.body);
            return verifyBody.get('code') === '123456' ? json(200, { data: authData }) : json(400, { message: '验证码错误', reason: 'invalid_code' });
        }
        return json(404, {});
    });
    const answers = ['000000', '123456'];
    env.window.V2Ext.prompt = () => Promise.resolve({ code: answers.shift() });
    const res = await env.window.fetch('/api/v1/passport/auth/login', { method: 'POST', body: 'email=a%40b.c&password=x' });
    assert.strictEqual(res.status, 200, mode + ': replaced response');
    assert.deepStrictEqual(await res.json(), { data: authData });
    assert.strictEqual(verifyBody.get('challenge'), 'c'.repeat(48));
    assert.strictEqual(answers.length, 0, mode + ': retried after a wrong code');

    // cancelled prompt: bundle gets the original error
    env.window.V2Ext.prompt = () => Promise.resolve(null);
    const res2 = await env.window.fetch('/api/v1/passport/auth/login', { method: 'POST', body: '' });
    assert.strictEqual(res2.status, 400);
    assert.strictEqual((await res2.json()).message, '需要两步验证');
}

async function testToken2LoginChallenge() {
    const env = load('user', noCaptcha, (url) => {
        if (/token2Login/.test(url)) return json(400, { message: 'x', data: { two_factor_required: true, challenge: 'd'.repeat(48) } });
        if (/2fa\/verify/.test(url)) return json(200, { data: { auth_data: 'jwt2' } });
        return json(404, {});
    });
    env.window.V2Ext.prompt = () => Promise.resolve({ code: 'abcde-fghij' });
    const res = await env.window.fetch('/api/v1/passport/auth/token2Login?verify=abc', {});
    assert.strictEqual((await res.json()).data.auth_data, 'jwt2');
}

async function testOtherResponsesUntouched() {
    const env = load('user', noCaptcha, () => json(400, { message: 'plain error' }));
    let prompted = false;
    env.window.V2Ext.prompt = () => { prompted = true; return Promise.resolve(null); };
    const res = await env.window.fetch('/api/v1/passport/auth/login', { method: 'POST', body: '' });
    assert.strictEqual(res.status, 400);
    assert.strictEqual(prompted, false);
}

async function testCaptchaInjected() {
    const cfg = { captcha: { provider: 'turnstile', site_key: 'site', scenes: { login: true, register: true, forget: false, email_verify: true }, bundle: false } };
    const env = load('user', cfg, () => json(200, { data: true }));
    let rendered = 0;
    env.window.turnstile = { render(holder, opts) { rendered++; assert.strictEqual(opts.sitekey, 'site'); opts.callback('TOKEN-' + rendered); } };
    await env.window.fetch('/api/v1/passport/auth/login', { method: 'POST', body: 'email=a&password=b', headers: { 'Content-Type': 'application/x-www-form-urlencoded' } });
    assert.strictEqual(new URLSearchParams(env.calls[0].init.body).get('captcha_data'), 'TOKEN-1');
    assert.strictEqual(new URLSearchParams(env.calls[0].init.body).get('email'), 'a');
    // JSON bodies keep their shape
    await env.window.fetch('http://x/api/v1/passport/comm/sendEmailVerify', { method: 'POST', body: JSON.stringify({ email: 'e' }) });
    assert.strictEqual(JSON.parse(env.calls[1].init.body).captcha_data, 'TOKEN-2');
    // scene off / GET / already has a token: untouched
    await env.window.fetch('/api/v1/passport/auth/forget', { method: 'POST', body: 'email=a' });
    assert.strictEqual(env.calls[2].init.body, 'email=a');
    await env.window.fetch('/api/v1/passport/auth/register', { method: 'POST', body: 'recaptcha_data=r' });
    assert.strictEqual(env.calls[3].init.body, 'recaptcha_data=r');
    await env.window.fetch('/api/v1/user/info', {});
    assert.strictEqual(rendered, 2);
}

async function testBundleRecaptchaLeftAlone() {
    const cfg = { captcha: { provider: 'recaptcha', site_key: 'site', scenes: { login: true, register: true, email_verify: true }, bundle: true } };
    const env = load('user', cfg, () => json(200, { data: true }));
    let rendered = 0;
    env.window.grecaptcha = { render(holder, opts) { rendered++; opts.callback('G'); } };
    await env.window.fetch('/api/v1/passport/auth/register', { method: 'POST', body: 'email=a' });
    assert.strictEqual(rendered, 0, 'bundle draws reCAPTCHA on register');
    await env.window.fetch('/api/v1/passport/auth/login', { method: 'POST', body: 'email=a' });
    assert.strictEqual(rendered, 1);
    assert.strictEqual(new URLSearchParams(env.calls[1].init.body).get('captcha_data'), 'G');
}

async function testAdminCaptchaOnlyOnLogin() {
    const cfg = { captcha: { provider: 'hcaptcha', site_key: 'site', scenes: { login: true, register: true }, bundle: false } };
    const env = load('admin', cfg, () => json(200, { data: true }));
    let rendered = 0;
    env.window.hcaptcha = { render(holder, opts) { rendered++; opts.callback('H'); } };
    await env.window.fetch('/api/v1/passport/auth/register', { method: 'POST', body: 'a=1' });
    await env.window.fetch('/api/v1/passport/auth/login', { method: 'POST', body: 'a=1' });
    assert.strictEqual(rendered, 1);
}

async function testAdminEnrolDialog() {
    const env = load('admin', noCaptcha, (url) => {
        if (/\/ext\/2fa\/self\/status/.test(url)) return json(200, { data: { enabled: false, pending: false, admin_forced: true, enrolment_allowed: false } });
        return json(400, { message: '请先开启两步验证', two_factor_enrol_required: true });
    });
    let modals = 0;
    const realModal = env.window.V2Ext.modal;
    env.window.V2Ext.modal = function (title, content) { modals++; return realModal(title, content); };
    const res = await env.window.fetch('/api/v1/secret/stat/getOverride', {});
    assert.strictEqual(res.status, 400, 'response itself is passed through');
    await env.window.fetch('/api/v1/secret/user/fetch', {});
    assert.strictEqual(modals, 1, 'enrol dialog opened once');
    await new Promise(r => setImmediate(r));
    assert.ok(env.calls.some(c => /\/api\/v1\/secret\/ext\/2fa\/self\/status/.test(c.url)), 'dialog loads own status');
}

(async () => {
    const tests = [
        ['user login challenge', () => testLoginChallenge('user')],
        ['admin login challenge', () => testLoginChallenge('admin')],
        ['token2Login challenge', testToken2LoginChallenge],
        ['other responses untouched', testOtherResponsesUntouched],
        ['captcha injected', testCaptchaInjected],
        ['bundle recaptcha left alone', testBundleRecaptchaLeftAlone],
        ['admin captcha only on login', testAdminCaptchaOnlyOnLogin],
        ['admin enrol dialog', testAdminEnrolDialog]
    ];
    let failed = 0;
    for (const [name, fn] of tests) {
        try { await fn(); console.log('ok   ' + name); } catch (e) { failed++; console.log('FAIL ' + name + '\n' + (e.stack || e)); }
    }
    process.exit(failed ? 1 : 0);
})();
