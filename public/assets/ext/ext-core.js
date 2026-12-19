/*
 * V2Board extension layer (vanilla JS, no build step).
 *
 * Loaded BEFORE the compiled umi.js bundles on both the admin page and the
 * user theme. Feature modules live in /assets/ext/admin/*.js and
 * /assets/ext/user/*.js and are auto-included by resources/views/ext/loader.blade.php.
 *
 * Module API:
 *   V2Ext.register({
 *     id: 'two-factor',            // unique id
 *     title: '两步验证',            // nav label
 *     order: 10,                   // optional sort key
 *     render: function (el, ext) { ... }  // optional: draws a panel inside the ext console
 *     init: function (ext) { ... }        // optional: runs once at load (hooks, etc.)
 *   });
 *
 * Helpers on V2Ext:
 *   api(method, path, data)  -> Promise<json.data>; path relative to apiBase
 *                               (admin: /api/v1/{secure_path}, user: /api/v1)
 *                               rejects with Error(message) on non-2xx
 *   rawApi(method, url, data) -> same but absolute url
 *   h(tag, attrs, ...children) -> DOM element builder
 *   table(columns, rows)       -> <table>; columns: [{title, key | render(row)}]
 *   form(fields, onSubmit)     -> <form>; fields: [{name,label,type,value,options,placeholder}]
 *   modal(title, contentEl)    -> {close()}
 *   toast(msg, type)           -> 'success' | 'error' | 'info'
 *   prompt(title, fields)      -> Promise<values|null> (modal form)
 *   download(filename, blobOrText)
 *   onRequest(fn(ctx))         -> ctx: {url, init}; may mutate ctx.init / return Promise
 *   onResponse(fn(ctx, res))   -> may return a Promise<Response> to replace the response
 *   open(moduleId)             -> opens the console on that module
 */
(function () {
    'use strict';
    if (window.V2Ext) return;

    var cfg = window.V2ExtConfig || {};
    var modules = [];
    var reqHooks = [];
    var resHooks = [];

    function getAuth() {
        try { return window.localStorage.getItem('authorization') || ''; } catch (e) { return ''; }
    }

    function encodeForm(data) {
        var parts = [];
        function add(k, v) {
            if (v === undefined || v === null) return;
            if (Array.isArray(v)) { v.forEach(function (x) { add(k + '[]', x); }); return; }
            if (typeof v === 'object') { Object.keys(v).forEach(function (sk) { add(k + '[' + sk + ']', v[sk]); }); return; }
            if (typeof v === 'boolean') v = v ? 1 : 0;
            parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(v));
        }
        Object.keys(data || {}).forEach(function (k) { add(k, data[k]); });
        return parts.join('&');
    }

    var nativeFetch = window.fetch ? window.fetch.bind(window) : null;

    function rawApi(method, url, data) {
        method = (method || 'GET').toUpperCase();
        var init = { method: method, headers: { 'authorization': getAuth() }, credentials: 'include' };
        if (data instanceof FormData) {
            init.body = data;
        } else if (method === 'GET') {
            var qs = encodeForm(data);
            if (qs) url += (url.indexOf('?') === -1 ? '?' : '&') + qs;
        } else {
            init.headers['Content-Type'] = 'application/x-www-form-urlencoded';
            init.body = encodeForm(data);
        }
        return nativeFetch(url, init).then(function (res) {
            var ct = res.headers.get('content-type') || '';
            if (ct.indexOf('application/json') === -1) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                return res.blob().then(function (b) { return { __blob: b, __res: res }; });
            }
            return res.json().then(function (json) {
                if (!res.ok) {
                    // a 422 from Laravel carries the generic "The given data was invalid." plus per-field errors: show the first field error
                    var firstError = json && json.errors && Object.values(json.errors)[0];
                    var generic = json && json.message === 'The given data was invalid.';
                    var msg = json && ((generic && firstError) || json.message || firstError) || ('HTTP ' + res.status);
                    if (Array.isArray(msg)) msg = msg[0];
                    var err = new Error(msg);
                    err.status = res.status; err.body = json;
                    throw err;
                }
                return json && json.data !== undefined ? json.data : json;
            });
        });
    }

    function api(method, path, data) {
        return rawApi(method, (cfg.apiBase || '/api/v1') + path, data);
    }

    // ---- fetch interception -------------------------------------------------
    if (nativeFetch) {
        window.fetch = function (input, init) {
            var ctx = { url: typeof input === 'string' ? input : (input && input.url) || '', init: init || {}, input: input };
            var p = Promise.resolve();
            reqHooks.forEach(function (fn) {
                p = p.then(function () { return fn(ctx); });
            });
            return p.then(function () {
                var target = typeof ctx.input === 'string' ? ctx.url : ctx.input;
                return nativeFetch(target, ctx.init);
            }).then(function (res) {
                var q = Promise.resolve(res);
                resHooks.forEach(function (fn) {
                    q = q.then(function (current) {
                        return Promise.resolve(fn(ctx, current)).then(function (replaced) { return replaced || current; });
                    });
                });
                return q;
            });
        };
    }

    /** Parse a fetch body (string/URLSearchParams/FormData/JSON string) to a plain object. */
    function parseBody(body) {
        if (!body) return {};
        if (typeof body === 'string') {
            var t = body.trim();
            if (t.charAt(0) === '{') { try { return JSON.parse(t); } catch (e) { } }
            var o = {};
            new URLSearchParams(t).forEach(function (v, k) { o[k] = v; });
            return o;
        }
        if (body instanceof URLSearchParams || body instanceof FormData) {
            var r = {};
            body.forEach(function (v, k) { r[k] = v; });
            return r;
        }
        return {};
    }

    /** Return a new body of the same shape as `original` with `extra` fields merged in. */
    function mergeBody(original, extra) {
        if (original instanceof FormData) { Object.keys(extra).forEach(function (k) { original.set(k, extra[k]); }); return original; }
        if (typeof original === 'string' && original.trim().charAt(0) === '{') {
            var j = parseBody(original); Object.keys(extra).forEach(function (k) { j[k] = extra[k]; }); return JSON.stringify(j);
        }
        var params = new URLSearchParams(typeof original === 'string' ? original : (original || ''));
        Object.keys(extra).forEach(function (k) { params.set(k, extra[k]); });
        return params.toString();
    }

    // ---- DOM helpers --------------------------------------------------------
    function h(tag, attrs) {
        var el = document.createElement(tag);
        attrs = attrs || {};
        Object.keys(attrs).forEach(function (k) {
            var v = attrs[k];
            if (v === undefined || v === null || v === false) return;
            if (k === 'style' && typeof v === 'object') Object.assign(el.style, v);
            else if (k.indexOf('on') === 0 && typeof v === 'function') el.addEventListener(k.slice(2).toLowerCase(), v);
            else if (k === 'class') el.className = v;
            else if (k === 'html') el.innerHTML = v;
            else if (k in el && typeof v !== 'string') el[k] = v;
            else el.setAttribute(k, v === true ? '' : v);
        });
        for (var i = 2; i < arguments.length; i++) append(el, arguments[i]);
        return el;
    }
    function append(el, child) {
        if (child === undefined || child === null || child === false) return;
        if (Array.isArray(child)) { child.forEach(function (c) { append(el, c); }); return; }
        el.appendChild(child instanceof Node ? child : document.createTextNode(String(child)));
    }

    function table(columns, rows) {
        return h('table', { class: 'v2ext-table' },
            h('thead', null, h('tr', null, columns.map(function (c) { return h('th', null, c.title); }))),
            h('tbody', null, (rows && rows.length ? rows : []).map(function (row) {
                return h('tr', null, columns.map(function (c) {
                    var v = c.render ? c.render(row) : row[c.key];
                    return h('td', null, v === undefined || v === null ? '' : v);
                }));
            }), rows && rows.length ? null : h('tr', null, h('td', { colspan: columns.length, class: 'v2ext-empty' }, '暂无数据')))
        );
    }

    function form(fields, onSubmit, submitText) {
        var f = h('form', { class: 'v2ext-form' });
        fields.forEach(function (fd) {
            var input;
            if (fd.type === 'select') {
                input = h('select', { name: fd.name, multiple: !!fd.multiple },
                    (fd.options || []).map(function (o) {
                        var opt = typeof o === 'object' ? o : { value: o, label: o };
                        var selected = fd.multiple ? (fd.value || []).map(String).indexOf(String(opt.value)) !== -1 : String(fd.value) === String(opt.value);
                        return h('option', { value: opt.value, selected: selected }, opt.label);
                    }));
            } else if (fd.type === 'textarea') {
                input = h('textarea', { name: fd.name, rows: fd.rows || 4, placeholder: fd.placeholder || '' });
                input.value = fd.value === undefined || fd.value === null ? '' : fd.value;
            } else if (fd.type === 'checkbox') {
                input = h('input', { type: 'checkbox', name: fd.name, checked: !!fd.value && fd.value !== '0' });
            } else {
                input = h('input', { type: fd.type || 'text', name: fd.name, placeholder: fd.placeholder || '', accept: fd.accept, multiple: fd.multiple });
                if (fd.type !== 'file') input.value = fd.value === undefined || fd.value === null ? '' : fd.value;
            }
            f.appendChild(h('label', { class: 'v2ext-field' }, h('span', null, fd.label || fd.name), input, fd.help ? h('small', null, fd.help) : null));
        });
        f.appendChild(h('button', { type: 'submit', class: 'v2ext-btn v2ext-btn-primary' }, submitText || '提交'));
        f.addEventListener('submit', function (e) {
            e.preventDefault();
            var values = {};
            fields.forEach(function (fd) {
                var el = f.elements[fd.name];
                if (!el) return;
                if (fd.type === 'checkbox') values[fd.name] = el.checked ? 1 : 0;
                else if (fd.type === 'file') values[fd.name] = el.files;
                else if (fd.type === 'select' && fd.multiple) values[fd.name] = Array.prototype.filter.call(el.options, function (o) { return o.selected; }).map(function (o) { return o.value; });
                else values[fd.name] = el.value;
            });
            onSubmit(values, f);
        });
        return f;
    }

    function modal(title, content) {
        var mask = h('div', { class: 'v2ext-mask' });
        var box = h('div', { class: 'v2ext-modal' },
            h('div', { class: 'v2ext-modal-head' }, h('b', null, title), h('button', { class: 'v2ext-x', type: 'button', onclick: close }, '×')),
            h('div', { class: 'v2ext-modal-body' }, content));
        mask.appendChild(box);
        document.body.appendChild(mask);
        function close() { if (mask.parentNode) mask.parentNode.removeChild(mask); }
        return { close: close, el: box };
    }

    function prompt(title, fields, submitText) {
        return new Promise(function (resolve) {
            var done = false;
            var m;
            var f = form(fields, function (values) { done = true; m.close(); resolve(values); }, submitText || '确定');
            m = modal(title, f);
            m.el.querySelector('.v2ext-x').addEventListener('click', function () { if (!done) resolve(null); });
            var first = f.querySelector('input,select,textarea');
            if (first) setTimeout(function () { first.focus(); }, 30);
        });
    }

    function toast(msg, type) {
        var t = h('div', { class: 'v2ext-toast v2ext-toast-' + (type || 'info') }, msg);
        document.body.appendChild(t);
        setTimeout(function () { if (t.parentNode) t.parentNode.removeChild(t); }, 3500);
    }

    function download(filename, data) {
        var blob = data instanceof Blob ? data : new Blob([data], { type: 'text/plain;charset=utf-8' });
        var a = h('a', { href: URL.createObjectURL(blob), download: filename });
        document.body.appendChild(a); a.click(); a.remove();
    }

    // ---- console (launcher + panel) ----------------------------------------
    var consoleEl = null;
    function open(id) {
        if (!document.body) return;
        var visible = modules.filter(function (m) { return typeof m.render === 'function' && (!m.visible || m.visible()); });
        if (!visible.length) return;
        if (!consoleEl) {
            consoleEl = h('div', { class: 'v2ext-console' });
            document.body.appendChild(consoleEl);
        }
        consoleEl.innerHTML = '';
        consoleEl.style.display = 'flex';
        var nav = h('div', { class: 'v2ext-nav' }, h('div', { class: 'v2ext-nav-title' }, cfg.mode === 'admin' ? '扩展功能' : '更多功能'));
        var body = h('div', { class: 'v2ext-body' });
        var current = id || (visible[0] && visible[0].id);
        visible.forEach(function (m) {
            nav.appendChild(h('a', { href: 'javascript:;', class: m.id === current ? 'active' : '', onclick: function () { open(m.id); } }, m.title));
        });
        nav.appendChild(h('a', { href: 'javascript:;', class: 'v2ext-close', onclick: function () { consoleEl.style.display = 'none'; } }, '关闭 ✕'));
        consoleEl.appendChild(nav);
        consoleEl.appendChild(body);
        var mod = visible.filter(function (m) { return m.id === current; })[0];
        if (mod) {
            body.appendChild(h('h2', null, mod.title));
            var holder = h('div');
            body.appendChild(holder);
            try { mod.render(holder, V2Ext); } catch (e) { holder.textContent = '模块加载失败: ' + e.message; }
        }
    }

    function mountLauncher() {
        if (document.getElementById('v2ext-launcher')) return;
        if (cfg.mode === 'user' && !getAuth()) return; // only after login
        var btn = h('button', { id: 'v2ext-launcher', type: 'button', title: '扩展功能', onclick: function () { open(); } }, '⚙');
        document.body.appendChild(btn);
    }

    function register(mod) {
        if (!mod || !mod.id) return;
        modules = modules.filter(function (m) { return m.id !== mod.id; });
        modules.push(mod);
        modules.sort(function (a, b) { return (a.order == null ? 100 : a.order) - (b.order == null ? 100 : b.order); });
        if (typeof mod.init === 'function') {
            try { mod.init(V2Ext); } catch (e) { console.error('[v2ext]', mod.id, e); }
        }
    }

    function fmtTime(ts) {
        if (!ts) return '-';
        var d = new Date(ts * 1000);
        function p(n) { return n < 10 ? '0' + n : n; }
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
    }
    function fmtBytes(b) {
        b = Number(b) || 0;
        var u = ['B', 'KB', 'MB', 'GB', 'TB']; var i = 0;
        while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; }
        return b.toFixed(i ? 2 : 0) + ' ' + u[i];
    }
    function fmtMoney(cents) { return ((Number(cents) || 0) / 100).toFixed(2); }

    var V2Ext = window.V2Ext = {
        config: cfg,
        mode: cfg.mode,
        register: register,
        api: api,
        rawApi: rawApi,
        h: h,
        table: table,
        form: form,
        modal: modal,
        prompt: prompt,
        toast: toast,
        download: download,
        open: open,
        parseBody: parseBody,
        mergeBody: mergeBody,
        encodeForm: encodeForm,
        getAuth: getAuth,
        fmtTime: fmtTime,
        fmtBytes: fmtBytes,
        fmtMoney: fmtMoney,
        onRequest: function (fn) { reqHooks.push(fn); },
        onResponse: function (fn) { resHooks.push(fn); },
        modules: function () { return modules.slice(); }
    };

    function boot() {
        mountLauncher();
        setInterval(mountLauncher, 3000); // user may log in later (SPA)
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
