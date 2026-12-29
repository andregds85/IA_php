/* ==========================================================================
   OpenCode PHP — frontend (JS puro, sem dependências)
   ========================================================================== */
(function () {
    'use strict';

    // ---------------------------------------------------------------------
    // Utilidades gerais
    // ---------------------------------------------------------------------
    const $ = (id) => document.getElementById(id);

    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[c]));

    function fmtBytes(n) {
        n = Number(n) || 0;
        if (n < 1024) return n + ' B';
        if (n < 1024 * 1024) return (n / 1024).toFixed(1).replace('.', ',') + ' KB';
        return (n / (1024 * 1024)).toFixed(1).replace('.', ',') + ' MB';
    }

    function fmtDuration(ms) {
        ms = Number(ms) || 0;
        if (ms < 1000) return ms + ' ms';
        if (ms < 60000) return (ms / 1000).toFixed(1).replace('.', ',') + ' s';
        const min = Math.floor(ms / 60000);
        const sec = Math.round((ms % 60000) / 1000);
        return min + ' min ' + sec + ' s';
    }

    function relativeTime(dt) {
        if (!dt) return '';
        const d = new Date(String(dt).replace(' ', 'T'));
        if (isNaN(d.getTime())) return '';
        const diff = (Date.now() - d.getTime()) / 1000;
        if (diff < 60) return 'agora';
        if (diff < 3600) return 'há ' + Math.floor(diff / 60) + ' min';
        if (diff < 86400) return 'há ' + Math.floor(diff / 3600) + ' h';
        if (diff < 86400 * 7) return 'há ' + Math.floor(diff / 86400) + ' d';
        return d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit', year: '2-digit' });
    }

    // ---------------------------------------------------------------------
    // Estado
    // ---------------------------------------------------------------------
    const state = {
        settings: null,
        providers: {},
        freeModels: [],
        app: {},
        sessions: [],
        session: null,
        messages: [],
        workspaceExists: true,
        draftWorkspace: null,
        activeRun: null,
        statusText: '',
        cancelling: false,
        live: null,
        lastAssistantBody: null,
        polling: null,
        busy: false,
        selectSeq: 0,
        lastEventError: null,
        toolViews: new Map(),
        models: [],
        filesOpen: false,
        filesPath: '.',
        previewText: '',
    };

    const els = {};

    function cacheEls() {
        [
            'app', 'sidebar', 'sidebar-backdrop', 'btn-toggle-sidebar', 'btn-new-session', 'session-list',
            'btn-settings', 'api-status', 'session-title', 'btn-workspace', 'workspace-path', 'run-status',
            'run-status-text', 'btn-stop', 'btn-files', 'model-bar', 'chat-scroll', 'messages', 'empty-state',
            'empty-warning', 'input', 'btn-send', 'btn-send-label', 'files-panel', 'btn-files-close',
            'files-path', 'files-list', 'settings-modal', 'btn-close-settings', 'btn-cancel-settings',
            'settings-form', 'sel-provider', 'provider-hint', 'inp-base-url', 'inp-api-key', 'clear-key-wrap',
            'chk-clear-key', 'key-hint', 'inp-model', 'models-list', 'btn-load-models', 'models-info',
            'inp-temperature', 'inp-max-tokens', 'inp-max-steps', 'inp-command-timeout', 'chk-allow-commands',
            'inp-blocked-commands', 'inp-workspace-root', 'inp-workspace', 'inp-php-bin', 'inp-system-extra',
            'test-result', 'btn-test', 'btn-save-settings', 'preview-modal', 'preview-title', 'preview-meta',
            'btn-copy-preview', 'btn-close-preview', 'preview-content', 'toasts', 'free-models', 'models-chips',
        ].forEach((id) => { els[id] = $(id); });
        // aliases em camelCase
        const aliases = {
            app: 'app', input: 'input', messages: 'messages', toasts: 'toasts', modelBar: 'model-bar',
            sessionList: 'session-list', sessionTitle: 'session-title', workspacePath: 'workspace-path',
            runStatus: 'run-status', runStatusText: 'run-status-text', btnStop: 'btn-stop',
            btnFiles: 'btn-files', btnSend: 'btn-send', btnSendLabel: 'btn-send-label',
            btnWorkspace: 'btn-workspace', chatScroll: 'chat-scroll', emptyState: 'empty-state',
            filesPanel: 'files-panel', filesPath: 'files-path', filesList: 'files-list',
            settingsModal: 'settings-modal', selProvider: 'sel-provider', providerHint: 'provider-hint',
            keyHint: 'key-hint', modelsList: 'models-list', modelsInfo: 'models-info',
            previewModal: 'preview-modal', previewTitle: 'preview-title', previewMeta: 'preview-meta',
            previewContent: 'preview-content', apiKey: 'inp-api-key', baseUrl: 'inp-base-url',
            model: 'inp-model', chkClearKey: 'chk-clear-key',
            freeModels: 'free-models', modelsChips: 'models-chips',
        };
        Object.entries(aliases).forEach(([name, id]) => { els[name] = els[id]; });
    }

    async function api(action, { method = 'GET', data = null, params = {} } = {}) {
        const url = new URL('api.php', window.location.href);
        url.searchParams.set('action', action);
        Object.entries(params || {}).forEach(([k, v]) => {
            if (v !== undefined && v !== null) url.searchParams.set(k, v);
        });
        const opts = { method, headers: { 'Accept': 'application/json' } };
        if (data !== null) {
            opts.method = method === 'GET' ? 'POST' : method;
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(data);
        }
        let res;
        try {
            res = await fetch(url.toString(), opts);
        } catch (networkError) {
            throw new Error('Sem conexão com o servidor local (Apache está rodando?)');
        }
        let json = null;
        const raw = await res.text();
        try { json = JSON.parse(raw); } catch (_e) { /* resposta não-JSON */ }
        if (!json) {
            throw new Error('Resposta inválida do servidor (HTTP ' + res.status + '). Verifique os logs em storage/logs.');
        }
        if (!res.ok || json.error) {
            const err = new Error(json.error || ('Erro HTTP ' + res.status));
            err.status = res.status;
            throw err;
        }
        return json;
    }

    // ---------------------------------------------------------------------
    // Toasts
    // ---------------------------------------------------------------------
    function toast(message, kind = 'info', ms = 4500) {
        if (!els.toasts) return;
        const el = document.createElement('div');
        el.className = 'toast ' + kind;
        const msg = document.createElement('span');
        msg.className = 'toast-msg';
        msg.textContent = String(message);
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'toast-x';
        close.textContent = '✕';
        close.addEventListener('click', () => el.remove());
        el.append(msg, close);
        els.toasts.appendChild(el);
        setTimeout(() => {
            el.classList.add('out');
            setTimeout(() => el.remove(), 260);
        }, ms);
    }

    // ---------------------------------------------------------------------
    // Markdown (renderizador próprio e seguro: escapa HTML antes)
    // ---------------------------------------------------------------------
    function inlineMd(raw) {
        const parts = String(raw).split(/(`[^`\n]+`)/g);
        let out = '';
        for (let i = 0; i < parts.length; i++) {
            if (i % 2 === 1) {
                out += '<code>' + esc(parts[i].slice(1, -1)) + '</code>';
                continue;
            }
            let s = esc(parts[i]);
            s = s.replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>');
            s = s.replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>');
            s = s.replace(/__([^_\n]+)__/g, '<strong>$1</strong>');
            s = s.replace(/~~([^~\n]+)~~/g, '<del>$1</del>');
            s = s.replace(/(^|[\s(])\*([^*\n]+)\*/g, '$1<em>$2</em>');
            s = s.replace(/(^|[\s(])_([^_\n]+)_(?=$|[\s.,;:!?)])/g, '$1<em>$2</em>');
            out += s;
        }
        return out;
    }

    function renderMarkdownBlocks(segment) {
        if (!segment || !segment.trim()) return '';
        const lines = segment.split('\n');
        const isBlockStart = (line) => /^\s*(#{1,6})\s+/.test(line)
            || /^\s*([-*+]|\d+[.)])\s+/.test(line)
            || /^\s*>\s?/.test(line)
            || /^\s*(---+|\*\*\*+|___+)\s*$/.test(line);
        let html = '';
        let i = 0;
        while (i < lines.length) {
            const line = lines[i];
            if (!line.trim()) { i++; continue; }
            let m;
            if ((m = line.match(/^\s*(#{1,6})\s+(.*)$/))) {
                const level = Math.min(6, m[1].length);
                html += '<h' + level + '>' + inlineMd(m[2].replace(/\s+#+\s*$/, '')) + '</h' + level + '>';
                i++;
                continue;
            }
            if (/^\s*(---+|\*\*\*+|___+)\s*$/.test(line)) { html += '<hr>'; i++; continue; }
            if (/^\s*>\s?/.test(line)) {
                const buf = [];
                while (i < lines.length && /^\s*>\s?/.test(lines[i])) {
                    buf.push(lines[i].replace(/^\s*>\s?/, ''));
                    i++;
                }
                html += '<blockquote>' + buf.map((l) => inlineMd(l)).join('<br>') + '</blockquote>';
                continue;
            }
            if (/^\s*[-*+]\s+/.test(line)) {
                const items = [];
                while (i < lines.length && /^\s*[-*+]\s+/.test(lines[i])) {
                    items.push(lines[i].replace(/^\s*[-*+]\s+/, ''));
                    i++;
                }
                html += '<ul>' + items.map((it) => '<li>' + inlineMd(it) + '</li>').join('') + '</ul>';
                continue;
            }
            if (/^\s*\d+[.)]\s+/.test(line)) {
                const items = [];
                while (i < lines.length && /^\s*\d+[.)]\s+/.test(lines[i])) {
                    items.push(lines[i].replace(/^\s*\d+[.)]\s+/, ''));
                    i++;
                }
                html += '<ol>' + items.map((it) => '<li>' + inlineMd(it) + '</li>').join('') + '</ol>';
                continue;
            }
            const buf = [];
            while (i < lines.length && lines[i].trim() && !isBlockStart(lines[i])) {
                buf.push(lines[i]);
                i++;
            }
            if (!buf.length) { buf.push(line); i++; }
            html += '<p>' + buf.map((l) => inlineMd(l.trim())).join('<br>') + '</p>';
        }
        return html;
    }

    function renderMarkdown(src) {
        if (src === null || src === undefined) return '';
        let text = String(src).replace(/\r\n?/g, '\n');
        const blocks = [];
        text = text.replace(/```([^\n`]*)\n?([\s\S]*?)(```|$)/g, (_m, lang, code) => {
            const language = String(lang || '').trim().split(/\s+/)[0] || '';
            blocks.push('<div class="code-block"><div class="code-head"><span class="code-lang">'
                + esc(language || 'código')
                + '</span><button type="button" class="copy-btn">copiar</button></div><pre><code>'
                + esc(String(code).replace(/\n$/, '')) + '</code></pre></div>');
            return '\n\u0000CODE' + (blocks.length - 1) + '\u0000\n';
        });
        const parts = text.split(/\u0000CODE(\d+)\u0000/);
        let html = '';
        for (let i = 0; i < parts.length; i++) {
            if (i % 2 === 1) {
                html += blocks[Number(parts[i])] ?? '';
            } else {
                html += renderMarkdownBlocks(parts[i]);
            }
        }
        return html;
    }

    // ---------------------------------------------------------------------
    // Ferramentas (cartões)
    // ---------------------------------------------------------------------
    const TOOL_ICONS = {
        list_files: '▤', read_file: '▤', search_text: '⌕', write_file: '✎', edit_file: '✎', run_command: '▶',
    };
    const toolIcon = (name) => TOOL_ICONS[name] || '⚙';

    function summarizeToolArgs(name, args) {
        args = args || {};
        switch (name) {
            case 'list_files':
                return (args.path || '.') + (args.pattern ? ' · ' + args.pattern : '');
            case 'read_file':
                return (args.path || '') + (args.offset ? ' · linha ' + args.offset : '');
            case 'search_text':
                return '"' + (args.query || '') + '"' + (args.path && args.path !== '.' ? ' em ' + args.path : '');
            case 'write_file':
                return (args.path || '') + ' · ' + String(args.content ?? '').length + ' caracteres';
            case 'edit_file':
                return (args.path || '') + (args.replace_all ? ' · substituir tudo' : '');
            case 'run_command':
                return String(args.command || '');
            default:
                return Object.keys(args).slice(0, 3).join(', ');
        }
    }

    function clipDeep(value, max = 1500) {
        if (typeof value === 'string') {
            return value.length > max ? value.slice(0, max) + '\n… [+' + (value.length - max) + ' caracteres]' : value;
        }
        if (Array.isArray(value)) return value.slice(0, 60).map((v) => clipDeep(v, max));
        if (value && typeof value === 'object') {
            const out = {};
            let n = 0;
            for (const [k, v] of Object.entries(value)) {
                if (n++ >= 80) { out['…'] = '…'; break; }
                out[k] = clipDeep(v, max);
            }
            return out;
        }
        return value;
    }

    function prettyArgs(args) {
        try { return JSON.stringify(clipDeep(args || {}, 1500), null, 2); }
        catch (_e) { return String(args); }
    }

    function parseToolContent(content) {
        if (content === null || content === undefined) return null;
        if (typeof content === 'object') return content;
        try {
            const v = JSON.parse(content);
            return (v && typeof v === 'object') ? v : { ok: true, raw: String(content) };
        } catch (_e) {
            return { ok: true, raw: String(content) };
        }
    }

    function formatToolResult(name, res) {
        if (res === null || res === undefined) return '(sem resultado)';
        if (typeof res !== 'object') return String(res);
        if (res.raw !== undefined) return String(res.raw);
        if (res.ok === false && res.error !== undefined && res.output === undefined && res.content === undefined && res.matches === undefined && res.entries === undefined && res.files === undefined) {
            return 'Erro: ' + res.error;
        }
        switch (name) {
            case 'read_file': {
                let out = res.content ?? '';
                if (!out && res.error) out = 'Erro: ' + res.error;
                const info = [];
                if (res.note) info.push(res.note);
                if (res.encoding_note) info.push(res.encoding_note);
                return out + (info.length ? '\n\n— ' + info.join(' ') : '');
            }
            case 'list_files': {
                let out;
                if (Array.isArray(res.files)) {
                    out = res.files.length ? res.files.join('\n') : '(nenhum arquivo encontrado)';
                } else {
                    const entries = Array.isArray(res.entries) ? res.entries : [];
                    out = entries.length
                        ? entries.map((e) => e.type === 'dir' ? e.path + '/' : e.path + (e.size != null ? '  (' + fmtBytes(e.size) + ')' : '')).join('\n')
                        : '(pasta vazia)';
                }
                if (res.truncated) out += '\n… (lista truncada)';
                return out;
            }
            case 'search_text': {
                const matches = Array.isArray(res.matches) ? res.matches : [];
                let out = matches.length ? matches.join('\n') : '(nenhum resultado)';
                if (res.truncated) out += '\n… (resultados truncados)';
                return out;
            }
            case 'write_file':
                return 'Arquivo ' + (res.action || 'gravado') + ': ' + res.path + ' (' + res.bytes + ' bytes)';
            case 'edit_file':
                return (res.replacements ?? 0) + ' substituição(ões) em ' + res.path + (res.encoding_note ? '\n' + res.encoding_note : '');
            case 'run_command': {
                let out = '';
                if (res.error && res.ok === false) out += res.error + '\n';
                out += res.output ?? '';
                out += '\n\n[exit code: ' + res.exit_code + (res.timed_out ? ' · TEMPO LIMITE EXCEDIDO' : '') + ']';
                return out;
            }
            default:
                if (res.ok === false && res.error) return 'Erro: ' + res.error;
                return JSON.stringify(res, null, 2);
        }
    }

    function setToolStatus(view, status) {
        view.card.dataset.status = status;
        if (status === 'running') {
            view.statusEl.innerHTML = '<span class="spinner"></span>';
        } else {
            view.statusEl.textContent = status === 'ok' ? '✓' : status === 'pending' ? '…' : '✕';
        }
    }

    function toolViewFor(id, opts) {
        if (state.toolViews.has(id)) return state.toolViews.get(id);
        const card = document.createElement('details');
        card.className = 'tool-card';
        card.dataset.toolId = id;
        card.dataset.status = opts.status || 'running';

        const summary = document.createElement('summary');
        const ico = document.createElement('span');
        ico.className = 'tool-ico';
        ico.textContent = toolIcon(opts.name);
        const nameEl = document.createElement('span');
        nameEl.className = 'tool-name';
        nameEl.textContent = opts.name || 'tool';
        const sumEl = document.createElement('span');
        sumEl.className = 'tool-summary';
        sumEl.textContent = opts.summary ?? summarizeToolArgs(opts.name, opts.args || {});
        const statusEl = document.createElement('span');
        statusEl.className = 'tool-status';
        summary.append(ico, nameEl, sumEl, statusEl);

        const body = document.createElement('div');
        body.className = 'tool-body';
        const secArgs = document.createElement('div');
        secArgs.className = 'tool-sec';
        const labArgs = document.createElement('div');
        labArgs.className = 'tool-label';
        labArgs.textContent = 'Argumentos';
        const argsPre = document.createElement('pre');
        argsPre.className = 'tool-args';
        argsPre.textContent = prettyArgs(opts.args || {});
        secArgs.append(labArgs, argsPre);

        const secRes = document.createElement('div');
        secRes.className = 'tool-sec tool-result-sec hidden';
        const labRes = document.createElement('div');
        labRes.className = 'tool-label';
        labRes.textContent = 'Resultado';
        const resultPre = document.createElement('pre');
        resultPre.className = 'tool-result';
        secRes.append(labRes, resultPre);
        body.append(secArgs, secRes);
        card.append(summary, body);

        const view = { id, name: opts.name || 'tool', card, statusEl, argsPre, resultSec: secRes, resultPre };
        setToolStatus(view, card.dataset.status);
        if (opts.resultText !== undefined && opts.resultText !== null) {
            secRes.classList.remove('hidden');
            resultPre.textContent = opts.resultText;
            if (card.dataset.status === 'error') card.open = true;
        }
        state.toolViews.set(id, view);
        return view;
    }

    function findToolCardInDom(id) {
        const cards = els.messages.querySelectorAll('.tool-card');
        for (const c of cards) {
            if (c.dataset.toolId === id) return c;
        }
        return null;
    }

    function registerViewFromDom(card, name) {
        const view = {
            id: card.dataset.toolId,
            name: name || card.querySelector('.tool-name')?.textContent || 'tool',
            card,
            statusEl: card.querySelector('.tool-status'),
            argsPre: card.querySelector('.tool-args'),
            resultSec: card.querySelector('.tool-result-sec'),
            resultPre: card.querySelector('.tool-result'),
        };
        state.toolViews.set(view.id, view);
        return view;
    }

    // ---------------------------------------------------------------------
    // Renderização de mensagens (persistidas)
    // ---------------------------------------------------------------------
    function buildUserMessage(m) {
        const wrap = document.createElement('div');
        wrap.className = 'msg user';
        const bubble = document.createElement('div');
        bubble.className = 'bubble';
        bubble.textContent = m.content || '';
        wrap.appendChild(bubble);
        return wrap;
    }

    function buildAssistantMessage(m, toolResults, consumed) {
        const wrap = document.createElement('div');
        wrap.className = 'msg assistant';
        const avatar = document.createElement('div');
        avatar.className = 'avatar';
        avatar.textContent = 'AI';
        const bubble = document.createElement('div');
        bubble.className = 'bubble';
        const meta = m.meta || {};

        if (meta.reasoning && String(meta.reasoning).trim() !== '') {
            const det = document.createElement('details');
            det.className = 'reasoning';
            if (!m.content) det.open = true;
            const sum = document.createElement('summary');
            sum.textContent = 'Raciocínio';
            const txt = document.createElement('div');
            txt.className = 'reasoning-text';
            txt.textContent = meta.reasoning;
            det.append(sum, txt);
            bubble.appendChild(det);
        }

        if (m.content) {
            const md = document.createElement('div');
            md.className = 'markdown';
            md.innerHTML = renderMarkdown(m.content);
            bubble.appendChild(md);
        }

        if (Array.isArray(m.tool_calls) && m.tool_calls.length) {
            const cards = document.createElement('div');
            cards.className = 'tool-cards';
            for (const tc of m.tool_calls) {
                const name = (tc.function && tc.function.name) || 'tool';
                let args = {};
                try { args = JSON.parse((tc.function && tc.function.arguments) || '{}') || {}; } catch (_e) { args = {}; }
                const tr = toolResults.get(tc.id);
                let status = 'running';
                let resultText = null;
                if (tr) {
                    consumed.add(tr.id);
                    const parsed = parseToolContent(tr.content);
                    const ok = (parsed && typeof parsed === 'object' && 'ok' in parsed) ? !!parsed.ok : !!(tr.meta && tr.meta.ok);
                    status = ok ? 'ok' : 'error';
                    resultText = formatToolResult(name, parsed);
                } else if (state.activeRun) {
                    status = 'running';
                } else {
                    status = 'error';
                    resultText = 'Sem resultado registrado para esta ferramenta.';
                }
                const view = toolViewFor(tc.id, { name, args, status, resultText });
                cards.appendChild(view.card);
            }
            bubble.appendChild(cards);
        }

        const parts = [];
        if (meta.model) parts.push(String(meta.model));
        const u = meta.usage;
        if (u && (u.prompt_tokens || u.completion_tokens)) {
            parts.push('↑' + (u.prompt_tokens || 0) + ' ↓' + (u.completion_tokens || 0) + ' tokens');
        }
        if (meta.duration_ms) parts.push(fmtDuration(meta.duration_ms));
        if (parts.length && (m.content || (m.tool_calls && m.tool_calls.length))) {
            const line = document.createElement('div');
            line.className = 'meta-line';
            line.textContent = parts.join('  ·  ');
            bubble.appendChild(line);
        }

        wrap.append(avatar, bubble);
        return wrap;
    }

    function renderMessages() {
        state.toolViews.clear();
        state.live = null;
        state.lastAssistantBody = null;
        els.messages.innerHTML = '';
        const msgs = state.messages || [];
        els.emptyState.classList.toggle('hidden', msgs.length > 0);
        if (!msgs.length) return;

        const toolResults = new Map();
        for (const m of msgs) {
            if (m.role === 'tool' && m.tool_call_id) toolResults.set(m.tool_call_id, m);
        }
        const consumed = new Set();
        const frag = document.createDocumentFragment();
        for (const m of msgs) {
            if (m.role === 'user') frag.appendChild(buildUserMessage(m));
            else if (m.role === 'assistant') frag.appendChild(buildAssistantMessage(m, toolResults, consumed));
        }
        els.messages.appendChild(frag);
        scrollToBottom(true, true);
    }

    function appendNotice(kind, title, text) {
        els.emptyState.classList.add('hidden');
        const el = document.createElement('div');
        el.className = 'system-notice ' + kind;
        const strong = document.createElement('strong');
        strong.textContent = title;
        const span = document.createElement('span');
        span.textContent = text;
        el.append(strong, span);
        els.messages.appendChild(el);
        scrollToBottom(true);
    }

    // ---------------------------------------------------------------------
    // Streaming ao vivo (eventos)
    // ---------------------------------------------------------------------
    function scrollToBottom(force = false, instant = false) {
        const sc = els.chatScroll;
        if (!sc) return;
        const near = sc.scrollHeight - sc.scrollTop - sc.clientHeight < 160;
        if (force || near) {
            if (instant) {
                const prev = sc.style.scrollBehavior;
                sc.style.scrollBehavior = 'auto';
                sc.scrollTop = sc.scrollHeight;
                sc.style.scrollBehavior = prev;
            } else {
                sc.scrollTop = sc.scrollHeight;
            }
        }
    }

    function makeTyping() {
        const t = document.createElement('div');
        t.className = 'typing';
        t.innerHTML = '<span></span><span></span><span></span>';
        return t;
    }

    function ensureLive(step) {
        if (state.live && state.live.step === step) return state.live;
        if (state.live) {
            // turno anterior sem assistant_end explícito: finaliza
            if (state.live.typingEl) state.live.typingEl.remove();
            state.live.el.classList.remove('live');
        }
        const wrap = document.createElement('div');
        wrap.className = 'msg assistant live';
        const avatar = document.createElement('div');
        avatar.className = 'avatar';
        avatar.textContent = 'AI';
        const bubble = document.createElement('div');
        bubble.className = 'bubble';
        const body = document.createElement('div');
        body.className = 'live-body';
        bubble.appendChild(body);
        wrap.append(avatar, bubble);
        els.emptyState.classList.add('hidden');
        els.messages.appendChild(wrap);

        const live = {
            step, el: wrap, body, textBuf: '',
            reasonEl: null, reasonTextEl: null, textEl: null, cardsEl: null,
            typingEl: null, raf: false,
        };
        live.typingEl = makeTyping();
        body.appendChild(live.typingEl);
        state.live = live;
        state.lastAssistantBody = null;
        scrollToBottom(true);
        return live;
    }

    function dropTyping(live) {
        if (live && live.typingEl) {
            live.typingEl.remove();
            live.typingEl = null;
        }
    }

    function liveReasoning(text) {
        const live = state.live;
        if (!live || !text) return;
        if (!live.reasonEl) {
            const det = document.createElement('details');
            det.className = 'reasoning';
            det.open = true;
            const sum = document.createElement('summary');
            sum.textContent = 'Raciocínio';
            const txt = document.createElement('div');
            txt.className = 'reasoning-text';
            det.append(sum, txt);
            live.body.insertBefore(det, live.typingEl || null);
            live.reasonEl = det;
            live.reasonTextEl = txt;
            dropTyping(live);
        }
        live.reasonTextEl.textContent += text;
        live.reasonTextEl.scrollTop = live.reasonTextEl.scrollHeight;
        scrollToBottom(false);
    }

    function liveText(text) {
        const live = state.live;
        if (!live || !text) return;
        if (!live.textEl) {
            const md = document.createElement('div');
            md.className = 'markdown live-text';
            live.body.insertBefore(md, live.typingEl || null);
            live.textEl = md;
            dropTyping(live);
        }
        live.textBuf += text;
        if (!live.raf) {
            live.raf = true;
            requestAnimationFrame(() => {
                live.raf = false;
                if (!live.textEl) return;
                live.textEl.innerHTML = renderMarkdown(live.textBuf);
                scrollToBottom(false);
            });
        }
    }

    function liveCardsContainer(live) {
        if (!live.cardsEl) {
            const div = document.createElement('div');
            div.className = 'tool-cards';
            live.body.insertBefore(div, live.typingEl || null);
            live.cardsEl = div;
        }
        return live.cardsEl;
    }

    function beginAssistant(step) {
        ensureLive(step);
    }

    function endAssistant() {
        const live = state.live;
        if (!live) return;
        if (live.textEl) live.textEl.innerHTML = renderMarkdown(live.textBuf);
        dropTyping(live);
        live.el.classList.remove('live');
        state.lastAssistantBody = live.body;
        state.live = null;
    }

    function startTool(data) {
        const id = data.tool_call_id;
        const name = data.name || 'tool';
        const args = data.args || {};
        const summary = data.summary || summarizeToolArgs(name, args);
        if (!id) return;

        if (state.toolViews.has(id)) {
            const view = state.toolViews.get(id);
            setToolStatus(view, 'running');
            view.argsPre.textContent = prettyArgs(args);
            view.resultSec.classList.add('hidden');
            return;
        }

        const live = state.live;
        let body = null;
        if (live) body = live.body;
        else if (state.lastAssistantBody) body = state.lastAssistantBody;

        let cardsEl;
        if (live && live.body === body) {
            cardsEl = liveCardsContainer(live);
            dropTyping(live);
        } else if (body) {
            cardsEl = body.querySelector('.tool-cards');
            if (!cardsEl) {
                cardsEl = document.createElement('div');
                cardsEl.className = 'tool-cards';
                body.appendChild(cardsEl);
            }
        } else {
            // Eventos começaram no meio de um passo (raro): cria um balão novo.
            const fallback = ensureLive(0);
            dropTyping(fallback);
            body = fallback.body;
            cardsEl = liveCardsContainer(fallback);
        }

        const view = toolViewFor(id, { name, args, summary, status: 'running' });
        cardsEl.appendChild(view.card);
        scrollToBottom(false);
    }

    function endTool(data) {
        const id = data.tool_call_id;
        if (!id) return;
        const name = data.name || 'tool';
        const result = data.result || {};
        const ok = !!data.ok;

        let view = state.toolViews.get(id);
        if (!view) {
            const card = findToolCardInDom(id);
            if (!card) return;
            view = registerViewFromDom(card, name);
        }
        setToolStatus(view, ok ? 'ok' : 'error');
        view.resultSec.classList.remove('hidden');
        view.resultPre.textContent = formatToolResult(name, result);
        if (!ok) view.card.open = true;
        scrollToBottom(false);
    }

    function handleEvent(ev) {
        if (!ev || !ev.type) return;
        const d = ev.data || {};
        switch (ev.type) {
            case 'assistant_start':
                state.statusText = '';
                beginAssistant(Number(d.step || 0));
                updateRunUI();
                break;
            case 'status':
                state.statusText = String(d.message || '');
                updateRunUI();
                break;
            case 'reasoning_delta':
                if (state.statusText) { state.statusText = ''; updateRunUI(); }
                liveReasoning(String(d.text || ''));
                break;
            case 'text_delta':
                if (state.statusText) { state.statusText = ''; updateRunUI(); }
                liveText(String(d.text || ''));
                break;
            case 'assistant_end':
                endAssistant();
                break;
            case 'tool_start':
                startTool(d);
                break;
            case 'tool_end':
                endTool(d);
                break;
            case 'error':
                state.lastEventError = d.message || 'Erro desconhecido.';
                break;
            default:
                break; // done / cancelled são tratados pelo status da execução
        }
    }

    // ---------------------------------------------------------------------
    // Execução (polling)
    // ---------------------------------------------------------------------
    function stopPolling() {
        const p = state.polling;
        if (p) {
            p.stopped = true;
            if (p.timer) clearTimeout(p.timer);
        }
        state.polling = null;
    }

    function startPolling(runId, after) {
        stopPolling();
        state.polling = { runId, after: after || 0, timer: null, stopped: false, errors: 0 };
        pollOnce();
    }

    async function pollOnce() {
        const p = state.polling;
        if (!p || p.stopped) return;
        try {
            const res = await api('run.poll', { params: { run_id: p.runId, after: p.after } });
            if (!p || p.stopped) return;
            p.errors = 0;
            for (const ev of (res.events || [])) handleEvent(ev);
            p.after = Math.max(p.after, res.last_seq || 0);
            const run = res.run;
            if (state.activeRun && state.activeRun.id === run.id && (run.status === 'queued' || run.status === 'running')) {
                state.activeRun.status = run.status;
            }
            updateRunUI();
            if (run.status === 'done' || run.status === 'error' || run.status === 'cancelled') {
                await finishRun(run);
                return;
            }
            p.timer = setTimeout(pollOnce, 260);
        } catch (e) {
            if (!p || p.stopped) return;
            p.errors = (p.errors || 0) + 1;
            if (p.errors >= 8) {
                stopPolling();
                state.activeRun = null;
                updateRunUI();
                updateComposer();
                toast('Não foi possível acompanhar a execução: ' + e.message, 'error', 8000);
                return;
            }
            p.timer = setTimeout(pollOnce, 650);
        }
    }

    async function finishRun(run) {
        stopPolling();
        state.live = null;
        state.lastAssistantBody = null;
        state.activeRun = null;
        state.statusText = '';
        state.cancelling = false;
        await loadMessages();
        await refreshSessions();
        renderHeader();
        updateComposer();
        if (run.status === 'error') {
            const msg = run.error || state.lastEventError || 'Erro desconhecido.';
            appendNotice('error', 'Erro na execução', msg);
            toast('A execução falhou: ' + msg, 'error', 9000);
        } else if (run.status === 'cancelled') {
            appendNotice('warn', 'Execução cancelada', 'A execução foi interrompida pelo usuário.');
        }
        focusInputIfIdle();
    }

    async function attachToRun(runId) {
        stopPolling();
        state.live = null;
        state.lastAssistantBody = null;
        state.cancelling = false;
        const sid = state.session ? state.session.id : null;
        const res = await api('run.attach', { params: { run_id: runId } });
        if (sid && state.session && state.session.id !== sid) return; // usuário trocou de sessão
        if (res.session) state.session = res.session;
        state.messages = res.messages || [];
        state.workspaceExists = !!res.workspace_exists;
        state.statusText = '';
        const active = res.run.status === 'queued' || res.run.status === 'running';
        state.activeRun = active ? res.run : null;
        state.lastEventError = null;

        renderHeader();
        renderSessions();
        renderMessages();
        updateRunUI();
        updateComposer();

        if (!active) {
            await refreshSessions();
            if (res.run.status === 'error') {
                const msg = res.run.error || 'Erro desconhecido.';
                appendNotice('error', 'Erro na execução', msg);
                toast('A execução falhou: ' + msg, 'error', 9000);
            } else if (res.run.status === 'cancelled') {
                appendNotice('warn', 'Execução cancelada', 'A execução foi interrompida pelo usuário.');
            }
            return;
        }
        for (const ev of (res.events || [])) handleEvent(ev);
        startPolling(runId, res.last_seq || 0);
    }

    async function cancelRun() {
        if (!state.activeRun || state.cancelling) return;
        state.cancelling = true;
        els.btnStop.disabled = true;
        els.btnStop.textContent = 'Cancelando…';
        try {
            await api('run.cancel', { method: 'POST', data: { run_id: state.activeRun.id } });
        } catch (e) {
            state.cancelling = false;
            toast('Não foi possível cancelar: ' + e.message, 'error', 6000);
        }
        updateRunUI();
    }

    // ---------------------------------------------------------------------
    // Sessões e cabeçalho
    // ---------------------------------------------------------------------
    function updateRunUI() {
        const active = state.activeRun;
        els.runStatus.classList.toggle('hidden', !active);
        els.btnStop.classList.toggle('hidden', !active);
        if (active) {
            els.runStatusText.textContent = active.status === 'queued'
                ? 'Na fila…'
                : (state.statusText || 'Trabalhando…');
            els.btnStop.disabled = !!state.cancelling;
            els.btnStop.textContent = state.cancelling ? 'Cancelando…' : '■ Parar';
        } else {
            els.btnStop.disabled = false;
            els.btnStop.textContent = '■ Parar';
        }
        els.btnSend.disabled = state.busy || !!active;
        els.btnSendLabel.textContent = state.busy ? 'Enviando…' : 'Enviar';
    }

    function updateComposer() {
        updateRunUI();
    }

    function updateModelBar() {
        const s = state.settings;
        if (!s) return;
        const provider = state.providers[s.provider] || { label: s.provider, needs_key: false };
        const needsKey = !!provider.needs_key;
        const keyOk = !needsKey || !!s.api_key_set;
        let host = '';
        try { host = new URL(s.base_url).host; } catch (_e) { host = ''; }
        const chips = [];
        if (needsKey) {
            chips.push('<span class="mb-chip ' + (keyOk ? 'ok' : 'warn') + '">'
                + (keyOk ? 'chave salva ' + esc(s.api_key_hint || '') : 'sem chave de API') + '</span>');
        } else {
            chips.push('<span class="mb-chip ok">sem chave</span>');
        }
        if (s.provider === 'openrouter' && !String(s.model).endsWith(':free')) {
            chips.push('<span class="mb-chip warn">modelo não é :free</span>');
        }
        const parts = [];
        parts.push('<span class="mb-dot ' + (keyOk ? '' : 'warn') + '"></span>');
        parts.push('<strong>' + esc(provider.label || s.provider) + '</strong>');
        parts.push('<span class="mb-sep">·</span><code>' + esc(s.model) + '</code>');
        if (host) parts.push('<span class="mb-sep">·</span><span class="mb-url">' + esc(host) + '</span>');
        parts.push(chips.join(''));
        parts.push('<span class="mb-sep">·</span><span class="mb-url">clique para configurar</span>');
        els.modelBar.innerHTML = parts.join('');

        if (els['api-status']) {
            els['api-status'].textContent = (provider.label || s.provider) + ' · ' + s.model;
            els['api-status'].classList.toggle('warn', !keyOk);
        }
    }

    function updateEmptyWarning() {
        const el = els['empty-warning'];
        if (!el || !state.settings) return;
        const s = state.settings;
        const provider = state.providers[s.provider] || {};
        if (provider.needs_key && !s.api_key_set) {
            el.textContent = 'Nenhuma chave de API configurada para "' + (provider.label || s.provider)
                + '". Abra Configurações (⚙) para informar a chave ou escolher um provedor sem chave.';
            el.classList.remove('hidden');
        } else {
            el.classList.add('hidden');
        }
    }

    function renderHeader() {
        const s = state.session;
        els.sessionTitle.textContent = s ? s.title : 'Nova conversa';
        const ws = s ? s.workspace : (state.draftWorkspace || (state.settings && state.settings.workspace) || '');
        els.workspacePath.textContent = ws || '—';
        els.workspacePath.title = ws || '';
        els.btnWorkspace.title = 'Pasta de trabalho: ' + ws + ' (clique para trocar)';
        els.btnWorkspace.classList.toggle('missing', s ? !state.workspaceExists : false);
        els.btnFiles.disabled = !s;
        updateModelBar();
        updateEmptyWarning();
        updateRunUI();
    }

    function renderSessions() {
        els.sessionList.innerHTML = '';
        if (!state.sessions.length) {
            const empty = document.createElement('div');
            empty.className = 'side-empty';
            empty.textContent = 'Nenhuma sessão ainda. Envie uma mensagem para começar.';
            els.sessionList.appendChild(empty);
            return;
        }
        const frag = document.createDocumentFragment();
        for (const s of state.sessions) {
            const item = document.createElement('div');
            item.className = 'session-item' + (state.session && s.id === state.session.id ? ' active' : '');
            item.dataset.id = s.id;
            const busy = !!s.active_run_id;
            const base = String(s.workspace || '').split(/[\\/]/).filter(Boolean).pop() || String(s.workspace || '');

            const open = document.createElement('button');
            open.type = 'button';
            open.className = 'session-open';
            open.title = s.title;
            open.innerHTML = '<span class="session-dot ' + (busy ? 'busy' : '') + '"></span>'
                + '<span class="session-text"><span class="session-name">' + esc(s.title) + '</span>'
                + '<span class="session-meta">' + esc(base) + ' · ' + esc(relativeTime(s.updated_at)) + '</span></span>'
                + (busy ? '<span class="mini-spinner"></span>' : '');

            const tools = document.createElement('span');
            tools.className = 'session-tools';
            const rename = document.createElement('button');
            rename.type = 'button';
            rename.className = 'session-act';
            rename.dataset.act = 'rename';
            rename.title = 'Renomear';
            rename.setAttribute('aria-label', 'Renomear');
            rename.textContent = '✎';
            const del = document.createElement('button');
            del.type = 'button';
            del.className = 'session-act';
            del.dataset.act = 'delete';
            del.title = 'Excluir';
            del.setAttribute('aria-label', 'Excluir');
            del.textContent = '✕';
            tools.append(rename, del);

            item.append(open, tools);
            frag.appendChild(item);
        }
        els.sessionList.appendChild(frag);
    }

    async function refreshSessions() {
        try {
            const res = await api('sessions.list');
            state.sessions = res.sessions || [];
            if (state.session) {
                const cur = state.sessions.find((x) => x.id === state.session.id);
                if (cur) {
                    state.session = Object.assign({}, state.session, cur);
                    els.sessionTitle.textContent = state.session.title;
                }
            }
            renderSessions();
        } catch (_e) { /* silencioso: a lista é atualizada na próxima ação */ }
    }

    async function selectSession(id) {
        if (state.busy) {
            toast('Aguarde o envio atual terminar.', 'info', 2000);
            return;
        }
        closeMobileSidebar();
        stopPolling();
        state.live = null;
        state.lastAssistantBody = null;
        state.activeRun = null;
        state.statusText = '';
        state.cancelling = false;
        state.filesPath = '.';
        const token = ++state.selectSeq;
        localStorage.setItem('oc_session', id);
        try {
            const res = await api('messages.list', { params: { session_id: id } });
            if (token !== state.selectSeq) return;
            state.session = res.session;
            state.messages = res.messages || [];
            state.workspaceExists = !!res.workspace_exists;
            state.activeRun = res.active_run || null;
            renderHeader();
            renderSessions();
            renderMessages();
            updateComposer();
            if (res.active_run) {
                await attachToRun(res.active_run.id);
            } else if (state.filesOpen) {
                loadFiles('.');
            }
            scrollToBottom(true, true);
        } catch (e) {
            if (token !== state.selectSeq) return;
            toast('Erro ao abrir a sessão: ' + e.message, 'error', 7000);
        }
    }

    async function loadMessages() {
        const sid = state.session ? state.session.id : null;
        if (!sid) {
            state.messages = [];
            renderMessages();
            return;
        }
        try {
            const res = await api('messages.list', { params: { session_id: sid } });
            if (!state.session || state.session.id !== sid) return;
            state.session = Object.assign({}, state.session, res.session);
            state.messages = res.messages || [];
            state.workspaceExists = !!res.workspace_exists;
            if (!state.polling) state.activeRun = res.active_run || null;
            renderHeader();
            renderMessages();
            updateComposer();
        } catch (e) {
            toast('Erro ao carregar mensagens: ' + e.message, 'error', 7000);
        }
    }

    function newSession() {
        if (state.busy) return;
        if (state.activeRun) {
            toast('Cancele a execução em andamento antes de iniciar outra sessão.', 'warn');
            return;
        }
        closeMobileSidebar();
        if (!state.session) { focusInput(); return; }
        if (!state.messages.length) {
            focusInput();
            toast('Você já está em uma sessão vazia.', 'info', 1800);
            return;
        }
        stopPolling();
        state.selectSeq++;
        state.session = null;
        state.messages = [];
        state.activeRun = null;
        state.statusText = '';
        state.cancelling = false;
        state.live = null;
        state.lastAssistantBody = null;
        state.workspaceExists = true;
        state.filesPath = '.';
        localStorage.removeItem('oc_session');
        closeFilesPanel();
        renderSessions();
        renderHeader();
        renderMessages();
        updateComposer();
        focusInput();
    }

    async function renameSession(id, currentTitle) {
        const answer = window.prompt('Novo título da sessão:', currentTitle);
        if (answer === null) return;
        const title = answer.trim();
        if (!title) return;
        try {
            const res = await api('sessions.rename', { method: 'POST', data: { id, title } });
            state.sessions = res.sessions || state.sessions;
            if (state.session && state.session.id === id) {
                state.session = Object.assign({}, state.session, res.session);
                els.sessionTitle.textContent = state.session.title;
                els.sessionTitle.title = state.session.title;
            }
            renderSessions();
        } catch (e) {
            toast('Erro ao renomear: ' + e.message, 'error', 6000);
        }
    }

    async function deleteSession(id) {
        const target = state.sessions.find((s) => s.id === id);
        const label = target ? target.title : 'esta sessão';
        if (!window.confirm('Excluir a sessão "' + label + '"? O histórico de mensagens será apagado.')) return;
        try {
            const wasCurrent = state.session && state.session.id === id;
            const res = await api('sessions.delete', { method: 'POST', data: { id } });
            state.sessions = res.sessions || [];
            if (wasCurrent) {
                stopPolling();
                state.selectSeq++;
                state.session = null;
                state.messages = [];
                state.activeRun = null;
                state.statusText = '';
                state.live = null;
                state.lastAssistantBody = null;
                closeFilesPanel();
                localStorage.removeItem('oc_session');
                const next = state.sessions[0];
                if (next) {
                    renderSessions();
                    await selectSession(next.id);
                } else {
                    renderSessions();
                    renderHeader();
                    renderMessages();
                    updateComposer();
                }
            } else {
                renderSessions();
            }
            toast('Sessão excluída.', 'ok', 2500);
        } catch (e) {
            toast('Erro ao excluir: ' + e.message, 'error', 7000);
        }
    }

    async function changeWorkspace() {
        if (!state.settings) return;
        if (state.activeRun) {
            toast('Cancele a execução em andamento antes de trocar a pasta de trabalho.', 'warn');
            return;
        }
        const s = state.settings;
        const current = state.session ? state.session.workspace : (state.draftWorkspace || s.workspace);
        const answer = window.prompt('Pasta de trabalho (precisa estar dentro de ' + s.workspace_root + '):', current);
        if (answer === null) return;
        const value = answer.trim();
        if (!value) return;
        if (!state.session) {
            state.draftWorkspace = value;
            renderHeader();
            return;
        }
        try {
            const res = await api('sessions.workspace', { method: 'POST', data: { id: state.session.id, workspace: value } });
            state.session = Object.assign({}, state.session, res.session);
            state.workspaceExists = true;
            if (res.sessions) state.sessions = res.sessions;
            state.filesPath = '.';
            renderHeader();
            renderSessions();
            if (state.filesOpen) loadFiles('.');
            toast('Pasta de trabalho atualizada.', 'ok', 2500);
        } catch (e) {
            toast(e.message, 'error', 8000);
        }
    }

    // ---------------------------------------------------------------------
    // Envio de mensagens
    // ---------------------------------------------------------------------
    function autoResize() {
        const ta = els.input;
        ta.style.height = 'auto';
        ta.style.height = Math.min(ta.scrollHeight, 220) + 'px';
    }

    function focusInput() {
        if (els.input && !els.input.disabled) els.input.focus();
    }

    function focusInputIfIdle() {
        if (!state.busy && !state.activeRun) focusInput();
    }

    function appendOptimisticUser(text) {
        els.emptyState.classList.add('hidden');
        const wrap = document.createElement('div');
        wrap.className = 'msg user';
        wrap.id = 'optimistic-user';
        const bubble = document.createElement('div');
        bubble.className = 'bubble';
        bubble.textContent = text;
        wrap.appendChild(bubble);
        els.messages.appendChild(wrap);
        scrollToBottom(true);
    }

    function removeOptimisticUser() {
        const el = $('optimistic-user');
        if (el) el.remove();
    }

    async function sendMessage() {
        if (state.busy) return;
        if (state.activeRun) {
            toast('Aguarde a execução atual terminar ou clique em Parar.', 'warn', 2500);
            return;
        }
        const text = els.input.value.trim();
        if (!text) { focusInput(); return; }

        state.busy = true;
        updateComposer();
        let sessionCreated = false;
        let sent = false;
        try {
            if (!state.session) {
                const created = await api('sessions.create', {
                    method: 'POST',
                    data: { workspace: state.draftWorkspace || undefined },
                });
                state.session = created.session;
                state.sessions = created.sessions || state.sessions;
                state.draftWorkspace = null;
                sessionCreated = true;
                localStorage.setItem('oc_session', state.session.id);
            }
            els.input.value = '';
            autoResize();
            appendOptimisticUser(text);
            const res = await api('chat.send', {
                method: 'POST',
                data: { session_id: state.session.id, content: text },
            });
            sent = true;
            state.sessions = res.sessions || state.sessions;
            state.session = Object.assign({}, state.session, res.session);
            state.activeRun = { id: res.run_id, status: 'queued', session_id: state.session.id };
            state.statusText = '';
            state.cancelling = false;
            renderHeader();
            renderSessions();
            await attachToRun(res.run_id);
        } catch (e) {
            removeOptimisticUser();
            if (!els.input.value) {
                els.input.value = text;
                autoResize();
            }
            if (state.session && sent === false && !sessionCreated) {
                // remove a mensagem otimista também no servidor? nada foi gravado se chat.send falhou antes de gravar
                loadMessages().catch(() => {});
            }
            if (state.session && !state.activeRun) {
                renderMessages();
            }
            toast(e.message || 'Falha ao enviar a mensagem.', 'error', 9000);
        } finally {
            state.busy = false;
            updateComposer();
            focusInputIfIdle();
        }
    }

    // ---------------------------------------------------------------------
    // Painel de arquivos
    // ---------------------------------------------------------------------
    function joinPath(base, name) {
        if (!base || base === '.') return name;
        return base.replace(/\/+$/, '') + '/' + name;
    }

    function closeFilesPanel() {
        state.filesOpen = false;
        els.filesPanel.classList.add('hidden');
        els.btnFiles.classList.remove('active');
    }

    async function toggleFiles() {
        if (!state.session) {
            toast('Envie ao menos uma mensagem para criar a sessão.', 'info', 2500);
            return;
        }
        if (state.filesOpen) { closeFilesPanel(); return; }
        state.filesOpen = true;
        els.filesPanel.classList.remove('hidden');
        els.btnFiles.classList.add('active');
        await loadFiles(state.filesPath || '.');
    }

    async function loadFiles(path) {
        if (!state.session) return;
        try {
            const res = await api('files.list', { params: { session_id: state.session.id, path } });
            state.filesPath = res.path || '.';
            renderFiles(res);
        } catch (e) {
            els.filesList.innerHTML = '';
            const err = document.createElement('div');
            err.className = 'files-empty';
            err.textContent = e.message;
            els.filesList.appendChild(err);
        }
    }

    function renderFiles(res) {
        // Breadcrumb
        els.filesPath.innerHTML = '';
        const path = state.filesPath || '.';
        const segs = path === '.' ? [] : path.split('/');
        const rootBtn = document.createElement('button');
        rootBtn.type = 'button';
        rootBtn.className = 'crumb' + (segs.length === 0 ? ' current' : '');
        rootBtn.textContent = 'workspace';
        rootBtn.dataset.path = '.';
        els.filesPath.appendChild(rootBtn);
        let acc = '';
        segs.forEach((seg) => {
            acc = acc ? acc + '/' + seg : seg;
            const sep = document.createElement('span');
            sep.className = 'crumb-sep';
            sep.textContent = ' / ';
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'crumb';
            b.textContent = seg;
            b.dataset.path = acc;
            els.filesPath.append(sep, b);
        });
        const lastCrumb = els.filesPath.lastElementChild;
        if (lastCrumb && lastCrumb.classList.contains('crumb')) lastCrumb.classList.add('current');

        els.filesList.innerHTML = '';
        const entries = res.entries || [];
        if (path !== '.') {
            const up = document.createElement('button');
            up.type = 'button';
            up.className = 'file-item dir';
            up.dataset.up = '1';
            up.innerHTML = '<span class="f-ico">↑</span><span class="f-name">..</span>';
            els.filesList.appendChild(up);
        }
        if (!entries.length) {
            const empty = document.createElement('div');
            empty.className = 'files-empty';
            empty.textContent = '(pasta vazia)';
            els.filesList.appendChild(empty);
        }
        for (const entry of entries) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'file-item ' + entry.type;
            btn.dataset.name = entry.name;
            btn.dataset.type = entry.type;
            const ico = document.createElement('span');
            ico.className = 'f-ico';
            ico.textContent = entry.type === 'dir' ? '▸' : '·';
            const name = document.createElement('span');
            name.className = 'f-name';
            name.textContent = entry.name;
            const size = document.createElement('span');
            size.className = 'f-size';
            size.textContent = entry.type === 'file' ? fmtBytes(entry.size) : '';
            btn.append(ico, name, size);
            els.filesList.appendChild(btn);
        }
        if (res.truncated) {
            const note = document.createElement('div');
            note.className = 'files-empty';
            note.textContent = '… lista truncada (mais de 500 itens)';
            els.filesList.appendChild(note);
        }
    }

    function onFilesListClick(e) {
        const crumb = e.target.closest('.crumb');
        if (crumb) {
            if (!crumb.classList.contains('current')) loadFiles(crumb.dataset.path || '.');
            return;
        }
        const item = e.target.closest('.file-item');
        if (!item) return;
        if (item.dataset.up) {
            const parts = (state.filesPath || '.').split('/');
            parts.pop();
            loadFiles(parts.length ? parts.join('/') : '.');
            return;
        }
        const name = item.dataset.name;
        const full = joinPath(state.filesPath || '.', name);
        if (item.dataset.type === 'dir') loadFiles(full);
        else openPreview(full);
    }

    async function openPreview(path) {
        if (!state.session) return;
        try {
            const res = await api('files.read', { params: { session_id: state.session.id, path } });
            state.previewText = res.content || '';
            els.previewTitle.textContent = res.path || path;
            els.previewMeta.textContent = fmtBytes(res.size) + ' · somente leitura';
            els.previewContent.textContent = state.previewText;
            openModal(els.previewModal);
        } catch (e) {
            toast(e.message, 'error', 7000);
        }
    }

    // ---------------------------------------------------------------------
    // Modais
    // ---------------------------------------------------------------------
    function openModal(el) {
        el.classList.remove('hidden');
        document.body.style.overflow = 'hidden';
    }

    function closeModal(el) {
        el.classList.add('hidden');
        if (els.settingsModal.classList.contains('hidden') && els.previewModal.classList.contains('hidden')) {
            document.body.style.overflow = '';
        }
    }

    // ---------------------------------------------------------------------
    // Configurações
    // ---------------------------------------------------------------------
    function showProviderHint() {
        const key = els.selProvider.value;
        const p = state.providers[key];
        if (!p) { els.providerHint.textContent = ''; return; }
        els.providerHint.textContent = p.description || '';
        els.providerHint.classList.toggle('warn', !!p.needs_key);
    }

    function toggleClearKeyUi() {
        const s = state.settings || {};
        const clear = els.chkClearKey.checked;
        els.apiKey.disabled = clear;
        els.apiKey.placeholder = clear
            ? 'A chave salva será apagada ao salvar'
            : (s.api_key_set ? 'Chave salva (' + (s.api_key_hint || '') + ') — deixe em branco para manter' : 'Cole a chave da API (ou deixe vazio se não precisar)');
    }

    function openSettings() {
        const s = state.settings;
        if (!s) return;

        // Provedores
        els.selProvider.innerHTML = '';
        Object.entries(state.providers).forEach(([key, p]) => {
            const opt = document.createElement('option');
            opt.value = key;
            opt.textContent = p.label || key;
            els.selProvider.appendChild(opt);
        });
        els.selProvider.value = s.provider;

        els.baseUrl.value = s.base_url || '';
        els.model.value = s.model || '';
        els.apiKey.value = '';
        els.apiKey.disabled = false;
        els.chkClearKey.checked = false;
        els['clear-key-wrap'].classList.toggle('hidden', !s.api_key_set);
        els.keyHint.textContent = s.api_key_set
            ? 'Chave salva no banco (' + (s.api_key_hint || '') + '). Deixe o campo vazio para mantê-la.'
            : 'Nenhuma chave salva. Provedores gratuitos locais ou endpoints personalizados podem dispensar chave.';
        toggleClearKeyUi();

        els['inp-temperature'].value = s.temperature ?? '';
        els['inp-max-tokens'].value = s.max_tokens ?? '';
        els['inp-max-steps'].value = s.max_steps ?? '20';
        els['inp-command-timeout'].value = s.command_timeout ?? '60';
        els['chk-allow-commands'].checked = s.allow_commands === '1';
        els['inp-blocked-commands'].value = s.blocked_commands ?? '';
        els['inp-workspace-root'].value = s.workspace_root ?? '';
        els['inp-workspace'].value = s.workspace ?? '';
        els['inp-php-bin'].value = s.php_bin ?? '';
        els['inp-system-extra'].value = s.system_prompt_extra ?? '';

        els['models-info'].textContent = '';
        els.modelsList.innerHTML = '';
        els.modelsChips.innerHTML = '';
        els['test-result'].classList.add('hidden');
        els['test-result'].textContent = '';
        els['test-result'].className = 'test-result full hidden';
        showProviderHint();
        renderFreeModels();
        openModal(els.settingsModal);
        setTimeout(() => { try { els.baseUrl.focus(); } catch (_e) {} }, 40);
    }

    function renderFreeModels(selectedKey = '') {
        const wrap = els.freeModels;
        if (!wrap) return;
        const groups = state.freeModels || [];
        if (!groups.length) {
            wrap.innerHTML = '<div class="free-empty">Nenhuma lista de modelos grátis disponível.</div>';
            return;
        }
        if (!selectedKey && state.settings) {
            selectedKey = [state.settings.provider, state.settings.base_url, state.settings.model].join('|');
        }
        let html = '';
        groups.forEach((g) => {
            html += '<div class="free-group"><div class="free-group-title">' + esc(g.title || g.id || '') + '</div>';
            (g.models || []).forEach((m) => {
                const key = [m.provider, m.base_url, m.model].join('|');
                const badges = [];
                if (m.needs_key) badges.push('<span class="free-badge warn">chave gratuita</span>');
                else badges.push('<span class="free-badge ok">sem chave</span>');
                if (m.tools === true) badges.push('<span class="free-badge">ferramentas</span>');
                if (m.tools === false) badges.push('<span class="free-badge warn">sem ferramentas</span>');
                const note = esc(m.note || '')
                    + (m.key_url ? ' <a href="' + esc(m.key_url) + '" target="_blank" rel="noopener noreferrer">Obter chave gratuita ↗</a>' : '');
                html += '<div class="free-item' + (key === selectedKey ? ' active' : '') + '" data-key="' + esc(key) + '">'
                    + '<div class="free-main"><div class="free-name"><strong>' + esc(m.label || m.provider) + '</strong> '
                    + '<code>' + esc(m.model || '') + '</code> ' + badges.join(' ') + '</div>'
                    + '<div class="free-note">' + note + '</div></div>'
                    + '<button type="button" class="btn btn-ghost btn-sm free-use"'
                    + ' data-provider="' + esc(m.provider) + '" data-base-url="' + esc(m.base_url || '') + '"'
                    + ' data-model="' + esc(m.model || '') + '" data-needs-key="' + (m.needs_key ? '1' : '0') + '"'
                    + ' data-key-url="' + esc(m.key_url || '') + '" data-label="' + esc(m.label || m.provider) + '"'
                    + ' data-model-key="' + esc(key) + '">Usar</button>'
                    + '</div>';
            });
            html += '</div>';
        });
        wrap.innerHTML = html;
    }

    async function useFreeModel(btn) {
        const d = btn.dataset;
        const provider = state.providers[d.provider];
        if (!provider) {
            toast('Provedor não disponível: ' + d.provider, 'error', 5000);
            return;
        }
        els.selProvider.value = d.provider;
        els.baseUrl.value = d.baseUrl || '';
        els.model.value = d.model || '';
        showProviderHint();
        els.modelsList.innerHTML = '';
        els.modelsChips.innerHTML = '';
        els['models-info'].textContent = '';
        state.models = [];
        renderFreeModels(d.modelKey || '');

        if (d.needsKey === '1') {
            if (d.keyUrl) {
                els.keyHint.innerHTML = 'Provedor grátis, mas exige chave gratuita. '
                    + '<a href="' + esc(d.keyUrl) + '" target="_blank" rel="noopener noreferrer">Obter chave em '
                    + esc(d.keyUrl.replace(/^https?:\/\//, '')) + ' ↗</a>. Cole a chave no campo acima e clique em "Carregar modelos".';
            } else {
                els.keyHint.textContent = 'Provedor grátis, mas exige chave. Cole a chave no campo acima e clique em "Carregar modelos".';
            }
            els.apiKey.focus();
            toast('Provedor preenchido: ' + (d.label || d.provider) + '. Cole a chave gratuita e clique em "Carregar modelos".', 'info', 6000);
            return;
        }

        els.keyHint.textContent = 'Modelo sem chave selecionado. A configuração já será salva.';
        els.keyHint.classList.remove('warn');
        // Modelos sem chave funcionam na hora: um clique preenche e salva.
        const ok = await saveSettings('Modelo grátis ativo: ' + (d.label || d.provider) + ' · ' + d.model);
        if (!ok) {
            renderFreeModels(d.modelKey || '');
        }
    }

    function closeSettings() {
        closeModal(els.settingsModal);
    }

    function showTestResult(kind, text) {
        const el = els['test-result'];
        if (!text) {
            el.classList.add('hidden');
            el.textContent = '';
            return;
        }
        el.className = 'test-result full ' + kind;
        el.textContent = text;
        el.classList.remove('hidden');
    }

    function setLoading(btn, loading, label) {
        if (loading) {
            if (!btn.dataset.originalLabel) btn.dataset.originalLabel = btn.textContent;
            btn.disabled = true;
            btn.textContent = label || 'Aguarde…';
        } else {
            btn.disabled = false;
            btn.textContent = label || btn.dataset.originalLabel || btn.textContent;
        }
    }

    function settingsFormValues() {
        return {
            base_url: els.baseUrl.value.trim(),
            api_key: els.apiKey.value.trim(),
        };
    }

    async function fetchModelsFromForm() {
        const vals = settingsFormValues();
        return await api('settings.models', { method: 'POST', data: vals });
    }

    function renderModelChips(models) {
        if (!els.modelsChips) return;
        const list = models || [];
        const shown = list.slice(0, 30);
        els.modelsChips.innerHTML = shown.map((m) => '<button type="button" class="model-chip" data-model="'
            + esc(m) + '" title="Usar este modelo">' + esc(m) + '</button>').join('')
            + (list.length > shown.length
                ? '<span class="hint">+' + (list.length - shown.length) + ' modelos — digite no campo Modelo para filtrar</span>'
                : '');
        syncModelChipSelection();
    }

    function syncModelChipSelection() {
        if (!els.modelsChips) return;
        const cur = (els.model.value || '').trim();
        els.modelsChips.querySelectorAll('.model-chip').forEach((chip) => {
            chip.classList.toggle('active', chip.dataset.model === cur);
        });
    }

    function populateModelList(models) {
        const sorted = models.slice().sort((a, b) => {
            const ad = /deepseek/i.test(a) ? 0 : 1;
            const bd = /deepseek/i.test(b) ? 0 : 1;
            return ad - bd || a.localeCompare(b);
        });
        els.modelsList.innerHTML = sorted.map((m) => '<option value="' + esc(m) + '"></option>').join('');
    }

    async function loadModels() {
        const btn = els['btn-load-models'];
        setLoading(btn, true, 'Carregando…');
        els['models-info'].textContent = '';
        try {
            const res = await fetchModelsFromForm();
            state.models = res.models || [];
            populateModelList(state.models);
            renderModelChips(state.models);
            const ds = state.models.filter((m) => /deepseek/i.test(m));
            els['models-info'].textContent = state.models.length + ' modelo(s) disponível(is)'
                + (ds.length ? ' · ' + ds.length + ' com "deepseek" (ex.: ' + ds.slice(0, 3).join(', ') + ')' : '');
            if (!els.model.value.trim() && state.models.length) {
                els.model.value = ds[0] || state.models[0];
                syncModelChipSelection();
            }
        } catch (e) {
            renderModelChips([]);
            toast('Não foi possível carregar os modelos: ' + e.message, 'error', 9000);
        } finally {
            setLoading(btn, false, 'Carregar modelos');
        }
    }

    async function testConnection() {
        const btn = els['btn-test'];
        setLoading(btn, true, 'Testando…');
        showTestResult('', '');
        try {
            const res = await fetchModelsFromForm();
            const models = res.models || [];
            const preview = models.slice(0, 8).join(', ') + (models.length > 8 ? '…' : '');
            showTestResult('ok', 'Conexão OK — ' + models.length + ' modelo(s) disponível(is)'
                + (preview ? ': ' + preview : '') + '.');
        } catch (e) {
            showTestResult('error', 'Falha na conexão: ' + e.message);
        } finally {
            setLoading(btn, false, 'Testar conexão');
        }
    }

    async function saveSettings(successToast = 'Configurações salvas.') {
        const btn = els['btn-save-settings'];
        const payload = {
            provider: els.selProvider.value,
            base_url: els.baseUrl.value.trim(),
            model: els.model.value.trim(),
            temperature: els['inp-temperature'].value.trim(),
            max_tokens: els['inp-max-tokens'].value.trim(),
            max_steps: els['inp-max-steps'].value.trim(),
            command_timeout: els['inp-command-timeout'].value.trim(),
            allow_commands: !!els['chk-allow-commands'].checked,
            blocked_commands: els['inp-blocked-commands'].value,
            workspace_root: els['inp-workspace-root'].value.trim(),
            workspace: els['inp-workspace'].value.trim(),
            php_bin: els['inp-php-bin'].value.trim(),
            system_prompt_extra: els['inp-system-extra'].value,
            clear_api_key: !!els.chkClearKey.checked,
        };
        if (els.apiKey.value.trim() !== '') payload.api_key = els.apiKey.value.trim();

        setLoading(btn, true, 'Salvando…');
        try {
            const res = await api('settings.save', { method: 'POST', data: payload });
            state.settings = res.settings;
            state.providers = res.providers || state.providers;
            state.draftWorkspace = null;
            closeSettings();
            renderHeader();
            updateEmptyWarning();
            toast(successToast, 'ok', 3200);
            if (state.session) loadFiles(state.filesPath || '.');
            return true;
        } catch (e) {
            toast('Erro ao salvar: ' + e.message, 'error', 9000);
            return false;
        } finally {
            setLoading(btn, false, 'Salvar configurações');
        }
    }

    // ---------------------------------------------------------------------
    // Mobile / sidebar
    // ---------------------------------------------------------------------
    function openMobileSidebar() { els.app.classList.add('sidebar-open'); }
    function closeMobileSidebar() { els.app.classList.remove('sidebar-open'); }

    // ---------------------------------------------------------------------
    // Eventos
    // ---------------------------------------------------------------------
    function bindEvents() {
        els['btn-new-session'].addEventListener('click', newSession);
        els['btn-settings'].addEventListener('click', openSettings);
        els['btn-toggle-sidebar'].addEventListener('click', openMobileSidebar);
        els['sidebar-backdrop'].addEventListener('click', closeMobileSidebar);

        // Lista de sessões (delegação)
        els['session-list'].addEventListener('click', (e) => {
            const item = e.target.closest('.session-item');
            if (!item) return;
            const id = item.dataset.id;
            const act = e.target.closest('.session-act');
            if (act) {
                const cur = state.sessions.find((s) => s.id === id);
                if (act.dataset.act === 'rename') renameSession(id, cur ? cur.title : '');
                else if (act.dataset.act === 'delete') deleteSession(id);
                return;
            }
            if (e.target.closest('.session-open')) selectSession(id);
        });

        els.btnWorkspace.addEventListener('click', changeWorkspace);
        els.btnStop.addEventListener('click', cancelRun);
        els.btnFiles.addEventListener('click', toggleFiles);
        els['btn-files-close'].addEventListener('click', closeFilesPanel);
        els['files-path'].addEventListener('click', (e) => {
            const crumb = e.target.closest('.crumb');
            if (crumb && !crumb.classList.contains('current')) loadFiles(crumb.dataset.path || '.');
        });
        els['files-list'].addEventListener('click', onFilesListClick);
        els['btn-copy-preview'].addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(state.previewText || '');
                toast('Conteúdo copiado.', 'ok', 1600);
            } catch (_e) {
                toast('Não foi possível copiar automaticamente.', 'warn', 3000);
            }
        });

        els.modelBar.addEventListener('click', openSettings);
        els.modelBar.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openSettings(); }
        });

        // Composer
        els.input.addEventListener('input', autoResize);
        els.input.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                e.preventDefault();
                sendMessage();
            }
        });
        els['btn-send'].addEventListener('click', sendMessage);

        // Sugestões do estado vazio
        els['empty-state'].addEventListener('click', (e) => {
            const s = e.target.closest('.suggestion');
            if (!s) return;
            els.input.value = s.dataset.suggestion || '';
            autoResize();
            focusInput();
        });

        // Copiar blocos de código (delegação)
        els.messages.addEventListener('click', async (e) => {
            const btn = e.target.closest('.copy-btn');
            if (!btn) return;
            const block = btn.closest('.code-block');
            const code = block ? block.querySelector('code') : null;
            if (!code) return;
            try {
                await navigator.clipboard.writeText(code.textContent || '');
                const prev = btn.textContent;
                btn.textContent = 'copiado!';
                setTimeout(() => { btn.textContent = prev; }, 1300);
            } catch (_e) { toast('Não foi possível copiar.', 'warn', 2000); }
        });

        // Configurações
        els.selProvider.addEventListener('change', () => {
            const p = state.providers[els.selProvider.value];
            if (p) {
                els.baseUrl.value = p.base_url || '';
                els.model.value = p.model || '';
            }
            els.modelsList.innerHTML = '';
            els.modelsChips.innerHTML = '';
            els['models-info'].textContent = '';
            state.models = [];
            showProviderHint();
            renderFreeModels();
        });
        els.freeModels.addEventListener('click', (e) => {
            const btn = e.target.closest('.free-use');
            if (btn) useFreeModel(btn);
        });
        els.modelsChips.addEventListener('click', (e) => {
            const chip = e.target.closest('.model-chip');
            if (!chip) return;
            els.model.value = chip.dataset.model || '';
            els.model.focus();
            syncModelChipSelection();
        });
        els.model.addEventListener('input', syncModelChipSelection);
        els.chkClearKey.addEventListener('change', toggleClearKeyUi);
        els['btn-load-models'].addEventListener('click', loadModels);
        els['btn-test'].addEventListener('click', testConnection);
        els['btn-save-settings'].addEventListener('click', () => saveSettings());
        els['settings-form'].addEventListener('submit', (e) => { e.preventDefault(); saveSettings(); });
        els['btn-close-settings'].addEventListener('click', closeSettings);
        els['btn-cancel-settings'].addEventListener('click', closeSettings);
        els['settings-modal'].addEventListener('mousedown', (e) => {
            if (e.target === els['settings-modal']) closeSettings();
        });
        els['preview-modal'].addEventListener('mousedown', (e) => {
            if (e.target === els['preview-modal']) closeModal(els['preview-modal']);
        });
        els['btn-close-preview'].addEventListener('click', () => closeModal(els['preview-modal']));

        document.addEventListener('keydown', (e) => {
            if (e.key !== 'Escape') return;
            if (!els['preview-modal'].classList.contains('hidden')) { closeModal(els['preview-modal']); return; }
            if (!els['settings-modal'].classList.contains('hidden')) { closeSettings(); return; }
            if (els.app.classList.contains('sidebar-open')) { closeMobileSidebar(); return; }
            if (state.filesOpen) closeFilesPanel();
        });
    }

    // ---------------------------------------------------------------------
    // Inicialização
    // ---------------------------------------------------------------------
    function showFatal(message) {
        els.emptyState.classList.add('hidden');
        els.messages.innerHTML = '';
        appendNotice('error', 'Falha ao iniciar', message);
        toast(message, 'error', 12000);
    }

    async function init() {
        cacheEls();
        bindEvents();
        try {
            const [settingsRes, sessionsRes] = await Promise.all([
                api('settings.get'),
                api('sessions.list'),
            ]);
            state.settings = settingsRes.settings;
            state.providers = settingsRes.providers || {};
            state.freeModels = settingsRes.free_models || [];
            state.app = settingsRes.app || {};
            state.sessions = sessionsRes.sessions || [];
        } catch (e) {
            showFatal('Não foi possível conectar ao servidor/banco: ' + e.message
                + ' — confira se o Apache e o MySQL do XAMPP estão ligados e se o banco opencode_php foi criado automaticamente.');
            return;
        }

        renderSessions();
        renderHeader();
        updateComposer();

        const last = localStorage.getItem('oc_session');
        const target = state.sessions.find((s) => s.id === last) || state.sessions[0];
        if (target) {
            await selectSession(target.id);
        } else {
            renderHeader();
            renderMessages();
        }

        const provider = state.providers[state.settings.provider] || {};
        if (provider.needs_key && !state.settings.api_key_set) {
            // Abre as configurações automaticamente; o próprio modal explica que falta a chave.
            setTimeout(() => {
                if (els.settingsModal.classList.contains('hidden')) openSettings();
            }, 350);
        }
        focusInput();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
