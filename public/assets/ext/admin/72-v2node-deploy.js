/*
 * Area "v2node" (admin): v2node 一键部署命令生成。
 * API: GET /ext/v2node/deploy -> { script_url, api_host, api_key, gh_proxy, audit:{mode,endpoint,has_token,interval}, nodes:[...] }
 * Audit 配置由面板随节点配置下发，命令里不再带 Audit 参数。
 * Values from the API are rendered with V2Ext.h / textContent only (never innerHTML).
 */
(function () {
    var PLACEHOLDER_HOST = 'https://面板地址';
    var PLACEHOLDER_KEY = '通讯密钥';

    // ------------------------------------------------------------- pure helpers (tested)
    function shQuote(v) {
        return "'" + String(v === undefined || v === null ? '' : v).replace(/'/g, "'\\''") + "'";
    }

    function scriptUrl(info) {
        return (info.gh_proxy || '') + (info.script_url || '');
    }

    // 先下载到临时文件再执行：不依赖 bash 的进程替换（dash 等也能粘贴），下载失败时不会静默成功
    var SCRIPT_TMP = '/root/v2node-deploy.sh';
    var CN_MIRROR = 'https://ghfast.top/';
    // 没填加速前缀时由节点机器按出口国家自动选：CN 先镜像后直连，其他国家只直连，测不出先直连后镜像。
    // 与 app/Ext/V2node/DeployCommand.php 的 fetch() 保持一致。
    function fetchScript(info) {
        var url = String(info.script_url || '');
        if (info.gh_proxy || !/^https:\/\/(raw\.githubusercontent\.com|github\.com)\//.test(url)) {
            return 'curl -fsSL ' + shQuote(scriptUrl(info)) + ' -o ' + SCRIPT_TMP;
        }
        return '(U=' + shQuote(url) + '; M=' + CN_MIRROR + '; ' +
            'L=$(curl -fsS -m 4 https://www.cloudflare.com/cdn-cgi/trace 2>/dev/null | sed -n "s/^loc=//p"); ' +
            'case "$L" in ""|XX) L=$(curl -fsS -m 4 https://ipinfo.io/country 2>/dev/null);; esac; ' +
            'case "$L" in CN) A=$M$U; B=$U;; [A-Z][A-Z]) A=$U; B=$U;; *) A=$U; B=$M$U;; esac; ' +
            'curl -fsSL --connect-timeout 10 -m 60 "$A" -o ' + SCRIPT_TMP +
            ' || curl -fsSL --connect-timeout 10 -m 60 "$B" -o ' + SCRIPT_TMP + ')';
    }
    function fetchPrefix(info) {
        return fetchScript(info) + ' && bash ' + SCRIPT_TMP;
    }

    // 子节点用父节点 ID 部署；去重并保持勾选顺序
    function deployIds(nodes) {
        var seen = {};
        var out = [];
        (nodes || []).forEach(function (n) {
            var id = n.parent_id ? n.parent_id : n.id;
            id = parseInt(id, 10);
            if (!id || seen[id]) return;
            seen[id] = true;
            out.push(id);
        });
        return out;
    }

    function installCommand(info, nodes) {
        var ids = deployIds(nodes);
        if (!ids.length) return '';
        var cmd = fetchPrefix(info) +
            ' --api-host ' + shQuote(info.api_host || PLACEHOLDER_HOST) +
            ' --api-key ' + shQuote(info.api_key || PLACEHOLDER_KEY) +
            ' --node-id ' + ids.join(',');
        if (info.gh_proxy) cmd += ' --gh-proxy ' + shQuote(info.gh_proxy);
        return cmd;
    }

    function actionCommand(info, action) {
        var cmd = fetchPrefix(info) + ' ' + action;
        if (info.gh_proxy) cmd += ' --gh-proxy ' + shQuote(info.gh_proxy);
        return cmd;
    }

    var build = { shQuote: shQuote, scriptUrl: scriptUrl, deployIds: deployIds, installCommand: installCommand, actionCommand: actionCommand };
    if (typeof window !== 'undefined') window.__v2nodeDeployBuild = build;

    var ext = typeof window !== 'undefined' ? window.V2Ext : null;
    if (!ext) return;
    var h = ext.h;

    // ------------------------------------------------------------- UI helpers
    function btn(text, onclick, kind) {
        return h('button', { type: 'button', class: 'v2ext-btn' + (kind ? ' v2ext-btn-' + kind : ''), onclick: onclick }, text);
    }

    function copyText(text, fallbackEl) {
        if (!text) { ext.toast('没有可复制的内容', 'error'); return; }
        function fallback() {
            var ta = fallbackEl;
            var temp = false;
            if (!ta) {
                ta = h('textarea', { style: { position: 'fixed', left: '-9999px', top: '0' } });
                ta.value = text;
                document.body.appendChild(ta);
                temp = true;
            }
            ta.focus();
            ta.select();
            var ok = false;
            try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
            if (temp) ta.remove();
            if (ok) ext.toast('已复制', 'success'); else ext.toast('复制失败，请手动选中复制', 'error');
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () { ext.toast('已复制', 'success'); }, fallback);
        } else {
            fallback();
        }
    }

    function box(color, bg, children) {
        return h('div', { style: { border: '1px solid ' + color, background: bg, borderRadius: '6px', padding: '10px 14px', margin: '0 0 12px', lineHeight: '1.7' } }, children);
    }

    function codeArea(value, rows) {
        var ta = h('textarea', {
            readonly: true, rows: rows || 3, spellcheck: false,
            style: { width: '100%', fontFamily: 'Menlo, Consolas, monospace', fontSize: '13px', padding: '8px', border: '1px solid #d1d5db', borderRadius: '4px', background: '#f9fafb', boxSizing: 'border-box', resize: 'vertical' }
        });
        ta.value = value;
        return ta;
    }

    function auditBar(info) {
        var a = info.audit || {};
        var settingsBtn = btn('去设置', function () { ext.open('ext-settings'); });
        var hint = h('div', { style: { color: '#6b7280' } }, '修改请到 扩展设置 → v2node 部署与审计 ', settingsBtn);
        if (a.mode === 'on') {
            if (!a.has_token) {
                return box('#f59e0b', '#fffbeb', [
                    h('div', { style: { fontWeight: '600', color: '#b45309' } }, 'Audit 已开启，但还没有填写上报 Token，分析端会拒绝上报'),
                    h('div', null, '上报地址：' + (a.endpoint || '-') + '，周期 ' + (a.interval || 60) + ' 秒'),
                    hint
                ]);
            }
            return box('#16a34a', '#f0fdf4', [
                h('div', { style: { fontWeight: '600', color: '#15803d' } }, 'Audit 已开启：由面板下发到所有 v2node 节点'),
                h('div', null, '上报地址：' + (a.endpoint || '-') + '，周期 ' + (a.interval || 60) + ' 秒'),
                hint
            ]);
        }
        if (a.mode === 'force_off') {
            return box('#dc2626', '#fef2f2', [
                h('div', { style: { fontWeight: '600', color: '#b91c1c' } }, 'Audit 强制关闭：所有 v2node 节点都不上报（即使节点本地配置开启）'),
                hint
            ]);
        }
        return box('#d1d5db', '#fff', [
            h('div', { style: { fontWeight: '600' } }, 'Audit 不下发：节点沿用本地 config.json 的 Audit 配置'),
            hint
        ]);
    }

    function warnings(info) {
        var list = [];
        if (!info.api_host) list.push('请先在 扩展设置 → v2node 部署与审计 填写节点对接地址（命令里暂用占位 ' + PLACEHOLDER_HOST + '）');
        if (!info.api_key) list.push('还没有设置通讯密钥，请到 系统配置 → 服务端 设置通讯密钥（命令里暂用占位「' + PLACEHOLDER_KEY + '」）');
        if (!list.length) return null;
        return box('#dc2626', '#fef2f2', list.map(function (t) { return h('div', { style: { color: '#b91c1c' } }, t); }));
    }

    function commandBlock(title, value, rows) {
        var ta = codeArea(value, rows);
        return h('div', { style: { margin: '0 0 12px' } },
            h('div', { style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', margin: '0 0 4px' } },
                h('strong', null, title), btn('复制', function () { copyText(ta.value, ta); }, 'primary')),
            ta);
    }

    // ------------------------------------------------------------- render
    function render(el) {
        el.textContent = '加载中...';
        ext.api('GET', '/ext/v2node/deploy').then(function (info) {
            info = info || {};
            el.innerHTML = '';
            var nodes = (info.nodes || []).slice().sort(function (a, b) { return (a.id || 0) - (b.id || 0); });
            var byId = {};
            nodes.forEach(function (n) { byId[n.id] = n; });
            var checked = {};

            el.appendChild(auditBar(info));
            var warn = warnings(info);
            if (warn) el.appendChild(warn);

            // 生成的命令
            var cmdTa = codeArea('勾选节点生成命令', 3);
            var countEl = h('span', { style: { color: '#6b7280', marginLeft: '8px' } });
            function selected() {
                return nodes.filter(function (n) { return checked[n.id]; });
            }
            function refresh() {
                var sel = selected();
                var cmd = installCommand(info, sel);
                cmdTa.value = cmd || '勾选节点生成命令';
                var ids = deployIds(sel);
                countEl.textContent = sel.length ? '已选 ' + sel.length + ' 个，部署节点 ID：' + ids.join(',') : '';
                allBox.checked = nodes.length > 0 && sel.length === nodes.length;
                allBox.indeterminate = sel.length > 0 && sel.length < nodes.length;
            }

            var allBox = h('input', { type: 'checkbox', title: '全选' });
            allBox.addEventListener('change', function () {
                nodes.forEach(function (n) {
                    checked[n.id] = allBox.checked;
                    if (rowBoxes[n.id]) rowBoxes[n.id].checked = allBox.checked;
                });
                refresh();
            });
            var rowBoxes = {};

            el.appendChild(h('h3', null, '节点'));
            el.appendChild(ext.table([
                { title: allBox, render: function (n) {
                    var cb = h('input', { type: 'checkbox' });
                    cb.addEventListener('change', function () { checked[n.id] = cb.checked; refresh(); });
                    rowBoxes[n.id] = cb;
                    return cb;
                } },
                { title: 'ID', render: function (n) { return String(n.id); } },
                { title: '名称', render: function (n) {
                    if (!n.parent_id) return n.name || '';
                    var p = byId[n.parent_id];
                    return h('span', null, (n.name || '') + '（子节点）',
                        h('div', { style: { color: '#6b7280', fontSize: '12px' } }, '部署时使用父节点 ID ' + n.parent_id + (p ? '（' + (p.name || '') + '）' : '')));
                } },
                { title: '地址', render: function (n) { return n.host || ''; } },
                { title: '协议', render: function (n) { return n.protocol || ''; } },
                { title: '显示', render: function (n) { return n.show ? '是' : '否'; } },
                { title: '操作', render: function (n) {
                    return btn('复制命令', function () { copyText(installCommand(info, [n])); });
                } }
            ], nodes));

            el.appendChild(h('div', { style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', margin: '0 0 4px' } },
                h('span', null, h('strong', null, '部署命令'), countEl),
                btn('复制', function () {
                    if (!selected().length) { ext.toast('请先勾选节点', 'error'); return; }
                    copyText(cmdTa.value, cmdTa);
                }, 'primary')));
            el.appendChild(cmdTa);
            el.appendChild(h('div', { style: { height: '12px' } }));

            el.appendChild(h('h3', null, '升级 / 回滚'));
            el.appendChild(commandBlock('升级（保留配置，只换二进制到最新 Release）', actionCommand(info, 'upgrade'), 2));
            el.appendChild(commandBlock('回滚到上一次部署前', actionCommand(info, 'rollback'), 2));

            el.appendChild(h('h3', null, '说明'));
            el.appendChild(h('ul', { style: { color: '#4b5563', lineHeight: '1.8', paddingLeft: '20px' } },
                h('li', null, '在节点机器上用 root 执行。同一台机器上的多个节点勾选在一起，生成一条命令。'),
                h('li', null, '机器上在跑的 V2bX / XrayR 会被停用（不删除），失败会自动回滚。'),
                h('li', null, 'Audit 不用写在命令里：节点启动后会自动从面板拿到上报地址和 Token，面板改了节点会自动重载。'),
                h('li', null, '子节点没有单独的进程，部署时用父节点 ID。'),
                h('li', null, '命令里包含通讯密钥，请勿公开分享。'),
                h('li', null, '国内机器会自动改用 ghfast.top 镜像下载，不用另外设置。')));

            refresh();
        }).catch(function (e) { el.textContent = e.message; });
    }

    ext.register({
        id: 'v2node-deploy',
        title: 'v2node 一键部署',
        order: 72,
        render: render
    });
})();
