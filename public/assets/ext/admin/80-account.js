/*
 * Area "account" (admin): 账户注销申请 — self-service deletion requests (#17).
 * API: /ext/account/deletion/{fetch,cancel,execute}. Settings live in "扩展设置"
 * (group "账户自助"). Values are rendered with V2Ext.h / textContent only.
 */
(function () {
    var ext = window.V2Ext;
    if (!ext) return;
    var h = ext.h;
    var STATUS = { 0: '冷静期中', 1: '已注销', 2: '已撤销' };
    var REASON = { login: '用户重新登录', user: '用户撤销', admin: '管理员撤销' };

    function fetchPage(params) {
        var qs = ext.encodeForm(params);
        return window.fetch((ext.config.apiBase || '') + '/ext/account/deletion/fetch' + (qs ? '?' + qs : ''), {
            headers: { authorization: ext.getAuth() }, credentials: 'include'
        }).then(function (res) {
            return res.json().then(function (json) {
                if (!res.ok) throw new Error((json && json.message) || ('HTTP ' + res.status));
                return json;
            });
        });
    }

    ext.register({
        id: 'account-deletion',
        title: '账户注销申请',
        order: 80,
        render: function (el) {
            var st = { current: 1, pageSize: 20, status: '0' };
            var filter = h('select', { style: { padding: '5px 8px', border: '1px solid #d1d5db', borderRadius: '4px' } },
                [['', '全部'], ['0', '冷静期中'], ['1', '已注销'], ['2', '已撤销']].map(function (o) {
                    return h('option', { value: o[0], selected: o[0] === st.status }, o[1]);
                }));
            var list = h('div');
            filter.addEventListener('change', function () { st.status = filter.value; st.current = 1; load(); });
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('p', { style: { marginTop: 0 } }, '用户自助注销为匿名化处理（邮箱改为 deleted-<id>@deleted.invalid、凭据重置、封禁、清除工单内容），订单与佣金记录保留。冷静期中的申请由定时任务 account:process-deletions 每小时执行；用户在冷静期内登录会自动撤销。'),
                h('label', null, '状态 ', filter)));
            el.appendChild(list);

            function act(path, row, question) {
                if (!window.confirm(question)) return;
                ext.api('POST', '/ext/account/deletion/' + path, { user_id: row.user_id }).then(function () {
                    ext.toast('已完成', 'success');
                    load();
                }).catch(function (e) { ext.toast(e.message, 'error'); });
            }

            function load() {
                list.textContent = '加载中...';
                var params = { current: st.current, pageSize: st.pageSize };
                if (st.status !== '') params.status = st.status;
                fetchPage(params).then(function (json) {
                    list.textContent = '';
                    list.appendChild(ext.table([
                        { title: '用户 ID', key: 'user_id' },
                        { title: '邮箱', key: 'email' },
                        { title: '状态', render: function (r) { return STATUS[r.status] || r.status; } },
                        { title: '申请时间', render: function (r) { return ext.fmtTime(r.requested_at); } },
                        { title: '计划执行', render: function (r) { return r.status === 0 ? ext.fmtTime(r.execute_at) : '-'; } },
                        {
                            title: '结果', render: function (r) {
                                if (r.status === 1) return '注销于 ' + ext.fmtTime(r.done_at);
                                if (r.status === 2) return (REASON[r.cancel_reason] || r.cancel_reason || '') + ' ' + ext.fmtTime(r.cancelled_at);
                                return '';
                            }
                        },
                        {
                            title: '操作', render: function (r) {
                                if (r.status !== 0) return '';
                                return h('span', null,
                                    h('button', { type: 'button', class: 'v2ext-btn', onclick: function () { act('cancel', r, '撤销用户 #' + r.user_id + ' 的注销申请？'); } }, '撤销'),
                                    h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-danger', onclick: function () { act('execute', r, '立即注销用户 #' + r.user_id + '？该操作不可恢复。'); } }, '立即执行'));
                            }
                        }
                    ], json.data || []));
                    var pages = Math.max(1, Math.ceil((json.total || 0) / st.pageSize));
                    list.appendChild(h('div', null,
                        h('button', { type: 'button', class: 'v2ext-btn', disabled: st.current <= 1, onclick: function () { st.current--; load(); } }, '上一页'),
                        h('span', null, ' 第 ' + st.current + ' / ' + pages + ' 页，共 ' + (json.total || 0) + ' 条 '),
                        h('button', { type: 'button', class: 'v2ext-btn', disabled: st.current >= pages, onclick: function () { st.current++; load(); } }, '下一页')));
                }).catch(function (e) { list.textContent = e.message; });
            }
            load();
        }
    });
})();
