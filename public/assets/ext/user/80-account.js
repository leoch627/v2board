/*
 * Area "account" (user):
 *  - console panel "数据与注销": download my data (JSON), self-service account deletion
 *  - console panel "在线设备": online IPs reported by nodes, "下线所有设备" (= new UUID)
 *  - after logging in again during a deletion grace period: toast that the deletion was cancelled
 * Backend: app/Ext/Account, routes in app/Http/Routes/V1/AccountRoute.php.
 * All API values are rendered with V2Ext.h (textContent), never innerHTML.
 */
(function () {
    var ext = window.V2Ext;
    if (!ext) return;
    var h = ext.h;

    function cfg() {
        return (ext.config.publicConfig || {}).account || {};
    }

    function logoutLocal() {
        try { window.localStorage.removeItem('authorization'); } catch (e) { /* ignore */ }
        window.location.hash = '#/login';
        window.location.reload();
    }

    function fmtDays(seconds) {
        return Math.max(0, Math.ceil(seconds / 86400));
    }

    // ------------------------------------------------------------ data & deletion
    ext.register({
        id: 'account-data',
        title: '数据与注销',
        order: 80,
        visible: function () { var c = cfg(); return !!(c.export || c['delete']); },

        init: function () {
            if (!cfg()['delete']) return;
            var checked = false;
            function check() {
                if (checked || !ext.getAuth()) return;
                checked = true;
                ext.api('GET', '/user/ext/account/status').then(function (s) {
                    var d = s && s.deletion;
                    if (!d || d.status !== 2 || d.cancel_reason !== 'login' || !d.cancelled_at) return;
                    if (Date.now() / 1000 - d.cancelled_at > 7 * 86400) return;
                    var key = 'v2ext_account_cancel_seen';
                    try {
                        if (window.localStorage.getItem(key) === String(d.cancelled_at)) return;
                        window.localStorage.setItem(key, String(d.cancelled_at));
                    } catch (e) { /* ignore */ }
                    ext.toast('您已重新登录，账户注销申请已自动撤销', 'success');
                }).catch(function () { checked = false; });
            }
            setTimeout(check, 1500);
            setInterval(check, 5000);
        },

        render: function (el) {
            var self = this;
            el.textContent = '加载中...';
            ext.api('GET', '/user/ext/account/status').then(function (s) {
                el.textContent = '';
                if (s.export_enabled) el.appendChild(self.exportCard());
                if (s.delete_enabled) el.appendChild(self.deleteCard(s));
            }).catch(function (e) { el.textContent = e.message; });
        },

        exportCard: function () {
            var btn = h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary' }, '下载我的数据');
            btn.addEventListener('click', function () {
                btn.disabled = true;
                ext.api('GET', '/user/ext/account/export').then(function (res) {
                    var blob = res && res.__blob ? res.__blob : new Blob([JSON.stringify(res, null, 2)], { type: 'application/json' });
                    var name = 'account-data.json';
                    var cd = res && res.__res ? res.__res.headers.get('content-disposition') || '' : '';
                    var m = /filename="([A-Za-z0-9._-]+)"/.exec(cd);
                    if (m) name = m[1];
                    ext.download(name, blob);
                    ext.toast('已开始下载', 'success');
                }).catch(function (e) { ext.toast(e.message, 'error'); })
                    .then(function () { btn.disabled = false; });
            });
            return h('div', { class: 'v2ext-card' },
                h('h3', { style: { marginTop: 0 } }, '导出个人数据'),
                h('p', null, '下载一份 JSON 文件，包含账户资料、订单、工单及消息、邀请码、佣金记录、流量统计汇总和第三方登录绑定。文件不含密码、订阅令牌和 UUID，但包含您的个人信息，请妥善保管。'),
                btn);
        },

        deleteCard: function (s) {
            var self = this;
            var card = h('div', { class: 'v2ext-card', style: { borderLeft: '4px solid #dc2626' } },
                h('h3', { style: { marginTop: 0 } }, '注销账户'));
            if (!s.can_delete) {
                card.appendChild(h('p', null, '当前账户（管理员或员工）不能自助注销。'));
                return card;
            }
            card.appendChild(h('p', null, '注销后：登录邮箱、密码、订阅链接和 UUID 全部失效，套餐与剩余流量清空且不退款，余额与佣金不予退还，工单内容被清除；订单记录会以匿名方式保留用于财务对账。该操作不可恢复。'));
            card.appendChild(h('p', null, s.grace_days > 0
                ? '提交后将立即退出登录，并在 ' + s.grace_days + ' 天后执行注销。在此期间重新登录即可撤销。'
                : '提交后将立即注销并退出登录。'));
            card.appendChild(h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-danger', onclick: function () { self.startDelete(s); } }, '注销我的账户'));
            return card;
        },

        startDelete: function (s, withCode) {
            var self = this;
            var fields = [
                { name: 'password', label: '当前密码', type: 'password' },
                { name: 'confirm', label: '请输入 DELETE 确认', placeholder: 'DELETE' }
            ];
            if (s.two_factor_required || withCode) fields.splice(1, 0, { name: 'code', label: '两步验证码', placeholder: '6 位验证码' });
            ext.prompt('确认注销账户', fields, '确认注销').then(function (v) {
                if (!v) return;
                if (v.confirm !== 'DELETE') { ext.toast('请输入大写的 DELETE 确认', 'error'); return; }
                ext.api('POST', '/user/ext/account/delete', v).then(function (r) {
                    if (r.status === 1) {
                        window.alert('账户已注销。');
                    } else {
                        window.alert('注销申请已提交，将在 ' + fmtDays(r.execute_at - Date.now() / 1000) + ' 天后执行（' + ext.fmtTime(r.execute_at) + '）。在此之前重新登录即可撤销。');
                    }
                    logoutLocal();
                }).catch(function (e) {
                    if (e.body && e.body.need_code && !v.code) { self.startDelete(s, true); return; }
                    ext.toast(e.message, 'error');
                });
            });
        }
    });

    // ------------------------------------------------------------ online devices
    var NODE_TYPES = { v2node: 'V2node', shadowsocks: 'Shadowsocks', vmess: 'VMess', trojan: 'Trojan', tuic: 'TUIC', hysteria: 'Hysteria', vless: 'VLESS', anytls: 'AnyTLS' };

    ext.register({
        id: 'account-devices',
        title: '在线设备',
        order: 81,
        visible: function () { return !!cfg().devices; },

        render: function (el) {
            var self = this;
            el.textContent = '加载中...';
            ext.api('GET', '/user/ext/account/devices').then(function (d) {
                el.textContent = '';
                var limit = d.device_limit ? ('，设备数上限 ' + d.device_limit) : '';
                el.appendChild(h('div', { class: 'v2ext-card' },
                    h('p', { style: { marginTop: 0 } }, '以下为节点最近两分钟内上报的在线 IP（同一设备经不同节点连接会出现多次）。当前在线 IP 数：' + (d.alive_ip || 0) + limit + '。'),
                    h('button', { type: 'button', class: 'v2ext-btn', onclick: function () { self.render(el); } }, '刷新'),
                    d.logout_enabled ? h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-danger', onclick: function () { self.logoutAll(el); } }, '下线所有设备') : null));
                el.appendChild(ext.table([
                    { title: 'IP', key: 'ip' },
                    { title: '节点', render: function (r) { return r.node_name || (r.node_type ? (NODE_TYPES[r.node_type] || r.node_type) + ' #' + r.node_id : '-'); } },
                    { title: '最后上报', render: function (r) { return ext.fmtTime(r.last_seen_at); } }
                ], d.devices || []));
            }).catch(function (e) { el.textContent = e.message; });
        },

        logoutAll: function (el) {
            var self = this;
            var msg = '节点不支持单独踢下某个 IP，「下线所有设备」会重置您的 UUID：\n\n'
                + '· 约 1 分钟内所有设备（包括您自己的）都会断开；\n'
                + '· 订阅链接不变，您的设备在客户端中「更新订阅」后即可重新连接；\n'
                + '· 如果怀疑订阅链接已泄露，请改用「订阅访问记录」中的「重置订阅链接」。\n\n确定继续吗？';
            if (!window.confirm(msg)) return;
            ext.api('POST', '/user/ext/account/devices/logout', { confirm: 1 }).then(function (r) {
                ext.toast('已重置 UUID，约 ' + Math.max(1, Math.round((r.pull_interval || 60) / 60)) + ' 分钟内所有设备将断开，请在客户端更新订阅', 'success');
                self.render(el);
            }).catch(function (e) { ext.toast(e.message, 'error'); });
        }
    });
})();
