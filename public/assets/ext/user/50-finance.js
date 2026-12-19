/*
 * Area "finance" (user): 余额充值 + 余额明细.
 * The top-up order is created through the existing POST /user/order/save
 * (plan_id=0, period=deposit, deposit_amount in cents); the user then pays it on
 * the theme's own order page (#/order/{trade_no}).
 * API: /user/ext/finance/deposit/{info,bonus}, /user/ext/finance/ledger.
 * Values from the API are rendered with V2Ext.h / textContent only.
 */
(function () {
    var ext = window.V2Ext;
    if (!ext) return;
    var h = ext.h;

    function money(cents) { return ext.fmtMoney(cents); }

    V2Ext.register({
        id: 'finance-topup',
        title: '余额充值',
        order: 50,
        render: function (el) {
            var info = null;
            var balanceEl = h('div', { style: { fontSize: '22px', fontWeight: 600, margin: '4px 0 10px' } }, '...');
            var tiersEl = h('div');
            var amount = h('input', { type: 'number', min: '0.01', step: '0.01', placeholder: '充值金额', style: { padding: '6px 8px', border: '1px solid #d1d5db', borderRadius: '4px', width: '160px' } });
            var preview = h('div', { style: { margin: '8px 0', color: '#374151' } });
            var quick = h('div', { style: { margin: '8px 0' } });
            var submitBtn = h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: submit }, '去支付');

            el.appendChild(h('div', { class: 'v2ext-card' },
                h('div', { style: { color: '#6b7280' } }, '当前余额'),
                balanceEl,
                tiersEl,
                h('div', { style: { marginTop: '10px' } }, amount, ' ', submitBtn),
                quick,
                preview,
                h('p', { style: { color: '#6b7280', marginBottom: 0 } }, '余额可用于购买和续费订阅。创建充值订单后会跳转到订单页面选择支付方式。')));

            function cents() {
                var n = parseFloat(amount.value);
                return isFinite(n) ? Math.round(n * 100) : 0;
            }

            function bonusFor(c) {
                var add = 0;
                (info && info.tiers || []).forEach(function (t) { if (c >= t.amount) add = Math.max(add, t.bonus); });
                return add;
            }

            function updatePreview() {
                var c = cents();
                if (c <= 0) { preview.textContent = ''; return; }
                var bonus = bonusFor(c);
                preview.textContent = '支付 ' + (info ? info.currency_symbol : '') + money(c) +
                    (bonus ? '，赠送 ' + money(bonus) : '') + '，到账 ' + money(c + bonus);
            }
            amount.addEventListener('input', updatePreview);

            function submit() {
                var c = cents();
                if (c <= 0) { ext.toast('请输入充值金额', 'error'); return; }
                if (info && c > info.max_amount) { ext.toast('充值金额过大，请联系管理员', 'error'); return; }
                submitBtn.disabled = true;
                ext.api('POST', '/user/order/save', { plan_id: 0, period: 'deposit', deposit_amount: c }).then(function (tradeNo) {
                    ext.toast('充值订单已创建，正在前往支付', 'success');
                    var consoleEl = document.querySelector('.v2ext-console');
                    if (consoleEl) consoleEl.style.display = 'none';
                    window.location.hash = '#/order/' + encodeURIComponent(String(tradeNo));
                }).catch(function (e) {
                    ext.toast(e.message, 'error');
                }).then(function () { submitBtn.disabled = false; });
            }

            ext.api('GET', '/user/ext/finance/deposit/info').then(function (data) {
                info = data;
                balanceEl.textContent = data.currency_symbol + money(data.balance);
                tiersEl.innerHTML = '';
                if (data.tiers && data.tiers.length) {
                    tiersEl.appendChild(h('div', { style: { fontWeight: 600, marginBottom: '4px' } }, '充值赠送'));
                    tiersEl.appendChild(ext.table([
                        { title: '单笔充值满', render: function (t) { return data.currency_symbol + money(t.amount); } },
                        { title: '赠送', render: function (t) { return data.currency_symbol + money(t.bonus); } }
                    ], data.tiers));
                    quick.innerHTML = '';
                    data.tiers.forEach(function (t) {
                        quick.appendChild(h('button', { type: 'button', class: 'v2ext-btn', onclick: function () { amount.value = money(t.amount); updatePreview(); } },
                            data.currency_symbol + money(t.amount) + ' 送 ' + money(t.bonus)));
                    });
                }
            }).catch(function (e) { balanceEl.textContent = e.message; });
        }
    });

    V2Ext.register({
        id: 'finance-ledger',
        title: '余额明细',
        order: 51,
        render: function (el) {
            var state = { current: 1, page_size: 20 };
            var listEl = h('div', null, '加载中...');
            el.appendChild(listEl);

            function load() {
                listEl.textContent = '加载中...';
                var url = (ext.config.apiBase || '/api/v1') + '/user/ext/finance/ledger?' + ext.encodeForm({ current: state.current, page_size: state.page_size });
                window.fetch(url, { headers: { authorization: ext.getAuth() }, credentials: 'include' }).then(function (res) {
                    return res.json().then(function (json) {
                        if (!res.ok) throw new Error((json && json.message) || ('HTTP ' + res.status));
                        return json;
                    });
                }).then(function (json) {
                    listEl.innerHTML = '';
                    listEl.appendChild(ext.table([
                        { title: '时间', render: function (r) { return ext.fmtTime(r.created_at); } },
                        { title: '类型', key: 'reason_label' },
                        { title: '金额', render: function (r) {
                            var n = Number(r.delta) || 0;
                            return h('span', { style: { color: n >= 0 ? '#16a34a' : '#dc2626', fontWeight: 600 } }, (n > 0 ? '+' : '') + money(n));
                        } },
                        { title: '余额', render: function (r) { return r.balance_after === null ? '-' : money(r.balance_after); } },
                        { title: '订单号', render: function (r) { return r.trade_no || '-'; } }
                    ], json.data || []));
                    var total = json.total || 0;
                    var pages = Math.max(1, Math.ceil(total / state.page_size));
                    listEl.appendChild(h('div', { style: { display: 'flex', alignItems: 'center', gap: '8px', marginTop: '8px' } },
                        h('button', { type: 'button', class: 'v2ext-btn', disabled: state.current <= 1, onclick: function () { state.current--; load(); } }, '上一页'),
                        h('span', null, '第 ' + state.current + ' / ' + pages + ' 页，共 ' + total + ' 条'),
                        h('button', { type: 'button', class: 'v2ext-btn', disabled: state.current >= pages, onclick: function () { state.current++; load(); } }, '下一页')));
                }).catch(function (e) { listEl.textContent = e.message; });
            }
            load();
        }
    });
})();
