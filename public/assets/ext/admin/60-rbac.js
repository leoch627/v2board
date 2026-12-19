/*
 * Area "rbac" (admin): 角色与权限 — roles with a checkbox tree of the permission catalog,
 * role assignment of admin users, and "我的权限" for role-limited admins.
 * API: /ext/rbac/{me,catalog}, /ext/rbac/role/{fetch,save,drop}, /ext/rbac/admin/{fetch,assign,revoke}.
 * Role admins get HTTP 401 (not 403, which would log them out) with {message, permission} on denied routes.
 * All values are rendered with V2Ext.h / textContent (never innerHTML).
 */
(function () {
    var ext = window.V2Ext;
    if (!ext) return;
    var h = ext.h;
    var SENSITIVE = ['config', 'payment', 'theme', 'system', 'ext.settings', 'ext.rbac'];
    var me = null; // {is_super, role_id, role_name, permissions}

    function isSensitive(res) {
        return SENSITIVE.some(function (s) { return res === s || res.indexOf(s + '.') === 0; });
    }

    /** Mirrors App\Services\Rbac\RbacService::grants (UI hints only; the server decides). */
    function grants(perm) {
        if (!me) return false;
        if (me.is_super) return true;
        var list = me.permissions || [];
        if (list.indexOf(perm) !== -1) return true;
        var res = perm.slice(0, perm.lastIndexOf('.'));
        if (list.indexOf(res + '.*') !== -1) return true;
        return list.indexOf('*') !== -1 && !isSensitive(res);
    }
    ext.rbac = { grants: grants, me: function () { return me; } };

    function loadMe() {
        return ext.api('GET', '/ext/rbac/me').then(function (data) { me = data; return data; });
    }

    function tag(text, color) {
        return h('span', { style: { display: 'inline-block', padding: '0 6px', margin: '0 4px 2px 0', borderRadius: '3px', fontSize: '12px', background: color || '#eef2ff', color: '#374151' } }, text);
    }

    function permTags(perms) {
        if (!perms || !perms.length) return h('span', { style: { color: '#9ca3af' } }, '（无权限）');
        return h('span', null, perms.map(function (p) { return tag(p, isSensitive(p.slice(0, p.lastIndexOf('.'))) ? '#fee2e2' : null); }));
    }

    // ------------------------------------------------------------ role editor
    function editRole(role, catalog, onSaved) {
        role = role || { name: '', description: '', permissions: [] };
        var selected = {};
        (role.permissions || []).forEach(function (p) { selected[p] = true; });
        var known = { '*': true };
        var nameInput = h('input', { type: 'text', value: role.name || '', placeholder: '角色名称', style: { width: '240px' } });
        var descInput = h('input', { type: 'text', value: role.description || '', placeholder: '说明（可选）', style: { width: '360px' } });

        function box(perm, label, title) {
            known[perm] = true;
            var cb = h('input', { type: 'checkbox', checked: !!selected[perm], onchange: function () { selected[perm] = cb.checked; } });
            return h('label', { title: title || perm, style: { marginRight: '14px', whiteSpace: 'nowrap', cursor: 'pointer' } }, cb, ' ', label);
        }

        var rows = catalog.resources.map(function (res) {
            var cells = [box(res.resource + '.*', '全部（含以后新增）')];
            res.permissions.forEach(function (p) {
                cells.push(box(p.key, p.level === 'read' ? '读取' : '写入', p.key + '\n' + p.routes.join('\n')));
            });
            var routes = h('div', { style: { display: 'none', color: '#6b7280', fontSize: '12px', padding: '4px 0 0 4px' } },
                res.permissions.map(function (p) { return h('div', null, p.key + ': ' + p.routes.join(', ')); }));
            return h('div', { style: { borderBottom: '1px solid #f3f4f6', padding: '6px 0' } },
                h('div', { style: { display: 'flex', alignItems: 'center', flexWrap: 'wrap' } },
                    h('b', { style: { width: '190px' } }, res.label, ' ',
                        h('span', { style: { color: '#9ca3af', fontWeight: 'normal', fontSize: '12px' } }, res.resource)),
                    res.sensitive ? tag('敏感', '#fee2e2') : null,
                    cells,
                    h('a', { href: 'javascript:;', style: { fontSize: '12px' }, onclick: function () { routes.style.display = routes.style.display === 'none' ? 'block' : 'none'; } }, '接口')),
                routes);
        });
        // every catalog box is registered above; a remaining stored permission is not in the catalog
        var unknown = (role.permissions || []).filter(function (p) { return !known[p]; });

        var content = h('div', { style: { width: '860px', maxWidth: '90vw' } },
            h('div', { style: { marginBottom: '8px' } }, nameInput, ' ', descInput),
            h('div', { class: 'v2ext-card', style: { background: '#fffbeb' } },
                box('*', '所有非敏感权限 (*)'),
                h('small', { style: { color: '#6b7280' } }, '「*」不包含标为敏感的资源（系统配置、支付、主题、系统、扩展设置、角色与权限），这些需单独勾选。未纳入目录的接口一律拒绝。')),
            unknown.length ? h('div', { class: 'v2ext-card' }, h('div', { style: { marginBottom: '4px' } }, '当前目录中不存在的权限（对应功能未安装，保留不变）：'),
                unknown.map(function (p) { return box(p, p); })) : null,
            h('div', { style: { maxHeight: '55vh', overflow: 'auto' } }, rows),
            h('div', { style: { marginTop: '10px' } },
                h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: save }, '保存')));
        var m = ext.modal(role.id ? '编辑角色：' + role.name : '新建角色', content);

        function save() {
            var perms = Object.keys(selected).filter(function (k) { return selected[k]; });
            var payload = { name: nameInput.value.trim(), description: descInput.value.trim(), permissions: perms };
            if (role.id) payload.id = role.id;
            ext.api('POST', '/ext/rbac/role/save', payload).then(function () {
                ext.toast('已保存', 'success');
                m.close();
                onSaved();
            }).catch(function (e) { ext.toast(e.message, 'error'); });
        }
    }

    // ------------------------------------------------------------- main panel
    ext.register({
        id: 'rbac',
        title: '角色与权限',
        order: 60,
        init: function () { loadMe().catch(function () { }); },
        visible: function () { return !me || grants('ext.rbac.read'); },
        render: function (el) {
            var catalog = null;
            var roles = [];
            var rolesEl = h('div', null, '加载中...');
            var adminsEl = h('div', null, '加载中...');
            var canWrite = grants('ext.rbac.write');
            el.appendChild(h('p', { style: { marginTop: 0, color: '#6b7280' } },
                '未分配角色的管理员（is_admin=1）是超级管理员，权限不受限制。分配角色后只能访问角色允许的接口；权限目录由后台路由自动生成，新功能的接口默认拒绝，需在角色中勾选。'));
            el.appendChild(h('h3', null, '角色'));
            if (canWrite) {
                el.appendChild(h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () { editRole(null, catalog, reload); } }, '新建角色'));
            }
            el.appendChild(rolesEl);
            el.appendChild(h('h3', null, '管理员'));
            if (canWrite) el.appendChild(addAdminForm());
            el.appendChild(adminsEl);

            function addAdminForm() {
                var email = h('input', { type: 'email', placeholder: '用户邮箱', style: { width: '240px' } });
                var sel = h('select', null);
                var f = h('form', { style: { display: 'flex', gap: '8px', alignItems: 'center', marginBottom: '10px' } },
                    email, sel, h('button', { type: 'submit', class: 'v2ext-btn' }, '设为该角色管理员'));
                f.addEventListener('submit', function (e) {
                    e.preventDefault();
                    if (!email.value.trim() || !sel.value) return;
                    if (!window.confirm('将 ' + email.value.trim() + ' 设为「' + sel.options[sel.selectedIndex].text + '」角色的管理员？')) return;
                    ext.api('POST', '/ext/rbac/admin/assign', { email: email.value.trim(), role_id: sel.value }).then(function () {
                        ext.toast('已设置', 'success'); email.value = ''; reload();
                    }).catch(function (err) { ext.toast(err.message, 'error'); });
                });
                f.fillRoles = function () {
                    sel.innerHTML = '';
                    roles.forEach(function (r) { sel.appendChild(h('option', { value: r.id }, r.name)); });
                };
                el.addForm = f;
                return f;
            }

            function roleSelect(current) {
                return h('select', null, roles.map(function (r) { return h('option', { value: r.id, selected: r.id === current }, r.name); }));
            }

            function renderRoles() {
                rolesEl.innerHTML = '';
                rolesEl.appendChild(ext.table([
                    { title: '角色', render: function (r) { return h('span', null, r.name, r.is_preset ? tag('预设') : null); } },
                    { title: '说明', key: 'description' },
                    { title: '权限', render: function (r) { return permTags(r.permissions); } },
                    { title: '管理员数', key: 'user_count' },
                    { title: '操作', render: function (r) {
                        if (!canWrite) return '';
                        return h('span', null,
                            h('a', { href: 'javascript:;', onclick: function () { editRole(r, catalog, reload); } }, '编辑'),
                            r.is_preset ? null : [' | ', h('a', { href: 'javascript:;', style: { color: '#dc2626' }, onclick: function () {
                                if (!window.confirm('删除角色「' + r.name + '」？')) return;
                                ext.api('POST', '/ext/rbac/role/drop', { id: r.id }).then(function () { ext.toast('已删除', 'success'); reload(); })
                                    .catch(function (e) { ext.toast(e.message, 'error'); });
                            } }, '删除')]);
                    } }
                ], roles));
            }

            function act(path, payload, text) {
                if (!window.confirm(text)) return;
                ext.api('POST', path, payload).then(function () { ext.toast('已完成', 'success'); reload(); })
                    .catch(function (e) { ext.toast(e.message, 'error'); });
            }

            function renderAdmins(admins) {
                adminsEl.innerHTML = '';
                adminsEl.appendChild(ext.table([
                    { title: 'ID', key: 'id' },
                    { title: '邮箱', render: function (a) { return a.email + (a.banned ? '（已封禁）' : '') + (me && a.id === me.id ? '（我）' : ''); } },
                    { title: '身份', render: function (a) { return a.is_super ? tag('超级管理员', '#dcfce7') : h('span', null, a.role_name || '-'); } },
                    { title: '最后登录', render: function (a) { return ext.fmtTime(a.last_login_at); } },
                    { title: '操作', render: function (a) {
                        if (!canWrite) return '';
                        var sel = roleSelect(a.role_id);
                        return h('span', { style: { display: 'inline-flex', gap: '6px', alignItems: 'center', flexWrap: 'wrap' } },
                            sel,
                            h('button', { type: 'button', class: 'v2ext-btn', onclick: function () {
                                act('/ext/rbac/admin/assign', { user_id: a.id, role_id: sel.value },
                                    (a.is_super ? '将超级管理员 ' : '将 ') + a.email + ' 设为「' + sel.options[sel.selectedIndex].text + '」角色？');
                            } }, '设置角色'),
                            a.is_super || !me || !me.is_super ? null : h('button', { type: 'button', class: 'v2ext-btn', onclick: function () {
                                act('/ext/rbac/admin/revoke', { user_id: a.id, mode: 'super' }, '将 ' + a.email + ' 设为超级管理员（不受任何权限限制）？');
                            } }, '设为超级管理员'),
                            h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-danger', onclick: function () {
                                act('/ext/rbac/admin/revoke', { user_id: a.id, mode: 'demote' }, '撤销 ' + a.email + ' 的管理员身份并使其下线？');
                            } }, '撤销管理员'));
                    } }
                ], admins));
            }

            function reload() {
                Promise.all([
                    catalog ? Promise.resolve(catalog) : ext.api('GET', '/ext/rbac/catalog'),
                    ext.api('GET', '/ext/rbac/role/fetch'),
                    ext.api('GET', '/ext/rbac/admin/fetch')
                ]).then(function (res) {
                    catalog = res[0];
                    roles = res[1] || [];
                    renderRoles();
                    renderAdmins(res[2] || []);
                    if (el.addForm) el.addForm.fillRoles();
                }).catch(function (e) { rolesEl.textContent = e.message; adminsEl.textContent = ''; });
            }
            loadMe().then(reload, reload);
        }
    });

    // ------------------------------------------------ own permissions (role admins)
    ext.register({
        id: 'rbac-me',
        title: '我的权限',
        order: 61,
        visible: function () { return !!me && !me.is_super; },
        render: function (el) {
            loadMe().then(function (data) {
                el.appendChild(h('div', { class: 'v2ext-card' },
                    h('p', null, '当前角色：', h('b', null, data.role_name || '（角色已删除）')),
                    h('p', null, '权限：', permTags(data.permissions)),
                    h('p', { style: { color: '#6b7280' } }, '后台中无权限的页面会提示「无权限：需要 …」。如需更多权限请联系超级管理员。')));
            }).catch(function (e) { el.textContent = e.message; });
        }
    });
})();
