/*
 * Area "account": ticket image attachments (#19). The same file is used for the
 * user theme (public/assets/ext/user) and the admin panel (public/assets/ext/admin);
 * keep both copies identical.
 *
 * How it hooks into the compiled ticket chat view (no source available):
 *  - V2Ext.onResponse watches GET .../ticket/fetch?id=N to learn the open ticket and the
 *    order of its messages; the chat renders one child of .js-chat-messages per message.
 *  - thumbnails are appended to each message bubble; images are fetched with the
 *    Authorization header and shown through blob: URLs (no token in image URLs).
 *  - an "添加图片" bar is added to .js-chat-form (also: paste an image into the input).
 *    Uploads attach to your latest message if you wrote the last one, otherwise they are
 *    sent with your next message (press Enter as usual).
 * Backend: app/Ext/TicketAttachment, routes in app/Http/Routes/V1/AccountRoute.php.
 */
(function () {
    var ext = window.V2Ext;
    if (!ext) return;
    var h = ext.h;
    var cfg = (ext.config.publicConfig || {}).ticketAttachment || {};
    if (!cfg.enabled) return;

    var BASE = ext.mode === 'admin' ? '/ext/ticket-attachment' : '/user/ext/ticket-attachment';
    var FETCH_RE = /\/ticket\/fetch\?(?:.*&)?id=(\d+)/;
    var state = { ticketId: null, messageIds: [], attachments: [], blobUrls: {}, loading: null };

    function api(method, path, data) { return ext.api(method, BASE + path, data); }

    function loadAttachments(ticketId) {
        var p = api('GET', '/fetch', { ticket_id: ticketId }).then(function (rows) {
            if (state.ticketId !== ticketId) return;
            state.attachments = Array.isArray(rows) ? rows : [];
            schedule();
        }).catch(function () { /* the ticket view keeps working without attachments */ });
        state.loading = p;
        return p;
    }

    function imageUrl(id) {
        if (state.blobUrls[id]) return Promise.resolve(state.blobUrls[id]);
        return api('GET', '/file', { id: id }).then(function (res) {
            if (!res || !res.__blob) throw new Error('not an image');
            var url = URL.createObjectURL(res.__blob);
            state.blobUrls[id] = url;
            return url;
        });
    }

    function thumb(a, onRemove) {
        var img = h('img', { alt: '图片', style: { width: '72px', height: '72px', objectFit: 'cover', borderRadius: '4px', cursor: 'zoom-in', background: '#e5e7eb', display: 'block' } });
        imageUrl(a.id).then(function (u) { img.src = u; }).catch(function () { img.alt = '加载失败'; });
        img.addEventListener('click', function (e) {
            e.stopPropagation();
            imageUrl(a.id).then(function (u) {
                ext.modal('图片', h('img', { src: u, alt: '', style: { maxWidth: '86vw', maxHeight: '78vh', display: 'block' } }));
            });
        });
        var wrap = h('span', { style: { position: 'relative', display: 'inline-block', margin: '4px 6px 0 0' } }, img);
        if (onRemove) {
            wrap.appendChild(h('button', {
                type: 'button', title: '移除',
                style: { position: 'absolute', top: '-6px', right: '-6px', width: '20px', height: '20px', borderRadius: '50%', border: 'none', background: '#dc2626', color: '#fff', cursor: 'pointer', lineHeight: '18px', padding: 0 },
                onclick: function (e) { e.stopPropagation(); onRemove(a); }
            }, '×'));
        }
        return wrap;
    }

    function removeAttachment(a) {
        if (!window.confirm('移除这张图片？')) return;
        api('POST', '/delete', { id: a.id }).then(function () {
            loadAttachments(state.ticketId);
        }).catch(function (e) { ext.toast(e.message, 'error'); });
    }

    function upload(files) {
        var ticketId = state.ticketId;
        if (!ticketId || !files || !files.length) return;
        var max = (cfg.max_kb || 2048) * 1024;
        var list = Array.prototype.slice.call(files, 0, cfg.max_count || 3);
        var chain = Promise.resolve();
        list.forEach(function (f) {
            chain = chain.then(function () {
                if (!/^image\/(jpeg|png|webp|gif)$/.test(f.type)) { ext.toast('仅支持 jpg / png / webp / gif 图片', 'error'); return; }
                if (f.size > max) { ext.toast('图片不能超过 ' + cfg.max_kb + ' KB', 'error'); return; }
                var fd = new FormData();
                fd.append('ticket_id', ticketId);
                fd.append('file', f, f.name || 'image');
                return api('POST', '/upload', fd).catch(function (e) { ext.toast(e.message, 'error'); });
            });
        });
        chain.then(function () { loadAttachments(ticketId); });
    }

    // ------------------------------------------------------------ DOM decoration
    function decorateMessages() {
        var box = document.querySelector('.js-chat-messages');
        if (!box || !state.ticketId) return;
        var byMessage = {};
        state.attachments.forEach(function (a) {
            if (a.message_id === null || a.message_id === undefined) return;
            (byMessage[a.message_id] = byMessage[a.message_id] || []).push(a);
        });
        var children = box.children;
        for (var i = 0; i < children.length && i < state.messageIds.length; i++) {
            var row = children[i];
            var items = byMessage[state.messageIds[i]] || [];
            var key = items.map(function (a) { return a.id; }).join(',');
            var existing = row.querySelector('.v2ext-ta-thumbs');
            if (existing && existing.getAttribute('data-key') === key) continue;
            if (existing) existing.parentNode.removeChild(existing);
            if (!items.length) continue;
            var bubble = row.querySelector('.d-inline-block') || row;
            var holder = h('div', { class: 'v2ext-ta-thumbs', 'data-key': key, style: { marginTop: '6px' } });
            items.forEach(function (a) { holder.appendChild(thumb(a, null)); });
            bubble.appendChild(holder);
        }
    }

    function decorateForm() {
        var form = document.querySelector('.js-chat-form');
        if (!form || !state.ticketId) return;
        var bar = form.querySelector('.v2ext-ta-bar');
        if (!bar) {
            var input = h('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp,image/gif', multiple: true, style: { display: 'none' } });
            input.addEventListener('change', function () { upload(input.files); input.value = ''; });
            bar = h('div', { class: 'v2ext-ta-bar', style: { display: 'flex', flexWrap: 'wrap', alignItems: 'center', gap: '4px', padding: '0 0 6px' } },
                h('button', { type: 'button', class: 'v2ext-btn', style: { padding: '2px 10px' }, onclick: function () { input.click(); } }, '添加图片'),
                h('small', { class: 'v2ext-ta-hint', style: { color: '#6b7280' } }, ''),
                h('span', { class: 'v2ext-ta-staged' }),
                input);
            form.insertBefore(bar, form.firstChild);
            var text = form.querySelector('.js-chat-input');
            if (text && !text.getAttribute('data-v2ext-paste')) {
                text.setAttribute('data-v2ext-paste', '1');
                text.addEventListener('paste', function (e) {
                    var items = (e.clipboardData && e.clipboardData.files) || [];
                    if (items.length) { e.preventDefault(); upload(items); }
                });
            }
        }
        var staged = state.attachments.filter(function (a) { return a.mine && (a.message_id === null || a.message_id === undefined); });
        var key = staged.map(function (a) { return a.id; }).join(',');
        var holder = bar.querySelector('.v2ext-ta-staged');
        var hint = bar.querySelector('.v2ext-ta-hint');
        var hintText = staged.length ? '以下图片将随您的下一条消息发送：' : '最多 ' + (cfg.max_count || 3) + ' 张，每张不超过 ' + (cfg.max_kb || 2048) + ' KB，也可直接粘贴图片';
        if (hint.textContent !== hintText) hint.textContent = hintText; // avoid feeding the MutationObserver
        if (holder.getAttribute('data-key') === key) return;
        holder.setAttribute('data-key', key);
        holder.textContent = '';
        staged.forEach(function (a) { holder.appendChild(thumb(a, removeAttachment)); });
    }

    var scheduled = false;
    function schedule() {
        if (scheduled) return;
        scheduled = true;
        setTimeout(function () {
            scheduled = false;
            try { decorateMessages(); decorateForm(); } catch (e) { console.error('[v2ext ticket-attachment]', e); }
        }, 60);
    }

    ext.onResponse(function (ctx, res) {
        var method = ((ctx.init && ctx.init.method) || 'GET').toUpperCase();
        if (method !== 'GET' || !res || !res.ok) return;
        var m = FETCH_RE.exec(ctx.url || '');
        if (!m) return;
        var ticketId = parseInt(m[1], 10);
        res.clone().json().then(function (json) {
            var t = json && json.data;
            if (!t || !Array.isArray(t.message)) return;
            var ids = t.message.map(function (msg) { return msg.id; });
            var changed = state.ticketId !== ticketId || ids.join(',') !== state.messageIds.join(',');
            if (state.ticketId !== ticketId) state.attachments = [];
            state.ticketId = ticketId;
            state.messageIds = ids;
            // the chat views poll every 5 s: reload attachments only when something changed, or every 30 s
            if (changed || Date.now() - (state.loadedAt || 0) > 30000) {
                state.loadedAt = Date.now();
                loadAttachments(ticketId);
            } else {
                schedule();
            }
        }).catch(function () { /* ignore */ });
    });

    ext.register({
        id: 'ticket-attachment',
        title: '工单图片',
        order: 81,
        init: function () {
            function boot() {
                if (window.MutationObserver) {
                    new MutationObserver(function () {
                        if (state.ticketId && document.querySelector('.js-chat-messages')) schedule();
                    }).observe(document.body, { childList: true, subtree: true });
                }
            }
            if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
        }
    });
})();
