/*
 * Area "audit" (admin): 操作审计日志 + 订阅访问日志 / 可疑用户.
 * API: /ext/audit/log/{fetch,detail,export}, /ext/audit/sub-log/{fetch,suspicious}.
 * All user-controlled values are rendered with V2Ext.h / textContent (never innerHTML).
 */
(function () {
    var ext = window.V2Ext;
    if (!ext) return;
    var h = ext.h;

    /** GET returning the whole JSON body ({data, total}); V2Ext.api only returns json.data. */
    function apiFull(path, params) {
        var clean = {};
        Object.keys(params || {}).forEach(function (k) {
            if (params[k] !== '' && params[k] !== null && params[k] !== undefined) clean[k] = params[k];
        });
        var qs = ext.encodeForm(clean);
        var url = (ext.config.apiBase || '') + path + (qs ? '?' + qs : '');
        return window.fetch(url, { headers: { authorization: ext.getAuth() }, credentials: 'include' }).then(function (res) {
            return res.json().then(function (json) {
                if (!res.ok) {
                    var msg = (json && (json.message || (json.errors && Object.values(json.errors)[0]))) || ('HTTP ' + res.status);
                    if (Array.isArray(msg)) msg = msg[0];
                    throw new Error(msg);
                }
                return json;
            });
        });
    }

    function input(name, placeholder, type, width) {
        return h('input', { name: name, type: type || 'text', placeholder: placeholder || '', style: { padding: '5px 8px', border: '1px solid #d1d5db', borderRadius: '4px', width: width || '150px' } });
    }

    function select(name, options) {
        return h('select', { name: name, style: { padding: '5px 8px', border: '1px solid #d1d5db', borderRadius: '4px' } },
            options.map(function (o) { return h('option', { value: o[0] }, o[1]); }));
    }

    function labeled(label, el) {
        return h('label', { style: { display: 'inline-flex', alignItems: 'center', gap: '4px', margin: '0 12px 8px 0' } }, h('span', { style: { color: '#6b7280' } }, label), el);
    }

    function values(container) {
        var out = {};
        Array.prototype.forEach.call(container.querySelectorAll('input[name],select[name]'), function (el) {
            out[el.name] = el.value.trim();
        });
        return out;
    }

    function pager(state, total, reload) {
        var pages = Math.max(1, Math.ceil(total / state.page_size));
        return h('div', { style: { display: 'flex', alignItems: 'center', gap: '8px' } },
            h('button', { type: 'button', class: 'v2ext-btn', disabled: state.current <= 1, onclick: function () { state.current--; reload(); } }, '上一页'),
            h('span', null, '第 ' + state.current + ' / ' + pages + ' 页，共 ' + total + ' 条'),
            h('button', { type: 'button', class: 'v2ext-btn', disabled: state.current >= pages, onclick: function () { state.current++; reload(); } }, '下一页'));
    }

    function statusTag(code) {
        var ok = code > 0 && code < 400;
        return h('span', { style: { color: ok ? '#16a34a' : '#dc2626', fontWeight: 600 } }, String(code || '-'));
    }

    function pre(text) {
        var el = h('pre', { style: { background: '#f9fafb', border: '1px solid #e5e7eb', padding: '10px', maxHeight: '50vh', overflow: 'auto', whiteSpace: 'pre-wrap', wordBreak: 'break-all', margin: 0 } });
        el.textContent = text;
        return el;
    }

    // ---------------------------------------------------------------- audit log
    function showDetail(id) {
        ext.api('GET', '/ext/audit/log/detail', { id: id }).then(function (row) {
            var params = row.params;
            var text = typeof params === 'string' ? params : JSON.stringify(params, null, 2);
            var rows = [
                ['ID', row.id],
                ['时间', ext.fmtTime(row.created_at)],
                ['管理员', (row.admin_email || '') + ' (#' + row.admin_id + ')'],
                ['请求', row.method + ' ' + row.path],
                ['动作', row.action],
                ['目标', row.target_type ? row.target_type + ' #' + row.target_id : (row.target_id || '-')],
                ['状态码', row.status_code],
                ['IP', row.ip || '-'],
                ['User-Agent', row.user_agent || '-']
            ];
            ext.modal('操作详情 #' + row.id, h('div', { style: { width: '720px', maxWidth: '86vw' } },
                ext.table([{ title: '字段', key: 0 }, { title: '值', key: 1 }], rows),
                h('div', { style: { fontWeight: 600, margin: '8px 0' } }, '请求参数（敏感字段已脱敏）'),
                pre(text)));
        }).catch(function (e) { ext.toast(e.message, 'error'); });
    }

    ext.register({
        id: 'audit-log',
        title: '操作审计日志',
        order: 30,
        render: function (el) {
            var state = { current: 1, page_size: 20, filters: {} };
            var filters = h('div', null,
                labeled('管理员', input('admin', '邮箱关键词或 ID')),
                labeled('关键词', input('keyword', '动作或路径，如 user/update')),
                labeled('目标ID', input('target_id', '如用户ID / 订单号', 'text', '130px')),
                labeled('方法', select('method', [['', '全部'], ['POST', 'POST'], ['PUT', 'PUT'], ['PATCH', 'PATCH'], ['DELETE', 'DELETE']])),
                labeled('结果', select('status', [['', '全部'], ['success', '成功 (<400)'], ['error', '失败 (>=400)']])),
                labeled('开始日期', input('date_from', '', 'date', '140px')),
                labeled('结束日期', input('date_to', '', 'date', '140px')));
            var listEl = h('div', null, '加载中...');
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('p', { style: { marginTop: 0, color: '#6b7280' } }, '记录所有后台非 GET 操作（敏感参数已脱敏，后台路径以 {admin} 代替）。保留天数可在「扩展设置」中配置。'),
                filters,
                h('div', null,
                    h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () { state.current = 1; state.filters = values(filters); load(); } }, '查询'),
                    h('button', { type: 'button', class: 'v2ext-btn', onclick: function () {
                        Array.prototype.forEach.call(filters.querySelectorAll('input,select'), function (i) { i.value = ''; });
                        state.current = 1; state.filters = {}; load();
                    } }, '重置'),
                    h('button', { type: 'button', class: 'v2ext-btn', onclick: exportCsv }, '导出 CSV'))));
            el.appendChild(listEl);

            function exportCsv() {
                var params = values(filters);
                Object.keys(params).forEach(function (k) { if (params[k] === '') delete params[k]; });
                ext.api('GET', '/ext/audit/log/export', params).then(function (res) {
                    if (res && res.__blob) ext.download('admin-audit-log.csv', res.__blob);
                    else ext.toast('导出失败', 'error');
                }).catch(function (e) { ext.toast(e.message, 'error'); });
            }

            function load() {
                listEl.textContent = '加载中...';
                var params = { current: state.current, page_size: state.page_size };
                Object.keys(state.filters).forEach(function (k) { params[k] = state.filters[k]; });
                apiFull('/ext/audit/log/fetch', params).then(function (json) {
                    listEl.innerHTML = '';
                    listEl.appendChild(ext.table([
                        { title: '时间', render: function (r) { return ext.fmtTime(r.created_at); } },
                        { title: '管理员', render: function (r) { return (r.admin_email || '-') + ' (#' + r.admin_id + ')'; } },
                        { title: '方法', key: 'method' },
                        { title: '动作', key: 'action' },
                        { title: '路径', key: 'path' },
                        { title: '目标', render: function (r) { return r.target_id ? (r.target_type ? r.target_type + ' #' : '#') + r.target_id : '-'; } },
                        { title: '状态', render: function (r) { return statusTag(r.status_code); } },
                        { title: 'IP', key: 'ip' },
                        { title: '操作', render: function (r) { return h('a', { href: 'javascript:;', onclick: function () { showDetail(r.id); } }, '详情'); } }
                    ], json.data || []));
                    listEl.appendChild(pager(state, json.total || 0, load));
                }).catch(function (e) { listEl.textContent = e.message; });
            }
            load();
        }
    });

    // ------------------------------------------------------- subscription logs
    ext.register({
        id: 'audit-sub-log',
        title: '订阅访问日志',
        order: 31,
        render: function (el) {
            // suspicious users
            var suspFilters = h('div', null,
                labeled('时间范围', select('hours', [['24', '最近 24 小时'], ['1', '最近 1 小时'], ['6', '最近 6 小时'], ['72', '最近 3 天'], ['168', '最近 7 天']])),
                labeled('至少不同 IP 数', input('min_ips', '2', 'number', '80px')),
                h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () { loadSuspicious(); } }, '刷新'));
            var suspEl = h('div', null, '加载中...');
            el.appendChild(h('h3', null, '可疑用户（按不同 IP 数排序）'));
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('p', { style: { marginTop: 0, color: '#6b7280' } }, '订阅链接被大量不同 IP 拉取，通常意味着链接被分享或泄露。可在「扩展设置」中开启自动检测（通知 / 自动重置）。'),
                suspFilters, suspEl));

            // logs
            var state = { current: 1, page_size: 20, filters: {} };
            var logFilters = h('div', null,
                labeled('用户ID', input('user_id', '', 'number', '100px')),
                labeled('邮箱', input('email', '邮箱关键词')),
                labeled('IP', input('ip', 'IP 前缀')),
                h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () { state.current = 1; state.filters = values(logFilters); loadLogs(); } }, '查询'));
            var logEl = h('div', null, '加载中...');
            el.appendChild(h('h3', null, '访问记录'));
            el.appendChild(h('div', { class: 'v2ext-card' }, logFilters, logEl));

            function showUser(userId) {
                logFilters.querySelector('[name=user_id]').value = userId;
                logFilters.querySelector('[name=email]').value = '';
                logFilters.querySelector('[name=ip]').value = '';
                state.current = 1; state.filters = values(logFilters);
                loadLogs();
                logEl.scrollIntoView({ behavior: 'smooth' });
            }

            function resetUser(row) {
                if (!window.confirm('确定重置用户 ' + (row.email || ('#' + row.user_id)) + ' 的订阅链接（UUID 与 Token）吗？用户需要重新导入订阅。')) return;
                ext.api('POST', '/user/resetSecret', { id: row.user_id }).then(function () {
                    ext.toast('已重置', 'success');
                }).catch(function (e) { ext.toast(e.message, 'error'); });
            }

            function loadSuspicious() {
                suspEl.textContent = '加载中...';
                var p = values(suspFilters);
                ext.api('GET', '/ext/audit/sub-log/suspicious', { hours: p.hours || 24, min_ips: p.min_ips || 2, limit: 50 }).then(function (rows) {
                    suspEl.innerHTML = '';
                    suspEl.appendChild(ext.table([
                        { title: '用户ID', key: 'user_id' },
                        { title: '邮箱', render: function (r) { return (r.email || '-') + (r.banned ? '（已封禁）' : ''); } },
                        { title: '不同 IP 数', render: function (r) { return h('b', { style: { color: r.distinct_ips >= 10 ? '#dc2626' : '#111' } }, String(r.distinct_ips)); } },
                        { title: '拉取次数', key: 'pulls' },
                        { title: '最后拉取', render: function (r) { return ext.fmtTime(r.last_at); } },
                        { title: '操作', render: function (r) {
                            return h('span', null,
                                h('a', { href: 'javascript:;', onclick: function () { showUser(r.user_id); } }, '查看记录'), ' | ',
                                h('a', { href: 'javascript:;', style: { color: '#dc2626' }, onclick: function () { resetUser(r); } }, '重置订阅'));
                        } }
                    ], rows || []));
                }).catch(function (e) { suspEl.textContent = e.message; });
            }

            function loadLogs() {
                logEl.textContent = '加载中...';
                var params = { current: state.current, page_size: state.page_size };
                Object.keys(state.filters).forEach(function (k) { params[k] = state.filters[k]; });
                apiFull('/ext/audit/sub-log/fetch', params).then(function (json) {
                    logEl.innerHTML = '';
                    logEl.appendChild(ext.table([
                        { title: '时间', render: function (r) { return ext.fmtTime(r.created_at); } },
                        { title: '用户', render: function (r) { return (r.email || '-') + ' (#' + r.user_id + ')'; } },
                        { title: 'IP', key: 'ip' },
                        { title: '客户端', key: 'client' },
                        { title: 'User-Agent', key: 'user_agent' }
                    ], json.data || []));
                    logEl.appendChild(pager(state, json.total || 0, loadLogs));
                }).catch(function (e) { logEl.textContent = e.message; });
            }

            loadSuspicious();
            loadLogs();
        }
    });
})();
