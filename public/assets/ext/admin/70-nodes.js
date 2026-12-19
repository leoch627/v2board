/*
 * Area "nodes" (admin): 节点监控（状态 / 负载趋势 / 告警静音与阈值）、用户分节点流量、节点批量管理（批量修改 / 导出 / 导入）.
 * API: /ext/nodes/{overview,load,traffic,top-users,mute,thresholds,check,user-traffic,bulk-update,export,import}
 * Charts are plain SVG drawn here (no chart library). Values from the API are rendered with
 * V2Ext.h / textContent only (never innerHTML).
 */
(function () {
    var ext = window.V2Ext;
    if (!ext) return;
    var h = ext.h;
    var SVG_NS = 'http://www.w3.org/2000/svg';
    var TYPES = ['shadowsocks', 'vmess', 'trojan', 'tuic', 'hysteria', 'vless', 'anytls', 'v2node'];
    var COLORS = { cpu: '#2563eb', mem: '#16a34a', disk: '#d97706', swap: '#9333ea', u: '#0ea5e9', d: '#6366f1' };

    // ------------------------------------------------------------- helpers
    function s(tag, attrs) {
        var el = document.createElementNS(SVG_NS, tag);
        Object.keys(attrs || {}).forEach(function (k) { el.setAttribute(k, attrs[k]); });
        for (var i = 2; i < arguments.length; i++) {
            var c = arguments[i];
            if (c === null || c === undefined) continue;
            el.appendChild(typeof c === 'string' || typeof c === 'number' ? document.createTextNode(String(c)) : c);
        }
        return el;
    }

    function input(name, placeholder, type, width) {
        return h('input', { name: name, type: type || 'text', placeholder: placeholder || '', style: { padding: '5px 8px', border: '1px solid #d1d5db', borderRadius: '4px', width: width || '150px' } });
    }

    function select(name, options, value) {
        var el = h('select', { name: name, style: { padding: '5px 8px', border: '1px solid #d1d5db', borderRadius: '4px' } },
            options.map(function (o) { return h('option', { value: o[0] }, o[1]); }));
        if (value !== undefined) el.value = value;
        return el;
    }

    function labeled(label, el) {
        return h('label', { style: { display: 'inline-flex', alignItems: 'center', gap: '4px', margin: '0 12px 8px 0' } }, h('span', { style: { color: '#6b7280' } }, label), el);
    }

    function btn(text, onclick, kind) {
        return h('button', { type: 'button', class: 'v2ext-btn' + (kind ? ' v2ext-btn-' + kind : ''), onclick: onclick }, text);
    }

    function pct(v) {
        return v === null || v === undefined ? '-' : (Math.round(v * 10) / 10) + '%';
    }

    function ago(ts, now) {
        if (!ts) return '从未';
        var d = Math.max(0, (now || Math.floor(Date.now() / 1000)) - ts);
        if (d < 60) return d + ' 秒前';
        if (d < 3600) return Math.floor(d / 60) + ' 分钟前';
        if (d < 86400) return Math.floor(d / 3600) + ' 小时前';
        return Math.floor(d / 86400) + ' 天前';
    }

    function dot(color, text) {
        return h('span', { style: { display: 'inline-flex', alignItems: 'center', gap: '4px' } },
            h('span', { style: { width: '8px', height: '8px', borderRadius: '50%', background: color, display: 'inline-block' } }), text);
    }

    function today() {
        var d = new Date();
        function p(n) { return n < 10 ? '0' + n : String(n); }
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
    }

    function daysAgo(n) {
        var d = new Date(Date.now() - n * 86400000);
        function p(x) { return x < 10 ? '0' + x : String(x); }
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
    }

    function fmtClock(ts, withDate) {
        var d = new Date(ts * 1000);
        function p(n) { return n < 10 ? '0' + n : n; }
        var t = p(d.getHours()) + ':' + p(d.getMinutes());
        return withDate ? (d.getMonth() + 1) + '/' + d.getDate() + ' ' + t : t;
    }

    function nodeKey(n) { return n.type + ':' + n.id; }

    // --------------------------------------------------------------- charts
    /**
     * Line chart. series: [{key, label, color, points: [[t, v], ...]}]; opts: {height, max, lines: [{value, color, label}], fmtY, fmtX}
     */
    function lineChart(series, opts) {
        opts = opts || {};
        var W = 760, H = opts.height || 220, L = 44, R = 12, T = 12, B = 28;
        var all = [];
        series.forEach(function (se) { se.points.forEach(function (p) { if (p[1] !== null && p[1] !== undefined) all.push(p); }); });
        var wrap = h('div', { style: { position: 'relative' } });
        if (!all.length) {
            wrap.appendChild(h('div', { class: 'v2ext-empty', style: { padding: '30px', textAlign: 'center', color: '#9ca3af' } }, '暂无数据（节点后端需上报负载）'));
            return wrap;
        }
        var minX = opts.minX !== undefined ? opts.minX : Math.min.apply(null, all.map(function (p) { return p[0]; }));
        var maxX = opts.maxX !== undefined ? opts.maxX : Math.max.apply(null, all.map(function (p) { return p[0]; }));
        if (maxX === minX) maxX = minX + 1;
        var maxY = opts.max || Math.max.apply(null, all.map(function (p) { return p[1]; })) || 1;
        function x(t) { return L + (t - minX) / (maxX - minX) * (W - L - R); }
        function y(v) { return T + (1 - v / maxY) * (H - T - B); }
        var fmtY = opts.fmtY || function (v) { return Math.round(v) + '%'; };
        var fmtX = opts.fmtX || function (t) { return fmtClock(t, maxX - minX > 86400); };
        var svg = s('svg', { viewBox: '0 0 ' + W + ' ' + H, width: '100%', style: 'max-width:' + W + 'px;display:block;font:11px sans-serif' });
        var i;
        for (i = 0; i <= 4; i++) {
            var v = maxY * i / 4;
            svg.appendChild(s('line', { x1: L, x2: W - R, y1: y(v), y2: y(v), stroke: '#e5e7eb' }));
            svg.appendChild(s('text', { x: L - 4, y: y(v) + 4, 'text-anchor': 'end', fill: '#6b7280' }, fmtY(v)));
        }
        for (i = 0; i <= 5; i++) {
            var t = minX + (maxX - minX) * i / 5;
            svg.appendChild(s('text', { x: x(t), y: H - 8, 'text-anchor': 'middle', fill: '#6b7280' }, fmtX(Math.round(t))));
        }
        (opts.lines || []).forEach(function (ln) {
            if (!ln.value || ln.value > maxY) return;
            svg.appendChild(s('line', { x1: L, x2: W - R, y1: y(ln.value), y2: y(ln.value), stroke: ln.color, 'stroke-dasharray': '4 3', 'stroke-width': 1 }));
            svg.appendChild(s('text', { x: W - R - 2, y: y(ln.value) - 3, 'text-anchor': 'end', fill: ln.color }, ln.label));
        });
        series.forEach(function (se) {
            var d = '';
            var gap = opts.gap || 0;
            var prev = null;
            se.points.forEach(function (p) {
                if (p[1] === null || p[1] === undefined) { prev = null; return; }
                var cmd = (prev === null || (gap && p[0] - prev > gap)) ? 'M' : 'L';
                d += cmd + x(p[0]).toFixed(1) + ' ' + y(p[1]).toFixed(1) + ' ';
                prev = p[0];
            });
            if (d) svg.appendChild(s('path', { d: d, fill: 'none', stroke: se.color, 'stroke-width': 1.6 }));
        });
        // hover guide
        var guide = s('line', { y1: T, y2: H - B, stroke: '#9ca3af', 'stroke-width': 1, visibility: 'hidden' });
        svg.appendChild(guide);
        var tip = h('div', { style: { position: 'absolute', top: '4px', pointerEvents: 'none', background: 'rgba(17,24,39,.85)', color: '#fff', padding: '4px 8px', borderRadius: '4px', fontSize: '12px', display: 'none', whiteSpace: 'nowrap' } });
        svg.addEventListener('mousemove', function (e) {
            var rect = svg.getBoundingClientRect();
            var px = (e.clientX - rect.left) / rect.width * W;
            if (px < L || px > W - R) { guide.setAttribute('visibility', 'hidden'); tip.style.display = 'none'; return; }
            var t = minX + (px - L) / (W - L - R) * (maxX - minX);
            var lines = [fmtClock(Math.round(t), true)];
            series.forEach(function (se) {
                var best = null;
                se.points.forEach(function (p) { if (p[1] !== null && (best === null || Math.abs(p[0] - t) < Math.abs(best[0] - t))) best = p; });
                if (best) lines.push(se.label + '：' + fmtY(best[1]));
            });
            guide.setAttribute('x1', px); guide.setAttribute('x2', px); guide.setAttribute('visibility', 'visible');
            tip.textContent = lines.join('  ');
            tip.style.display = 'block';
            tip.style.left = Math.min(rect.width - 220, Math.max(0, (e.clientX - rect.left) + 10)) + 'px';
        });
        svg.addEventListener('mouseleave', function () { guide.setAttribute('visibility', 'hidden'); tip.style.display = 'none'; });
        wrap.appendChild(svg);
        wrap.appendChild(tip);
        wrap.appendChild(h('div', { style: { display: 'flex', gap: '14px', marginTop: '4px' } }, series.map(function (se) {
            return dot(se.color, se.label);
        })));
        return wrap;
    }

    /** Stacked bar chart; rows: [{label, values: {key: n}}]; keys: [{key, label, color}] */
    function barChart(rows, keys, fmt) {
        var W = 760, H = 200, L = 60, R = 8, T = 10, B = 28;
        if (!rows.length) return h('div', { class: 'v2ext-empty', style: { padding: '30px', textAlign: 'center', color: '#9ca3af' } }, '暂无数据');
        var max = Math.max.apply(null, rows.map(function (r) {
            return keys.reduce(function (sum, k) { return sum + (r.values[k.key] || 0); }, 0);
        })) || 1;
        var svg = s('svg', { viewBox: '0 0 ' + W + ' ' + H, width: '100%', style: 'max-width:' + W + 'px;display:block;font:11px sans-serif' });
        var bw = (W - L - R) / rows.length;
        for (var i = 0; i <= 4; i++) {
            var yv = T + (H - T - B) * (1 - i / 4);
            svg.appendChild(s('line', { x1: L, x2: W - R, y1: yv, y2: yv, stroke: '#e5e7eb' }));
            svg.appendChild(s('text', { x: L - 4, y: yv + 4, 'text-anchor': 'end', fill: '#6b7280' }, fmt(max * i / 4)));
        }
        rows.forEach(function (r, idx) {
            var base = H - B;
            var title = [r.label];
            keys.forEach(function (k) {
                var v = r.values[k.key] || 0;
                var hh = v / max * (H - T - B);
                var rect = s('rect', { x: L + idx * bw + bw * 0.15, y: base - hh, width: Math.max(1, bw * 0.7), height: hh, fill: k.color });
                svg.appendChild(rect);
                base -= hh;
                title.push(k.label + ' ' + fmt(v));
            });
            var hit = s('rect', { x: L + idx * bw, y: T, width: bw, height: H - T - B, fill: 'transparent' }, s('title', null, title.join('\n')));
            svg.appendChild(hit);
            var every = Math.ceil(rows.length / 10);
            if (idx % every === 0) svg.appendChild(s('text', { x: L + idx * bw + bw / 2, y: H - 8, 'text-anchor': 'middle', fill: '#6b7280' }, r.label));
        });
        return h('div', null, svg, h('div', { style: { display: 'flex', gap: '14px', marginTop: '4px' } }, keys.map(function (k) { return dot(k.color, k.label); })));
    }

    /** Horizontal bar list: items [{label, value, sub}] */
    function barList(items, fmt) {
        var max = Math.max.apply(null, items.map(function (i) { return i.value; }).concat([1]));
        return h('div', null, items.map(function (it) {
            return h('div', { style: { margin: '6px 0' } },
                h('div', { style: { display: 'flex', justifyContent: 'space-between', fontSize: '13px' } },
                    h('span', null, it.label), h('span', { style: { color: '#6b7280' } }, fmt(it.value) + (it.sub ? '  ' + it.sub : ''))),
                h('div', { style: { background: '#f3f4f6', borderRadius: '3px', height: '8px' } },
                    h('div', { style: { background: '#2563eb', borderRadius: '3px', height: '8px', width: (it.value / max * 100).toFixed(1) + '%' } })));
        }));
    }

    // ---------------------------------------------------------- monitoring
    function showTrend(node) {
        var body = h('div', { style: { width: '800px', maxWidth: '90vw' } });
        var hoursSel = select('hours', [['1', '最近 1 小时'], ['6', '最近 6 小时'], ['24', '最近 24 小时'], ['72', '最近 3 天'], ['168', '最近 7 天']], '24');
        var loadEl = h('div', null, '加载中...');
        var trafficEl = h('div', null, '加载中...');
        var topEl = h('div', null, '加载中...');
        body.appendChild(h('div', null, labeled('范围', hoursSel)));
        body.appendChild(h('h4', { style: { margin: '6px 0' } }, '负载'));
        body.appendChild(loadEl);
        body.appendChild(h('h4', { style: { margin: '14px 0 6px' } }, '每日流量（最近 30 天）'));
        body.appendChild(trafficEl);
        body.appendChild(h('h4', { style: { margin: '14px 0 6px' } }, '流量用户排行（最近 30 天，需开启「记录用户分节点流量」）'));
        body.appendChild(topEl);
        ext.modal('节点趋势：' + node.name + '（' + node.type + ' #' + node.id + '）', body);

        function loadLoad() {
            loadEl.textContent = '加载中...';
            ext.api('GET', '/ext/nodes/load', { type: node.type, id: node.id, hours: hoursSel.value }).then(function (data) {
                loadEl.innerHTML = '';
                var pts = function (k) { return data.series.map(function (p) { return [p.t, p[k]]; }); };
                var th = data.thresholds || {};
                var gap = Math.max(300, (data.to - data.from) / 240 * 3);
                loadEl.appendChild(lineChart([
                    { key: 'cpu', label: 'CPU', color: COLORS.cpu, points: pts('cpu') },
                    { key: 'mem', label: '内存', color: COLORS.mem, points: pts('mem') },
                    { key: 'disk', label: '磁盘', color: COLORS.disk, points: pts('disk') },
                    { key: 'swap', label: 'Swap', color: COLORS.swap, points: pts('swap') }
                ], {
                    max: 100, minX: data.from, maxX: data.to, gap: gap,
                    lines: [
                        { value: th.cpu, color: COLORS.cpu, label: 'CPU 阈值 ' + th.cpu + '%' },
                        { value: th.mem, color: COLORS.mem, label: '内存阈值 ' + th.mem + '%' },
                        { value: th.disk, color: COLORS.disk, label: '磁盘阈值 ' + th.disk + '%' }
                    ]
                }));
                var online = data.series.filter(function (p) { return p.online !== null; });
                if (online.length) {
                    loadEl.appendChild(h('div', { style: { margin: '10px 0 4px', color: '#6b7280' } }, '在线人数'));
                    loadEl.appendChild(lineChart([{ key: 'online', label: '在线', color: '#0f766e', points: online.map(function (p) { return [p.t, p.online]; }) }],
                        { height: 140, minX: data.from, maxX: data.to, gap: gap, fmtY: function (v) { return String(Math.round(v)); } }));
                }
            }).catch(function (e) { loadEl.textContent = e.message; });
        }
        hoursSel.addEventListener('change', loadLoad);
        loadLoad();

        ext.api('GET', '/ext/nodes/traffic', { type: node.type, id: node.id, days: 30 }).then(function (rows) {
            trafficEl.innerHTML = '';
            trafficEl.appendChild(barChart(rows.map(function (r) {
                return { label: r.date.slice(5), values: { u: r.u, d: r.d } };
            }), [{ key: 'u', label: '上行', color: COLORS.u }, { key: 'd', label: '下行', color: COLORS.d }], ext.fmtBytes));
        }).catch(function (e) { trafficEl.textContent = e.message; });

        ext.api('GET', '/ext/nodes/top-users', { type: node.type, id: node.id, start: daysAgo(29), end: today() }).then(function (rows) {
            topEl.innerHTML = '';
            if (!rows.length) { topEl.textContent = '暂无数据'; return; }
            topEl.appendChild(barList(rows.slice(0, 20).map(function (r) {
                return { label: (r.email || '已删除用户') + ' (#' + r.user_id + ')', value: r.total };
            }), ext.fmtBytes));
        }).catch(function (e) { topEl.textContent = e.message; });
    }

    function editMute(node, reload) {
        ext.prompt('告警静音：' + node.name, [
            { name: 'mode', label: '静音', type: 'select', value: node.muted ? 'off' : '60', options: [
                ['60', '静音 1 小时'], ['360', '静音 6 小时'], ['1440', '静音 1 天'], ['10080', '静音 7 天'], ['forever', '一直静音'], ['off', '取消静音']
            ].map(function (o) { return { value: o[0], label: o[1] }; }) }
        ], '保存').then(function (v) {
            if (!v) return;
            var data = { type: node.type, id: node.id, muted: v.mode === 'off' ? 0 : 1 };
            if (v.mode !== 'off' && v.mode !== 'forever') data.minutes = v.mode;
            ext.api('POST', '/ext/nodes/mute', data).then(function () { ext.toast('已保存', 'success'); reload(); })
                .catch(function (e) { ext.toast(e.message, 'error'); });
        });
    }

    function editThresholds(node, reload) {
        var t = node.thresholds || {};
        ext.prompt('负载告警阈值：' + node.name + '（留空使用全局设置，0 表示不检查）', [
            { name: 'cpu', label: 'CPU %（当前生效 ' + node.effective_thresholds.cpu + '）', type: 'number', value: t.cpu === null ? '' : t.cpu },
            { name: 'mem', label: '内存 %（当前生效 ' + node.effective_thresholds.mem + '）', type: 'number', value: t.mem === null ? '' : t.mem },
            { name: 'disk', label: '磁盘 %（当前生效 ' + node.effective_thresholds.disk + '）', type: 'number', value: t.disk === null ? '' : t.disk }
        ], '保存').then(function (v) {
            if (!v) return;
            v.type = node.type; v.id = node.id;
            ext.api('POST', '/ext/nodes/thresholds', v).then(function () { ext.toast('已保存', 'success'); reload(); })
                .catch(function (e) { ext.toast(e.message, 'error'); });
        });
    }

    function statusCell(n, now) {
        if (n.online === null) return dot('#9ca3af', '未知');
        var text = (n.online ? '在线' : '掉线') + ' · ' + ago(n.last_contact, now);
        return dot(n.online ? '#16a34a' : '#dc2626', text);
    }

    function loadCell(n, field, limit) {
        var v = n.load ? n.load[field] : null;
        if (v === null || v === undefined) return '-';
        var over = limit > 0 && v >= limit;
        return h('span', { style: { color: over ? '#dc2626' : 'inherit', fontWeight: over ? 600 : 400 } }, pct(v));
    }

    ext.register({
        id: 'nodes-monitor',
        title: '节点监控',
        order: 70,
        render: function (el) {
            var filters = h('div', null,
                labeled('类型', select('type', [['', '全部']].concat(TYPES.map(function (t) { return [t, t]; })))),
                labeled('状态', select('status', [['', '全部'], ['online', '在线'], ['offline', '掉线'], ['unknown', '未知'], ['alert', '负载告警'], ['muted', '已静音']])),
                labeled('名称', input('keyword', '名称 / 地址关键词')),
                labeled('子节点', select('children', [['0', '隐藏'], ['1', '显示']])));
            var summary = h('div', { style: { margin: '6px 0', color: '#374151' } });
            var listEl = h('div', null, '加载中...');
            var data = null;
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('p', { style: { marginTop: 0, color: '#6b7280' } }, '节点状态取自节点最后一次与面板通讯的时间；CPU / 内存 / 磁盘需要节点后端通过 UniProxy status 接口上报。告警渠道、阈值与静默期在「扩展设置 → 节点监控与告警」中配置。'),
                filters,
                h('div', null,
                    btn('刷新', function () { load(); }, 'primary'),
                    btn('立即检查告警', function () {
                        ext.api('POST', '/ext/nodes/check').then(function (r) {
                            ext.toast('已检查 ' + r.checked + ' 个节点：掉线 ' + r.offline.length + '，恢复 ' + r.recovered.length + '，负载告警 ' + r.load_alert.length, 'success');
                            load();
                        }).catch(function (e) { ext.toast(e.message, 'error'); });
                    }),
                    btn('告警设置', function () { ext.open('ext-settings'); })),
                summary));
            el.appendChild(listEl);
            Array.prototype.forEach.call(filters.querySelectorAll('select,input'), function (i) {
                i.addEventListener(i.tagName === 'INPUT' ? 'input' : 'change', draw);
            });

            function draw() {
                if (!data) return;
                var f = {};
                Array.prototype.forEach.call(filters.querySelectorAll('[name]'), function (i) { f[i.name] = i.value.trim().toLowerCase(); });
                var rows = data.nodes.filter(function (n) {
                    if (f.children !== '1' && n.parent_id) return false;
                    if (f.type && n.type !== f.type) return false;
                    if (f.keyword && (n.name + ' ' + n.host).toLowerCase().indexOf(f.keyword) === -1) return false;
                    if (f.status === 'online' && n.online !== true) return false;
                    if (f.status === 'offline' && n.online !== false) return false;
                    if (f.status === 'unknown' && n.online !== null) return false;
                    if (f.status === 'alert' && !n.load_status) return false;
                    if (f.status === 'muted' && !n.muted) return false;
                    return true;
                });
                var parents = data.nodes.filter(function (n) { return !n.parent_id; });
                var count = function (fn) { return parents.filter(fn).length; };
                summary.textContent = '父节点 ' + parents.length + ' 个：在线 ' + count(function (n) { return n.online === true; }) +
                    '，掉线 ' + count(function (n) { return n.online === false; }) + '，未知 ' + count(function (n) { return n.online === null; }) +
                    '，负载告警 ' + count(function (n) { return n.load_status; }) + '。掉线判定 ' + data.offline_seconds + ' 秒；掉线告警' +
                    (data.alert_enable ? '已开启' : '未开启') + '，负载告警' + (data.load_alert_enable ? '已开启' : '未开启') + '。';
                listEl.innerHTML = '';
                listEl.appendChild(ext.table([
                    { title: '节点', render: function (n) {
                        return h('div', null, h('div', { style: { fontWeight: 600 } }, n.name),
                            h('div', { style: { color: '#9ca3af', fontSize: '12px' } }, n.type + ' #' + n.id + (n.parent_id ? ' · 子节点（父 #' + n.parent_id + '）' : '') + (n.show ? '' : ' · 隐藏')));
                    } },
                    { title: '地址', key: 'host' },
                    { title: '状态', render: function (n) { return statusCell(n, data.now); } },
                    { title: 'CPU', render: function (n) { return loadCell(n, 'cpu', n.effective_thresholds.cpu); } },
                    { title: '内存', render: function (n) { return loadCell(n, 'mem_percent', n.effective_thresholds.mem); } },
                    { title: '磁盘', render: function (n) { return loadCell(n, 'disk_percent', n.effective_thresholds.disk); } },
                    { title: '在线', render: function (n) { return n.heartbeat.online === null ? '-' : String(n.heartbeat.online); } },
                    { title: '告警', render: function (n) {
                        var parts = [];
                        if (n.load_status) parts.push(h('div', { style: { color: '#d97706' } }, n.load_reason || '负载过高'));
                        if (n.muted) parts.push(h('div', { style: { color: '#6b7280' } }, '静音' + (n.mute_until ? '至 ' + ext.fmtTime(n.mute_until) : '')));
                        return parts.length ? h('div', null, parts) : '-';
                    } },
                    { title: '操作', render: function (n) {
                        var links = [h('a', { href: 'javascript:;', onclick: function () { showTrend(n); } }, '趋势')];
                        if (!n.parent_id) {
                            links.push(' · ', h('a', { href: 'javascript:;', onclick: function () { editMute(n, load); } }, n.muted ? '取消静音' : '静音'));
                            links.push(' · ', h('a', { href: 'javascript:;', onclick: function () { editThresholds(n, load); } }, '阈值'));
                        }
                        return h('span', null, links);
                    } }
                ], rows));
            }

            function load() {
                listEl.textContent = '加载中...';
                ext.api('GET', '/ext/nodes/overview').then(function (d) { data = d; draw(); })
                    .catch(function (e) { listEl.textContent = e.message; });
            }
            load();
        }
    });

    // ------------------------------------------------- per-user node traffic
    function trafficView(data) {
        var wrap = h('div');
        var t = data.total || {};
        wrap.appendChild(h('p', null, data.start + ' 至 ' + data.end + '：合计 ' + ext.fmtBytes(t.total || 0) +
            '（上行 ' + ext.fmtBytes(t.u || 0) + '，下行 ' + ext.fmtBytes(t.d || 0) + '），按倍率计费 ' + ext.fmtBytes(t.charged || 0)));
        if (!data.nodes.length) { wrap.appendChild(h('div', { class: 'v2ext-empty' }, '暂无数据')); return wrap; }
        wrap.appendChild(barList(data.nodes.map(function (n) {
            return { label: (n.name || '已删除节点') + '（' + n.server_type + ' #' + n.server_id + '）', value: n.total, sub: '计费 ' + ext.fmtBytes(n.charged) };
        }), ext.fmtBytes));
        var names = {};
        data.nodes.forEach(function (n) { names[n.server_type + ':' + n.server_id] = n.name || '已删除节点'; });
        wrap.appendChild(h('h4', { style: { margin: '14px 0 6px' } }, data.period === 'month' ? '按月明细' : '按日明细'));
        wrap.appendChild(ext.table([
            { title: data.period === 'month' ? '月份' : '日期', key: 'date' },
            { title: '节点', render: function (r) { return names[r.server_type + ':' + r.server_id]; } },
            { title: '上行', render: function (r) { return ext.fmtBytes(r.u); } },
            { title: '下行', render: function (r) { return ext.fmtBytes(r.d); } },
            { title: '合计', render: function (r) { return ext.fmtBytes(r.total); } },
            { title: '计费流量', render: function (r) { return ext.fmtBytes(r.charged); } }
        ], data.rows));
        return wrap;
    }

    ext.register({
        id: 'nodes-user-traffic',
        title: '用户分节点流量',
        order: 71,
        render: function (el) {
            var filters = h('div', null,
                labeled('用户', input('user', '用户 ID 或邮箱', 'text', '200px')),
                labeled('粒度', select('period', [['day', '按日'], ['month', '按月']])),
                labeled('开始', input('start', '', 'date', '140px')),
                labeled('结束', input('end', '', 'date', '140px')));
            filters.querySelector('[name=start]').value = daysAgo(29);
            filters.querySelector('[name=end]').value = today();
            var result = h('div');
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('p', { style: { marginTop: 0, color: '#6b7280' } }, '查看用户在每个节点上的流量（需开启「记录用户分节点流量」，开启后的数据才会被记录）。计费流量 = (上行 + 下行) × 节点倍率。'),
                filters, btn('查询', query, 'primary')));
            el.appendChild(result);
            filters.querySelector('[name=user]').addEventListener('keydown', function (e) { if (e.key === 'Enter') query(); });

            function query() {
                var user = filters.querySelector('[name=user]').value.trim();
                if (!user) { ext.toast('请输入用户 ID 或邮箱', 'error'); return; }
                var params = {
                    period: filters.querySelector('[name=period]').value,
                    start: filters.querySelector('[name=start]').value,
                    end: filters.querySelector('[name=end]').value
                };
                if (/^\d+$/.test(user)) params.user_id = user; else params.email = user;
                result.textContent = '加载中...';
                ext.api('GET', '/ext/nodes/user-traffic', params).then(function (data) {
                    result.innerHTML = '';
                    result.appendChild(h('h3', null, data.user.email + ' (#' + data.user.id + ')'));
                    result.appendChild(trafficView(data));
                }).catch(function (e) { result.textContent = e.message; });
            }
        }
    });

    // ------------------------------------------------- bulk edit / transfer
    function bulkDialog(selected, done) {
        var groups = [];
        var body = h('div', { style: { width: '560px', maxWidth: '86vw' } }, '加载权限组...');
        var m = ext.modal('批量修改 ' + selected.length + ' 个节点', body);
        ext.api('GET', '/server/group/fetch').then(function (list) {
            groups = list || [];
            build();
        }).catch(function (e) { body.textContent = e.message; });

        function row(label, enabler, control, help) {
            return h('div', { style: { display: 'flex', alignItems: 'flex-start', gap: '8px', margin: '10px 0' } },
                h('label', { style: { width: '130px', display: 'inline-flex', gap: '4px', alignItems: 'center' } }, enabler, label),
                h('div', { style: { flex: 1 } }, control, help ? h('div', { style: { color: '#9ca3af', fontSize: '12px', marginTop: '2px' } }, help) : null));
        }

        function build() {
            body.innerHTML = '';
            var fields = {};
            function enabler(key) { var cb = h('input', { type: 'checkbox' }); fields[key] = { cb: cb }; return cb; }
            var groupSel = h('select', { multiple: true, size: Math.min(6, Math.max(3, groups.length)), style: { width: '100%' } },
                groups.map(function (g) { return h('option', { value: g.id }, g.name + ' (#' + g.id + ')'); }));
            var groupMode = select('group_mode', [['add', '添加到'], ['remove', '从中移除'], ['set', '替换为']]);
            var rate = input('rate', '如 1.5', 'number', '120px'); rate.step = '0.01'; rate.min = '0';
            var show = select('show', [['1', '显示'], ['0', '隐藏']]);
            var tagMode = select('tags_mode', [['add', '添加'], ['remove', '移除'], ['set', '替换为']]);
            var tags = input('tags', '多个用逗号分隔', 'text', '260px');
            var tls = select('tls', [['1', '开启'], ['0', '关闭']]);
            var sni = input('server_name', '留空表示清除', 'text', '260px');
            var insecure = select('insecure', [['0', '否'], ['1', '是']]);
            body.appendChild(row('权限组', enabler('group'), h('div', null, groupMode, groupSel)));
            body.appendChild(row('倍率', enabler('rate'), rate));
            body.appendChild(row('显示', enabler('show'), show));
            body.appendChild(row('标签', enabler('tags'), h('div', null, tagMode, ' ', tags)));
            body.appendChild(row('TLS', enabler('tls'), tls, '仅 vmess / vless / v2node；Reality 需在节点编辑中单独设置'));
            body.appendChild(row('SNI (server_name)', enabler('sni'), sni, 'shadowsocks 不适用；vmess/vless/v2node 写入 TLS 设置'));
            body.appendChild(row('跳过证书验证', enabler('insecure'), insecure, 'trojan: allow_insecure，tuic/hysteria/anytls: insecure，vmess/vless/v2node: TLS 设置'));
            var resultEl = h('div', { style: { marginTop: '8px' } });
            body.appendChild(h('div', { style: { marginTop: '12px' } }, btn('应用修改', submit, 'primary'), btn('取消', function () { m.close(); })));
            body.appendChild(resultEl);

            function submit() {
                var data = { nodes: selected.map(nodeKey) };
                if (fields.group.cb.checked) {
                    data.group_mode = groupMode.value;
                    data.group_ids = Array.prototype.filter.call(groupSel.options, function (o) { return o.selected; }).map(function (o) { return o.value; });
                    if (!data.group_ids.length) { ext.toast('请选择权限组', 'error'); return; }
                }
                if (fields.rate.cb.checked) data.rate = rate.value;
                if (fields.show.cb.checked) data.show = show.value;
                if (fields.tags.cb.checked) {
                    data.tags_mode = tagMode.value;
                    data.tags = tags.value.split(/[,，]/).map(function (t) { return t.trim(); }).filter(Boolean);
                    if (!data.tags.length && data.tags_mode !== 'set') { ext.toast('请输入标签', 'error'); return; }
                    if (!data.tags.length) data.tags = [''];
                }
                if (fields.tls.cb.checked) data.tls = tls.value;
                if (fields.sni.cb.checked) data.server_name = sni.value.trim();
                if (fields.insecure.cb.checked) data.insecure = insecure.value;
                if (Object.keys(data).length === 1) { ext.toast('请勾选要修改的项目', 'error'); return; }
                if (!window.confirm('确定修改选中的 ' + selected.length + ' 个节点吗？')) return;
                ext.api('POST', '/ext/nodes/bulk-update', data).then(function (r) {
                    ext.toast('已修改 ' + r.updated + ' 个节点', 'success');
                    resultEl.innerHTML = '';
                    if (r.skipped.length || r.not_found.length) {
                        resultEl.appendChild(h('div', { style: { color: '#d97706' } }, '部分字段不适用于以下节点，已跳过：'));
                        resultEl.appendChild(h('ul', null, r.skipped.map(function (sk) {
                            return h('li', null, sk.name + '（' + sk.node + '）：' + sk.fields.join('、'));
                        }).concat(r.not_found.map(function (k) { return h('li', null, k + '：节点不存在'); }))));
                    } else {
                        m.close();
                    }
                    done();
                }).catch(function (e) { ext.toast(e.message, 'error'); });
            }
        }
    }

    function exportNodes(selected) {
        var data = selected ? { nodes: selected.map(nodeKey) } : { all: 1 };
        ext.api('POST', '/ext/nodes/export', data).then(function (res) {
            if (res && res.__blob) ext.download('nodes-' + today() + '.json', res.__blob);
            else ext.toast('导出失败', 'error');
        }).catch(function (e) { ext.toast(e.message, 'error'); });
    }

    function importDialog(done) {
        var file = h('input', { type: 'file', accept: '.json,application/json' });
        var text = h('textarea', { rows: 10, placeholder: '选择导出的 JSON 文件，或在此粘贴内容', style: { width: '100%', fontFamily: 'monospace', fontSize: '12px' } });
        var resultEl = h('div', { style: { marginTop: '8px' } });
        var body = h('div', { style: { width: '640px', maxWidth: '88vw' } },
            h('p', { style: { marginTop: 0, color: '#6b7280' } }, '导入总是创建新节点（不会覆盖已有节点）。权限组与路由按 ID 匹配，必须已存在；文件中包含的父子节点会自动对应；保留 created_at 以保持 SS2022 / Hysteria 等由创建时间派生的密钥不变。任一节点校验失败则全部不导入。'),
            file, text,
            h('div', { style: { marginTop: '10px' } }, btn('导入', submit, 'primary')),
            resultEl);
        var m = ext.modal('导入节点', body);
        file.addEventListener('change', function () {
            var f = file.files && file.files[0];
            if (!f) return;
            var reader = new FileReader();
            reader.onload = function () { text.value = String(reader.result || ''); };
            reader.readAsText(f);
        });
        function submit() {
            var payload = text.value.trim();
            if (!payload) { ext.toast('请提供导入内容', 'error'); return; }
            resultEl.textContent = '导入中...';
            ext.api('POST', '/ext/nodes/import', { secret_payload: payload }).then(function (r) {
                ext.toast('已导入 ' + r.created + ' 个节点', 'success');
                resultEl.innerHTML = '';
                resultEl.appendChild(h('div', { style: { color: '#16a34a' } }, '已创建：' + r.nodes.map(function (n) { return n.name + '（' + n.type + ' #' + n.id + '）'; }).join('，')));
                if (r.warnings.length) resultEl.appendChild(h('ul', { style: { color: '#d97706' } }, r.warnings.map(function (w) { return h('li', null, w); })));
                done();
                if (!r.warnings.length) setTimeout(function () { m.close(); }, 800);
            }).catch(function (e) {
                resultEl.innerHTML = '';
                var errors = (e.body && e.body.errors && e.body.errors.payload) || [e.message];
                resultEl.appendChild(h('ul', { style: { color: '#dc2626' } }, [].concat(errors).map(function (x) { return h('li', null, x); })));
            });
        }
    }

    ext.register({
        id: 'nodes-bulk',
        title: '节点批量管理',
        order: 72,
        render: function (el) {
            var picked = {};
            var nodes = [];
            var filters = h('div', null,
                labeled('类型', select('type', [['', '全部']].concat(TYPES.map(function (t) { return [t, t]; })))),
                labeled('名称', input('keyword', '名称 / 地址 / 标签')));
            var info = h('span', { style: { marginLeft: '8px', color: '#6b7280' } });
            var listEl = h('div', null, '加载中...');
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('p', { style: { marginTop: 0, color: '#6b7280' } }, '勾选节点后可批量修改权限组、倍率、显示、标签与 TLS 字段（不同类型节点的对应字段会自动匹配，不适用的会跳过），或导出为 JSON。导出文件包含节点的全部配置（含密钥），请妥善保管。'),
                filters,
                h('div', null,
                    btn('批量修改', function () {
                        var sel = selectedNodes();
                        if (!sel.length) { ext.toast('请先勾选节点', 'error'); return; }
                        bulkDialog(sel, load);
                    }, 'primary'),
                    btn('导出选中', function () {
                        var sel = selectedNodes();
                        if (!sel.length) { ext.toast('请先勾选节点', 'error'); return; }
                        exportNodes(sel);
                    }),
                    btn('导出全部', function () { exportNodes(null); }),
                    btn('导入', function () { importDialog(load); }),
                    info)));
            el.appendChild(listEl);
            Array.prototype.forEach.call(filters.querySelectorAll('select,input'), function (i) {
                i.addEventListener(i.tagName === 'INPUT' ? 'input' : 'change', draw);
            });

            function selectedNodes() { return nodes.filter(function (n) { return picked[nodeKey(n)]; }); }

            function visible() {
                var type = filters.querySelector('[name=type]').value;
                var kw = filters.querySelector('[name=keyword]').value.trim().toLowerCase();
                return nodes.filter(function (n) {
                    if (type && n.type !== type) return false;
                    if (kw && (n.name + ' ' + n.host + ' ' + (n.tags || []).join(' ')).toLowerCase().indexOf(kw) === -1) return false;
                    return true;
                });
            }

            function draw() {
                var rows = visible();
                info.textContent = '已选 ' + selectedNodes().length + ' / ' + nodes.length;
                var all = h('input', { type: 'checkbox', checked: rows.length > 0 && rows.every(function (n) { return picked[nodeKey(n)]; }) });
                all.addEventListener('change', function () {
                    rows.forEach(function (n) { picked[nodeKey(n)] = all.checked; });
                    draw();
                });
                listEl.innerHTML = '';
                var tbl = ext.table([
                    { title: '', render: function (n) {
                        var cb = h('input', { type: 'checkbox', checked: !!picked[nodeKey(n)] });
                        cb.addEventListener('change', function () { picked[nodeKey(n)] = cb.checked; info.textContent = '已选 ' + selectedNodes().length + ' / ' + nodes.length; });
                        return cb;
                    } },
                    { title: '类型', key: 'type' },
                    { title: 'ID', key: 'id' },
                    { title: '名称', render: function (n) { return n.name + (n.parent_id ? '（子节点）' : ''); } },
                    { title: '地址', key: 'host' },
                    { title: '权限组', render: function (n) { return (n.group_id || []).join(','); } },
                    { title: '倍率', key: 'rate' },
                    { title: '显示', render: function (n) { return n.show ? '是' : '否'; } },
                    { title: '标签', render: function (n) { return (n.tags || []).join(','); } }
                ], rows);
                tbl.querySelector('thead th').appendChild(all);
                listEl.appendChild(tbl);
            }

            function load() {
                listEl.textContent = '加载中...';
                ext.api('GET', '/ext/nodes/overview').then(function (d) {
                    nodes = d.nodes;
                    var keys = {};
                    nodes.forEach(function (n) { keys[nodeKey(n)] = true; });
                    Object.keys(picked).forEach(function (k) { if (!keys[k]) delete picked[k]; });
                    draw();
                }).catch(function (e) { listEl.textContent = e.message; });
            }
            load();
        }
    });
})();
