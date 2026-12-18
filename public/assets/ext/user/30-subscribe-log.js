/*
 * Area "audit" (user): 订阅访问记录 — the user's own recent subscription pulls
 * plus a button that calls the existing reset endpoint (GET /user/resetSecurity).
 * Values from the API are rendered with V2Ext.h / textContent only.
 */
V2Ext.register({
    id: 'subscribe-log',
    title: '订阅访问记录',
    order: 30,
    render: function (el, ext) {
        var h = ext.h;
        var summary = h('p', { style: { margin: '8px 0 0' } });
        var resultEl = h('div');
        var listEl = h('div', null, '加载中...');

        function resetLink() {
            if (!window.confirm('重置后旧的订阅链接将立即失效，所有设备都需要重新导入新的订阅链接。确定重置吗？')) return;
            ext.api('GET', '/user/resetSecurity').then(function (url) {
                ext.toast('订阅链接已重置', 'success');
                resultEl.innerHTML = '';
                var box = h('input', { type: 'text', readonly: true, style: { width: '100%', padding: '6px 8px', border: '1px solid #d1d5db', borderRadius: '4px' } });
                box.value = typeof url === 'string' ? url : '';
                resultEl.appendChild(h('div', { class: 'v2ext-field', style: { marginTop: '12px' } },
                    h('span', null, '新的订阅链接（请在客户端中重新导入，刷新页面后仪表盘也会显示新链接）'),
                    box,
                    h('div', null, h('button', { type: 'button', class: 'v2ext-btn', onclick: function () {
                        box.select();
                        try {
                            if (navigator.clipboard) navigator.clipboard.writeText(box.value);
                            else document.execCommand('copy');
                            ext.toast('已复制', 'success');
                        } catch (e) { ext.toast('复制失败，请手动复制', 'error'); }
                    } }, '复制'))));
            }).catch(function (e) { ext.toast(e.message, 'error'); });
        }

        el.appendChild(h('div', { class: 'v2ext-card' },
            h('p', { style: { marginTop: 0 } }, '以下是您的订阅链接最近被拉取的记录。如果出现您不认识的 IP 或客户端，说明订阅链接可能已经泄露，请立即重置订阅链接。'),
            h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-danger', onclick: resetLink }, '重置订阅链接'),
            summary,
            resultEl));
        el.appendChild(listEl);

        ext.api('GET', '/user/ext/subscribe-log/fetch', { limit: 100 }).then(function (data) {
            summary.textContent = '最近 24 小时内拉取过订阅的不同 IP 数：' + (data.distinct_ip_24h || 0);
            listEl.innerHTML = '';
            listEl.appendChild(ext.table([
                { title: '时间', render: function (r) { return ext.fmtTime(r.created_at); } },
                { title: 'IP', key: 'ip' },
                { title: '客户端', key: 'client' },
                { title: 'User-Agent', key: 'user_agent' }
            ], data.list || []));
        }).catch(function (e) { listEl.textContent = e.message; });
    }
});
