/*
 * Area "notify" (admin): Webhook 推送 — endpoints, test send, delivery log, redeliver.
 * API: /ext/webhook/{events,fetch,save,delete,test,deliveries,delivery,redeliver}.
 * Secrets are write-only (the API only returns has_secret). All values rendered via V2Ext.h / textContent.
 */
(function () {
    var ext = window.V2Ext;
    if (!ext) return;
    var h = ext.h;
    var STATUS = { 0: ['等待中', '#d97706'], 1: ['成功', '#16a34a'], 2: ['失败', '#dc2626'] };
    var eventsCache = null;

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

    function events() {
        if (eventsCache) return Promise.resolve(eventsCache);
        return ext.api('GET', '/ext/webhook/events').then(function (list) { eventsCache = list || []; return eventsCache; });
    }

    function eventTitle(name) {
        if (name === '*') return '全部事件';
        if (name === 'ext.webhook.test') return '测试推送';
        var found = (eventsCache || []).filter(function (e) { return e.name === name; })[0];
        return found ? found.title + ' (' + name + ')' : name;
    }

    function statusTag(status) {
        var s = STATUS[status] || ['-', '#6b7280'];
        return h('span', { style: { color: s[1], fontWeight: 600 } }, s[0]);
    }

    function pre(text) {
        var el = h('pre', { style: { background: '#f9fafb', border: '1px solid #e5e7eb', padding: '10px', maxHeight: '40vh', overflow: 'auto', whiteSpace: 'pre-wrap', wordBreak: 'break-all', margin: 0 } });
        el.textContent = text;
        return el;
    }

    function input(name, value, attrs) {
        var el = h('input', Object.assign({ name: name, type: 'text', style: { width: '100%', padding: '6px 8px', border: '1px solid #d1d5db', borderRadius: '4px', boxSizing: 'border-box' } }, attrs || {}));
        el.value = value === undefined || value === null ? '' : value;
        return el;
    }

    function field(label, el, help) {
        return h('label', { class: 'v2ext-field' }, h('span', null, label), el, help ? h('small', null, help) : null);
    }

    function randomSecret() {
        var bytes = new Uint8Array(24);
        (window.crypto || window.msCrypto).getRandomValues(bytes);
        return Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    }

    function editEndpoint(row, done) {
        events().then(function (list) {
            row = row || { events: ['*'], enabled: 1 };
            var name = input('name', row.name, { placeholder: '如：CRM、Discord 机器人' });
            var url = input('url', row.url, { placeholder: 'https://example.com/v2board-webhook' });
            var secret = input('secret', '', { type: 'text', placeholder: row.id ? '留空则不修改' : '至少 16 位' });
            var secretNote = h('small', null, row.id ? (row.has_secret ? '已设置密钥（不会显示）。留空保持不变，填写则替换。' : '') : '用于 HMAC-SHA256 签名，请妥善保存：保存后无法再次查看。');
            var gen = h('button', { type: 'button', class: 'v2ext-btn', onclick: function () { secret.value = randomSecret(); } }, '随机生成');
            var enabled = h('input', { type: 'checkbox', checked: !!row.enabled });
            var selected = (row.events || []).slice();
            var boxes = [];
            function eventBox(name, title) {
                var cb = h('input', { type: 'checkbox', value: name, checked: selected.indexOf(name) !== -1 });
                boxes.push(cb);
                return h('label', { style: { display: 'inline-flex', alignItems: 'center', gap: '4px', margin: '0 14px 6px 0' } }, cb, h('span', null, title));
            }
            var eventsEl = h('div', null, eventBox('*', '全部事件（含以后新增的）'), h('br'),
                list.map(function (e) { return eventBox(e.name, e.title + ' · ' + e.name); }));
            var m;
            var save = h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () {
                var data = {
                    name: name.value.trim(), url: url.value.trim(), enabled: enabled.checked ? 1 : 0,
                    events: boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; })
                };
                if (row.id) data.id = row.id;
                if (secret.value) data.secret = secret.value;
                if (!data.events.length) { ext.toast('请至少选择一个事件', 'error'); return; }
                ext.api('POST', '/ext/webhook/save', data).then(function () {
                    ext.toast('已保存', 'success');
                    m.close();
                    done();
                }).catch(function (e) { ext.toast(e.message, 'error'); });
            } }, '保存');
            m = ext.modal(row.id ? '编辑 Webhook #' + row.id : '新建 Webhook', h('div', { style: { width: '640px', maxWidth: '86vw' } },
                field('名称', name),
                field('推送地址', url, '仅支持 http / https。默认拒绝内网、回环等地址（可在「扩展设置 → Webhook 推送」中允许）。'),
                h('label', { class: 'v2ext-field' }, h('span', null, '签名密钥'), h('div', { style: { display: 'flex', gap: '8px' } }, secret, gen), secretNote),
                h('div', { class: 'v2ext-field' }, h('span', null, '订阅事件'), eventsEl),
                h('label', { style: { display: 'inline-flex', alignItems: 'center', gap: '6px', margin: '4px 0 12px' } }, enabled, h('span', null, '启用')),
                h('div', null, save)));
        }).catch(function (e) { ext.toast(e.message, 'error'); });
    }

    function showDelivery(id, reload) {
        ext.api('GET', '/ext/webhook/delivery', { id: id }).then(function (d) {
            var rows = [
                ['ID', d.id],
                ['事件', eventTitle(d.event)],
                ['状态', statusTag(d.status)],
                ['尝试次数', d.attempts],
                ['响应状态码', d.response_code || '-'],
                ['耗时', (d.duration_ms || 0) + ' ms'],
                ['错误', d.error || '-'],
                ['下次重试', d.next_retry_at ? ext.fmtTime(d.next_retry_at) : '-'],
                ['重新投递自', d.redelivery_of ? '#' + d.redelivery_of : '-'],
                ['创建时间', ext.fmtTime(d.created_at)],
                ['更新时间', ext.fmtTime(d.updated_at)]
            ];
            var m;
            m = ext.modal('投递详情 #' + d.id, h('div', { style: { width: '760px', maxWidth: '86vw' } },
                ext.table([{ title: '字段', key: 0 }, { title: '值', key: 1 }], rows),
                h('div', { style: { fontWeight: 600, margin: '8px 0' } }, '请求体'),
                pre(d.request_body || ''),
                h('div', { style: { fontWeight: 600, margin: '8px 0' } }, '响应内容（最多 2000 字符）'),
                pre(d.response_body || ''),
                h('div', { style: { marginTop: '12px' } }, h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () {
                    redeliver(d.id, function () { m.close(); if (reload) reload(); });
                } }, '重新投递'))));
        }).catch(function (e) { ext.toast(e.message, 'error'); });
    }

    function redeliver(id, done) {
        if (!window.confirm('将以相同的事件与数据创建一次新的投递（新的投递 ID 与签名），确定吗？')) return;
        ext.api('POST', '/ext/webhook/redeliver', { id: id }).then(function (d) {
            ext.toast('已加入投递队列 #' + d.id, 'success');
            if (done) done();
        }).catch(function (e) { ext.toast(e.message, 'error'); });
    }

    function deliveriesPanel(state) {
        var wrap = h('div');
        var filters = h('div', { style: { marginBottom: '8px' } });
        var listEl = h('div', null, '加载中...');
        var endpointSel = h('select', { style: { padding: '5px 8px', border: '1px solid #d1d5db', borderRadius: '4px' } });
        var eventSel = h('select', { style: { padding: '5px 8px', border: '1px solid #d1d5db', borderRadius: '4px' } });
        var statusSel = h('select', { style: { padding: '5px 8px', border: '1px solid #d1d5db', borderRadius: '4px' } },
            [['', '全部状态'], ['0', '等待中'], ['1', '成功'], ['2', '失败']].map(function (o) { return h('option', { value: o[0] }, o[1]); }));
        filters.appendChild(endpointSel);
        filters.appendChild(document.createTextNode(' '));
        filters.appendChild(eventSel);
        filters.appendChild(document.createTextNode(' '));
        filters.appendChild(statusSel);
        filters.appendChild(document.createTextNode(' '));
        filters.appendChild(h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () { state.current = 1; load(); } }, '查询'));
        wrap.appendChild(filters);
        wrap.appendChild(listEl);

        function setOptions(sel, options, value) {
            sel.innerHTML = '';
            options.forEach(function (o) { sel.appendChild(h('option', { value: o[0], selected: String(o[0]) === String(value || '') }, o[1])); });
        }

        function load() {
            listEl.textContent = '加载中...';
            var params = { current: state.current, page_size: 20, endpoint_id: endpointSel.value, event: eventSel.value, status: statusSel.value };
            apiFull('/ext/webhook/deliveries', params).then(function (json) {
                listEl.innerHTML = '';
                listEl.appendChild(ext.table([
                    { title: 'ID', key: 'id' },
                    { title: '时间', render: function (r) { return ext.fmtTime(r.created_at); } },
                    { title: 'Webhook', render: function (r) { var e = state.endpoints[r.endpoint_id]; return e ? (e.name || e.url) : '#' + r.endpoint_id; } },
                    { title: '事件', render: function (r) { return eventTitle(r.event); } },
                    { title: '状态', render: function (r) { return statusTag(r.status); } },
                    { title: '次数', key: 'attempts' },
                    { title: '状态码', render: function (r) { return r.response_code ? String(r.response_code) : '-'; } },
                    { title: '错误', render: function (r) { return r.error || ''; } },
                    { title: '操作', render: function (r) {
                        return h('span', null,
                            h('a', { href: 'javascript:;', onclick: function () { showDelivery(r.id, load); } }, '详情'), ' ',
                            h('a', { href: 'javascript:;', onclick: function () { redeliver(r.id, load); } }, '重新投递'));
                    } }
                ], json.data || []));
                var total = json.total || 0;
                var pages = Math.max(1, Math.ceil(total / 20));
                listEl.appendChild(h('div', { style: { display: 'flex', alignItems: 'center', gap: '8px' } },
                    h('button', { type: 'button', class: 'v2ext-btn', disabled: state.current <= 1, onclick: function () { state.current--; load(); } }, '上一页'),
                    h('span', null, '第 ' + state.current + ' / ' + pages + ' 页，共 ' + total + ' 条'),
                    h('button', { type: 'button', class: 'v2ext-btn', disabled: state.current >= pages, onclick: function () { state.current++; load(); } }, '下一页')));
            }).catch(function (e) { listEl.textContent = e.message; });
        }

        return {
            el: wrap,
            refresh: function (endpointId) {
                var endpointOptions = [['', '全部 Webhook']];
                Object.keys(state.endpoints).forEach(function (id) { var e = state.endpoints[id]; endpointOptions.push([id, (e.name || e.url) + ' #' + id]); });
                setOptions(endpointSel, endpointOptions, endpointId !== undefined ? endpointId : endpointSel.value);
                var eventOptions = [['', '全部事件'], ['ext.webhook.test', '测试推送']];
                (eventsCache || []).forEach(function (e) { eventOptions.push([e.name, e.title]); });
                setOptions(eventSel, eventOptions, eventSel.value);
                state.current = 1;
                load();
            }
        };
    }

    ext.register({
        id: 'webhook',
        title: 'Webhook 推送',
        order: 90,
        render: function (el) {
            var state = { current: 1, endpoints: {} };
            var listEl = h('div', null, '加载中...');
            var deliveries = deliveriesPanel(state);

            el.appendChild(h('div', { class: 'v2ext-card' },
                h('p', { style: { marginTop: 0, color: '#6b7280' } }, '事件发生时向以下地址 POST JSON：{"id","event","created_at","data"}。请求头 X-V2board-Event、X-V2board-Delivery、X-V2board-Timestamp，签名 X-V2board-Signature: sha256=HMAC_SHA256(密钥, 时间戳 + "." + 原始请求体)。返回 2xx 视为成功，否则按 10 秒、1 分钟、5 分钟、30 分钟……重试。'),
                h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () { editEndpoint(null, loadEndpoints); } }, '新建 Webhook')));
            el.appendChild(listEl);
            el.appendChild(h('h3', null, '投递日志'));
            el.appendChild(h('div', { class: 'v2ext-card' }, deliveries.el));

            function test(row) {
                ext.toast('正在发送测试推送...', 'info');
                ext.api('POST', '/ext/webhook/test', { id: row.id }).then(function (d) {
                    if (d.status === 1) ext.toast('测试成功：HTTP ' + d.response_code, 'success');
                    else ext.toast('测试失败：' + (d.error || ('HTTP ' + d.response_code)), 'error');
                    loadEndpoints();
                }).catch(function (e) { ext.toast(e.message, 'error'); });
            }

            function remove(row) {
                if (!window.confirm('确定删除 Webhook「' + (row.name || row.url) + '」及其全部投递日志吗？')) return;
                ext.api('POST', '/ext/webhook/delete', { id: row.id }).then(function () {
                    ext.toast('已删除', 'success');
                    loadEndpoints();
                }).catch(function (e) { ext.toast(e.message, 'error'); });
            }

            function loadEndpoints() {
                events().then(function () {
                    return ext.api('GET', '/ext/webhook/fetch');
                }).then(function (rows) {
                    state.endpoints = {};
                    (rows || []).forEach(function (r) { state.endpoints[r.id] = r; });
                    listEl.innerHTML = '';
                    listEl.appendChild(ext.table([
                        { title: 'ID', key: 'id' },
                        { title: '名称', render: function (r) { return r.name || '-'; } },
                        { title: '地址', key: 'url' },
                        { title: '事件', render: function (r) { return (r.events || []).map(eventTitle).join('，'); } },
                        { title: '状态', render: function (r) { return h('span', { style: { color: r.enabled ? '#16a34a' : '#6b7280' } }, r.enabled ? '启用' : '停用'); } },
                        { title: '最近投递', render: function (r) {
                            var d = r.last_delivery;
                            if (!d) return '-';
                            return h('span', null, statusTag(d.status), ' ', (d.response_code ? String(d.response_code) + ' · ' : '') + ext.fmtTime(d.created_at));
                        } },
                        { title: '24h 失败', render: function (r) { return h('span', { style: { color: r.failed_24h ? '#dc2626' : '' } }, String(r.failed_24h || 0)); } },
                        { title: '操作', render: function (r) {
                            return h('span', null,
                                h('a', { href: 'javascript:;', onclick: function () { editEndpoint(r, loadEndpoints); } }, '编辑'), ' ',
                                h('a', { href: 'javascript:;', onclick: function () { test(r); } }, '测试'), ' ',
                                h('a', { href: 'javascript:;', onclick: function () { deliveries.refresh(String(r.id)); } }, '日志'), ' ',
                                h('a', { href: 'javascript:;', style: { color: '#dc2626' }, onclick: function () { remove(r); } }, '删除'));
                        } }
                    ], rows || []));
                    deliveries.refresh();
                }).catch(function (e) { listEl.textContent = e.message; });
            }
            loadEndpoints();
        }
    });
})();
