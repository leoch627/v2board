/* Third-party login bindings: search by email / user id / provider account, remove bindings. */
V2Ext.register({
    id: 'oauth-bindings',
    title: '第三方登录绑定',
    order: 20,

    LABELS: { github: 'GitHub', google: 'Google', telegram: 'Telegram' },

    render: function (el, ext) {
        var self = this;
        var h = ext.h;
        var state = { keyword: '', provider: '', current: 1, pageSize: 20 };
        var keywordInput = h('input', { type: 'text', placeholder: '邮箱 / 用户ID / 第三方账号ID或用户名', style: { minWidth: '260px' } });
        var providerSelect = h('select', null,
            h('option', { value: '' }, '全部平台'),
            Object.keys(this.LABELS).map(function (k) { return h('option', { value: k }, self.LABELS[k]); }));
        var result = h('div');
        var searchForm = h('form', { class: 'v2ext-toolbar', style: { display: 'flex', gap: '8px', alignItems: 'center', flexWrap: 'wrap', marginBottom: '12px' } },
            keywordInput, providerSelect,
            h('button', { type: 'submit', class: 'v2ext-btn v2ext-btn-primary' }, '搜索'));
        searchForm.addEventListener('submit', function (e) {
            e.preventDefault();
            state.keyword = keywordInput.value.trim();
            state.provider = providerSelect.value;
            state.current = 1;
            load();
        });
        el.appendChild(h('p', { class: 'v2ext-muted' }, '用户绑定的 GitHub / Google / Telegram 账号。解除后该第三方账号将无法登录对应用户。第三方登录的开关与密钥在「扩展设置 → 第三方登录」中配置。'));
        el.appendChild(searchForm);
        el.appendChild(result);

        function remove(payload, text) {
            if (!window.confirm(text)) return;
            ext.api('POST', '/ext/oauth/delete', payload).then(function () {
                ext.toast('已解除', 'success');
                load();
            }).catch(function (e) { ext.toast(e.message, 'error'); });
        }

        function load() {
            result.textContent = '加载中...';
            ext.api('GET', '/ext/oauth/fetch', state).then(function (data) {
                result.textContent = '';
                var list = (data && data.list) || [];
                var total = (data && data.total) || 0;
                result.appendChild(ext.table([
                    { title: 'ID', key: 'id' },
                    { title: '用户ID', key: 'user_id' },
                    { title: '用户邮箱', render: function (r) { return r.email || '(用户已删除)'; } },
                    { title: '平台', render: function (r) { return self.LABELS[r.provider] || r.provider; } },
                    { title: '第三方账号ID', key: 'provider_user_id' },
                    { title: '第三方用户名', key: 'provider_username' },
                    { title: '第三方邮箱', key: 'provider_email' },
                    { title: '绑定时间', render: function (r) { return ext.fmtTime(r.created_at); } },
                    {
                        title: '操作', render: function (r) {
                            return h('button', {
                                type: 'button', class: 'v2ext-btn',
                                onclick: function () { remove({ id: r.id }, '确定解除用户 #' + r.user_id + ' 的 ' + (self.LABELS[r.provider] || r.provider) + ' 绑定吗？'); }
                            }, '解除');
                        }
                    }
                ], list));
                var pages = Math.max(1, Math.ceil(total / state.pageSize));
                result.appendChild(h('div', { style: { display: 'flex', gap: '8px', alignItems: 'center', marginTop: '8px' } },
                    h('span', null, '共 ' + total + ' 条，第 ' + state.current + ' / ' + pages + ' 页'),
                    h('button', { type: 'button', class: 'v2ext-btn', disabled: state.current <= 1, onclick: function () { state.current--; load(); } }, '上一页'),
                    h('button', { type: 'button', class: 'v2ext-btn', disabled: state.current >= pages, onclick: function () { state.current++; load(); } }, '下一页')));

                var legacy = (data && data.legacy) || [];
                if (state.keyword && legacy.length) {
                    result.appendChild(h('h3', { style: { marginTop: '20px' } }, '机器人绑定的 Telegram'));
                    result.appendChild(h('p', { class: 'v2ext-muted' }, '通过 Telegram 机器人 /bind 绑定的账号（用于通知），开启相应设置时也可用于 Telegram 登录。'));
                    result.appendChild(ext.table([
                        { title: '用户ID', key: 'user_id' },
                        { title: '用户邮箱', key: 'email' },
                        { title: 'Telegram ID', key: 'telegram_id' },
                        {
                            title: '操作', render: function (r) {
                                return h('button', {
                                    type: 'button', class: 'v2ext-btn',
                                    onclick: function () { remove({ user_id: r.user_id, legacy_telegram: 1 }, '确定解除用户 #' + r.user_id + ' 的机器人 Telegram 绑定吗？（同时停止机器人通知）'); }
                                }, '解除');
                            }
                        }
                    ], legacy));
                }
            }).catch(function (e) { result.textContent = e.message; });
        }

        load();
    }
});
