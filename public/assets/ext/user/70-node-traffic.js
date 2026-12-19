/*
 * Area "nodes" (user): 分节点流量 — my traffic per node for a date range, by day or month.
 * API: GET /user/ext/node-traffic/fetch?period=day|month&start=Y-m-d&end=Y-m-d
 * Hidden when the admin turns off node_user_stat_user_visible (publicConfig.nodes.user_traffic).
 * Values from the API are rendered with V2Ext.h / textContent only.
 */
V2Ext.register({
    id: 'node-traffic',
    title: '分节点流量',
    order: 70,
    visible: function () {
        var c = (V2Ext.config.publicConfig || {}).nodes || {};
        return c.user_traffic !== false;
    },
    render: function (el, ext) {
        var h = ext.h;
        function p(n) { return n < 10 ? '0' + n : String(n); }
        function ymd(d) { return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()); }
        var now = new Date();
        var style = { padding: '5px 8px', border: '1px solid #d1d5db', borderRadius: '4px' };
        var period = h('select', { style: style }, h('option', { value: 'day' }, '按日'), h('option', { value: 'month' }, '按月'));
        var start = h('input', { type: 'date', style: style });
        var end = h('input', { type: 'date', style: style });
        start.value = ymd(new Date(now.getTime() - 29 * 86400000));
        end.value = ymd(now);
        period.addEventListener('change', function () {
            if (period.value === 'month') start.value = ymd(new Date(now.getFullYear(), now.getMonth() - 5, 1));
            else start.value = ymd(new Date(now.getTime() - 29 * 86400000));
            end.value = ymd(now);
            load();
        });
        var result = h('div', null, '加载中...');
        el.appendChild(h('div', { class: 'v2ext-card' },
            h('p', { style: { marginTop: 0 } }, '查看您在各个节点上使用的流量。计费流量 = (上行 + 下行) × 节点倍率，即实际从套餐中扣除的流量。'),
            h('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '8px', alignItems: 'center' } },
                period, start, h('span', null, '至'), end,
                h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: load }, '查询'))));
        el.appendChild(result);

        function bars(nodes) {
            var max = Math.max.apply(null, nodes.map(function (n) { return n.charged; }).concat([1]));
            return h('div', null, nodes.map(function (n) {
                return h('div', { style: { margin: '8px 0' } },
                    h('div', { style: { display: 'flex', justifyContent: 'space-between', fontSize: '13px', gap: '8px' } },
                        h('span', null, n.name || '已下线节点'),
                        h('span', { style: { color: '#6b7280' } }, '计费 ' + ext.fmtBytes(n.charged) + '（实际 ' + ext.fmtBytes(n.total) + '）')),
                    h('div', { style: { background: '#f3f4f6', borderRadius: '3px', height: '8px' } },
                        h('div', { style: { background: '#2563eb', borderRadius: '3px', height: '8px', width: (n.charged / max * 100).toFixed(1) + '%' } })));
            }));
        }

        function load() {
            result.textContent = '加载中...';
            ext.api('GET', '/user/ext/node-traffic/fetch', { period: period.value, start: start.value, end: end.value }).then(function (data) {
                result.innerHTML = '';
                var t = data.total || {};
                result.appendChild(h('p', null, data.start + ' 至 ' + data.end + '：计费流量 ' + ext.fmtBytes(t.charged || 0) +
                    '，实际流量 ' + ext.fmtBytes(t.total || 0) + '（上行 ' + ext.fmtBytes(t.u || 0) + '，下行 ' + ext.fmtBytes(t.d || 0) + '）'));
                if (!data.nodes.length) {
                    result.appendChild(h('div', { class: 'v2ext-empty' }, '该时间段内没有流量记录'));
                    return;
                }
                result.appendChild(bars(data.nodes));
                var names = {};
                data.nodes.forEach(function (n) { names[n.server_type + ':' + n.server_id] = n.name || '已下线节点'; });
                result.appendChild(h('h4', { style: { margin: '14px 0 6px' } }, data.period === 'month' ? '按月明细' : '按日明细'));
                result.appendChild(ext.table([
                    { title: data.period === 'month' ? '月份' : '日期', key: 'date' },
                    { title: '节点', render: function (r) { return names[r.server_type + ':' + r.server_id]; } },
                    { title: '上行', render: function (r) { return ext.fmtBytes(r.u); } },
                    { title: '下行', render: function (r) { return ext.fmtBytes(r.d); } },
                    { title: '计费流量', render: function (r) { return ext.fmtBytes(r.charged); } }
                ], data.rows));
            }).catch(function (e) { result.textContent = e.message; });
        }
        load();
    }
});
