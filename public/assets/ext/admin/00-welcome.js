/* Overview panel for the admin extension console: lists the installed modules. */
V2Ext.register({
    id: 'ext-overview',
    title: '概览',
    order: 0,
    render: function (el, ext) {
        var h = ext.h;
        el.appendChild(h('div', { class: 'v2ext-card' },
            h('p', null, '这里是 V2Board 扩展功能控制台，左侧为已安装的扩展模块。'),
            h('ul', null, ext.modules().filter(function (m) { return m.id !== 'ext-overview' && m.render; })
                .map(function (m) { return h('li', null, h('a', { href: 'javascript:;', onclick: function () { ext.open(m.id); } }, m.title)); }))));
    }
});
