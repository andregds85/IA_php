# OpenCode PHP

Um sistema web em **PHP + MySQL** inspirado no OpenCode: um agente de código com interface de chat (estilo terminal escuro), streaming ao vivo, cartões de ferramentas, sessões persistidas e um workspace onde ele pode **listar, ler, pesquisar, criar e editar arquivos** e **executar comandos** — tudo orquestrado por uma API de LLM na nuvem compatível com OpenAI (DeepSeek e outras).

- **Sem login**: a aplicação é para uso local (um único usuário). Não há tela de autenticação.
- **Sem build / sem CDN**: HTML, CSS e JavaScript puros (nenhuma dependência externa no navegador).
- **Roda no XAMPP**: Apache + PHP 8.2 + MariaDB/MySQL.

> **Importante — sobre "API de LLM na nuvem sem chave":**
> - **Pollinations (padrão do sistema, sem chave)**: API em nuvem compatível com OpenAI que funciona **sem cadastro e sem chave** (`https://text.pollinations.ai/openai`, modelo `openai-fast`, com tool calling). É a opção **já configurada** ao abrir o sistema. Por ser uma camada pública e gratuita, é lenta e limitada (na camada anônima, 1 resposta a cada 45 s por rede — o agente aguarda e tenta de novo sozinho quando o provedor responde 402/429/503). O modelo é o Nemotron do provedor, **não** o DeepSeek.
> - **DeepSeek oficial**: **não existe API oficial do DeepSeek gratuita e sem chave**. A API oficial (`api.deepseek.com`) exige uma chave paga criada em `platform.deepseek.com`.
> - **OpenRouter**: modelos DeepSeek com sufixo `:free` usando uma chave gratuita de `openrouter.ai/keys` (os nomes mudam; use *Carregar modelos* para ver os atuais).
> - **Ollama local**: modelos DeepSeek rodando na sua máquina (`deepseek-r1:7b`), sem chave nenhuma e sem limite de requisições.
> - **Personalizado**: qualquer endpoint compatível com OpenAI (local ou de terceiros), com chave opcional.
>
> Todos esses provedores estão disponíveis em *Configurações*.

---

## 1. Como abrir

Pré-requisitos (já presentes no XAMPP):

1. Apache e MySQL ligados no **XAMPP Control Panel**.
2. Extensões PHP habilitadas: `pdo_mysql`, `curl`, `mbstring`, `openssl` (padrão do XAMPP).
3. Acesse: **http://localhost/mvc%20-%20Copia/**

Na primeira execução:

- O banco `opencode_php` e as tabelas são **criados automaticamente** (veja `sql/schema.sql`).
- O provedor padrão é o **Pollinations (nuvem grátis, sem chave)**: já funciona sem configurar nada. Se você trocar para um provedor que exige chave (DeepSeek oficial/OpenRouter) e não houver chave salva, o modal **Configurações** abre sozinho explicando como configurar.

Credenciais do banco em `config/config.php` (padrão: `127.0.0.1:3306`, banco `opencode_php`, usuário `root`, senha vazia). É possível sobrescrever tudo criando `config/config.local.php` retornando um array com a mesma estrutura, ou usando as variáveis de ambiente `OPENCODE_DB_HOST`, `OPENCODE_DB_PORT`, `OPENCODE_DB_NAME`, `OPENCODE_DB_USER`, `OPENCODE_DB_PASS`.

---

## 2. Configurando o provedor (LLM)

O botão **⚙ Configurações** (ou clicar na barra de modelo logo abaixo do cabeçalho) abre o formulário:

| Provedor | URL base | Modelo sugerido | Chave | Observação |
|---|---|---|---|---|
| **Pollinations (nuvem grátis, sem chave)** | `https://text.pollinations.ai/openai` | `openai-fast` | **Não precisa** | Padrão do sistema. Nuvem pública, tool calling funciona; camada anônima lenta (1 resposta/45 s por rede). Em `text.pollinations.ai` o cliente fala direto com `/openai` e `/openai/models` |
| **DeepSeek oficial** | `https://api.deepseek.com/v1` | `deepseek-chat` | Obrigatória (paga, `platform.deepseek.com`) | Também aceita `deepseek-reasoner` (o raciocínio é exibido em "Raciocínio") |
| **OpenRouter (modelos grátis)** | `https://openrouter.ai/api/v1` | `deepseek/deepseek-chat-v3.1:free` | Obrigatória (gratuita, `openrouter.ai/keys`) | Use *Carregar modelos* e escolha um modelo com `:free` |
| **Ollama local** | `http://localhost:11434/v1` | `deepseek-r1:7b` | Não precisa | Instale o Ollama, rode `ollama pull deepseek-r1:7b` e deixe-o aberto |
| **Personalizado** | qualquer URL compatível com OpenAI | livre | Opcional | Para servidores locais (LM Studio, vLLM, llama.cpp, etc.) ou gateways |

Campos e botões:

- **URL base da API** — em geral o sistema completa com `/chat/completions` (e `/models` para listar); na Pollinations (`text.pollinations.ai`) usa `/openai` e `/openai/models`.
- **Chave de API** — fica salva no MySQL (tabela `settings`) e **nunca é devolvida ao navegador** (a interface só mostra `…últimos4`). Deixe em branco para manter a chave atual; marque *Apagar a chave salva* para removê-la. A chave também pode ficar vazia em provedores que não exigem autenticação.
- **Modelo** — digite ou use **Carregar modelos** (consulta `GET /models` no provedor e preenche a lista; mostra quantos modelos contêm "deepseek").
- **Testar conexão** — valida URL/chave listando os modelos do provedor e mostra o resultado no próprio modal.
- **Temperatura** (0 a 2, vazio = padrão), **Máximo de tokens** (vazio = automático), **Máximo de passos por mensagem** (1 a 50), **Timeout de comandos** (5 a 300 s).
- **Permitir que o agente execute comandos** (`run_command`) e **Trechos de comandos bloqueados** (lista separada por vírgula/linha; por padrão bloqueia `format`, `shutdown`, `diskpart`, `bcdedit`, `reg delete`, `del /s`, `del /q`, `rd /s`, `rmdir /s`, `rm -rf /`, `mkfs`, `dd if=`, `:(){`).
- **Raiz permitida de workspaces** (padrão `C:/xampp/htdocs`) e **Pasta de trabalho padrão** (padrão: a própria pasta do projeto). As duas precisam existir e a pasta de trabalho precisa estar dentro da raiz.
- **Avançado**: binário do PHP CLI (vazio = detecção automática, ex.: `C:/xampp/php/php.exe`) e instruções extras para o prompt do agente.

---

## 3. Como usar

- **Sessões**: cada conversa é uma sessão com sua própria pasta de trabalho. A barra lateral lista as sessões (passe o mouse para **✎ renomear** ou **✕ excluir**); *Nova sessão* (+) limpa a tela. A última sessão aberta fica guardada no navegador (`localStorage`).
- **Pasta de trabalho**: chip no topo mostra a pasta da sessão. Clique para trocar (precisa estar dentro da raiz permitida). Em uma sessão vazia ainda não criada, a troca vale para a sessão que será criada.
- **Enviar**: digite a mensagem e tecle **Enter** (ou *Enviar*); **Shift+Enter** quebra linha. No primeiro envio a sessão é criada e o título vem da primeira linha da mensagem.
- **Ao vivo**: a resposta aparece em streaming; o raciocínio (quando o modelo envia `reasoning_content`) fica em um bloco *Raciocínio* recolhível, e cada ferramenta vira um **cartão de ferramenta** com resumo, argumentos, status (spinner → ✓ ou ✕) e resultado (clique para expandir).
- **Parar**: o botão *■ Parar* cancela a execução. Se o modelo estiver respondendo, o stream é interrompido na hora; se uma ferramenta já estiver rodando, ela termina e a execução é cancelada antes do próximo passo; se o agente estiver aguardando o limite do provedor gratuito, a espera é interrompida na hora. O aviso "Execução cancelada" fica na conversa.
- **Arquivos**: o botão *Arquivos* abre o painel lateral com a árvore preguiçosa da pasta de trabalho (pastas abrem ao clicar; até 500 itens por pasta). Clique em um arquivo para visualizar (somente leitura, até 400 KB; textos em Windows-1252 são convertidos para exibição) com botão *Copiar*.
- **Recarregar durante uma execução**: se a página for recarregada com o agente trabalhando, ao abrir a sessão o histórico é carregado e a execução é **retomada** de onde parou (via `run.attach` + polling), sem duplicar conteúdo.
- **Markdown**: renderizador próprio e seguro (escapa HTML antes de formatar): títulos, listas, citações, `**negrito**`, `*itálico*`, `~~riscado~~`, `` `código` ``, blocos de código com botão *copiar* e links http(s).
- **Erros e limites do provedor**: respostas 402/429/503 temporárias (ex.: `HTTP 402 FREE_LIMIT` da Pollinations com "Retry after Ns") são aguardadas automaticamente: a barra de status mostra "Limite do provedor gratuito: aguardando N s…" e o agente tenta de novo (até 2 vezes por passo, esperas de até 90 s). Outras falhas (chave inválida, erro no meio do stream, tempo esgotado, limite persistente) aparecem como aviso na conversa e em um toast, com a mensagem real devolvida pelo provedor.

### Ferramentas do agente

| Ferramenta | O que faz |
|---|---|
| `list_files` | Lista uma pasta do workspace (ordenada, pastas primeiro, ignora `.git`, `vendor`, `node_modules` etc.) ou lista arquivos recursivamente por padrão glob (ex.: `**/*.php`). |
| `read_file` | Lê um arquivo de texto com linhas numeradas (`offset`/`limit`), limite de 2 MB, rejeita binários e converte Windows-1252 para UTF-8. |
| `search_text` | Busca texto literal (com ou sem caixa) nos arquivos do workspace, com filtro glob, limite de resultados e tempo. Retorna `caminho:linha: trecho`. |
| `write_file` | Cria ou sobrescreve um arquivo (criando pastas necessárias), limite de 4 MB. |
| `edit_file` | Substitui um trecho exato (`old_string` → `new_string`), tratando diferenças CRLF/LF; exige que o trecho seja único, a menos que `replace_all` seja verdadeiro. |
| `run_command` | Executa um comando de shell na pasta de trabalho (ou `cwd` relativo dentro dela), com timeout, captura de stdout+stderr, código de saída e limite de saída. |

Os comandos são executados pelo shell do sistema (no Windows, `cmd.exe /c`; em outros sistemas, `/bin/sh -c`). Ao estourar o timeout, a **árvore de processos** é encerrada (`taskkill /F /T /PID` no Windows; `proc_terminate` em POSIX).

---

## 4. Segurança e limites (leia antes de usar)

- **Sem login**: qualquer pessoa que acesse a URL consegue usar o agente na sua máquina. Rode apenas em `localhost`/rede confiável e **não exponha esta pasta na internet**.
- **Sandbox de arquivos**: todos os caminhos das ferramentas e do visualizador passam por `Workspace::resolve`, que resolve o caminho real e bloqueia `..`, caminhos absolutos, links simbólicos e qualquer coisa fora da pasta de trabalho da sessão.
- **Sandbox de comandos**: comandos rodam com `cwd` dentro do workspace, com um filtro de trechos bloqueados (substring, sem diferenciar caixa) e opção para desabilitar totalmente. O filtro de comandos é uma **rede de proteção básica, não uma jaula completa** — um comando não bloqueado pode acessar o restante do sistema com as permissões do usuário do Apache. Use *Permitir que o agente execute comandos* com consciência disso.
- **Chave de API**: fica em texto puro no MySQL local (tabela `settings`). Não é exibida pela API da aplicação. Proteja o acesso ao MySQL/à máquina.
- **Diretórios internos protegidos**: `app/`, `bin/`, `config/`, `sql/`, `storage/` e `views/` têm `.htaccess` com `Require all denied` (funciona porque no XAMPP o `AllowOverride` é `All`). Ainda assim, evitar expor a pasta publicamente é a proteção principal.
- **Limites**: mensagens de até 100.000 caracteres; saída de comando capturada até ~200 KB (16 KB exibidos no cartão); ferramenta até 60 KB de JSON persistido; arquivos de leitura até 2 MB (ferramenta) / 400 KB (visualizador); máximo de 50 passos por mensagem.

---

## 5. Arquitetura

```
index.php            → front controller da interface (carrega views/app.php)
api.php              → front controller da API JSON (api.php?action=...)
views/app.php        → HTML da SPA (sidebar, chat, modais de configurações e preview)
assets/app.css       → tema escuro responsivo
assets/app.js        → SPA em JS puro (estado, markdown próprio, streaming, polling, arquivos)
config/config.php    → banco, nome do app, raiz de workspaces, php_bin (opcional: config.local.php)
sql/schema.sql       → esquema (settings, sessions, messages, runs)
bin/agent.php        → processo CLI que executa o agente (não acessível via web)
app/bootstrap.php    → constantes, autoload App\, timezone, log de erros
app/Support/helpers.php
app/Controllers/ApiController.php  → endpoints JSON
app/Core/
  Database.php       → PDO singleton; cria banco e aplica sql/schema.sql
  Settings.php       → padrões, provedores, validação e persistência das configurações
  SessionStore.php / MessageStore.php / RunStore.php → CRUD de sessões, mensagens e execuções
  Workspace.php      → sandbox de caminhos (resolve/relative)
  ToolRegistry.php   → definições das ferramentas (function calling) e execução
  ShellRunner.php    → execução de comandos com timeout e kill da árvore
  LlmClient.php      → cliente OpenAI-compatível: stream SSE, acúmulo de tool_calls, reasoning, cancelamento, /models (endpoint /openai da Pollinations)
  Agent.php          → loop do agente: prompt de sistema, passos, ferramentas, persistência, eventos, espera/cancelamento em limites do provedor
  EventLog.php       → log de eventos em JSONL (storage/runs/{runId}.jsonl)
  AgentLauncher.php  → inicia bin/agent.php em segundo plano (Windows: .bat + start /B; POSIX: nohup)
  ApiException.php / CancelledException.php
storage/runs/        → eventos (.jsonl), logs (.log), scripts (.bat), pedidos de cancelamento (.cancel)
storage/logs/        → php-error.log
```

### Fluxo de uma mensagem

1. O navegador envia `POST api.php?action=chat.send` com `{session_id, content}`.
2. `ApiController` cria a execução (`runs.status = queued`), grava a mensagem do usuário, atualiza o título da sessão e inicia `bin/agent.php <runId>` em segundo plano. Responde `{run_id, ...}`.
3. O processo CLI marca a execução como `running`, monta o histórico (mensagens do banco + prompt de sistema) e chama a API do LLM com streaming (`stream: true`, com `tools`). Se o provedor não suportar streaming, `LlmClient` repete sem stream.
4. Cada passo do loop:
   - emite `assistant_start` → recebe `reasoning_content`/`content` em deltas e emite `reasoning_delta`/`text_delta` (agrupados a cada ~60 ms/320 bytes);
   - persiste a mensagem do assistente (`messages` + `meta` com tokens/duração/finish_reason) e só então emite `assistant_end`;
   - para cada ferramenta pedida, emite `tool_start`, executa dentro do `Workspace`, persiste o resultado como mensagem `role=tool` e emite `tool_end`;
   - repete até o modelo responder sem ferramentas (fim `done`) ou atingir o máximo de passos (erro).
5. Erros inesperados emitem `error`, o cancelamento emite `cancelled`; em ambos os casos o status final é gravado depois do evento.
6. O navegador faz polling em `api.php?action=run.poll&run_id=...&after=<últimaSeq>` (~260 ms) e renderiza os eventos ao vivo. Ao terminar (status `done`, `error` ou `cancelled`), recarrega as mensagens persistidas do banco e a lista de sessões.

### API JSON (`api.php?action=...`)

| Ação | Método | Parâmetros | Retorno |
|---|---|---|---|
| `ping` | GET | — | `{ok, pong}` |
| `settings.get` | GET | — | `{settings, providers, app}` |
| `settings.save` | POST | JSON dos campos | `{ok, settings, providers}` |
| `settings.models` | POST | `{base_url, api_key?}` | `{ok, models, count}` |
| `sessions.list` | GET | — | `{sessions}` |
| `sessions.create` | POST | `{workspace?}` | `{ok, session, sessions}` |
| `sessions.rename` | POST | `{id, title}` | `{ok, session, sessions}` |
| `sessions.workspace` | POST | `{id, workspace}` | `{ok, workspace, session, sessions}` |
| `sessions.delete` | POST | `{id}` | `{ok, sessions}` |
| `messages.list` | GET | `session_id` | `{session, messages, active_run, workspace_exists}` |
| `chat.send` | POST | `{session_id, content}` | `{ok, run_id, user_message, session, sessions}` |
| `run.poll` | GET | `run_id, after` | `{run, events, last_seq}` |
| `run.attach` | GET | `run_id` | `{run, session, messages, active_run, workspace_exists, events, last_seq}` |
| `run.cancel` | POST | `{run_id}` | `{ok, run}` |
| `files.list` | GET | `session_id, path` | `{path, entries, truncated}` |
| `files.read` | GET | `session_id, path` | `{path, content, size}` |

Ações de escrita exigem `POST` com corpo JSON (erros retornam `{error}` com o status HTTP adequado: 400/404/405/409/422/500). Eventos são `{seq, type, ts, data}` com `type` em `assistant_start`, `status`, `reasoning_delta`, `text_delta`, `assistant_end`, `tool_start`, `tool_end`, `done`, `error`, `cancelled`.

### Banco de dados (`opencode_php`)

- **settings** (`k`, `v`, `updated_at`): configurações chave/valor.
- **sessions** (`id` 16 hex, `title`, `workspace`, `created_at`, `updated_at`).
- **messages** (`id`, `session_id`, `run_id`, `role` = user/assistant/tool, `content`, `tool_calls` JSON, `tool_call_id`, `tool_name`, `meta` JSON, `created_at`).
- **runs** (`id` 16 hex, `session_id`, `status` = queued/running/done/error/cancelled, `error`, `created_at`, `started_at`, `finished_at`).

Exclusões de sessão removem mensagens e execuções em cascata (`ON DELETE CASCADE`); os arquivos de `storage/runs` antigos não são apagados automaticamente (podem ser removidos com segurança quando não houver execução ativa).

---

## 6. Testes realizados

O sistema foi validado localmente com um **servidor simulado compatível com OpenAI** (SSE e JSON, em Node.js, fora do projeto) e com **Chrome headless via DevTools Protocol**:

- **API / agente (73 verificações, todas aprovadas)**: fluxo completo em 3 passos com `write_file`, `edit_file` e `run_command` (incluindo streaming de argumentos fatiados, raciocínio, tokens e persistência); retomada com `run.attach`; erro HTTP 401 da API; erro no meio do stream; cancelamento durante o streaming; cancelamento durante comando demorado (com `tool_end` e sem passo seguinte); resposta só texto/Markdown; erros de ferramenta (caminho fora do workspace, comando bloqueado, `old_string` inexistente, argumentos JSON inválidos); limite de passos; `<em>/models</em>`; validações de configurações e de sessões (workspace fora da raiz, pasta inexistente, base URL inválida, método errado, JSON inválido, ação desconhecida); `files.list`/`files.read` (inclusive bloqueio fora do workspace).
- **Comandos**: `run_command` com sucesso, saída de erro, timeout com encerramento da árvore de processos, comando bloqueado, execução desabilitada.
- **Interface (72 verificações, todas aprovadas)**: abertura limpa com modal automático, configuração do provedor personalizado pela própria UI (carregar modelos, testar conexão, salvar), estado vazio e sugestões, envio por Enter, Markdown seguro, raciocínio, cartões de ferramenta ao vivo e após reload no meio de execução, cancelar pelo botão *Parar*, erro da API com aviso e toast, painel de arquivos e preview, nova sessão/troca de workspace/renomear/excluir, layout mobile (390×844) e ausência de erros no console.
- **Integração real sem chave (Pollinations)**: chamadas de verdade a `https://text.pollinations.ai/openai`, sem nenhuma chave — resposta em streaming pelo app (3,8 s), chamada real de ferramenta `list_files` com `tool_start`/`tool_end` + segunda resposta do modelo (79 s), e smoke test da interface no Chrome headless (abertura sem modal, barra "Pollinations · openai-fast · sem chave", envio e resposta renderizada, sem erros de console).
- **Retry e cancelamento na espera (simulados com mock)**: `HTTP 402 FREE_LIMIT` com `Retry-After: 3` → evento `status`, espera, nova tentativa e `done` em ~5 s; `Retry-After: 30` com cancelamento durante a espera → cancelado em <2 s com evento `cancelled`.
- **Não testado com chaves reais**: não havia chave da DeepSeek nem da OpenRouter disponível no ambiente. O cliente segue o mesmo protocolo OpenAI-compatible usado pelo mock e pela Pollinations; para usar DeepSeek/OpenRouter basta configurar a chave/modelo em *Configurações* (ou apontar para o Ollama local). Se algum provedor mudar o formato, os logs ficam em `storage/logs/php-error.log` e `storage/runs/{runId}.log`.

---

## 7. Solução de problemas

- **O modal de Configurações abre sozinho** → é o comportamento esperado quando o provedor escolhido exige chave e nenhuma foi salva. Escolha outro provedor (ex.: *Pollinations* ou *Ollama local*) ou informe a chave.
- **"HTTP 402 FREE_LIMIT" / "Free limit reached" na Pollinations** → a camada anônima permite 1 resposta a cada 45 s por rede. O agente já aguarda e tenta de novo; se aparecer mesmo assim, a rede pode estar compartilhada/limitada — aguarde ou use Ollama local/chave própria.
- **"HTTP 503 SERVICE_UNAVAILABLE" / "Classic API is at its limit"** → o serviço público da Pollinations está sobrecarregado; o agente tenta de novo automaticamente (10 s), mas pode falhar se persistir. Tente novamente em alguns minutos.
- **O modelo respondeu sem usar a ferramenta** → `openai-fast` às vezes ignora ferramentas em pedidos vagos; seja explícito ("use a ferramenta list_files com path '.'").
- **"Resposta inválida do servidor"** → verifique se o Apache está rodando e veja `storage/logs/php-error.log`.
- **"Nenhuma chave de API configurada..."** ao executar → salve a chave ou troque para *Personalizado*/*Ollama local*.
- **"Não foi possível localizar o PHP CLI"** → preencha *Avançado → Binário do PHP CLI* com o caminho do `php.exe` (ex.: `C:/xampp/php/php.exe`).
- **Falha ao carregar modelos na OpenRouter** → confirme a chave em `openrouter.ai/keys` e use *Carregar modelos* para ver os nomes `:free` atuais (eles mudam com frequência).
- **Comando não executa** → confira *Permitir que o agente execute comandos* e a lista de trechos bloqueados nas Configurações.
- **Execução travada** → clique em *■ Parar*; se o processo do agente tiver sido encerrado à força, o status pode ficar como `running` no banco (a interface mostra o botão *Parar*, que marca a execução como cancelada; para limpar direto no MySQL: `UPDATE opencode_php.runs SET status='error', error='encerrado manualmente' WHERE status IN ('queued','running');`).
- **Quero começar do zero** → apague as linhas das tabelas (`sessions` em cascata) ou remova o banco `opencode_php` (ele será recriado com as configurações padrão no próximo acesso).
