# AI Image — arquitectura actual

Estado em 2026-12-16 (agente 2.0.0, esquema `AI_SCHEMA = '2'`). Funcionalidades e planos: [AIIMAGE_ROADMAP.md](AIIMAGE_ROADMAP.md).

## 1. Componentes

```
Browser (PK, sessão PHP)                    Servidor do PK (PHP + MySQL)                 Servidor de IA (Linux)
┌──────────────────────────┐   fetch JSON   ┌─────────────────────────────┐  HTTPS POST  ┌──────────────────────────────┐
│ tabs/aiimage.php (shell) │ ─────────────▶ │ api/aiimage.php             │ ◀─────────── │ supervisor (--run, systemd)  │
│ assets/aiimage/app/*.js  │  X-PK-AIImage  │  web: sessão PHP            │  Bearer pka_ │   └─ agente (--agent, filho) │
│  core.js = router+dados  │                │  agente: token              │  (heartbeat) │ worker (trabalhos à parte)   │
└──────────────────────────┘                │ MySQL: aiimg_*              │              │ ~/.config|.local/…/pk-aiimage│
                                            │ files/aiimage/signing.php   │              └──────────────────────────────┘
                                            └─────────────────────────────┘
```

| Peça | Ficheiro | Papel |
|---|---|---|
| Entrada no menu | `index.php` (`'aiimage' => 'AI Image'` em Infraestrutura), `tabs/admin.php` (permissão `aiimage`) | Única entrada do PK |
| Shell da app | `tabs/aiimage.php` | Registo `$AIIMG_NAV`, barra lateral, área central, modal partilhado `#aiModal` |
| Núcleo UI | `assets/aiimage/app/core.js` | Router por hash, carregamento a pedido dos módulos, `AIIMG.data` (polling 20 s), helpers |
| Módulos UI | `assets/aiimage/app/{overview,servers,installations,jobs,updates}.js` | Um ficheiro por secção; os outros 12 são placeholders gerados pelo core |
| API | `api/aiimage.php` | Emparelhamento, heartbeat, releases, histórico, acções web |
| Agente | `assets/aiimage/pk_aiimage_agent.py` | Supervisor + agente de comunicação (stdlib, Python ≥ 3.6) |
| Worker | `assets/aiimage/pk_aiimage_worker.py` | Executa treino/inferência em processos próprios |
| Recursos do PK | `ai_pk_stats()` / `ai_pk_tick()` em `api/aiimage.php` | Ver §7.1 |
| Testes | `tests/aiimage/` | Ver §9 |

Só `AI_FILES = ['pk_aiimage_agent.py', 'pk_aiimage_worker.py']` entram nas releases; `assets/aiimage/app/` é só da UI.

## 2. Modelo de dados (MySQL)

Criado/migrado pela própria API quando `aiimg_settings.schema` ≠ `AI_SCHEMA` (subir `AI_SCHEMA` ao mudar tabelas).

| Tabela | Conteúdo |
|---|---|
| `aiimg_servers` | id, owner_id, name, notes, run_as, pair_code/pair_expires (uso único, 24 h), `token_hash` (sha256 do `pka_…`), hostname/os_info/agent_user/agent_version, `proto` (1 = agente 1.0, 2 = 2.x), `release_version`, `release_sha` (sha256 do manifesto em uso; NULL = sem assinatura), `metrics_json`, `runtime_json` (normalizados), `updates_paused`, `failed_version`, `clear_failed`, last_ip/last_seen/paired_at. Colunas antigas sem uso: `agent_sha`, `update_fail_sha`, `update_msg` |
| `aiimg_releases` | version (única), `manifest` (texto exacto assinado), `manifest_sha`, `signature` (base64 Ed25519), status `draft/testing/approved/retired`, urgent, notes, `canary_server_id`, `test_ok`, `test_result`, created_by/at, approved_by/at |
| `aiimg_release_files` | (release_id, name) → sha256, content (MEDIUMBLOB, imutável) |
| `aiimg_history` | server_id, `eid` (id do evento; único por servidor), at, type, version, from_version, detail. Máx. 500 por servidor (limpeza ocasional) |
| `aiimg_settings` | `schema`, `updates_paused` (pausa global) |

Também lê `admin_users` (administradores) e `user_tokens` (nomes).

## 3. Autenticação e permissões

- **Web**: só sessão PHP (`$_SESSION['user_id']`). POST exige header `X-PK-AIImage: 1` (força preflight CORS; protege contra CSRF). Ver servidores e histórico: qualquer utilizador com o separador. Editar/re-emparelhar/revogar/remover/suspender um servidor: dono ou admin. Releases e pausa global: admins.
- **Emparelhamento**: `pair_code` aleatório (24 bytes), uso único, 24 h. O instalador só é mostrado a quem gere o servidor.
- **Agente**: `Authorization: Bearer pka_…` (e `X-PK-Agent-Token`, para servidores que não passam o Authorization ao PHP). Só o sha256 do token fica na BD. 401 = revogado → o agente sai com código 3 (o systemd não o reinicia).
- **Releases**: manifesto assinado com Ed25519 (sodium). Chave privada em `PK_AIIMAGE_SIGNING_KEY` (config.php) ou `files/aiimage/signing.php` (gerada na 1.ª release; fora do git). Chave pública fixada no agente no emparelhamento (`agent.json: release_pubkey`); verificação em Python puro (RFC 8032).
- **Dados do agente → UI**: `ai_norm_metrics` / `ai_norm_runtime` só deixam passar números, versões `\d+(\.\d+)*` e textos curtos sem `<>` nem caracteres de controlo; a UI escapa o resto com `AIIMG.esc`.

## 4. Fluxos

### 4.1 Emparelhamento
1. Web `create` → servidor com `pair_code`.
2. No servidor: `curl '<api>?action=installer&code=…' -o pk_aiimage_agent.py && python3 pk_aiimage_agent.py --install` (ou `sudo … --install --user NOME`). O instalador é o agente da última release aprovada (ou do disco, se não houver) com `__PK_API_URL__`, `__PK_PAIR_CODE__`, `__PK_DEVICE__`, `__PK_RUN_AS__`, `__PK_PUBKEY__` preenchidos.
3. `pair` troca o código por um token. O agente grava `~/.config/pk-aiimage/agent.json` (0600), regista-se como release actual (`adopted`, sem assinatura) e cria o serviço systemd `pk-aiimage-agent` (`ExecStart=… ~/.local/share/pk-aiimage/pk_aiimage_agent.py --run`).
4. No 1.º heartbeat o PK oferece a release assinada; o agente reinstala-a pelo processo normal (§4.3).

### 4.2 Heartbeat
O agente (filho) faz `agent_poll` a cada `interval` s (PK: 30; mín. 10, máx. 300; 1.º aos 5 s; ≤10 s enquanto confirma uma release). Online no PK = último contacto há < 90 s. Sem resposta: tenta de novo com espera crescente até 120 s.

### 4.3 Ciclo de vida de uma release
```
release_create ──▶ draft ──release_test(servidor)──▶ testing ──release_approve──▶ approved ──release_retire──▶ retired
                    (só o canário a recebe; eventos do canário → test_ok/test_result)   (todos os não suspensos)   (voltam à aprovada anterior)
```
`release_create` exige `VERSION` do ficheiro maior que todas as existentes. `release_approve` exige `test_ok = 1` ou `force` (aprovar sem teste); `urgent` faz instalar mesmo com trabalhos em curso.

Alvo de cada servidor (`ai_target`): pausa global → nenhum; servidor suspenso → nenhum; release em teste neste servidor → essa; senão a aprovada com maior versão; se for a `failed_version` → nenhum. É oferecido quando o `manifest_sha` do alvo ≠ `release.current_sha` reportado e não está já `pending`.

### 4.4 Instalação no agente (máquina de estados)
```
oferta ─▶ ocupado e não urgente? ─sim─▶ deferred (evento uma vez; tenta no próximo heartbeat)
            │não
            ▼
 verificar assinatura, produto, versão, ficheiros do manifesto ─falha─▶ failed[v] + evento failed
 requisitos (Python, plataforma, disco, comandos)
 descarregar cada ficheiro: tamanho + sha256 + compile()
 --selftest da release nova (subprocesso)
 releases/.new-* → rename → releases/<v>   (atómico)
            ▼
 state.pending = {v, sha, started, tries}; evento installed; filho sai com 75
            ▼
 supervisor arranca releases/<v>/pk_aiimage_agent.py --agent
   1.º heartbeat com sucesso + --selftest ─▶ healthy: current=v, previous=anterior,
                                             supervisor estável ← ficheiro da release (re-exec no próximo reinício do filho)
   sem confirmação em 300 s │ 2 arranques falhados ─▶ rollback: volta a current, failed[v]
 release actual termina 3× em 10 min (com previous) ─▶ rollback para previous
```
`failed[v]` não é tentada outra vez até a resposta trazer `clear_failed: v` ("Tentar de novo"). Os processos do worker nunca são terminados: não são filhos do agente.

### 4.5 Compatibilidade com o agente 1.0
O 1.0 não envia `proto`. O PK responde com `update {version, sha256}` (sha256 do script gerado); o 1.0 descarrega `agent_update`, confere sha256 + `compile()`, substitui-se e faz `execv … --run`. A 2.x arranca como supervisor, regista-se (`adopted`) com o mesmo `agent.json` (token mantido), fixa a chave pública embebida no script e o PK reenvia-lhe a release assinada. Se o 1.0 reportar `update_error`, essa versão fica `failed_version`.

## 5. Contratos PK ↔ agente

Todos os pedidos do agente: `POST <api>?action=<acção>`, corpo JSON, `User-Agent: pk-aiimage-agent/<versão>`. Erros: HTTP ≥ 400 com `{"error": "…"}`.

### `GET installer&code=<pair_code>`
→ `200 text/x-python` (script com placeholders preenchidos) · `404` texto se o código for inválido/expirado.

### `pair` (sem token)
```json
{"code": "…", "hostname": "gpu01", "os": "Ubuntu 24.04", "user": "ai", "version": "2.0.0", "proto": 2}
```
→ `{"token": "pka_…", "server_id": 7, "name": "GPU lab", "release_pubkey": "<base64 32 bytes>"}` · `404` código inválido/usado/expirado.

### `agent_poll` — agente 2.x (`proto: 2`)
```json
{
  "proto": 2, "version": "2.0.0", "hostname": "gpu01", "os": "Ubuntu 24.04", "user": "ai",
  "metrics": {"cpu_pct": 37.5, "load": [3.1, 2.4, 1.9], "cores": 16,
              "mem": {"total": 68719476736, "available": 30000000000},
              "disk": {"path": "/home/ai", "total": 1e12, "free": 4e11},
              "gpus": [{"name": "NVIDIA RTX 4090", "util": 88, "mem_used": 20000, "mem_total": 24564, "temp": 71}],
              "python": "3.12.3", "uptime": 86400},
  "busy": {"busy": true, "jobs": 1, "gpu_procs": 1, "gpu_names": ["python"]},
  "jobs": [{"id": "20261216-101500-a1b2c3", "name": "treino", "kind": "train", "status": "running",
            "pid": 1234, "started": 1765880100, "ended": null, "exit_code": null}],
  "release": {"current": "2.0.0", "current_sha": "<sha256 do manifesto|null>", "previous": "1.9.0",
              "pending": null, "failed": ["2.0.1"], "deferred": null},
  "events": [{"id": "<16 hex>", "at": 1765880100, "type": "healthy", "version": "2.0.0", "from": "1.9.0", "detail": "…"}],
  "status_only": 0
}
```
Unidades: memória/disco em bytes, `mem_used`/`mem_total` das GPUs em MiB, `temp` em °C, tempos em segundos Unix. `status_only: 1` (`--status`) não altera o estado no PK nem recebe ofertas.

Tipos de evento do agente: `adopted`, `installed`, `healthy`, `deferred`, `failed`, `rollback` (`version` = para onde voltou, `from` = a que falhou), `crash`. O PK acrescenta os seus: `paired`, `test`, `paused`, `resumed`, `retry`, `revoked`. Eventos repetidos (mesmo `id`) são confirmados mas não têm efeito.

Resposta:
```json
{"ok": true, "interval": 30, "ack_events": ["<id>", "…"],
 "clear_failed": "2.0.1",
 "release": {"version": "2.0.2", "manifest": "<texto JSON assinado>", "signature": "<base64 64 bytes>", "urgent": false}}
```
`clear_failed` e `release` são opcionais. O agente remove do `state.json` os eventos em `ack_events`.

### `agent_poll` — agente 1.0 (sem `proto`)
Pedido: `{"hostname", "os", "user", "version": "1.0", "template_sha", "metrics", "update_error"?}`
Resposta: `{"ok": true, "interval": 30, "ack_events": [], "update": {"version": "2.0.0", "sha256": "<sha256 do script>"}}` (`update` opcional).

### `agent_release_file`
`{"version": "2.0.2", "name": "pk_aiimage_worker.py"}` → `200 application/octet-stream` (bytes exactos do manifesto) · `404` se a release não estiver `testing`/`approved` ou o ficheiro não existir.

### `agent_update` (só 1.0)
`{}` → `200 text/x-python` + header `X-PK-Agent-Sha256` · `409` sem alvo.

### Manifesto (texto assinado)
```json
{"product": "pk-aiimage-agent", "schema": 1, "version": "2.0.2", "entry": "pk_aiimage_agent.py",
 "created_at": "2026-12-16T21:58:16+00:00",
 "files": [{"name": "pk_aiimage_agent.py", "sha256": "…", "size": 43912},
           {"name": "pk_aiimage_worker.py", "sha256": "…", "size": 6120}],
 "requires": {"python": "3.6", "platform": "linux", "min_free_mb": 50}}
```
Gerado por `ai_build_manifest()`. `requires` vem das constantes `REQUIRES_PYTHON`, `REQUIRES_PLATFORM`, `REQUIRES_FREE_MB` do agente; o agente aceita também `requires.commands` (lista de executáveis). Assinatura = Ed25519 sobre os bytes UTF-8 do texto exacto.

### Códigos de saída do agente
`0` normal · `3` revogado (sem reinício) · `75` (filho → supervisor) release nova instalada, arrancá-la · outros = falha (conta para rollback se for a release pendente ou se repetir).

## 6. Ficheiros no servidor de IA

| Caminho | Conteúdo |
|---|---|
| `~/.config/pk-aiimage/agent.json` (0600) | `api_url`, `token`, `server_id`, `name`, `pair_code_used`, `release_pubkey` |
| `~/.config/pk-aiimage/state.json` (+ `state.lock`) | `current`, `current_sha`, `previous`, `pending{version,sha,started,tries}`, `failed{versão: motivo}`, `deferred`, `events[]` (≤100), `crashes[]` |
| `~/.local/share/pk-aiimage/pk_aiimage_agent.py` | supervisor estável (o que o systemd arranca) |
| `~/.local/share/pk-aiimage/releases/<v>/` | ficheiros da release + `manifest.json` + `manifest.sig` (guarda actual, anterior e pendente) |
| `~/.local/share/pk-aiimage/current` | symlink → `releases/<actual>` (caminho estável do worker) |
| `~/.local/share/pk-aiimage/jobs/<id>.json` / `.log` | `{id, name, kind, cmd, cwd, status: starting|running|done|failed, pid, monitor_pid, started, ended, exit_code, worker}` |
| `~/.config/systemd/user/` ou `/etc/systemd/system/pk-aiimage-agent.service` | serviço (`Restart=always`, `RestartPreventExitStatus=3`) |

Variáveis para testes: `PK_AIIMAGE_CONFIG_DIR`, `PK_AIIMAGE_INSTALL_DIR`.

## 7. Interface (barra lateral interna)

- URL: `index.php?tab=aiimage#/<módulo>?<params>`; secção desconhecida → Overview; refresh mantém a secção (hash).
- `core.js`: ao mudar de hash chama `destroy()` do módulo anterior, carrega `assets/aiimage/app/<id>.js?v=<filemtime>` uma vez, chama `render(el, AIIMG.data, params)`. A cada 20 s, com a página visível e sem modal aberto, `AIIMG.refresh()` (acção `list`) chama `onData(data)` do módulo actual.
- Barra lateral: preferência em `localStorage['aiimg.sidebar']`; módulos `collapse` (Annotation Studio, Pipelines) recolhem-na ao entrar sem mudar a preferência; < 768 px fica só com ícones.
- Modal partilhado: `AIIMG.modal()` limpa o `onclick` anterior. Cada módulo prende os listeners a um `div` próprio (o contentor `#aiimgMain` é reutilizado).
- Como adicionar módulos: `CLAUDE.md` (secção AI Image).

Compatibilidade verificada: a navegação antiga (página única) foi substituída; não restam listeners globais além do de copiar (`[data-copy]`, limitado a `#aiimg`/`#aiModal`) e um único timer de polling, que pára quando o PK troca de separador (o elemento sai do DOM). As ligações entre módulos usam `#/…` (sem recarregar o PK).

### 7.1 Recursos do servidor do PK (Overview)
`list` (e `pk_cpu`) devolvem `pk_cpu` = `ai_pk_stats()`:

| Campo | Origem | Significado |
|---|---|---|
| `load`, `load_per_cpu`, `procs` | `/proc/loadavg` | Load average 1/5/15 min do kernel: processos a correr **ou à espera** (CPU ou disco). Não é percentagem |
| `cpu.now` `{pct, iowait, steal, span}` | Δ `/proc/stat` entre a leitura actual e a amostra mais recente (0,2 s–2 min) | CPU efectivamente utilizado (sem idle nem iowait) |
| `cpu.avg[3]` | Δ `/proc/stat` contra a amostra com idade mais próxima de 60/300/900 s (aceita ±25–30 %) | Média exacta do intervalo; `null` sem amostras dessa idade |
| `mem`, `swap` | `/proc/meminfo` (MemAvailable, Swap*) | bytes |
| `disk` | `disk_total_space`/`disk_free_space` da pasta do PK | bytes |
| `net` `{now, avg5, ifaces}` | Δ `/proc/net/dev` (sem `lo`, `veth*`, `docker*`, `br-*`, …) | bytes/s |

Custo: leitura de 3–4 ficheiros pequenos de `/proc` + um JSON de ≤ ~7 KB (< 1 ms com cache quente). Amostras em `sys_get_temp_dir()/pk-aiimage-pkstats-<hash>.json` (0600, `flock`): escrita só se a última amostra tiver ≥ 10 s, guarda 20 min. Os heartbeats dos agentes chamam `ai_pk_tick()` (um `stat()`; amostra só se a última tiver ≥ 30 s), para as médias de 5/15 min existirem sem a página aberta. Sem amostra no último minuto, o pedido faz uma 2.ª leitura 0,25 s depois (só no arranque a frio). Contadores a descer (reinício) apagam as amostras. Sem processos permanentes, comandos shell nem MySQL. O browser só actualiza com a página visível (20 s) e actualiza logo ao voltar a ficar visível se os dados tiverem > 20 s.

## 8. Revisão (2026-12-16)

### Corrigido nesta revisão
| Tipo | Problema | Correcção |
|---|---|---|
| Segurança | Um agente comprometido (ou token roubado) podia guardar HTML/JS em métricas/trabalhos e a UI inseria alguns números sem escape (XSS guardado) | `ai_norm_metrics` / `ai_norm_runtime` normalizam tudo no PK (números, versões, textos sem `<>`) |
| Estabilidade | Eventos reenviados (ack perdido) repetiam efeitos (marcar falhada, resultado do canário) | `ai_history()` devolve se inseriu; efeitos só para eventos novos |
| Estabilidade | Oferta com assinatura válida mas manifesto mal formado (ou resposta inesperada) lançava excepção não tratada no agente → crash; 3 crashes → rollback de uma versão saudável | validação estrita do manifesto + `except Exception` na oferta e no heartbeat |
| Desempenho | Cada heartbeat corria 5 `CREATE TABLE` + 7 consultas a `information_schema` | migração só quando `AI_SCHEMA` muda |
| Desempenho | `aiimg_history` crescia sem limite | 500 eventos por servidor (limpeza 1 em cada 50 heartbeats) |
| Estabilidade | `at` dos eventos vinha do relógio do agente sem validação | fora de [2000, agora + 1 dia] → hora do PK |
| Manutenção | Construção do manifesto duplicada (API/testes) | `ai_build_manifest()` |
| UI | Modal partilhado mantinha o `onclick` do módulo anterior | `AIIMG.modal()` limpa-o |

### Riscos e limitações que ficam
1. **Chave de assinatura no próprio servidor do PK**: quem comprometer o servidor do PK (ou um admin do PK) pode assinar e distribuir código que corre em todos os servidores de IA com o utilizador do agente. A assinatura protege contra alterações na BD/transporte, não contra o PK comprometido. Mitigação futura: assinar fora do PK (chave offline) e só carregar a assinatura.
2. **Sem rotação de chave**: se `files/aiimage/signing.php` se perder, cada servidor tem de ser re-emparelhado.
3. **Verificação de saúde depende do PK**: se o PK estiver em baixo nos 5 min a seguir a uma actualização, a release nova é revertida e marcada falhada (recupera com "Tentar de novo").
4. **Downgrade**: retirar uma release faz os servidores voltarem à aprovada anterior (intencional); não há bloqueio de versões antigas além do estado `retired`.
5. **HTTP sem TLS** é aceite (com aviso); não há fixação do certificado do PK.
6. **Escala**: `list` (a cada 20 s por browser aberto) faz ~3 consultas por servidor (`ai_target`) e lê todas as releases; adequado para dezenas de servidores, não centenas.
7. **systemd**: `systemctl restart pk-aiimage-agent` termina processos lançados *pelo* serviço; os trabalhos do worker lançados num terminal ficam fora dele. Se no futuro o agente lançar trabalhos, deve usar `systemd-run --user --scope` ou equivalente.
8. **Manutenção**: o código de emparelhamento está repetido em `api/shell.php`, `api/broker.php` e `api/aiimage.php`; colunas antigas (`agent_sha`, `update_fail_sha`, `update_msg`) ficam por compatibilidade.
9. **UI**: erros do polling (ex.: sessão expirada) não aparecem; só a acção seguinte mostra o erro.

## 9. Testes

| Teste | O que usa | Corre sem MySQL |
|---|---|---|
| `tests/aiimage/test_agent_e2e.py` | processos reais do agente 1.0 → 2.x + worker; PK simulado com o contrato de §5; assinaturas do PHP real (`sign_helper.php` → `ai_build_manifest`/`ai_sign`) | sim (≈ 4 min) |
| `tests/aiimage/test_api_integration.py` | `api/aiimage.php` real servido por `php -S` com uma BD de teste MySQL/MariaDB + agente real instalado pelo instalador da API | não — precisa de `PK_TEST_DB_*`, `pdo_mysql`, `sodium` |
| `tests/aiimage/test_pk_stats.php` | `ai_pk_stats()` com um `/proc` simulado (médias, rede, cache, reinício) e com o `/proc` real | sim |
| `tests/aiimage/ui_harness.py` | `tabs/aiimage.php` + módulos com API simulada, servido em 127.0.0.1 para testar no browser | sim (manual) |
| `tests/aiimage/run_all.sh` | lint + os dois primeiros (o da API é saltado, código 77, sem BD) | — |
