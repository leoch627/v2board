/*
 * Area "finance" (admin): 余额流水, 订单退款, 财务报表, 优惠券规则与统计.
 * API: /ext/finance/ledger/fetch, /ext/finance/refund/{order,create,fetch},
 *      /ext/finance/report/{fetch,export}, /ext/finance/coupon/{summary,rule/save,orders}.
 * Money is sent and received in cents; inputs are in yuan.
 * All values from the API are rendered with V2Ext.h / textContent (never innerHTML).
 */
(function () {
    var ext = window.V2Ext;
    if (!ext) return;
    var h = ext.h;

    /** GET returning the whole JSON body ({data, total, ...}); V2Ext.api only returns json.data. */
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

    function input(name, placeholder, type, width) {
        return h('input', { name: name, type: type || 'text', placeholder: placeholder || '', style: { padding: '5px 8px', border: '1px solid #d1d5db', borderRadius: '4px', width: width || '150px' } });
    }
    function select(name, options) {
        return h('select', { name: name, style: { padding: '5px 8px', border: '1px solid #d1d5db', borderRadius: '4px' } },
            options.map(function (o) { return h('option', { value: o[0] }, o[1]); }));
    }
    function labeled(label, el) {
        return h('label', { style: { display: 'inline-flex', alignItems: 'center', gap: '4px', margin: '0 12px 8px 0' } }, h('span', { style: { color: '#6b7280' } }, label), el);
    }
    function values(container) {
        var out = {};
        Array.prototype.forEach.call(container.querySelectorAll('input[name],select[name]'), function (el) {
            if (el.type === 'checkbox') out[el.name] = el.checked ? 1 : 0;
            else out[el.name] = el.value.trim();
        });
        return out;
    }
    function pager(state, total, reload) {
        var pages = Math.max(1, Math.ceil(total / state.page_size));
        return h('div', { style: { display: 'flex', alignItems: 'center', gap: '8px', marginTop: '8px' } },
            h('button', { type: 'button', class: 'v2ext-btn', disabled: state.current <= 1, onclick: function () { state.current--; reload(); } }, '上一页'),
            h('span', null, '第 ' + state.current + ' / ' + pages + ' 页，共 ' + total + ' 条'),
            h('button', { type: 'button', class: 'v2ext-btn', disabled: state.current >= pages, onclick: function () { state.current++; reload(); } }, '下一页'));
    }
    function money(cents) { return ext.fmtMoney(cents); }
    function signed(cents) {
        var n = Number(cents) || 0;
        return h('span', { style: { color: n >= 0 ? '#16a34a' : '#dc2626', fontWeight: 600 } }, (n > 0 ? '+' : '') + money(n));
    }
    function toCents(yuan) {
        var n = parseFloat(String(yuan).replace(/[^\d.\-]/g, ''));
        return isFinite(n) ? Math.round(n * 100) : NaN;
    }
    function today(offsetDays) {
        var d = new Date(Date.now() + (offsetDays || 0) * 86400000);
        function p(n) { return n < 10 ? '0' + n : n; }
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
    }

    // ------------------------------------------------------------- ledger
    ext.register({
        id: 'finance-ledger',
        title: '余额流水',
        order: 50,
        render: function (el) {
            var state = { current: 1, page_size: 20, filters: {} };
            var reasons = [['', '全部类型']];
            var reasonSelect = select('reason', reasons);
            var filters = h('div', null,
                labeled('用户ID', input('user_id', '', 'number', '100px')),
                labeled('邮箱', input('email', '完整邮箱')),
                labeled('类型', reasonSelect));
            var userEl = h('div', { style: { margin: '6px 0' } });
            var listEl = h('div', null, '加载中...');
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('p', { style: { marginTop: 0, color: '#6b7280' } }, '记录每一次余额变动（充值、赠送、余额支付、取消退回、退款、佣金划转、管理员调整等）。留空用户条件查看全站流水。'),
                filters,
                h('div', null,
                    h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () { state.current = 1; state.filters = values(filters); load(); } }, '查询'),
                    h('button', { type: 'button', class: 'v2ext-btn', onclick: function () {
                        Array.prototype.forEach.call(filters.querySelectorAll('input,select'), function (i) { i.value = ''; });
                        state.current = 1; state.filters = {}; load();
                    } }, '重置')),
                userEl));
            el.appendChild(listEl);

            function load() {
                listEl.textContent = '加载中...';
                var params = { current: state.current, page_size: state.page_size };
                Object.keys(state.filters).forEach(function (k) { params[k] = state.filters[k]; });
                apiFull('/ext/finance/ledger/fetch', params).then(function (json) {
                    if (reasonSelect.options.length <= 1 && json.reasons) {
                        Object.keys(json.reasons).forEach(function (k) { reasonSelect.appendChild(h('option', { value: k }, json.reasons[k])); });
                    }
                    userEl.textContent = json.user ? ('用户 ' + json.user.email + ' (#' + json.user.id + ')，当前余额 ' + money(json.user.balance)) : '';
                    listEl.innerHTML = '';
                    listEl.appendChild(ext.table([
                        { title: '时间', render: function (r) { return ext.fmtTime(r.created_at); } },
                        { title: '用户', render: function (r) { return (r.email || '-') + ' (#' + r.user_id + ')'; } },
                        { title: '类型', key: 'reason_label' },
                        { title: '变动', render: function (r) { return signed(r.delta); } },
                        { title: '变动后余额', render: function (r) { return r.balance_after === null ? '-' : money(r.balance_after); } },
                        { title: '关联', render: function (r) { return r.trade_no ? ('订单 ' + r.trade_no) : (r.ref_type ? r.ref_type + ' #' + (r.ref_id || '') : '-'); } },
                        { title: '操作人', render: function (r) { return r.operator_id ? (r.operator_email || ('#' + r.operator_id)) : '-'; } },
                        { title: '备注', render: function (r) { return r.remark || ''; } }
                    ], json.data || []));
                    listEl.appendChild(pager(state, json.total || 0, load));
                }).catch(function (e) { listEl.textContent = e.message; });
            }
            load();
        }
    });

    // ------------------------------------------------------------- refunds
    function refundTable(rows) {
        return ext.table([
            { title: '时间', render: function (r) { return ext.fmtTime(r.created_at); } },
            { title: '订单号', key: 'trade_no' },
            { title: '用户', render: function (r) { return (r.email || '-') + ' (#' + r.user_id + ')'; } },
            { title: '金额', render: function (r) { return money(r.amount); } },
            { title: '方式', render: function (r) { return r.method === 'balance' ? '退回余额' : '原路退回（线下）'; } },
            { title: '佣金处理', render: function (r) {
                var parts = [];
                if (r.commission_reduced) parts.push('未发放佣金减少 ' + money(r.commission_reduced));
                if (r.commission_target) parts.push('追回 ' + money(r.commission_clawback) + ' / 应追回 ' + money(r.commission_target));
                if (r.balance_deducted) parts.push('扣回余额 ' + money(r.balance_deducted));
                return parts.join('；') || '-';
            } },
            { title: '撤销套餐', render: function (r) { return r.plan_revoked ? '是' : '否'; } },
            { title: '操作人', render: function (r) { return r.operator_email || (r.operator_id ? '#' + r.operator_id : '-'); } },
            { title: '备注', render: function (r) { return r.remark || ''; } }
        ], rows || []);
    }

    ext.register({
        id: 'finance-refund',
        title: '订单退款',
        order: 51,
        render: function (el) {
            var tradeInput = input('trade_no', '订单号', 'text', '260px');
            var orderEl = h('div');
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('p', { style: { marginTop: 0, color: '#6b7280' } }, '对已完成的订单全额或部分退款。「退回余额」会把金额加到用户余额；「原路退回」只做记录（请在支付平台手动退款，本系统不会调用支付接口）。推广佣金会按退款比例回滚：未发放的直接减少，已发放的从邀请人佣金中追回（不会扣成负数）。'),
                labeled('订单号', tradeInput),
                h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () { loadOrder(tradeInput.value.trim()); } }, '查询订单'),
                orderEl));

            var state = { current: 1, page_size: 20 };
            var listEl = h('div', null, '加载中...');
            el.appendChild(h('h3', null, '退款记录'));
            el.appendChild(listEl);

            function loadOrder(tradeNo) {
                if (!tradeNo) { ext.toast('请输入订单号', 'error'); return; }
                orderEl.textContent = '加载中...';
                ext.api('GET', '/ext/finance/refund/order', { trade_no: tradeNo }).then(function (o) {
                    orderEl.innerHTML = '';
                    orderEl.appendChild(ext.table([{ title: '字段', key: 0 }, { title: '值', key: 1 }], [
                        ['订单号', o.trade_no],
                        ['用户', (o.email || '-') + ' (#' + o.user_id + ')，当前余额 ' + money(o.user_balance)],
                        ['商品', (o.plan_name || '-') + ' / ' + o.period],
                        ['状态', o.status_label],
                        ['实付', money(o.paid_amount) + '（在线 ' + money(o.total_amount) + ' + 手续费 ' + money(o.handling_amount) + ' + 余额 ' + money(o.balance_amount) + '）'],
                        ['已退款', money(o.refunded_total)],
                        ['可退金额', money(o.refundable)],
                        ['推广佣金', o.invite_user_email ? (o.invite_user_email + '：' + o.commission_status_label + '，订单佣金 ' + money(o.commission_balance) + '，已发放 ' + money(o.commission_paid)) : '无邀请人'],
                        ['支付时间', ext.fmtTime(o.paid_at)]
                    ]));
                    if (o.refunds && o.refunds.length) {
                        orderEl.appendChild(h('div', { style: { fontWeight: 600, margin: '8px 0' } }, '该订单的退款'));
                        orderEl.appendChild(refundTable(o.refunds));
                    }
                    if (o.block_reason) {
                        orderEl.appendChild(h('p', { style: { color: '#dc2626' } }, o.block_reason));
                        return;
                    }
                    var amount = input('amount', '最多 ' + money(o.refundable), 'text', '140px');
                    amount.value = money(o.refundable);
                    var method = select('method', o.methods.map(function (m) { return [m, m === 'balance' ? '退回余额' : '原路退回（线下已退）']; }));
                    var revoke = h('input', { type: 'checkbox', name: 'revoke_plan' });
                    var remark = input('remark', '备注（可选）', 'text', '240px');
                    var box = h('div', { class: 'v2ext-card', style: { marginTop: '10px' } },
                        labeled('退款金额', amount), labeled('退款方式', method),
                        o.is_deposit ? h('div', { style: { color: '#b45309', margin: '0 0 8px' } }, '充值订单：将从用户余额扣回退款金额及对应比例的充值赠送。') :
                            labeled('同时撤销套餐', h('span', null, revoke, ' 续费订单回退一个周期，其他订单立即到期')),
                        labeled('备注', remark),
                        h('div', null, h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-danger', onclick: submit }, '确认退款')));
                    orderEl.appendChild(box);

                    function submit() {
                        var cents = toCents(amount.value);
                        if (!(cents > 0)) { ext.toast('请输入有效的退款金额', 'error'); return; }
                        if (cents > o.refundable) { ext.toast('超过可退金额 ' + money(o.refundable), 'error'); return; }
                        var label = method.value === 'balance' ? '退回到用户余额' : '记录为原路退回';
                        if (!window.confirm('确定对订单 ' + o.trade_no + ' 退款 ' + money(cents) + '（' + label + (revoke.checked ? '，并撤销套餐' : '') + '）吗？此操作不可撤销。')) return;
                        ext.api('POST', '/ext/finance/refund/create', {
                            trade_no: o.trade_no, amount: cents, method: method.value, revoke_plan: revoke.checked ? 1 : 0, remark: remark.value.trim()
                        }).then(function () {
                            ext.toast('退款成功', 'success');
                            loadOrder(o.trade_no);
                            state.current = 1; loadList();
                        }).catch(function (e) { ext.toast(e.message, 'error'); });
                    }
                }).catch(function (e) { orderEl.textContent = e.message; });
            }

            function loadList() {
                listEl.textContent = '加载中...';
                apiFull('/ext/finance/refund/fetch', { current: state.current, page_size: state.page_size }).then(function (json) {
                    listEl.innerHTML = '';
                    listEl.appendChild(refundTable(json.data));
                    listEl.appendChild(pager(state, json.total || 0, loadList));
                }).catch(function (e) { listEl.textContent = e.message; });
            }
            loadList();
        }
    });

    // ------------------------------------------------------------- report
    ext.register({
        id: 'finance-report',
        title: '财务报表',
        order: 52,
        render: function (el) {
            var start = input('start_date', '', 'date', '150px');
            var end = input('end_date', '', 'date', '150px');
            start.value = today(-29); end.value = today(0);
            var group = select('group', [['day', '按日'], ['month', '按月']]);
            var filters = h('div', null, labeled('开始', start), labeled('结束', end), labeled('统计周期', group));
            var out = h('div');
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('p', { style: { marginTop: 0, color: '#6b7280' } }, '收入 = 在线支付金额（不含手续费）；净收入 = 收入 − 退款 − 佣金支出 + 佣金追回。余额消费不是新增收入，单独列出。按日最多 366 天，按月最多 60 个月。'),
                filters,
                h('div', null,
                    h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: load }, '查询'),
                    h('button', { type: 'button', class: 'v2ext-btn', onclick: exportCsv }, '导出 CSV（Excel）'))));
            el.appendChild(out);

            function params() { return values(filters); }

            function exportCsv() {
                var p = params();
                ext.api('GET', '/ext/finance/report/export', p).then(function (res) {
                    if (res && res.__blob) ext.download('finance-report-' + p.start_date + '-' + p.end_date + '-' + p.group + '.csv', res.__blob);
                    else ext.toast('导出失败', 'error');
                }).catch(function (e) { ext.toast(e.message, 'error'); });
            }

            function load() {
                out.textContent = '加载中...';
                ext.api('GET', '/ext/finance/report/fetch', params()).then(function (r) {
                    out.innerHTML = '';
                    var t = r.totals;
                    out.appendChild(h('div', { style: { display: 'flex', gap: '12px', flexWrap: 'wrap', margin: '8px 0' } },
                        [['收入', t.income], ['退款', t.refund_total], ['佣金支出', t.commission], ['净收入', t.net_income], ['余额消费', t.balance_paid]].map(function (c) {
                            return h('div', { class: 'v2ext-card', style: { minWidth: '120px' } },
                                h('div', { style: { color: '#6b7280' } }, c[0]), h('div', { style: { fontSize: '20px', fontWeight: 600 } }, money(c[1])));
                        })));
                    var rows = r.rows.concat([t]);
                    out.appendChild(ext.table([
                        { title: '周期', key: 'period' },
                        { title: '订单数', key: 'order_count' },
                        { title: '收入', render: function (x) { return money(x.income); } },
                        { title: '手续费', render: function (x) { return money(x.handling_fee); } },
                        { title: '其中充值', render: function (x) { return money(x.deposit_income); } },
                        { title: '余额消费', render: function (x) { return money(x.balance_paid); } },
                        { title: '佣金支出', render: function (x) { return money(x.commission); } },
                        { title: '退款(余额/原路)', render: function (x) { return money(x.refund_total) + ' (' + money(x.refund_balance) + ' / ' + money(x.refund_original) + ')'; } },
                        { title: '佣金追回', render: function (x) { return money(x.commission_clawback); } },
                        { title: '净收入', render: function (x) { return h('b', null, money(x.net_income)); } }
                    ], rows));
                    out.appendChild(h('h3', null, '支付渠道占比'));
                    out.appendChild(ext.table([
                        { title: '渠道', key: 'name' },
                        { title: '订单数', key: 'order_count' },
                        { title: '收入', render: function (c) { return money(c.income); } },
                        { title: '手续费', render: function (c) { return money(c.handling_fee); } },
                        { title: '占比', render: function (c) {
                            return h('div', { style: { display: 'flex', alignItems: 'center', gap: '6px' } },
                                h('div', { style: { width: '120px', height: '8px', background: '#e5e7eb', borderRadius: '4px', overflow: 'hidden' } },
                                    h('div', { style: { width: Math.min(100, Number(c.share) || 0) + '%', height: '100%', background: '#2563eb' } })),
                                h('span', null, c.share + '%'));
                        } }
                    ], r.channels));
                }).catch(function (e) { out.textContent = e.message; });
            }
            load();
        }
    });

    // ------------------------------------------------------------- coupons
    ext.register({
        id: 'finance-coupon',
        title: '优惠券规则与统计',
        order: 53,
        render: function (el) {
            var listEl = h('div', null, '加载中...');
            el.appendChild(h('div', { class: 'v2ext-card' },
                h('p', { style: { marginTop: 0, color: '#6b7280' } }, '为优惠券增加额外限制：仅限新用户（无已支付订单）、仅限新购（不能用于续费/变更/重置流量）、限定支付方式（结账时校验）、是否可与用户会员折扣叠加。优惠金额统计只计算优惠券部分（不含会员折扣），统计已支付订单。')));
            el.appendChild(listEl);
            var payments = [];

            function ruleText(rule) {
                if (!rule) return '无额外限制';
                var parts = [];
                if (rule.new_user_only) parts.push('仅新用户');
                if (rule.first_order_only) parts.push('仅新购');
                if (!rule.allow_vip_stack) parts.push('不与会员折扣叠加');
                if (rule.payment_ids && rule.payment_ids.length) {
                    parts.push('支付方式：' + rule.payment_ids.map(function (id) {
                        var p = payments.filter(function (x) { return x.id === id; })[0];
                        return p ? p.name : ('#' + id);
                    }).join('、'));
                }
                return parts.join('；') || '无额外限制';
            }

            function editRule(coupon, rule) {
                rule = rule || { new_user_only: 0, first_order_only: 0, allow_vip_stack: 1, payment_ids: [] };
                var box = h('div', { style: { width: '460px', maxWidth: '86vw' } });
                function check(name, label, checked) {
                    return h('label', { style: { display: 'block', margin: '6px 0' } }, h('input', { type: 'checkbox', name: name, checked: !!checked }), ' ', label);
                }
                box.appendChild(check('new_user_only', '仅限新用户（没有已支付订单）', rule.new_user_only));
                box.appendChild(check('first_order_only', '仅限新购订单（不含续费、变更订阅、重置流量）', rule.first_order_only));
                box.appendChild(check('allow_vip_stack', '允许与用户会员折扣叠加', rule.allow_vip_stack));
                box.appendChild(h('div', { style: { margin: '8px 0 4px', fontWeight: 600 } }, '限定支付方式（都不勾选 = 不限）'));
                var payBox = h('div');
                payments.forEach(function (p) {
                    payBox.appendChild(h('label', { style: { display: 'block', margin: '4px 0' } },
                        h('input', { type: 'checkbox', value: String(p.id), checked: (rule.payment_ids || []).indexOf(p.id) !== -1 }),
                        ' ' + p.name + (p.enable ? '' : '（未启用）')));
                });
                if (!payments.length) payBox.appendChild(h('span', { style: { color: '#6b7280' } }, '暂无支付方式'));
                box.appendChild(payBox);
                var m;
                box.appendChild(h('div', { style: { marginTop: '12px' } }, h('button', { type: 'button', class: 'v2ext-btn v2ext-btn-primary', onclick: function () {
                    var data = { coupon_id: coupon.id };
                    ['new_user_only', 'first_order_only', 'allow_vip_stack'].forEach(function (n) { data[n] = box.querySelector('[name=' + n + ']').checked ? 1 : 0; });
                    data.payment_ids = Array.prototype.filter.call(payBox.querySelectorAll('input'), function (i) { return i.checked; }).map(function (i) { return Number(i.value); });
                    ext.api('POST', '/ext/finance/coupon/rule/save', data).then(function () {
                        ext.toast('已保存', 'success'); m.close(); load();
                    }).catch(function (e) { ext.toast(e.message, 'error'); });
                } }, '保存')));
                m = ext.modal('优惠券规则：' + coupon.name + '（' + coupon.code + '）', box);
            }

            function showOrders(coupon) {
                var state = { current: 1, page_size: 20 };
                var wrap = h('div', { style: { width: '820px', maxWidth: '90vw' } }, '加载中...');
                ext.modal('使用记录：' + coupon.name + '（' + coupon.code + '）', wrap);
                function loadOrders() {
                    apiFull('/ext/finance/coupon/orders', { coupon_id: coupon.id, current: state.current, page_size: state.page_size }).then(function (json) {
                        wrap.innerHTML = '';
                        wrap.appendChild(ext.table([
                            { title: '订单号', key: 'trade_no' },
                            { title: '用户', render: function (r) { return (r.email || '-') + ' (#' + r.user_id + ')'; } },
                            { title: '周期', key: 'period' },
                            { title: '优惠', render: function (r) { return money(r.coupon_discount); } },
                            { title: '实付', render: function (r) { return money((r.total_amount || 0) + (r.balance_amount || 0)); } },
                            { title: '支付时间', render: function (r) { return ext.fmtTime(r.paid_at || r.created_at); } }
                        ], json.data || []));
                        wrap.appendChild(pager(state, json.total || 0, loadOrders));
                    }).catch(function (e) { wrap.textContent = e.message; });
                }
                loadOrders();
            }

            function load() {
                listEl.textContent = '加载中...';
                Promise.all([
                    apiFull('/coupon/fetch', { current: 1, pageSize: 500 }),
                    ext.api('GET', '/ext/finance/coupon/summary'),
                    payments.length ? Promise.resolve({ data: payments }) : apiFull('/payment/fetch', {})
                ]).then(function (res) {
                    payments = (res[2].data || []).map(function (p) { return { id: Number(p.id), name: p.name, enable: p.enable }; });
                    var summary = {};
                    (res[1] || []).forEach(function (s) { summary[s.coupon_id] = s; });
                    var coupons = res[0].data || [];
                    listEl.innerHTML = '';
                    listEl.appendChild(ext.table([
                        { title: 'ID', key: 'id' },
                        { title: '名称', key: 'name' },
                        { title: '券码', key: 'code' },
                        { title: '优惠', render: function (c) { return Number(c.type) === 1 ? ('减 ' + money(c.value)) : (c.value + '% 折扣'); } },
                        { title: '额外规则', render: function (c) { return ruleText(summary[c.id] && summary[c.id].rule); } },
                        { title: '使用次数', render: function (c) { return summary[c.id] ? summary[c.id].used_count + '（' + summary[c.id].user_count + ' 人）' : '0'; } },
                        { title: '优惠总额', render: function (c) { return money(summary[c.id] ? summary[c.id].total_discount : 0); } },
                        { title: '带来实付', render: function (c) { return money(summary[c.id] ? summary[c.id].total_paid : 0); } },
                        { title: '操作', render: function (c) {
                            return h('span', null,
                                h('a', { href: 'javascript:;', onclick: function () { editRule(c, summary[c.id] && summary[c.id].rule); } }, '设置规则'), ' | ',
                                h('a', { href: 'javascript:;', onclick: function () { showOrders(c); } }, '使用记录'));
                        } }
                    ], coupons));
                    if ((res[0].total || 0) > coupons.length) listEl.appendChild(h('p', { style: { color: '#6b7280' } }, '仅显示最近 ' + coupons.length + ' 张优惠券。'));
                }).catch(function (e) { listEl.textContent = e.message; });
            }
            load();
        }
    });
})();
