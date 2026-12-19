/*
 * Area "notify" (user): 通知偏好 — which reminders (到期 / 流量) are sent on which channel (邮件 / Telegram).
 * API: GET/POST /user/ext/notify/prefs. Values are rendered with V2Ext.h / textContent only.
 */
V2Ext.register({
    id: 'notify-prefs',
    title: '通知偏好',
    order: 90,
    render: function (el, ext) {
        var h = ext.h;
        var body = h('div', null, '加载中...');
        el.appendChild(h('div', { class: 'v2ext-card' },
            h('p', { style: { marginTop: 0 } }, '选择需要接收的提醒以及接收方式。到期提醒在服务到期前 24 小时内发送，流量提醒在流量使用达到 95% 时发送（每天最多一次）。'),
            body));

        var reminders = [
            { key: 'expire', label: '到期提醒' },
            { key: 'traffic', label: '流量提醒' }
        ];

        function draw(prefs) {
            body.innerHTML = '';
            var tgUsable = prefs.telegram_available && prefs.telegram_bound;
            var boxes = {};
            function box(name, disabled) {
                var input = h('input', { type: 'checkbox', name: name, checked: !!prefs[name], disabled: !!disabled && !prefs[name] });
                boxes[name] = input;
                return h('label', { style: { display: 'inline-flex', alignItems: 'center', gap: '4px', cursor: 'pointer' } }, input);
            }
            body.appendChild(ext.table([
                { title: '提醒', key: 'label' },
                { title: '邮件', render: function (r) { return box('remind_' + r.key + '_email', false); } },
                { title: 'Telegram', render: function (r) { return box('remind_' + r.key + '_telegram', !tgUsable); } }
            ], reminders));
            var hint = '';
            if (!prefs.telegram_available) hint = '本站暂未开启 Telegram 提醒。';
            else if (!prefs.telegram_bound) hint = '尚未绑定 Telegram：请先绑定 Telegram 账号后再开启 Telegram 提醒（绑定后也可以在机器人中发送 /remind on）。';
            if (hint) body.appendChild(h('p', { style: { color: '#6b7280' } }, hint));
            body.appendChild(h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', style: { marginTop: '12px' }, onclick: function () {
                var data = {};
                Object.keys(boxes).forEach(function (k) {
                    if (k.indexOf('_telegram') !== -1 && boxes[k].disabled) return;
                    data[k] = boxes[k].checked ? 1 : 0;
                });
                ext.api('POST', '/user/ext/notify/prefs', data).then(function (saved) {
                    ext.toast('已保存', 'success');
                    draw(saved);
                }).catch(function (e) { ext.toast(e.message, 'error'); });
            } }, '保存'));
        }

        ext.api('GET', '/user/ext/notify/prefs').then(draw).catch(function (e) { body.textContent = e.message; });
    }
});
