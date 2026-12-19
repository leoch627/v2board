/*
 * Third-party login (GitHub / Google / Telegram).
 *  - login page (#/login, and #/register when auto-register is on): "使用 xxx 登录" buttons
 *  - console panel "第三方账号绑定": bind / unbind
 *  - toasts for ?oauth_error= / ?oauth_bind= coming back from the backend redirects
 * Backend: app/Ext/OAuth, routes in app/Http/Routes/V1/OauthRoute.php.
 * All user-controlled text is rendered through V2Ext.h (textContent), never innerHTML.
 */
V2Ext.register({
    id: 'oauth',
    title: '第三方账号绑定',
    order: 20,

    LABELS: { github: 'GitHub', google: 'Google', telegram: 'Telegram' },
    MESSAGES: {
        state: '登录请求已过期或无效，请重新发起',
        denied: '已取消第三方授权',
        provider: '与第三方平台通信失败，请稍后再试',
        disabled: '该登录方式未启用',
        invalid: '第三方返回的数据无效',
        not_bound: '该第三方账号尚未绑定任何账户，请先使用邮箱密码登录，并在「第三方账号绑定」中绑定',
        banned: '该账户已被封禁',
        email_exists: '该邮箱已注册，请使用邮箱密码登录后在「第三方账号绑定」中绑定',
        no_email: '第三方账号未提供已验证的邮箱，无法自动注册',
        register_closed: '当前暂不开放注册',
        invite_required: '注册需要邀请码，请通过邀请链接注册',
        invite_invalid: '邀请码无效',
        email_not_allowed: '该邮箱不在允许注册的范围内',
        register_limit: '注册过于频繁，请稍后再试',
        ambiguous: '该 Telegram 账号关联了多个账户，请先使用邮箱密码登录后重新绑定',
        taken: '该第三方账号已绑定其他账户',
        exists: '当前账户已绑定该平台的其他账号，请先解绑',
        user: '账户不存在',
        unbound: '尚未绑定该平台账号',
        rate_limit: '操作过于频繁，请稍后再试',
        failed: '操作失败，请稍后再试'
    },

    cfg: function () {
        var c = (V2Ext.config.publicConfig || {}).oauth || {};
        return { providers: Array.isArray(c.providers) ? c.providers : [], bot: c.telegram_bot || null, autoRegister: !!c.auto_register };
    },

    visible: function () {
        return this.cfg().providers.length > 0;
    },

    message: function (reason) {
        return this.MESSAGES[reason] || this.MESSAGES.failed;
    },

    /** {route: 'login', query: {..}} from location.hash like #/login?a=b */
    parseHash: function () {
        var hash = (window.location.hash || '').replace(/^#/, '');
        var i = hash.indexOf('?');
        var route = (i === -1 ? hash : hash.slice(0, i)).replace(/^\/+/, '');
        var query = {};
        if (i !== -1) {
            new URLSearchParams(hash.slice(i + 1)).forEach(function (v, k) { query[k] = v; });
        }
        return { route: route, query: query };
    },

    cleanRedirect: function (r) {
        return typeof r === 'string' && /^[A-Za-z0-9][A-Za-z0-9_\-\/]{0,63}$/.test(r) && r.indexOf('//') === -1 ? r : 'dashboard';
    },

    /** Shows a toast for the result params the backend appends, then removes them from the URL. */
    handleResultParams: function () {
        var self = this;
        var p = this.parseHash();
        var q = p.query;
        if (!q.oauth_error && !q.oauth_bind) return;
        var label = this.LABELS[q.provider] || '第三方账号';
        var msg, type;
        if (q.oauth_error) {
            msg = this.message(q.oauth_error); type = 'error';
        } else if (q.oauth_bind === 'ok') {
            msg = label + ' 绑定成功'; type = 'success';
        } else {
            msg = label + ' 绑定失败：' + this.message(q.reason); type = 'error';
        }
        ['oauth_error', 'oauth_bind', 'provider', 'reason'].forEach(function (k) { delete q[k]; });
        var rest = new URLSearchParams(q).toString();
        try {
            window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search + '#/' + p.route + (rest ? '?' + rest : ''));
        } catch (e) { /* ignore */ }
        setTimeout(function () {
            V2Ext.toast(msg, type);
            if (q && type === 'success' && V2Ext.getAuth()) self.openLater();
        }, 600);
    },

    openLater: function () {
        setTimeout(function () { V2Ext.open('oauth'); }, 400);
    },

    /** Navigates to a frontend URL returned by the backend; reloads when only the hash changes. */
    goTo: function (url) {
        var a = document.createElement('a');
        a.href = url;
        if (a.protocol !== 'http:' && a.protocol !== 'https:') return;
        if (a.host === window.location.host && a.pathname === window.location.pathname && a.search === window.location.search) {
            window.location.hash = a.hash;
            window.location.reload();
        } else {
            window.location.href = a.href;
        }
    },

    /** Telegram Login Widget into `holder`; onAuth(user) receives the signed widget data. */
    telegramWidget: function (holder, onAuth) {
        var bot = this.cfg().bot;
        if (!bot || !/^[A-Za-z0-9_]{3,64}$/.test(bot)) return;
        window.__v2extOAuthTelegram = function (user) { onAuth(user); };
        var s = document.createElement('script');
        s.async = true;
        s.src = 'https://telegram.org/js/telegram-widget.js?22';
        s.setAttribute('data-telegram-login', bot);
        s.setAttribute('data-size', 'large');
        s.setAttribute('data-userpic', 'false');
        s.setAttribute('data-radius', '6');
        s.setAttribute('data-onauth', '__v2extOAuthTelegram(user)');
        holder.appendChild(s);
    },

    // ---- login / register page --------------------------------------------------
    mountLoginButtons: function () {
        var self = this;
        var p = this.parseHash();
        var onLogin = p.route === 'login';
        var onRegister = p.route === 'register' && this.cfg().autoRegister;
        var existing = document.getElementById('v2ext-oauth-login');
        if (!onLogin && !onRegister) { if (existing) existing.parentNode.removeChild(existing); return; }
        var providers = this.cfg().providers;
        if (!providers.length) return;
        var box = document.querySelector('.v2board-auth-box .block-content');
        if (!box || !box.querySelector('input[type=password]')) return;
        if (existing && box.contains(existing) && existing.getAttribute('data-route') === p.route) return;
        if (existing && existing.parentNode) existing.parentNode.removeChild(existing);

        var h = V2Ext.h;
        var redirect = this.cleanRedirect(p.query.redirect);
        var invite = onRegister && /^[A-Za-z0-9]{1,32}$/.test(p.query.code || '') ? p.query.code : null;
        var wrap = h('div', { id: 'v2ext-oauth-login', 'data-route': p.route, style: { marginTop: '16px' } },
            h('div', { class: 'text-center text-muted font-size-sm', style: { margin: '0 0 10px' } }, onRegister ? '或使用第三方账号注册' : '或使用第三方账号登录'));
        providers.forEach(function (provider) {
            if (provider === 'telegram') {
                var tg = h('div', { class: 'text-center', style: { minHeight: '40px', marginTop: '8px' } });
                wrap.appendChild(tg);
                self.telegramWidget(tg, function (user) { self.telegramLogin(user, redirect, invite); });
                return;
            }
            if (!self.LABELS[provider]) return;
            var qs = 'redirect=' + encodeURIComponent(redirect) + (invite ? '&invite_code=' + encodeURIComponent(invite) : '');
            wrap.appendChild(h('a', {
                class: 'btn btn-block btn-light font-w400',
                style: { marginTop: '8px', border: '1px solid #e4e7ed' },
                href: '/api/v1/passport/oauth/' + provider + '/redirect?' + qs
            }, '使用 ' + self.LABELS[provider] + (onRegister ? ' 注册' : ' 登录')));
        });
        box.appendChild(wrap);
    },

    telegramLogin: function (user, redirect, invite) {
        var self = this;
        var data = { tg_auth: JSON.stringify(user || {}), redirect: redirect };
        if (invite) data.invite_code = invite;
        V2Ext.api('POST', '/passport/oauth/telegram/callback', data).then(function (res) {
            if (res && typeof res.url === 'string') self.goTo(res.url);
        }).catch(function (e) {
            V2Ext.toast(e.body && e.body.reason ? self.message(e.body.reason) : e.message, 'error');
        });
    },

    init: function () {
        var self = this;
        var scheduled = false;
        function check() {
            scheduled = false;
            try { self.mountLoginButtons(); } catch (e) { console.error('[v2ext oauth]', e); }
        }
        function schedule() {
            if (scheduled) return;
            scheduled = true;
            setTimeout(check, 50);
        }
        function boot() {
            self.handleResultParams();
            schedule();
            if (window.MutationObserver) {
                new MutationObserver(schedule).observe(document.body, { childList: true, subtree: true });
            }
        }
        window.addEventListener('hashchange', function () { self.handleResultParams(); schedule(); });
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
    },

    // ---- console panel ------------------------------------------------------------
    render: function (el, ext) {
        var self = this;
        var h = ext.h;
        el.textContent = '加载中...';
        ext.api('GET', '/user/ext/oauth/bindings').then(function (rows) {
            el.textContent = '';
            el.appendChild(h('p', { class: 'v2ext-muted' }, '绑定后可使用第三方账号直接登录本站。解绑不影响邮箱密码登录。'));
            var tgHolder = h('div', { style: { marginTop: '12px' } });
            el.appendChild(ext.table([
                { title: '平台', render: function (r) { return self.LABELS[r.provider] || r.provider; } },
                {
                    title: '状态', render: function (r) {
                        if (!r.bound) return '未绑定';
                        return r.source === 'telegram_bot' ? '已绑定（通过机器人）' : '已绑定';
                    }
                },
                { title: '账号', render: function (r) { return r.provider_username || r.provider_email || (r.bound ? '-' : ''); } },
                { title: '绑定时间', render: function (r) { return r.created_at ? ext.fmtTime(r.created_at) : ''; } },
                {
                    title: '操作', render: function (r) {
                        if (r.bound) {
                            return h('button', { type: 'button', class: 'v2ext-btn', onclick: function () { self.unbind(r, el, ext); } }, '解绑');
                        }
                        if (!r.enabled) return '';
                        return h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () { self.bind(r.provider, tgHolder, el, ext); } }, '绑定');
                    }
                }
            ], rows || []));
            el.appendChild(tgHolder);
        }).catch(function (e) { el.textContent = e.message; });
    },

    bind: function (provider, tgHolder, el, ext) {
        var self = this;
        if (provider === 'telegram') {
            tgHolder.textContent = '';
            tgHolder.appendChild(ext.h('p', null, '点击下方按钮，在 Telegram 中确认授权：'));
            var w = ext.h('div');
            tgHolder.appendChild(w);
            this.telegramWidget(w, function (user) {
                ext.api('POST', '/user/ext/oauth/telegram/bind', { tg_auth: JSON.stringify(user || {}) }).then(function () {
                    ext.toast('Telegram 绑定成功', 'success');
                    self.render(el, ext);
                }).catch(function (e) { ext.toast(e.message, 'error'); });
            });
            return;
        }
        ext.api('POST', '/user/ext/oauth/bind_url', { provider: provider }).then(function (res) {
            var a = document.createElement('a');
            a.href = res && res.url;
            if (a.protocol === 'http:' || a.protocol === 'https:') window.location.href = a.href;
        }).catch(function (e) { ext.toast(e.message, 'error'); });
    },

    unbind: function (row, el, ext) {
        var self = this;
        var label = this.LABELS[row.provider] || row.provider;
        var tip = row.provider === 'telegram' ? '（同时会解除机器人通知绑定）' : '';
        if (!window.confirm('确定解绑 ' + label + ' 吗？' + tip)) return;
        ext.api('POST', '/user/ext/oauth/unbind', { provider: row.provider }).then(function () {
            ext.toast('已解绑 ' + label, 'success');
            self.render(el, ext);
        }).catch(function (e) { ext.toast(e.message, 'error'); });
    }
});
