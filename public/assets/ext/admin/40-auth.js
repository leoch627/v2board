/*
 * Area "auth" (admin): two-factor authentication.
 *  - admin login: same 2FA code prompt (and login captcha dialog) as the user theme.
 *  - "force 2FA for admins": admin API answers 400 two_factor_enrol_required until the admin
 *    has enrolled; this module then opens the enrol dialog (only /ext/2fa/self/* is allowed).
 *  - console panel "两步验证": own 2FA, list of users with 2FA and a per-user "重置" action.
 * Settings (允许用户开启 / 强制管理员 / 人机验证) are in 扩展设置 (01-settings.js).
 * All server-provided text is rendered through V2Ext.h (textContent), never innerHTML.
 */
(function () {
    var ext = window.V2Ext;
    if (!ext) return;
    var h = ext.h;

    // ---- shared with ext/{admin,user}/40-auth.js (keep both copies in sync) --------------

    var CAPTCHA_SCRIPTS = {
        turnstile: { url: 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=', global: 'turnstile' },
        hcaptcha: { url: 'https://js.hcaptcha.com/1/api.js?render=explicit&onload=', global: 'hcaptcha' },
        recaptcha: { url: 'https://www.recaptcha.net/recaptcha/api.js?render=explicit&onload=', global: 'grecaptcha' }
    };
    var SCENE_URLS = [
        [/\/api\/v1\/passport\/auth\/register(\?|$)/, 'register'],
        [/\/api\/v1\/passport\/auth\/login(\?|$)/, 'login'],
        [/\/api\/v1\/passport\/auth\/forget(\?|$)/, 'forget'],
        [/\/api\/v1\/passport\/comm\/sendEmailVerify(\?|$)/, 'email_verify']
    ];
    var LOGIN_URL = /\/api\/v1\/passport\/auth\/(login|token2Login)(\?|$)/;

    function captchaCfg() {
        var c = (ext.config.publicConfig || {}).captcha || {};
        return { provider: c.provider, siteKey: c.site_key, scenes: c.scenes || {}, bundle: !!c.bundle };
    }

    var captchaLoading = null;
    function loadCaptcha(provider) {
        var spec = CAPTCHA_SCRIPTS[provider];
        if (!spec) return Promise.reject(new Error('unknown provider'));
        var ready = function () { var g = window[spec.global]; return g && typeof g.render === 'function' ? g : null; };
        if (ready()) return Promise.resolve(ready());
        if (captchaLoading) return captchaLoading;
        captchaLoading = new Promise(function (resolve, reject) {
            var cb = '__v2extCaptchaReady';
            var timer = setTimeout(function () { captchaLoading = null; reject(new Error('timeout')); }, 15000);
            window[cb] = function () { clearTimeout(timer); resolve(ready()); };
            var s = document.createElement('script');
            s.async = true;
            s.src = spec.url + cb;
            s.onerror = function () { clearTimeout(timer); captchaLoading = null; reject(new Error('load failed')); };
            document.head.appendChild(s);
        });
        return captchaLoading;
    }

    /** Opens a dialog with the captcha widget; resolves with the token, or null when closed. */
    function askCaptcha() {
        var c = captchaCfg();
        return new Promise(function (resolve) {
            var done = false;
            var holder = h('div', { style: { minHeight: '80px', display: 'flex', justifyContent: 'center', alignItems: 'center' } }, '正在加载验证组件…');
            var m = ext.modal('人机验证', h('div', { style: { minWidth: '300px' } },
                h('p', { style: { margin: '0 0 12px', color: '#6b7280' } }, '请完成下方验证后继续'), holder));
            function finish(token) { if (done) return; done = true; resolve(token); }
            m.el.querySelector('.v2ext-x').addEventListener('click', function () { finish(null); });
            loadCaptcha(c.provider).then(function (api) {
                holder.textContent = '';
                api.render(holder, {
                    sitekey: c.siteKey,
                    callback: function (token) {
                        finish(token);
                        setTimeout(function () { m.close(); }, 250);
                    },
                    'error-callback': function () { holder.appendChild(h('div', { style: { color: '#dc2626' } }, '验证失败，请关闭后重试')); }
                });
            }, function () {
                holder.textContent = '验证组件加载失败，请检查网络后重试';
            });
        });
    }

    function installCaptchaHook(allowedScenes) {
        ext.onRequest(function (ctx) {
            var c = captchaCfg();
            if (!c.siteKey || !CAPTCHA_SCRIPTS[c.provider]) return;
            var scene = null;
            SCENE_URLS.forEach(function (p) { if (!scene && p[0].test(ctx.url)) scene = p[1]; });
            if (!scene || !c.scenes[scene] || allowedScenes.indexOf(scene) === -1) return;
            // the core bundle draws reCAPTCHA itself on these
            if (c.bundle && (scene === 'register' || scene === 'email_verify')) return;
            if (String(ctx.init.method || 'GET').toUpperCase() !== 'POST') return;
            var body = ext.parseBody(ctx.init.body);
            if (body.captcha_data || body.recaptcha_data) return;
            return askCaptcha().then(function (token) {
                if (!token) return;
                ctx.init.body = ext.mergeBody(ctx.init.body || '', { captcha_data: token });
                if (!(ctx.init.body instanceof FormData)) {
                    var headers = ctx.init.headers || {};
                    var hasType = headers instanceof Headers ? headers.has('Content-Type')
                        : Object.keys(headers).some(function (k) { return k.toLowerCase() === 'content-type'; });
                    if (!hasType) {
                        if (headers instanceof Headers) headers.set('Content-Type', 'application/x-www-form-urlencoded');
                        else headers['Content-Type'] = 'application/x-www-form-urlencoded';
                        ctx.init.headers = headers;
                    }
                }
            });
        });
    }

    function jsonResponse(status, body) {
        return new Response(JSON.stringify(body), { status: status, headers: { 'Content-Type': 'application/json' } });
    }

    /** Asks for the code until it verifies or the dialog is closed; resolves with a Response for the bundle. */
    function solveChallenge(challenge, original) {
        return new Promise(function (resolve) {
            function ask(hint) {
                ext.prompt('两步验证', [{
                    name: 'code', label: '动态码或恢复码', placeholder: '验证器中的 6 位数字，或 xxxxx-xxxxx',
                    help: hint || '此账户已开启两步验证。丢失验证器时可使用一次性恢复码'
                }], '验证').then(function (values) {
                    if (!values) { resolve(original); return; }
                    var code = String(values.code || '').trim();
                    if (!code) { ask('请输入验证码'); return; }
                    ext.rawApi('POST', '/api/v1/passport/auth/2fa/verify', { challenge: challenge, code: code }).then(function (data) {
                        resolve(jsonResponse(200, { data: data }));
                    }, function (err) {
                        var reason = err.body && err.body.reason;
                        if (reason === 'invalid_code') { ask(err.message + '，请重试'); return; }
                        resolve(jsonResponse(400, { message: err.message || '验证失败，请重新登录' }));
                    });
                });
                setTimeout(function () {
                    var input = document.querySelector('.v2ext-modal input[name=code]');
                    if (input) { input.setAttribute('autocomplete', 'one-time-code'); input.setAttribute('maxlength', '32'); }
                }, 40);
            }
            ask();
        });
    }

    function installLoginHook() {
        ext.onResponse(function (ctx, res) {
            if (res.status !== 400 || !LOGIN_URL.test(ctx.url)) return;
            return res.clone().json().then(function (json) {
                var d = json && json.data;
                if (!d || !d.two_factor_required || typeof d.challenge !== 'string') return;
                return solveChallenge(d.challenge, res);
            }, function () { /* not JSON */ });
        });
    }

    function codeList(codes) {
        var text = codes.join('\n');
        return h('div', { class: 'v2ext-card', style: { border: '1px solid #fcd34d', background: '#fffbeb' } },
            h('b', null, '恢复码（只显示这一次，请妥善保存）'),
            h('p', { style: { margin: '6px 0', color: '#92400e' } }, '验证器丢失时，每个恢复码可代替动态码使用一次。'),
            h('pre', { style: { fontFamily: 'monospace', fontSize: '15px', lineHeight: '1.7', margin: '8px 0', userSelect: 'all' } }, text),
            h('button', { type: 'button', class: 'v2ext-btn', onclick: function () { ext.download('recovery-codes.txt', text + '\n'); } }, '下载'),
            h('button', { type: 'button', class: 'v2ext-btn', onclick: function () {
                if (navigator.clipboard) navigator.clipboard.writeText(text).then(function () { ext.toast('已复制', 'success'); });
            } }, '复制'));
    }

    /**
     * Own 2FA panel. opts: {base: API prefix, codeField: request field for the code, onEnabled: fn}
     */
    function selfPanel(el, opts) {
        el.textContent = '加载中…';
        function call(method, path, data) { return ext.api(method, opts.base + path, data); }
        function withCode(values) { var d = {}; d[opts.codeField] = values.code; return d; }
        function fail(err) { ext.toast(err.message, 'error'); }

        function showEnabled(st, freshCodes) {
            el.textContent = '';
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('div', { style: { color: '#16a34a', fontWeight: '600', marginBottom: '6px' } }, '✓ 两步验证已开启'),
                h('div', null, '开启时间：' + ext.fmtTime(st.enabled_at)),
                h('div', null, '剩余恢复码：' + st.recovery_remaining + ' 个'),
                h('div', { style: { marginTop: '12px' } },
                    h('button', { type: 'button', class: 'v2ext-btn', onclick: function () {
                        ext.prompt('重新生成恢复码', [{ name: 'code', label: '动态码或恢复码' }], '生成').then(function (v) {
                            if (!v) return;
                            call('POST', '/recovery_codes', withCode(v)).then(function (d) {
                                st.recovery_remaining = d.recovery_codes.length;
                                showEnabled(st, d.recovery_codes);
                            }, fail);
                        });
                    } }, '重新生成恢复码'),
                    st.admin_forced ? h('small', { style: { color: '#6b7280' } }, '站点要求管理员开启两步验证，不能关闭') :
                        h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-danger', onclick: function () {
                            ext.prompt('关闭两步验证', [
                                { name: 'code', label: '动态码或恢复码' },
                                { name: 'password', label: '账户密码', type: 'password' }
                            ], '关闭').then(function (v) {
                                if (!v) return;
                                var d = withCode(v); d.password = v.password;
                                call('POST', '/disable', d).then(function () { ext.toast('已关闭两步验证', 'success'); load(); }, fail);
                            });
                        } }, '关闭两步验证'))));
            if (freshCodes) el.appendChild(codeList(freshCodes));
        }

        function showSetup(setup) {
            el.textContent = '';
            var grouped = setup.secret.replace(/(.{4})/g, '$1 ').trim();
            var code = h('input', { name: 'code', placeholder: '6 位数字', autocomplete: 'one-time-code', inputmode: 'numeric', maxlength: '8', style: { padding: '6px 8px', border: '1px solid #d1d5db', borderRadius: '4px', width: '140px', marginRight: '8px' } });
            var link = h('a', { href: setup.uri }, '在本设备的验证器中打开');
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('p', { style: { margin: '0 0 8px' } }, '1. 在验证器 App（Google Authenticator、Microsoft Authenticator、1Password 等）中选择「手动输入密钥」，填入：'),
                h('div', { style: { fontFamily: 'monospace', fontSize: '18px', letterSpacing: '1px', background: '#f3f4f6', padding: '8px 12px', borderRadius: '4px', userSelect: 'all', wordBreak: 'break-all' } }, grouped),
                h('div', { style: { color: '#6b7280', margin: '6px 0' } }, '账户：' + setup.account + '　发行方：' + setup.issuer + '　类型：基于时间（TOTP）'),
                h('div', { style: { margin: '6px 0 12px' } }, link, '　',
                    h('button', { type: 'button', class: 'v2ext-btn', onclick: function () {
                        if (navigator.clipboard) navigator.clipboard.writeText(setup.secret).then(function () { ext.toast('密钥已复制', 'success'); });
                    } }, '复制密钥')),
                h('details', null, h('summary', { style: { cursor: 'pointer', color: '#6b7280' } }, '显示 otpauth 链接（可用其他设备生成二维码扫描）'),
                    h('code', { style: { wordBreak: 'break-all', userSelect: 'all' } }, setup.uri)),
                h('p', { style: { margin: '14px 0 8px' } }, '2. 输入验证器显示的 6 位动态码完成绑定：'),
                h('form', { onsubmit: function (e) {
                    e.preventDefault();
                    call('POST', '/enable', withCode({ code: code.value.trim() })).then(function (d) {
                        ext.toast('两步验证已开启', 'success');
                        call('GET', '/status').then(function (st) {
                            showEnabled(st, d.recovery_codes);
                            if (opts.onEnabled) opts.onEnabled();
                        }, fail);
                    }, fail);
                } }, code, h('button', { type: 'submit', class: 'v2ext-btn v2ext-btn-primary' }, '确认开启'))));
            setTimeout(function () { code.focus(); }, 30);
        }

        function showDisabled(st) {
            el.textContent = '';
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('p', { style: { margin: '0 0 10px' } }, '开启后，登录（包括快捷登录与第三方登录）时除密码外还需输入验证器 App 中的动态码。'),
                st.admin_forced ? h('p', { style: { color: '#dc2626', margin: '0 0 10px' } }, '站点要求管理员开启两步验证，完成绑定前无法使用后台其他功能。') : null,
                (st.enrolment_allowed || st.admin_forced)
                    ? h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () {
                        call('POST', '/setup').then(showSetup, fail);
                    } }, st.pending ? '重新开始绑定' : '开始绑定')
                    : h('p', { style: { color: '#6b7280' } }, '站点暂未开放两步验证')));
        }

        function load() {
            call('GET', '/status').then(function (st) {
                if (st.enabled) showEnabled(st); else showDisabled(st);
            }, function (err) { el.textContent = '加载失败：' + err.message; });
        }
        load();
    }

    // ---- admin module --------------------------------------------------------------------

    installLoginHook();
    installCaptchaHook(['login']);

    var SELF = { base: '/ext/2fa/self', codeField: 'two_factor_code' }; // two_factor_code is masked in the audit log
    var enrolOpen = false;

    function openEnrolDialog(message) {
        if (enrolOpen) return;
        enrolOpen = true;
        var body = h('div', { style: { width: '560px', maxWidth: '86vw' } });
        var m = ext.modal('请先开启两步验证', h('div', null,
            h('p', { style: { margin: '0 0 12px', color: '#dc2626' } }, message || '站点要求管理员开启两步验证'), body));
        m.el.querySelector('.v2ext-x').addEventListener('click', function () { enrolOpen = false; });
        selfPanel(body, {
            base: SELF.base, codeField: SELF.codeField,
            onEnabled: function () {
                body.appendChild(h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () { window.location.reload(); } }, '已保存恢复码，继续使用后台'));
            }
        });
    }

    ext.onResponse(function (ctx, res) {
        if (res.status !== 400 || ctx.url.indexOf(ext.config.apiBase || '/api/v1/') === -1) return;
        return res.clone().json().then(function (json) {
            if (json && json.two_factor_enrol_required) openEnrolDialog(json.message);
        }, function () { /* not JSON */ });
    });

    function usersPanel(el) {
        var state = { keyword: '', current: 1, pageSize: 20 };
        var listEl = h('div');
        var kw = h('input', { placeholder: '用户 ID 或邮箱', style: { padding: '5px 8px', border: '1px solid #d1d5db', borderRadius: '4px', width: '220px', marginRight: '8px' } });
        el.appendChild(h('form', { style: { marginBottom: '8px' }, onsubmit: function (e) {
            e.preventDefault(); state.keyword = kw.value.trim(); state.current = 1; load();
        } }, kw, h('button', { type: 'submit', class: 'v2ext-btn' }, '搜索')));
        el.appendChild(listEl);

        function reset(row) {
            if (!window.confirm('确定重置用户 ' + row.email + '（ID ' + row.user_id + '）的两步验证？重置后该用户仅凭密码即可登录，可重新绑定。')) return;
            ext.api('POST', '/ext/2fa/reset', { user_id: row.user_id }).then(function () {
                ext.toast('已重置', 'success'); load();
            }, function (err) { ext.toast(err.message, 'error'); });
        }

        function load() {
            listEl.textContent = '加载中…';
            ext.api('GET', '/ext/2fa/fetch', { keyword: state.keyword, current: state.current, pageSize: state.pageSize }).then(function (d) {
                listEl.textContent = '';
                if (d.admin_forced) listEl.appendChild(h('p', { style: { color: '#6b7280', margin: '0 0 6px' } }, '已开启「强制管理员开启两步验证」'));
                listEl.appendChild(ext.table([
                    { title: '用户 ID', key: 'user_id' },
                    { title: '邮箱', key: 'email' },
                    { title: '身份', render: function (r) { return r.is_admin ? '管理员' : '用户'; } },
                    { title: '开启时间', render: function (r) { return ext.fmtTime(r.enabled_at); } },
                    { title: '操作', render: function (r) { return h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-danger', onclick: function () { reset(r); } }, '重置'); } }
                ], d.list));
                var pages = Math.max(1, Math.ceil(d.total / state.pageSize));
                listEl.appendChild(h('div', { style: { display: 'flex', alignItems: 'center', gap: '8px' } },
                    h('button', { type: 'button', class: 'v2ext-btn', disabled: state.current <= 1, onclick: function () { state.current--; load(); } }, '上一页'),
                    h('span', null, '第 ' + state.current + ' / ' + pages + ' 页，共 ' + d.total + ' 人'),
                    h('button', { type: 'button', class: 'v2ext-btn', disabled: state.current >= pages, onclick: function () { state.current++; load(); } }, '下一页')));
            }, function (err) { listEl.textContent = '加载失败：' + err.message; });
        }
        load();
    }

    ext.register({
        id: 'two-factor',
        title: '两步验证',
        order: 40,
        render: function (el) {
            var self = h('div');
            var users = h('div');
            el.appendChild(h('h3', null, '我的两步验证'));
            el.appendChild(self);
            el.appendChild(h('h3', null, '已开启两步验证的用户'));
            el.appendChild(h('p', { style: { color: '#6b7280', margin: '0 0 8px' } }, '用户丢失验证器且没有恢复码时，可在此重置。相关开关在「扩展设置 → 两步验证 / 人机验证」。'));
            el.appendChild(users);
            selfPanel(self, SELF);
            usersPanel(users);
        }
    });
})();
