/* Auto-generated settings forms for every group registered in app/Ext/Settings/*. */
V2Ext.register({
    id: 'ext-settings',
    title: '扩展设置',
    order: 1,
    render: function (el, ext) {
        var h = ext.h;
        el.textContent = '加载中...';
        ext.api('GET', '/ext/settings/fetch').then(function (groups) {
            el.innerHTML = '';
            if (!groups.length) { el.appendChild(h('p', null, '暂无扩展设置')); return; }
            groups.forEach(function (g) {
                var fields = Object.keys(g.fields).map(function (key) {
                    var f = g.fields[key];
                    var type = f.type || 'text';
                    var value = f.value;
                    var def = { name: key, label: f.label || key, help: f.help, value: value };
                    if (type === 'switch') def.type = 'checkbox';
                    else if (type === 'select') {
                        def.type = 'select';
                        def.multiple = !!f.multiple;
                        def.options = Object.keys(f.options || {}).map(function (k) { return { value: k, label: f.options[k] }; });
                    } else if (type === 'textarea') def.type = 'textarea';
                    else if (type === 'json') { def.type = 'textarea'; def.value = value === null || value === undefined ? '' : JSON.stringify(value, null, 2); def.rows = 6; }
                    else if (type === 'password') {
                        def.type = 'password';
                        def.placeholder = f.has_value ? '已设置（留空则保持不变）' : '未设置';
                    }
                    else if (type === 'number') def.type = 'number';
                    return def;
                });
                el.appendChild(h('h3', null, g.title || g.group));
                el.appendChild(ext.form(fields, function (values) {
                    ext.api('POST', '/ext/settings/save', values).then(function () {
                        ext.toast('已保存', 'success');
                    }).catch(function (e) { ext.toast(e.message, 'error'); });
                }, '保存'));
            });
        }).catch(function (e) { el.textContent = e.message; });
    }
});
