/*
 * Area "rbac / bulk ops" (admin): 批量用户操作 by the admin user filter.
 * Flow: build filter -> 预览 (count + sample) -> 执行 (sends expected_count = previewed count;
 * the server refuses if the match changed) -> result summary; history of past jobs.
 * API: /ext/bulk/preview, /ext/bulk/execute, /ext/bulk/job/{fetch,detail}.
 */
(function () {
    var ext = window.V2Ext;
    if (!ext) return;
    var h = ext.h;

    var KEYS = [
        ['email', '邮箱'], ['id', '用户ID'], ['plan_id', '订阅计划ID（null=无）'], ['expired_at', '到期时间(时间戳)'],
        ['transfer_enable', '总流量(GB)'], ['d', '下行流量(GB)'], ['device_limit', '设备数限制'], ['banned', '是否封禁(0/1)'],
        ['invite_user_id', '邀请人ID'], ['invite_by_email', '邀请人邮箱'], ['remarks', '备注'], ['uuid', 'UUID'], ['token', '订阅Token'], ['is_admin', '是否管理员(0/1)']
    ];
    var CONDITIONS = ['=', '!=', '>', '>=', '<', '<=', '模糊'];
    var ACTIONS = {
        extend_expiry: { label: '延长到期时间', fields: [
            { name: 'days', label: '天数（可为负数）', type: 'number', value: 30 },
            { name: 'from_now_if_expired', label: '已过期的用户从现在起算', type: 'checkbox', value: 1 }] },
        add_traffic: { label: '增加流量', fields: [{ name: 'gb', label: '流量 GB（可为负数，最低为 0）', type: 'number', value: 10 }] },
        change_plan: { label: '更换订阅计划（同时更换权限组）', fields: [
            { name: 'plan_id', label: '订阅计划', type: 'plan' },
            { name: 'apply_plan_traffic', label: '流量重置为计划流量', type: 'checkbox', value: 0 },
            { name: 'apply_plan_limits', label: '设备数 / 限速改为计划设置', type: 'checkbox', value: 0 }] },
        balance: { label: '设置 / 调整余额', fields: [
            { name: 'mode', label: '方式', type: 'select', options: [['adjust', '调整（增减）'], ['set', '设置为']] },
            { name: 'amount_yuan', label: '金额（元，调整可为负数）', type: 'number', value: '' }] },
        send_mail: { label: '发送邮件', fields: [
            { name: 'subject', label: '主题', type: 'text' }, { name: 'content', label: '内容', type: 'textarea' }] },
        send_telegram: { label: '发送 Telegram 消息（仅已绑定用户）', fields: [{ name: 'message', label: '消息（Markdown）', type: 'textarea' }] }
    };

    function inputStyle(width) { return { padding: '5px 8px', border: '1px solid #d1d5db', borderRadius: '4px', width: width || 'auto' }; }

    /** Flat form keys (filter[0][key]=...) so PHP parses an indexed list of objects. */
    function filterPayload(rows) {
        var out = {};
        rows.forEach(function (r, i) {
            out['filter[' + i + '][key]'] = r.key;
            out['filter[' + i + '][condition]'] = r.condition;
            out['filter[' + i + '][value]'] = r.value;
        });
        return out;
    }

    function apiFull(path, params) {
        var qs = ext.encodeForm(params || {});
        return window.fetch((ext.config.apiBase || '') + path + (qs ? '?' + qs : ''), { headers: { authorization: ext.getAuth() }, credentials: 'include' })
            .then(function (res) {
                return res.json().then(function (json) {
                    if (!res.ok) throw new Error((json && json.message) || ('HTTP ' + res.status));
                    return json;
                });
            });
    }

    function summary(job) {
        var s = job.summary || {};
        var reasons = Object.keys(s.skipped_reasons || {}).map(function (k) { return k + ' × ' + s.skipped_reasons[k]; });
        return h('div', { class: 'v2ext-card' },
            h('div', null, h('b', null, (job.action_label || job.action) + ' #' + job.id), ' — 状态 ', job.status),
            h('div', null, '匹配 ' + job.matched + '，成功 ' + job.succeeded + '，跳过 ' + job.skipped + '，失败 ' + job.failed +
                (s.duration_ms != null ? '，耗时 ' + s.duration_ms + ' ms' : '')),
            reasons.length ? h('div', null, '跳过原因：' + reasons.join('；')) : null,
            (s.errors || []).length ? h('div', { style: { color: '#dc2626' } }, '错误：', (s.errors || []).map(function (e) {
                return h('div', null, (e.user_id ? '#' + e.user_id + ' ' : '') + e.error);
            })) : null);
    }

    ext.register({
        id: 'bulk-users',
        title: '批量用户操作',
        order: 62,
        visible: function () { return !ext.rbac || !ext.rbac.me() || ext.rbac.grants('ext.bulk.read'); },
        render: function (el) {
            var filters = [];
            var previewed = null; // {count, signature}
            var filterBox = h('div');
            var actionSel = h('select', { style: inputStyle() }, Object.keys(ACTIONS).map(function (k) { return h('option', { value: k }, ACTIONS[k].label); }));
            var paramsBox = h('div', { style: { margin: '8px 0' } });
            var previewEl = h('div');
            var resultEl = h('div');
            var execBtn = h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-danger', disabled: true, onclick: execute }, '执行');
            var plans = [];

            el.appendChild(h('p', { style: { marginTop: 0, color: '#6b7280' } },
                '按条件筛选用户后批量操作（条件格式与用户管理的筛选相同，多个条件为“且”）。先预览匹配人数，执行时若人数已变化需重新预览。余额变更会逐个记录（reason=bulk_adjust）。'));
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('div', { style: { fontWeight: 600, marginBottom: '6px' } }, '筛选条件（不填则为全部用户）'),
                filterBox,
                h('button', { type: 'button', class: 'v2ext-btn', onclick: function () { filters.push({ key: 'email', condition: '模糊', value: '' }); invalidate(); drawFilters(); } }, '+ 添加条件')));
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('div', null, h('span', { style: { fontWeight: 600, marginRight: '8px' } }, '操作'), actionSel),
                paramsBox,
                h('div', null,
                    h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: preview }, '预览'), ' ', execBtn),
                previewEl));
            el.appendChild(resultEl);
            el.appendChild(h('h3', null, '执行记录'));
            var jobsEl = h('div', null, '加载中...');
            el.appendChild(jobsEl);

            actionSel.addEventListener('change', function () { invalidate(); drawParams(); });

            function invalidate() { previewed = null; execBtn.disabled = true; previewEl.innerHTML = ''; }

            function drawFilters() {
                filterBox.innerHTML = '';
                filters.forEach(function (f, i) {
                    var key = h('select', { style: inputStyle(), onchange: function () { f.key = key.value; invalidate(); } },
                        KEYS.map(function (k) { return h('option', { value: k[0], selected: k[0] === f.key }, k[1]); }));
                    var cond = h('select', { style: inputStyle(), onchange: function () { f.condition = cond.value; invalidate(); } },
                        CONDITIONS.map(function (c) { return h('option', { value: c, selected: c === f.condition }, c); }));
                    var val = h('input', { type: 'text', value: f.value, style: inputStyle('220px'), oninput: function () { f.value = val.value; invalidate(); } });
                    filterBox.appendChild(h('div', { style: { display: 'flex', gap: '6px', marginBottom: '6px' } }, key, cond, val,
                        h('button', { type: 'button', class: 'v2ext-btn', onclick: function () { filters.splice(i, 1); invalidate(); drawFilters(); } }, '删除')));
                });
            }

            function drawParams() {
                paramsBox.innerHTML = '';
                ACTIONS[actionSel.value].fields.forEach(function (f) {
                    var input;
                    if (f.type === 'checkbox') {
                        input = h('input', { type: 'checkbox', name: f.name, checked: !!f.value });
                    } else if (f.type === 'select') {
                        input = h('select', { name: f.name, style: inputStyle() }, f.options.map(function (o) { return h('option', { value: o[0] }, o[1]); }));
                    } else if (f.type === 'plan') {
                        input = h('select', { name: f.name, style: inputStyle() }, plans.map(function (p) { return h('option', { value: p.id }, p.name + ' (#' + p.id + ')'); }));
                    } else if (f.type === 'textarea') {
                        input = h('textarea', { name: f.name, rows: 4, style: inputStyle('420px') });
                    } else {
                        input = h('input', { type: f.type, name: f.name, value: f.value == null ? '' : f.value, style: inputStyle('160px') });
                    }
                    input.addEventListener('change', invalidate);
                    input.addEventListener('input', invalidate);
                    paramsBox.appendChild(h('label', { style: { display: 'flex', alignItems: 'center', gap: '6px', margin: '4px 0' } },
                        h('span', { style: { width: '220px', color: '#6b7280' } }, f.label), input));
                });
            }

            function params() {
                var out = {};
                ACTIONS[actionSel.value].fields.forEach(function (f) {
                    var input = paramsBox.querySelector('[name="' + f.name + '"]');
                    if (!input) return;
                    if (f.type === 'checkbox') out['params[' + f.name + ']'] = input.checked ? 1 : 0;
                    else if (f.name === 'amount_yuan') out['params[amount]'] = Math.round(parseFloat(input.value || '0') * 100);
                    else out['params[' + f.name + ']'] = input.value;
                });
                return out;
            }

            function payload(extra) {
                var data = filterPayload(filters.filter(function (f) { return String(f.value).trim() !== ''; }));
                data.action = actionSel.value;
                var p = params();
                Object.keys(p).forEach(function (k) { data[k] = p[k]; });
                Object.keys(extra || {}).forEach(function (k) { data[k] = extra[k]; });
                return data;
            }

            function preview() {
                previewEl.textContent = '统计中...';
                var data = payload();
                ext.api('POST', '/ext/bulk/preview', data).then(function (res) {
                    previewed = { count: res.count, signature: JSON.stringify(data) };
                    execBtn.disabled = res.count === 0;
                    previewEl.innerHTML = '';
                    previewEl.appendChild(h('div', { style: { marginTop: '8px' } },
                        h('b', null, '匹配 ' + res.count + ' 个用户'),
                        res.sample && res.sample.length ? h('div', { style: { color: '#6b7280' } }, '示例：' + res.sample.map(function (u) { return u.email + ' (#' + u.id + ')'; }).join('，') + (res.count > res.sample.length ? ' …' : '')) : null));
                }).catch(function (e) { previewed = null; execBtn.disabled = true; previewEl.textContent = e.message; });
            }

            function execute() {
                var data = payload();
                if (!previewed || previewed.signature !== JSON.stringify(data)) { ext.toast('条件或参数已修改，请重新预览', 'error'); invalidate(); return; }
                if (!window.confirm('确定对 ' + previewed.count + ' 个用户执行「' + ACTIONS[actionSel.value].label + '」？此操作不可撤销。')) return;
                execBtn.disabled = true;
                resultEl.textContent = '执行中，请勿关闭页面...';
                ext.api('POST', '/ext/bulk/execute', payload({ expected_count: previewed.count })).then(function (job) {
                    resultEl.innerHTML = '';
                    resultEl.appendChild(summary(job));
                    ext.toast('已完成', 'success');
                    invalidate();
                    loadJobs(1);
                }).catch(function (e) { resultEl.textContent = e.message; execBtn.disabled = false; });
            }

            var page = 1;
            function loadJobs(p) {
                page = p || page;
                apiFull('/ext/bulk/job/fetch', { current: page, page_size: 10 }).then(function (json) {
                    jobsEl.innerHTML = '';
                    jobsEl.appendChild(ext.table([
                        { title: 'ID', key: 'id' },
                        { title: '时间', render: function (r) { return ext.fmtTime(r.created_at); } },
                        { title: '管理员', render: function (r) { return r.admin_email + ' (#' + r.admin_id + ')'; } },
                        { title: '操作', render: function (r) { return ACTIONS[r.action] ? ACTIONS[r.action].label : r.action; } },
                        { title: '结果', render: function (r) { return r.status + '：匹配 ' + r.matched + ' / 成功 ' + r.succeeded + ' / 跳过 ' + r.skipped + ' / 失败 ' + r.failed; } },
                        { title: '', render: function (r) { return h('a', { href: 'javascript:;', onclick: function () {
                            ext.api('GET', '/ext/bulk/job/detail', { id: r.id }).then(function (job) {
                                var pre = h('pre', { style: { whiteSpace: 'pre-wrap', background: '#f9fafb', padding: '8px', maxHeight: '40vh', overflow: 'auto' } });
                                pre.textContent = JSON.stringify({ filter: job.filter, params: job.params }, null, 2);
                                ext.modal('执行记录 #' + job.id, h('div', { style: { width: '640px', maxWidth: '86vw' } }, summary(job), pre));
                            }).catch(function (e) { ext.toast(e.message, 'error'); });
                        } }, '详情'); } }
                    ], json.data || []));
                    var pages = Math.max(1, Math.ceil((json.total || 0) / 10));
                    jobsEl.appendChild(h('div', null,
                        h('button', { type: 'button', class: 'v2ext-btn', disabled: page <= 1, onclick: function () { loadJobs(page - 1); } }, '上一页'),
                        ' 第 ' + page + ' / ' + pages + ' 页 ',
                        h('button', { type: 'button', class: 'v2ext-btn', disabled: page >= pages, onclick: function () { loadJobs(page + 1); } }, '下一页')));
                }).catch(function (e) { jobsEl.textContent = e.message; });
            }

            drawFilters();
            drawParams();
            ext.api('GET', '/plan/fetch').then(function (list) { plans = list || []; drawParams(); }).catch(function () { });
            loadJobs(1);
        }
    });
})();
