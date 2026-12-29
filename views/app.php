<?php
/**
 * Interface da aplicação (SPA). Recebe $assetVersion de index.php.
 *
 * @var string $assetVersion
 */
$v = htmlspecialchars((string) ($assetVersion ?? '1'), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <title>OpenCode PHP — agente de código local</title>
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect width='64' height='64' rx='14' fill='%23ff8a3d'/%3E%3Cpath d='M18 22l12 10-12 10M34 42h14' fill='none' stroke='%231b0e04' stroke-width='6' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
    <link rel="stylesheet" href="assets/app.css?v=<?= $v ?>">
</head>
<body>
<div id="app" class="app">

    <!-- ============================ SIDEBAR ============================ -->
    <aside id="sidebar" class="sidebar" aria-label="Sessões">
        <div class="sidebar-head">
            <div class="brand">
                <span class="brand-mark" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 7l5 5-5 5"/><path d="M12 17h7"/></svg>
                </span>
                <div class="brand-text">
                    <div class="brand-name">OpenCode <span>PHP</span></div>
                    <div class="brand-sub">agente local · MySQL</div>
                </div>
            </div>
            <button id="btn-new-session" class="btn btn-primary btn-block" type="button">
                <span class="plus">+</span> Nova sessão
            </button>
        </div>

        <div class="sidebar-label">Sessões</div>
        <nav id="session-list" class="session-list" aria-label="Lista de sessões"></nav>

        <div class="sidebar-foot">
            <button id="btn-settings" class="btn btn-ghost btn-block" type="button">
                <span aria-hidden="true">⚙</span> Configurações
            </button>
            <div id="api-status" class="api-status">Carregando…</div>
        </div>
    </aside>
    <div id="sidebar-backdrop" class="sidebar-backdrop"></div>

    <!-- ============================== MAIN ============================== -->
    <main class="main">
        <header class="topbar">
            <button id="btn-toggle-sidebar" class="icon-btn only-mobile" type="button" title="Abrir sessões" aria-label="Abrir sessões">☰</button>
            <div class="topbar-title">
                <div id="session-title" class="session-title">Nova conversa</div>
                <button id="btn-workspace" class="workspace-chip" type="button" title="Trocar a pasta de trabalho da sessão">
                    <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7a2 2 0 012-2h4l2 2h8a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2z"/></svg>
                    <span id="workspace-path" class="ws-path">—</span>
                </button>
            </div>
            <div class="topbar-actions">
                <span id="run-status" class="run-status hidden"><span class="pulse-dot"></span><span id="run-status-text">Trabalhando…</span></span>
                <button id="btn-stop" class="btn btn-danger hidden" type="button" title="Interromper a execução atual">■ Parar</button>
                <button id="btn-files" class="btn btn-ghost" type="button" title="Ver os arquivos do workspace">
                    <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h10"/></svg>
                    Arquivos
                </button>
            </div>
        </header>

        <div id="model-bar" class="model-bar" role="button" tabindex="0" title="Abrir configurações do provedor"></div>

        <section id="chat-scroll" class="chat-scroll">
            <div id="messages" class="messages" aria-live="polite"></div>

            <div id="empty-state" class="empty-state">
                <div class="empty-hero">
                    <div class="empty-logo" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 7l5 5-5 5"/><path d="M12 17h7"/></svg>
                    </div>
                    <h1>O que vamos construir hoje?</h1>
                    <p>Um agente de código que lê e edita os arquivos do seu projeto, executa comandos e consulta a API do DeepSeek na nuvem — sem login.</p>
                </div>
                <div class="suggestions">
                    <button class="suggestion" type="button" data-suggestion="Liste os arquivos do projeto e explique a estrutura de pastas e arquivos.">
                        <span class="sug-ico">▤</span>
                        <span class="sug-title">Explorar o projeto</span>
                        <span class="sug-desc">Liste os arquivos e explique a estrutura de pastas e arquivos.</span>
                    </button>
                    <button class="suggestion" type="button" data-suggestion="Crie um arquivo hello.php que imprime 'Olá, mundo!' e execute com PHP para ver o resultado.">
                        <span class="sug-ico">＋</span>
                        <span class="sug-title">Criar e testar</span>
                        <span class="sug-desc">Crie um hello.php que imprime “Olá, mundo!” e execute com PHP.</span>
                    </button>
                    <button class="suggestion" type="button" data-suggestion="Procure por erros de sintaxe nos arquivos PHP do projeto e corrija o que encontrar.">
                        <span class="sug-ico">✎</span>
                        <span class="sug-title">Revisar código</span>
                        <span class="sug-desc">Procure erros de sintaxe nos arquivos PHP e corrija o que encontrar.</span>
                    </button>
                </div>
                <div id="empty-warning" class="empty-warning hidden"></div>
            </div>
        </section>

        <footer class="composer-wrap">
            <div class="composer">
                <textarea id="input" rows="1" placeholder="Descreva o que você quer que o agente faça no projeto…" spellcheck="false" autocomplete="off"></textarea>
                <div class="composer-actions">
                    <span class="composer-hint">Enter envia · Shift+Enter quebra linha</span>
                    <button id="btn-send" class="btn btn-primary" type="button">
                        <span id="btn-send-label">Enviar</span>
                        <span class="send-ico" aria-hidden="true">↵</span>
                    </button>
                </div>
            </div>
            <div class="composer-note">O agente pode ler/editar arquivos e executar comandos neste computador. Acompanhe as ferramentas exibidas na conversa.</div>
        </footer>
    </main>

    <!-- =========================== FILES PANEL =========================== -->
    <aside id="files-panel" class="files-panel hidden" aria-label="Arquivos do workspace">
        <div class="files-head">
            <strong>Arquivos</strong>
            <button id="btn-files-close" class="icon-btn" type="button" title="Fechar" aria-label="Fechar">✕</button>
        </div>
        <div id="files-path" class="files-path"></div>
        <div id="files-list" class="files-list"></div>
    </aside>
</div>

<!-- ========================= SETTINGS MODAL ========================= -->
<div id="settings-modal" class="modal hidden" role="dialog" aria-modal="true" aria-labelledby="settings-title">
    <div class="modal-card modal-lg">
        <div class="modal-head">
            <div>
                <h2 id="settings-title">Configurações</h2>
                <p class="modal-sub">Provedor da API em nuvem e comportamento do agente. As configurações ficam salvas no MySQL.</p>
            </div>
            <button id="btn-close-settings" class="icon-btn" type="button" title="Fechar" aria-label="Fechar">✕</button>
        </div>

        <form id="settings-form" class="modal-body form-grid" autocomplete="off">
            <div class="field full">
                <label>Modelos grátis</label>
                <div id="free-models" class="free-list" aria-live="polite"></div>
                <div class="hint">Clique em <strong>Usar</strong> para ativar um modelo. Os sem chave (Pollinations, LLM7) funcionam na hora; os demais são grátis com uma chave gratuita do provedor. Também dá para digitar provedor, URL e modelo manualmente nos campos abaixo.</div>
            </div>

            <div class="field full">
                <label for="sel-provider">Provedor</label>
                <select id="sel-provider"></select>
                <div id="provider-hint" class="provider-hint"></div>
            </div>

            <div class="field">
                <label for="inp-base-url">URL base da API</label>
                <input id="inp-base-url" type="url" placeholder="https://api.deepseek.com/v1" spellcheck="false">
                <div class="hint">Endpoint compatível com OpenAI. O sistema acrescenta <code>/chat/completions</code>.</div>
            </div>

            <div class="field">
                <label for="inp-api-key">Chave de API</label>
                <input id="inp-api-key" type="password" placeholder="Cole a chave da API" spellcheck="false" autocomplete="new-password">
                <label class="check-inline hidden" id="clear-key-wrap">
                    <input id="chk-clear-key" type="checkbox"> Apagar a chave salva
                </label>
                <div id="key-hint" class="hint"></div>
            </div>

            <div class="field full">
                <label for="inp-model">Modelo</label>
                <div class="input-row">
                    <input id="inp-model" type="text" list="models-list" placeholder="deepseek-chat" spellcheck="false">
                    <datalist id="models-list"></datalist>
                    <button id="btn-load-models" class="btn btn-ghost" type="button">Carregar modelos</button>
                </div>
                <div id="models-info" class="hint"></div>
                <div id="models-chips" class="model-chips"></div>
            </div>

            <div class="field">
                <label for="inp-temperature">Temperatura <span class="opt">(0 a 2, vazio = padrão)</span></label>
                <input id="inp-temperature" type="text" inputmode="decimal" placeholder="0.2">
            </div>

            <div class="field">
                <label for="inp-max-tokens">Máximo de tokens da resposta <span class="opt">(vazio = automático)</span></label>
                <input id="inp-max-tokens" type="text" inputmode="numeric" placeholder="automático">
            </div>

            <div class="field">
                <label for="inp-max-steps">Máximo de passos por mensagem <span class="opt">(1 a 50)</span></label>
                <input id="inp-max-steps" type="number" min="1" max="50" step="1" value="20">
                <div class="hint">Quantidade máxima de chamadas à API + ferramentas em uma única resposta.</div>
            </div>

            <div class="field">
                <label for="inp-command-timeout">Timeout de comandos (segundos) <span class="opt">(5 a 300)</span></label>
                <input id="inp-command-timeout" type="number" min="5" max="300" step="1" value="60">
            </div>

            <div class="field full">
                <label class="check-row">
                    <input id="chk-allow-commands" type="checkbox"> Permitir que o agente execute comandos no sistema (<code>run_command</code>)
                </label>
                <div class="hint">Os comandos rodam dentro da pasta de trabalho da sessão. Desmarque para desativar totalmente.</div>
            </div>

            <div class="field full">
                <label for="inp-blocked-commands">Trechos de comandos bloqueados <span class="opt">(separados por vírgula ou linha)</span></label>
                <textarea id="inp-blocked-commands" rows="2" spellcheck="false"></textarea>
            </div>

            <div class="field">
                <label for="inp-workspace-root">Raiz permitida de workspaces</label>
                <input id="inp-workspace-root" type="text" spellcheck="false">
                <div class="hint">As sessões só podem usar pastas dentro desta raiz.</div>
            </div>

            <div class="field">
                <label for="inp-workspace">Pasta de trabalho padrão</label>
                <input id="inp-workspace" type="text" spellcheck="false">
                <div class="hint">Usada nas novas sessões. Pode ser trocada por sessão no topo da conversa.</div>
            </div>

            <details class="advanced full">
                <summary>Avançado</summary>
                <div class="form-grid">
                    <div class="field">
                        <label for="inp-php-bin">Binário do PHP CLI <span class="opt">(vazio = detectar)</span></label>
                        <input id="inp-php-bin" type="text" placeholder="C:/xampp/php/php.exe" spellcheck="false">
                        <div class="hint">O agente roda em segundo plano com o PHP CLI. Normalmente a detecção automática funciona.</div>
                    </div>
                    <div class="field full">
                        <label for="inp-system-extra">Instruções extras para o agente <span class="opt">(opcional)</span></label>
                        <textarea id="inp-system-extra" rows="2" placeholder="Ex.: responda de forma bem curta; use PDO em vez de mysqli…"></textarea>
                        <div class="hint">Adicionadas ao final do prompt de sistema.</div>
                    </div>
                </div>
            </details>

            <div id="test-result" class="test-result full hidden"></div>
        </form>

        <div class="modal-foot">
            <button id="btn-test" class="btn btn-ghost" type="button">Testar conexão</button>
            <div class="spacer"></div>
            <button id="btn-cancel-settings" class="btn btn-ghost" type="button">Cancelar</button>
            <button id="btn-save-settings" class="btn btn-primary" type="button">Salvar configurações</button>
        </div>
    </div>
</div>

<!-- ========================= PREVIEW MODAL ========================= -->
<div id="preview-modal" class="modal hidden" role="dialog" aria-modal="true" aria-labelledby="preview-title">
    <div class="modal-card modal-xl">
        <div class="modal-head">
            <div class="preview-head-text">
                <h2 id="preview-title">Arquivo</h2>
                <p id="preview-meta" class="modal-sub"></p>
            </div>
            <div class="preview-actions">
                <button id="btn-copy-preview" class="btn btn-ghost" type="button">Copiar</button>
                <button id="btn-close-preview" class="icon-btn" type="button" title="Fechar" aria-label="Fechar">✕</button>
            </div>
        </div>
        <div class="modal-body">
            <pre id="preview-content" class="preview-content"></pre>
        </div>
    </div>
</div>

<div id="toasts" class="toasts" aria-live="assertive"></div>

<script src="assets/app.js?v=<?= $v ?>"></script>
</body>
</html>
