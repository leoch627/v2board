/*
 * Area "backup" (admin): read-only status of `php artisan v2board:backup`.
 * API: GET /ext/backup/status. Settings live in the "数据库备份" group of 扩展设置.
 * Values are rendered with V2Ext.h / textContent (never innerHTML).
 */
V2Ext.register({
    id: 'backup',
    title: '数据库备份',
    order: 95,
    render: function (el, ext) {
        var h = ext.h;
        var body = h('div', null, '加载中…');
        el.appendChild(h('div', { class: 'v2ext-card' },
            h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '8px' } },
                h('strong', null, '数据库备份'),
                h('span', null,
                    h('button', { type: 'button', class: 'v2ext-btn', onclick: function () { if (ext.open) ext.open('ext-settings'); } }, '备份设置'),
                    ' ',
                    h('button', { type: 'button', class: 'v2ext-btn', onclick: load }, '刷新'))),
            body));

        function row(label, value) {
            return h('tr', null, h('td', { style: { color: '#6b7280', paddingRight: '16px', whiteSpace: 'nowrap' } }, label), h('td', null, String(value)));
        }

        function load() {
            body.textContent = '加载中…';
            ext.api('GET', '/ext/backup/status').then(function (s) {
                body.textContent = '';
                var last = s.last_run;
                var lastText = '从未运行';
                if (last) {
                    lastText = (last.ok ? '成功' : '失败') + '，' + ext.fmtTime(last.finished_at)
                        + (last.file ? '，' + last.file + '（' + ext.fmtBytes(last.size) + '）' : '')
                        + (last.uploaded ? '，已上传' : '')
                        + (last.error ? '，错误：' + last.error : '');
                }
                body.appendChild(h('table', { style: { marginBottom: '12px' } },
                    row('每日自动备份', s.enabled ? '已开启（每天 ' + s.time + '）' : '未开启'),
                    row('导出方式', s.driver + (s.mysqldump_found ? '' : '（未找到 mysqldump，将使用 PHP 导出）')),
                    row('本地目录', s.local_dir + '（保留 ' + (s.local_keep || '全部') + ' 份）'),
                    row('S3 / R2', s.s3_enabled ? (s.s3_bucket || '-') + '/' + s.s3_prefix + '（保留 ' + (s.s3_keep || '全部') + ' 份）' : '未开启'),
                    row('上次运行', lastText),
                    row('手动执行', 'php artisan v2board:backup')));
                body.appendChild(ext.table([
                    { title: '本地备份', key: 'name' },
                    { title: '大小', render: function (r) { return ext.fmtBytes(r.size); } },
                    { title: '时间', render: function (r) { return ext.fmtTime(r.created_at); } }
                ], s.local_backups || []));
            }).catch(function (e) {
                body.textContent = '加载失败：' + e.message;
            });
        }
        load();
    }
});
