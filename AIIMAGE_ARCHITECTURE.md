# AI Image — arquitectura actual

Estado em 2026-12-17 (agente 2.7.2 modular, esquema `AI_SCHEMA = '14'`). Funcionalidades e planos: [AIIMAGE_ROADMAP.md](AIIMAGE_ROADMAP.md).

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
| Agente | `assets/aiimage/pk_aiimage_agent.py` + `pkagent_*.py` | Bootstrap/supervisor + módulos (§1.1; stdlib, Python ≥ 3.6) |
| Worker | `assets/aiimage/pk_aiimage_worker.py` | Linha de comandos: trabalhos, plugins, modelos |
| Pacotes | `assets/aiimage/packages/<nome>/` | Módulos Python adicionais distribuídos pelo PK (§4.6); exemplo `imgtools` |
| Recursos do PK | `ai_pk_stats()` / `ai_pk_tick()` em `api/aiimage.php` | Ver §7.1 |
| Testes | `tests/aiimage/` | Ver §9 |

Entram nas releases (`ai_agent_files()`): `pk_aiimage_agent.py`, `pk_aiimage_worker.py` e todos os `pkagent_*.py`. `assets/aiimage/app/` é só da UI; `assets/aiimage/packages/` vai por pacotes.

### 1.1 Agente modular (2.1)

| Módulo | Responsabilidade | Corre em |
|---|---|---|
| `pk_aiimage_agent.py` (bootstrap, ~590 linhas, só stdlib) | Caminhos, `agent.json`/`state.json` (com `flock`), emparelhamento (`pair`), HTTP mínimo, supervisor (arranque do filho, saúde, rollback), `adopt_self`, módulos embebidos (`BUNDLE`), carregamento dos módulos, CLI | supervisor (`--run`) e todos |
| `pkagent_comm.py` | Heartbeat `agent_poll`, monta o corpo a partir dos outros módulos e despacha a resposta | filho (`--agent`) |
| `pkagent_updates.py` | Ed25519 (RFC 8032), `verify_signed` (releases e pacotes), requisitos, download+sha256+compile, instalação atómica, `confirm_health`, adiamento/urgente | filho |
| `pkagent_monitor.py` | Métricas por heartbeat (CPU por `/proc/stat`, load, memória, disco, GPUs via `pkagent_gpu`) | filho |
| `pkagent_gpu.py` | GPUs NVIDIA: NVML por `ctypes` (sem processos) e `nvidia-smi` como alternativa: inventário, métricas, processos | filho / inventário |
| `pkagent_inventory.py` | Inventário (CPU, RAM, armazenamento, SO, GPUs/VRAM/driver/CUDA, Docker/Podman, NVIDIA Container Toolkit, Apptainer, Python, venv/conda, frameworks), em cache 1 h | filho |
| `pkagent_install.py` | systemd (utilizador/sistema), `--install/--uninstall/--status`, `KillMode=process`, correcção de serviços de utilizador antigos | CLI e filho |
| `pkagent_tasks.py` | Trabalhos em processos próprios (duplo fork + `setsid` + processo monitor + shim), estado em `jobs/`, stdout/stderr, progresso estruturado (`##pk-progress`), timeout, cancelamento, limites (CPUs, memória, saída), identificação persistente (pid + início + boot_id), admissão por recursos, `recover()` (retoma monitores perdidos), recusa em manutenção, ocupação, limpeza | worker / plugins / agente |
| `pkagent_storage.py` | `data/{datasets,models,results,cache}`, ocupação (máx. 1 varrimento / 10 min, ≤ 200 000 ficheiros), limpeza de registos antigos | filho / worker |
| `pkagent_models.py` | Registo local de modelos versionados (`data/models/<nome>/<versão>/model.json`) | worker / plugins |
| `pkagent_packages.py` | Pacotes assinados do PK: validação, instalação atómica, activação, desactivação, `index.json` | filho |
| `pkagent_plugins.py` | Descoberta dos plugins nos pacotes activos (manifesto normalizado pelo executor; inválidos ficam de fora), relatório ao PK (runtime, esquema, recursos, disponibilidade), lançamento pelo executor | worker / filho |
| `pkagent_executor.py` (2.5) | Executor genérico: validação do manifesto e dos parâmetros (esquema), ambientes `python` / `venv` / `docker`, reserva de recursos e admissão, montagem do comando (sempre o runner, nunca comandos livres) | worker / filho |
| `pkagent_runner.py` (2.5) | Corre o plugin dentro do processo do trabalho (só biblioteca padrão — funciona no venv e no contentor): `ctx`, progresso, checkpoints, SIGTERM → `SystemExit(143)`, resultado | processo do trabalho |
| `pkagent_recipes.py` (2.3) | Installation Manager: validação das receitas, operações autorizadas e verificações, dry-run/apply/verify/recover, diário para recuperação, relatório ao PK | filho (recebe) / processo do trabalho `install` (executa) |
| `pkagent_djobs.py` (2.4) | Job Manager distribuído: aceita/recusa tarefas atribuídas pelo PK (idempotente por `run_id`), escolhe GPUs livres, lança o plugin como trabalho, pára (cancel/abort, SIGKILL ao fim de 60 s), reporta estado/progresso/log/resultado até haver `job_ack`, capacidade | filho |

Regras: só a biblioteca padrão, sem dependências de IA; os módulos importam o bootstrap (`import pk_aiimage_agent as boot`); nenhum trabalho pesado corre no processo do agente.

**Bootstrap autónomo.** O supervisor estável (`~/.local/share/pk-aiimage/pk_aiimage_agent.py`) tem sempre os módulos embebidos na linha `BUNDLE = "…"` (base64 de JSON `{nome: base64}`): o instalador vem assim do PK (`__PK_BUNDLE__`), e `confirm_health` reescreve-o com os módulos da release confirmada. Se `releases/` desaparecer, o supervisor reconstrói a release com esses módulos (`adopted`) e o PK volta a enviar a assinada.

**Compatibilidade.** Os nomes dos ficheiros da release não têm `/` (a 2.0 recusa-os), por isso um agente 2.0.0 instala a 2.1 pelo seu próprio mecanismo; o filho já é a 2.1 e promove o supervisor. Os agentes 1.0 migram pelo `agent_update` (script com os módulos embebidos). O `state.json` e o `agent.json` não mudaram de formato; rollback 2.1 → 2.0 funciona (a 2.0 continua em `releases/`).

## 2. Modelo de dados (MySQL)

Criado/migrado pela própria API quando `aiimg_settings.schema` ≠ `AI_SCHEMA` (subir `AI_SCHEMA` ao mudar tabelas).

| Tabela | Conteúdo |
|---|---|
| `aiimg_servers` | id, owner_id, name, notes (descrição), `tags` (JSON, ≤ 20), `maintenance`/`maintenance_note`/`maintenance_since`, `inventory_json`/`inventory_sha`/`inventory_at`/`inventory_refresh`, `digests_json` (partes lentas que o PK tem), run_as, pair_code/pair_expires (uso único, 24 h), `token_hash` (sha256 do `pka_…`), hostname/os_info/agent_user/agent_version, `proto` (1 = agente 1.0, 2 = 2.x), `release_version`, `release_sha` (sha256 do manifesto em uso; NULL = sem assinatura), `metrics_json`, `runtime_json` (normalizados), `updates_paused`, `failed_version`, `clear_failed`, `clear_pkg_failed`, last_ip/last_seen/paired_at. Colunas antigas sem uso: `agent_sha`, `update_fail_sha`, `update_msg` |
| `aiimg_releases` | version (única), `manifest` (texto exacto assinado), `manifest_sha`, `signature` (base64 Ed25519), status `draft/testing/approved/retired`, urgent, notes, `canary_server_id`, `test_ok`, `test_result`, `checks_json` (verificações obrigatórias), created_by/at, approved_by/at |
| `aiimg_release_files` | (release_id, name) → sha256, content (MEDIUMBLOB, imutável) |
| `aiimg_history` | server_id, `eid` (id do evento; único por servidor), at, type, version, from_version, detail. Máx. 500 por servidor (limpeza ocasional) |
| `aiimg_packages` | name, version (únicos juntos), `manifest` (texto assinado), `manifest_sha`, `signature`, status `draft/approved/retired`, notes, `checks_json`, created_by/at, approved_by/at |
| `aiimg_package_files` | (package_id, name) → sha256, content (MEDIUMBLOB, máx. 16 MB por ficheiro). `name` pode ter subpastas |
| `aiimg_recipes` | rid + version (únicos juntos, imutáveis), title, `manifest` (texto assinado `{product: "pk-aiimage-recipe", recipe}`), `manifest_sha`, `signature`, status `active/retired`, `checks_json`, created_by/at |
| `aiimg_installs` | server_id, recipe_id (versão exacta), rid, version, mode `dry_run/apply/verify/recover`, `params_json`, status `awaiting/queued/sent/running/done/failed/cancelled/rejected`, requested_by/at, approved_by/at, `dry_run_id` (o dry-run que a instalação exige), `recover_of`, sent/started/ended_at, `progress_json`, `log` (≤ 60 000 caracteres finais), `result_json`, error |
| `aiimg_jobs` (schema 7) | `uuid` (único), `type` (plugin `pacote.plugin`), name, `params_json`, `priority` 0–9, `req_json` (gpus, vram_mb, mem_mb, cpus, tags), `pin_server_id` (fixada) / `server_id` (atribuída), status `queued/assigned/running/completed/failed/cancelled/interrupted`, `run_id` (execução actual), `last_run` (execução que pode ser retomada), `recover_of`, `cancel_requested`, `timeout_s`, `inputs_json`/`outputs_json` (referências), `max_attempts`, `auto_recover`, attempts, failures, `progress_json`, `log`, `result_json`, error, exit_code, created_by, `creator_admin`, created/assigned/started/ended_at, `lease_expires`, `last_report` |
| `aiimg_job_runs` | `run_id` (PK), job_id, server_id, attempt, status (`assigned/running/completed/failed/cancelled/interrupted/rejected/superseded/expired/unreachable`), recover_of, local_id (trabalho no servidor), assigned/started/ended_at, last_report, detail |
| `aiimg_store_objects` (schema 10) | índice do armazenamento MinIO: bucket, `okey`, `key_hash` (único com bucket), `sha256` (índice, para duplicados), size, name (original), content_type, created_by, server_id, run_id, created_at |
| `aiimg_store_perms` | (user_id — 0 = todos, bucket — nome ou `*`) → level `none/read/write`, updated_by/at |
| `aiimg_projects` (schema 11) | projecto: name (único), description, owner_id, tags_json, perms_json (só as diferenças às permissões por omissão), status `active/archived`, created_by/at, updated_at |
| `aiimg_project_members` | (project_id, user_id) → role `manager/researcher/annotator/viewer`, added_by/at (o proprietário não é membro) |
| `aiimg_assets` | registo de dataset/model/pipeline/experiment: name, version, description, bucket + `okey` (objecto ou prefixo no MinIO), sha256/size (do índice do Storage), home_project_id (origem); único (origem, tipo, nome, versão) |
| `aiimg_project_refs` | (project_id, asset_id) → mode `home` (origem) ou `shared` (partilha: só mais uma linha, nenhum ficheiro copiado) |
| `aiimg_audit` | histórico de auditoria: at, user_id, project_id (null = global, ex.: `store.perms`), action, target, detail (JSON), ok (0 = recusado), ip |
| `aiimg_collections` | colecção de dados originais (Dataset Manager): project_id, name (único no projecto), description, modality, provenance_json |
| `aiimg_items` | referência a um original do `ai-raw`: collection_id, sha256 (único na colecção), size, name (nome original), agrupamento da aquisição campaign/site/acq_date/video/sequence/frame, meta_json |
| `aiimg_datasets` | dataset lógico: project_id, name (único no projecto), description, owner_id, modality, tags_json, provenance_json, ontology_json (`{classes: [{id, name, color, parent}]}`), asset_id (o registo em `aiimg_assets`) |
| `aiimg_ds_versions` | versão de um dataset: status `draft` (no máximo uma) / `published` (imutável), number, base_version_id, group_by + split_json (última divisão automática), header_json, manifest_key/sha256/size, item_count, counts_json, leakage_json, published_by/at |
| `aiimg_ds_members` | (version_id, item_id) → split `train`/`val`/`test`/`none` — os splits são um atributo da referência, nunca uma cópia |
| `aiimg_annotations` | revisões das anotações (formato `pk-aiimage-annotation` 1.x em `data_json`, canónico, + SHA-256): dataset, `uid` (id estável) + `revision`, `is_current`, imagem, tipo, classe, origem, estado, categoria derivada, autor, modelo/versão, confiança; nunca se alteram nem apagam |
| `aiimg_an_images` | SHA-256 → largura/altura da imagem original (fixadas na primeira anotação; referencial das coordenadas) |
| `aiimg_io` | importações/exportações de datasets: kind `import`/`export`, `job_uuid` (tarefa do Job Manager), projecto, dataset, colecção (ou nome da nova), versão exportada, formato, origem e parâmetros, status `created`/`applying`/`applied`, relatório (copiado do MinIO quando a tarefa termina), estado da aplicação (por páginas), criado/aplicado por e quando |
| `aiimg_settings` | `schema`, `updates_paused` (pausa global), `store_config` (JSON), `store_secret` (cifrada), `store_usage` (cache 1 h) |

Também lê `admin_users` (administradores) e `user_tokens` (nomes).

## 3. Autenticação e permissões

- **Web**: só sessão PHP (`$_SESSION['user_id']`). POST exige header `X-PK-AIImage: 1` (força preflight CORS; protege contra CSRF). Ver servidores e histórico: qualquer utilizador com o separador. Editar/re-emparelhar/revogar/remover/suspender um servidor: dono ou admin. Releases e pausa global: admins.
- **Emparelhamento**: `pair_code` aleatório (24 bytes), uso único, 24 h. O instalador só é mostrado a quem gere o servidor.
- **Agente**: `Authorization: Bearer pka_…` (e `X-PK-Agent-Token`, para servidores que não passam o Authorization ao PHP). Só o sha256 do token fica na BD. 401 = revogado → o agente sai com código 3 (o systemd não o reinicia).
- **Releases**: manifesto assinado com Ed25519 (sodium). Chave privada em `PK_AIIMAGE_SIGNING_KEY` (config.php) ou `files/aiimage/signing.php` (gerada na 1.ª release; fora do git). Chave pública fixada no agente no emparelhamento (`agent.json: release_pubkey`); verificação em Python puro (RFC 8032).
- **Projects** (`api/aiimage_projects.php`): papéis por projecto — administrador do PK (todos os projectos, todos os direitos), proprietário (um por projecto, todos os direitos), gestor, investigador, anotador, consulta. Cada papel dá capacidades (`AI_PJ_CAPS`: ver, anotar, rever anotações, lançar, gerir referências, publicar versões de datasets, partilhar, ver o histórico, editar, gerir membros, gerir permissões, arquivar, transferir, apagar). Os gestores ajustam por projecto só `annotate/review/run/edit_refs/publish/share/view_audit` de investigador/anotador/consulta; gerir membros/permissões é sempre de gestores e proprietário; apagar/transferir só do proprietário. Verificado no servidor em cada acção (`ai_pj_need`); quem não pertence ao projecto recebe 404; as recusas ficam no histórico (`denied`). O acesso aos ficheiros no MinIO continua a ser o das permissões por bucket (Storage).
- **Dataset Manager** (`api/aiimage_datasets.php`): usa as capacidades do projecto de origem — ver = `view`; colecções, importar, versões de trabalho e metadados do dataset = `edit_refs`; publicar = `publish` (nova, gestores por omissão, ajustável para investigador/anotador/consulta); mudar o proprietário e apagar um dataset = `edit_meta`. Um dataset partilhado pelo Projects é só de leitura no projecto de destino (vê versões e manifestos, não as colecções de origem). O manifesto é escrito pelo PK com as credenciais do servidor, por isso publicar não depende das permissões por bucket.
- **Dados do agente → UI**: `ai_norm_metrics` / `ai_norm_runtime` só deixam passar números, versões `\d+(\.\d+)*` e textos curtos sem `<>` nem caracteres de controlo; a UI escapa o resto com `AIIMG.esc`.

## 4. Fluxos

### 4.1 Emparelhamento
1. Web `create` → servidor com `pair_code`.
2. No servidor: `curl '<api>?action=installer&code=…' -o pk_aiimage_agent.py && python3 pk_aiimage_agent.py --install` (ou `sudo … --install --user NOME`). O instalador é o bootstrap da última release aprovada (ou do disco, se não houver) com `__PK_API_URL__`, `__PK_PAIR_CODE__`, `__PK_DEVICE__`, `__PK_RUN_AS__`, `__PK_PUBKEY__` e `__PK_BUNDLE__` (os outros ficheiros da release) preenchidos — continua a ser um só ficheiro.
3. `pair` troca o código por um token. O agente grava `~/.config/pk-aiimage/agent.json` (0600), regista-se como release actual (`adopted`, sem assinatura) e cria o serviço systemd `pk-aiimage-agent` (`ExecStart=… ~/.local/share/pk-aiimage/pk_aiimage_agent.py --run`).
4. No 1.º heartbeat o PK oferece a release assinada; o agente reinstala-a pelo processo normal (§4.3).

### 4.2 Heartbeat
O agente (filho) faz `agent_poll` a cada `interval` s (PK: 30; mín. 10, máx. 300; 1.º aos 5 s; ≤10 s enquanto confirma uma release). Online no PK = último contacto há < 90 s. Sem resposta: tenta de novo com espera crescente até 120 s.

### 4.3 Ciclo de vida de uma release
```
release_create ──▶ draft ──release_test(servidor)──▶ testing ──release_approve──▶ approved ──release_retire──▶ retired
                    (só o canário a recebe; eventos do canário → test_ok/test_result)   (todos os não suspensos)   (voltam à aprovada anterior)
```
retired ──release_reactivate──▶ draft   (mesmo conteúdo assinado, revalidado; teste e aprovação limpos — testar/aprovar de novo)
```
`release_create` exige `VERSION` do ficheiro maior que todas as existentes **e que passem as verificações obrigatórias** (`ai_release_checks`, guardadas em `checks_json` e mostradas em Agent Updates); se alguma falhar responde `422 {error, checks}` e não cria nada:

| Verificação | Recusa |
|---|---|
| `files` | falta o bootstrap, o worker ou um módulo base (`AI_REQUIRED`) |
| `names` | nomes com `/` ou caracteres fora de `[A-Za-z0-9_.-]` (a 2.0 recusa-os) |
| `text` | ficheiro vazio, binário/não UTF-8, com marcas de conflito de merge, ou sem `\n` no fim (gravação a meio) |
| `stable` | algum ficheiro alterado há menos de `AI_STABLE_SECS` = 10 s (edição em curso); depois das verificações os ficheiros são relidos e têm de ser iguais |
| `version` | `VERSION`/`REQUIRES_PYTHON` inválidos |
| `placeholders` | instalador sem `__PK_API_URL__`… ou sem a linha `BUNDLE = "__PK_BUNDLE__"` (uma só vez) |
| `selftest` | `python3 -I -B pk_aiimage_agent.py --selftest` (importa e verifica todos os módulos) numa pasta temporária com `HOME`/config isolados, 30 s. Sem `python3`/`proc_open` no PK (ex.: Windows) fica "não executado" e só o agente o faz antes de instalar |

Os pacotes passam por `ai_package_checks` (`text`, `stable`, `plugins` = cada plugin aponta para um módulo e uma `def` que existem, `compile` de todos os `.py`).

`release_test` e `release_approve` (e `package_approve`) verificam de novo a integridade do que está na BD (`ai_stored_problem`: assinatura com a chave actual, sha256 e tamanho de cada ficheiro, sem ficheiros a mais). `release_approve` exige `test_ok = 1` ou `force` (aprovar sem teste — decisão explícita de um admin, nunca automática); `urgent` faz instalar mesmo com trabalhos em curso.

**Nada sai do disco sem verificação**: o instalador usa a última release aprovada; só quando ainda não há nenhuma usa os ficheiros do disco, e apenas se passarem nas mesmas verificações (senão `503`). As releases e os pacotes oferecidos aos agentes são sempre o conteúdo imutável e assinado da BD, nunca os ficheiros de `assets/`.

**Compatibilidade no PK** (`ai_compat_problem`, o agente volta a verificar tudo): uma release cujo `requires.python` é maior que o Python reportado pelo servidor não é oferecida (`target_why` = "vX incompatível: Python 3.5 < 3.6"), e não pode ser posta em teste nesse servidor; um pacote não é oferecido a agentes com versão menor que `requires.agent` nem com Python insuficiente.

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
O 1.0 não envia `proto`. O PK responde com `update {version, sha256}` (sha256 do script gerado, com os módulos embebidos); o 1.0 descarrega `agent_update`, confere sha256 + `compile()`, substitui-se e faz `execv … --run`. A 2.x arranca como supervisor, regista-se (`adopted`) com o mesmo `agent.json` (token mantido), fixa a chave pública embebida no script e o PK reenvia-lhe a release assinada. Se o 1.0 reportar `update_error`, essa versão fica `failed_version`.

### 4.6 Pacotes e plugins (agente 2.1+)
```
assets/aiimage/packages/<nome>/package.json + ficheiros ──package_create──▶ draft ──package_approve──▶ approved ──package_retire──▶ retired
retired ──package_reactivate──▶ draft   (aprovar de novo para voltar a ser oferecido)
```
- `package.json`: `{"name", "version", "description", "requires": {"python", "agent", "platform", "min_free_mb", "commands"}, "plugins": {"<id>": {"module", "function", "kind": "train|infer", "description"}}}`. Ficheiros: tudo na pasta excepto `package.json`, `__pycache__/`, `*.pyc` e ocultos; até 5 níveis de subpastas.
- `package_create` (admin) exige versão maior que as existentes desse nome; o manifesto é assinado com a mesma chave das releases.
- A cada heartbeat de um agente com a feature `packages` (e sem pausa global/do servidor), o PK envia `packages_wanted` (nomes com versão aprovada) e as ofertas da **última versão aprovada** de cada nome que o agente não tem activa com o mesmo `manifest_sha` e que não falhou lá.
- O agente valida (assinatura, `product: pk-aiimage-package`, nome/versão, requisitos, sha256/tamanho/sintaxe), instala em `packages/<nome>/<versão>/` (atómico), muda o symlink `current` **sem reiniciar** e guarda a versão anterior (e qualquer versão usada por um trabalho em curso). Nome fora de `packages_wanted` → desactivado (`current` removido).
- Eventos: `pkginstalled`, `pkgfailed`, `pkgremoved` (`version` = versão do pacote, `detail` começa por `<nome>:`). "Repetir pacotes" (`retry_update {packages: true}`) → `clear_pkg_failed`.

**Plugins.** `fn(params: dict, ctx) -> dict`, sempre num trabalho próprio: `pk_aiimage_worker.py plugin <pacote>.<id> --params JSON` → `pkagent_executor.submit` → `pkagent_tasks.launch([<python>, -I, pkagent_runner.py, jobs/<job>.spec.json])` (ver §4.11). O runner acrescenta a pasta do pacote ao `sys.path` e chama a função; `ctx` = `job_id`, `workdir` (`data/results/<job>/`), `data_dir`, `params`, `log(msg)` (stdout → `jobs/<job>.log`), `progress(pct, msg, step=, total=, eta=, metrics=)` (linha `##pk-progress` no stdout, no máx. 1/s), `save_state()` / `load_state()` (checkpoint), `model_path(nome, versão)`, `stopping`. Resultado em `jobs/<job>.result.json`. O trabalho guarda `package_dir`, por isso continua a funcionar se o pacote for actualizado ou desactivado entretanto. Plugins sem `params` no manifesto (pacotes anteriores à 2.5) continuam a receber o objecto tal como vem.

### 4.8 Inventário, recursos e heartbeat pequeno (agente 2.2+)
- **Inventário** (`pkagent_inventory.collect`): recolhido no arranque do agente, de hora a hora e quando o PK pede (`inventory_refresh`, botão "Recolher de novo"). Comandos externos (`docker info`, `nvcc`, `ldconfig -p`, `nvidia-ctk`…) só correm aí, com tempo limite de 5–8 s, nunca no heartbeat. Frameworks (torch, tensorflow, onnxruntime, …) são detectadas com `importlib.util.find_spec`, sem as importar.
- **GPUs**: `pkagent_gpu.Gpu` usa a NVML (`libnvidia-ml.so.1` por `ctypes`, também a do WSL) — nome, UUID, VRAM, capacidade de computação, limite de potência, driver, versão CUDA máxima do driver, utilização, temperatura, potência, processos (`…GetComputeRunningProcesses_v2`, ou v1). Sem NVML usa `nvidia-smi` (um processo por chamada). Compatibilidade CUDA: versão máxima do driver vs toolkit (`nvcc`), `libcudart`/`libcudnn` (`ldconfig`), avisos quando o toolkit é mais recente que o driver.
- **Recursos** — três níveis: *físicos* (inventário: núcleos, RAM, VRAM por GPU, discos); *disponíveis* (métricas a cada heartbeat: CPU %, RAM disponível, VRAM livre e utilização por GPU, disco livre, processos por GPU em `busy.per_gpu`); *reservados por tarefas* (`busy.reserved` = soma das reservas declaradas pelos trabalhos em curso: `pk_aiimage_worker.py run|plugin --gpus 0,1 --cpus 8 --mem 32G --vram 20G`). As reservas são contabilidade (não são limites do kernel); `--gpus` define `CUDA_VISIBLE_DEVICES`; o worker avisa se a GPU já está reservada por outro trabalho.
- **Heartbeat delta**: as partes que mudam pouco (`packages`, `plugins`, `storage`, `models`, `install`, `inventory`) vão como `digests: {parte: sha256}` e completas só quando o digest muda. O PK guarda os digests (`digests_json`, `inventory_sha`) e responde `delta: true`; se não tiver o digest anunciado (BD restaurada, gravação falhada) responde `resend: [partes]`. Um PK antigo (sem `delta`) recebe tudo, como na 2.1; um agente 2.1 (sem a feature) continua a funcionar como antes. No teste: heartbeat ≈ 1,5 KB contra ≈ 3,7 KB com as partes lentas e o inventário (mais em servidores com muitas GPUs, discos e ambientes); essas partes só vão quando mudam.
- **Manutenção** (`server_maintenance`): `maintenance: {on, note}` em cada resposta a agentes com a feature; o agente guarda-o no `state.json`; o worker recusa trabalhos novos (excepto `--force`, que fica registado no trabalho como `forced`); o PK não oferece releases nem pacotes; os trabalhos em curso continuam. Eventos do PK `maintenance` / `maint_off`.

### 4.9 Installation Manager (agente 2.3+, feature `recipes`)
**Receitas** (`assets/aiimage/recipes/<id>.json`): declarativas e versionadas. Cada uma declara `requires` (distro, python, agent, gpu, min_free_mb, commands, python_modules, conflicts_dpkg), `params` (tipos `name`, `choice`, `bool`, `python`, `cuda`), `depends` (outras receitas e parâmetros), `privileged`, `operations` (as únicas operações que pode usar), `steps`, `verify` (verificação após instalação) e `recover` (`undo`: operações a desfazer, `auto`: desfazer sozinho se falhar, `notes`). Incluídas: Docker Engine, NVIDIA Container Toolkit, ambiente virtual Python, PyTorch com CUDA, OpenCV, Hugging Face Transformers, MinIO SDK.

**Sem execução arbitrária.** Não há operação "shell": cada passo é uma operação implementada em `pkagent_recipes.py` e cada verificação um teste de lá. Os argumentos são validados por expressões regulares e listas fechadas (repositórios apt `docker`/`nvidia-container-toolkit` com URL e chave fixas no código, índices pip `download.pytorch.org/whl/<variante>`, serviços `docker`/`containerd`, grupos `docker`/`video`/`render`, ferramentas e probes Python fixos). Os comandos são listas argv (`subprocess` sem shell), com ambiente mínimo. O PK valida a estrutura ao publicar (`ai_recipe_problems` + `pkagent_recipes.py validate`, se houver python3) e o agente valida de novo, depois de verificar a assinatura, antes de executar.

| Operação | Root | Idempotência (o que verifica antes) | Recuperação |
|---|---|---|---|
| `apt_repo` | sim | ficheiro `.list` igual e chave presente, **ou** o mesmo repositório (URI + codename) já activo noutra fonte apt (`sources.list`, `*.list`, `*.sources` deb822 — ex.: Docker instalado pelas instruções oficiais); nesse caso não cria outro ficheiro | apaga a chave e o `.list` criados |
| `apt_install` | sim | `dpkg-query` de cada pacote; antes de instalar simula (`apt-get -s`) e **recusa** se a transacção tocar em drivers NVIDIA/kernel | `apt-get remove` só dos pacotes que esta instalação adicionou |
| `systemd_enable` | sim | `is-enabled` + `is-active` | — |
| `service_restart` | sim | só corre se um passo anterior mudou algo (`only_if_changed`); recusa com contentores Docker a correr, excepto com o parâmetro `allow_restart` | — |
| `group_add` | sim | `id -nG` | `gpasswd -d` |
| `nvidia_ctk_runtime` | sim | runtime `nvidia` em `/etc/docker/daemon.json` | repõe o `daemon.json` anterior (guardado no diário) |
| `venv_create` | não | marcador `.pk-venv` + `import pip`; uma pasta que não foi criada pelo PK nunca é tocada | apaga o ambiente só se foi criado por esta instalação |
| `pip_install` | não | versão instalada cumpre a especificação | `pip uninstall` só dos pacotes que esta instalação adicionou |

**Drivers NVIDIA e kernel nunca são instalados nem actualizados**: os nomes `linux-image|headers|modules…`, `nvidia-driver|dkms|kernel|utils…`, `libnvidia-gl|compute…`, `cuda-drivers`, `dkms` são recusados no PK, na validação do agente e na simulação apt (dependências incluídas). As receitas que precisam de GPU (`requires.gpu`) falham no requisito se não houver driver; a variante do PyTorch é escolhida pela versão CUDA máxima do driver instalado (`cuda: auto` → cu128…cu118, sem GPU → cpu).

**Modos**: `dry_run` (requisitos, dependências, o que cada passo faria — com a simulação apt — e o estado actual das verificações; não altera nada), `apply` (salta o que já está feito, aplica, volta a verificar cada passo e corre a verificação final; falha se não passar), `verify` (só as verificações), `recover` (desfaz pela ordem inversa o que o diário de uma instalação registou, limitado a `recover.undo`).

**Fluxo e confirmação administrativa**: um admin publica a receita do disco (`recipe_publish`: versão nova obrigatória, verificações, assinatura Ed25519, imutável). O dono do servidor ou um admin pede um dry-run ou uma verificação (em fila logo). Pedir a instalação exige um dry-run bem sucedido da mesma versão e parâmetros nas últimas 24 h e fica `awaiting`; só um admin a aprova (`install_approve` com `confirm`, depois de ver o plano do dry-run) ou rejeita. A recuperação também precisa de aprovação. Cancelar só antes de o agente a receber.

**Execução no agente**: o PK envia no heartbeat um pedido de cada vez por servidor (`installs`, com as receitas das dependências); o agente verifica a assinatura, valida, regista em `installs/<id>.json` e lança `pkagent_recipes.py exec <id>` como trabalho `install` (processo próprio, independente do agente; corre também em manutenção). Progresso (`[ 47%] passo`), comandos e a sua saída vão para o log do trabalho; o diário (`installs/<id>.journal.json`) é gravado antes e depois de cada passo. O agente reporta (`installs`: estado, progresso, fim do log; no fim o resultado completo) a cada 5 s até o PK confirmar (`install_ack`). Histórico: `instreq`, `instok` (PK), `install`, `installfail`.

**Root**: as operações privilegiadas correm com `sudo -n` (nunca pede password) ou directamente se o agente correr como root. Sem isso o requisito `sudo` falha no dry-run e nada é alterado — mas só se algum passo privilegiado tiver de mudar alguma coisa (o detalhe diz quais); se já estiver tudo feito (ex.: Docker instalado à mão) o requisito passa e a receita fica verificada sem root. Exemplo de `/etc/sudoers.d/pk-aiimage` (utilizador `ai`; atenção: estes comandos como root equivalem a dar root ao utilizador do agente — usa só em servidores onde isso é aceitável, ou instala estas receitas à mão):
```
ai ALL=(root) NOPASSWD: /usr/bin/apt-get, /usr/bin/install, /usr/bin/rm, /usr/bin/systemctl, /usr/sbin/usermod, /usr/bin/gpasswd, /usr/bin/nvidia-ctk, /usr/bin/docker
```

### 4.10 Job Manager distribuído (agente 2.4+, feature `jobs`)

**Modelo.** Uma tarefa (`aiimg_jobs`, UUID) tem tipo, parâmetros, prioridade (0–9), requisitos de hardware (GPUs, VRAM por GPU, RAM, CPUs, etiquetas do servidor), servidor fixado ou não, timeout, referências de entradas e de resultados (`s3:`, `path:`, `model:`, `dataset:`, `job:<UUID>`, `url:`; o PK não copia ficheiros, passa-as ao plugin) e tentativas. Cada atribuição a um servidor é uma **execução** (`aiimg_job_runs`, `run_id` de 32 hex). O tipo é **sempre um plugin de um pacote aprovado e assinado** (`pacote.plugin`, `fn(params, ctx)`): o Job Manager não aceita comandos.

**Estados.** `queued` → `assigned` (o PK escolheu o servidor; lease de 120 s para o agente confirmar) → `running` (lease de 300 s, renovado por cada relatório) → `completed` / `failed` / `cancelled`. `interrupted` = o PK deixou de ter notícias (lease expirado) ou o agente perdeu o processo (reinício do servidor).

**Ligação iniciada pelo agente.** Tudo vai no heartbeat (`agent_poll`): o agente envia `djobs` (estado de cada execução que conhece e ainda não foi confirmada — as activas sempre) e `djobs_cap` (`max`, `running`, `free_gpus`, `accepting`; 2.5+: `cpus_total`, `cpus_free`, `mem_free_mb`, `docker`); o PK responde `job_offers`, `job_cancel`, `job_abort` e `job_ack`. Com tarefas activas o heartbeat passa a 10 s.

**Atribuição** (`ai_jobs_poll` → `ai_job_match`): por prioridade e antiguidade, só tarefas que o servidor pode receber (tipo instalado e disponível — ex.: um plugin Docker num servidor sem Docker não conta —, requisitos = máximo entre os pedidos e a reserva mínima do plugin, CPUs e memória livres reportadas pelo agente 2.5+, capacidade, GPUs livres com a VRAM pedida, RAM, CPUs, etiquetas, fixação, manutenção, permissão — quem não é admin só corre tarefas nos servidores de que é dono); uma tarefa que não cabe não bloqueia as seguintes; no máx. 5 por heartbeat; `UPDATE … WHERE status='queued' AND run_id IS NULL` garante que só um servidor fica com cada tarefa; não repete um servidor que a recusou há < 2 min.

**Duplicados e idempotência.**
- O PK só aceita relatórios da execução actual (`ai_job_decide`): uma execução antiga que reapareça (depois de um retry ou de uma reatribuição) recebe `job_abort` e o resultado dela não substitui o da actual.
- Ofertas repetidas (resposta perdida → o PK reenvia enquanto o agente não a reportar) têm o mesmo `run_id`: o agente grava `djobs/<run_id>.json` **antes** de arrancar e ignora run_ids que já conhece.
- Relatórios finais são reenviados até `job_ack`; repetidos só recebem `ack`.
- `job_create` aceita o UUID do cliente (a UI gera um por formulário): repetir o pedido devolve a mesma tarefa.
- As transições na BD são condicionais (`WHERE id=? AND status=? AND run_id <=> ?`).

**Perda de comunicação e reconciliação.** O agente nunca pára uma tarefa por falta de PK: a execução é um trabalho do `pkagent_tasks` (processo próprio, sobrevive a reinícios do agente). No PK, passado o lease sem relatórios, a tarefa fica `interrupted` (histórico `jobinterrupt`) mas mantém o `run_id`. Ao voltar, o agente envia `djobs_reconnect: {offline_secs}` enquanto não tiver um heartbeat bem sucedido, e o mesmo heartbeat traz o estado de todas as execuções; o PK reconcilia:
- execução actual a correr → `running` (`jobreconcile`); já terminada → estado final com o resultado;
- tarefa que voltou à fila e ainda não foi reatribuída (`last_run` = esta execução) → **retomada** em vez de se arrancar outra (`jobreadopt`);
- tarefa cancelada, repetida ou reatribuída entretanto → `job_abort`;
- execução `running` no PK que o agente não reporta → o agente perdeu-a → `interrupted`.

Resumo no histórico do servidor (`jobreconcile`: reportadas, reencontradas, retomadas, paradas, perdidas).

**Lançar, cancelar, retry, recuperação.** `job_create` (em fila), `job_cancel` (em fila/interrompida: já; atribuída/a correr: `job_cancel` ao agente, que envia SIGTERM e SIGKILL 60 s depois → `cancelled`), `job_retry` (falhada/cancelada/interrompida → nova execução do zero, qualquer servidor ou o indicado; a antiga é parada se reaparecer), `job_recover` (interrompida/falhada → fila fixada no mesmo servidor com `recover_of`; se a execução antiga ainda estiver viva é retomada, senão a nova recebe `ctx.resume = {run_id, workdir}` com a pasta — e os checkpoints — da anterior), `job_priority` (em fila). Retry automático: `max_attempts` (falhas). Recuperação automática (`auto_recover`): processo perdido, ou sem notícias há mais de 2 leases → volta à fila com `recover_of` (pode correr noutro servidor). Timeout imposto pelo agente (SIGTERM, SIGKILL 30 s depois → `failed`).

**Agente.** `receive` recusa (`rejected`, o PK volta a pôr em fila) em manutenção, sem capacidade (`djobs_max` em `agent.json`, `PK_AIIMAGE_DJOBS_MAX`; por omissão o maior entre o nº de GPUs e min(8, CPUs) — cada tarefa só arranca se a reserva couber nos recursos livres), tipo não instalado, sem GPUs livres com a VRAM pedida, recursos livres insuficientes ou ambiente indisponível (2.5+); parâmetros inválidos → `failed` com `no_retry` (o PK não repete); reserva as GPUs escolhidas (`CUDA_VISIBLE_DEVICES`) e passa ao plugin `ctx.uuid`, `ctx.run_id`, `ctx.inputs`, `ctx.outputs`, `ctx.resume`. Relatórios: estado, progresso, `exit_code`, erro, fim do log (3 000 caracteres a correr, 60 000 no fim) e `result.json` (≤ 200 KB) no fim.

### 4.11 Executor genérico de tarefas (agente 2.5+, feature `executor`)

**Registo dos tipos.** Cada tipo de tarefa é um plugin de um pacote aprovado e assinado; o `package.json` declara, além de `module`/`function`/`kind`/`description`:
```json
"cpu_burn": {"runtime": "python | venv | docker",
             "venv": {"name": "pkdemo", "create": true, "system_site": false},
             "docker": {"image": "python:3.12-slim", "python": "python3", "network": false, "gpu": false, "pull": "missing|never"},
             "params": {"seconds": {"type": "int", "min": 1, "max": 86400, "default": 20, "description": "…"}},
             "additional_params": false, "resources": {"cpus": 1, "mem_mb": 128, "gpus": 0, "vram_mb": 0}, "timeout": 90000}
```
Tipos de parâmetro: `str` (`max_len`, `pattern`), `int` / `float` (`min`, `max`), `bool`, `enum` (`values`), `list` (`items`, `max_items`), `path` (`area`: datasets/results/models/cache, `must`: file/dir/any — relativo à área, nunca sai dela); todos com `required`, `default`, `description`. O manifesto é validado na verificação obrigatória do pacote (`ai_plugin_spec`, recusa runtime desconhecido, imagem ou interpretador com metacaracteres, esquema inválido) e vai **assinado**; o agente valida-o de novo (`pkagent_executor.norm_plugin`, mesmas regras) e põe de parte os inválidos.

**Parâmetros validados** três vezes: na UI (formulário gerado do esquema), no `job_create` (`ai_param_check` contra o esquema que os agentes reportam; 422 com o motivo) e no agente antes de executar (`validate`: tipos, limites, padrões, desconhecidos recusados, caminhos resolvidos dentro da área e com existência verificada).

**Ambientes.** O comando é sempre `<python> -I pkagent_runner.py jobs/<id>.spec.json` (o spec tem módulo/função/pacote/parâmetros validados/pastas); nunca há comandos livres.
- `python`: o interpretador do agente, `-I`, ambiente limpo (`PATH`, `HOME`=`TMPDIR`=pasta de trabalho, `LANG`, `PK_AIIMAGE_*`, `CUDA_VISIBLE_DEVICES`).
- `venv`: `data/envs/<nome>/bin/python -I` — criado pelo Installation Manager (receita python-venv, com dependências) ou pelo executor sem rede (`create: true`, `python3 -m venv --without-pip`).
- `docker`: `docker run -d --name pk-job-<id> --init --pids-limit 4096 --security-opt no-new-privileges --cap-drop ALL --user <uid>:<gid> --network none` (salvo `network: true`) `--cpus/--cpuset-cpus/--memory/--memory-swap` da reserva, `--gpus device=…` se houver GPUs reservadas (precisa do runtime NVIDIA); monta só a pasta de trabalho (rw), o pacote, o runner, o spec e os parâmetros `path` (ro). O monitor segue `docker logs -f`/`docker wait`, pára com `docker stop -t <graça>` e remove o contentor no fim.

**Recursos e simultaneidade.** Reserva = máximo entre a do plugin e a pedida; GPUs → `CUDA_VISIBLE_DEVICES`, CPUs → afinidade (`sched_setaffinity`, as menos usadas pelos outros trabalhos), memória → limite. `launch(admit_check=True)` recusa (`Refused`) se a reserva não couber nos livres (CPUs, 90 % da RAM menos as reservas e ≤ `MemAvailable`, GPUs não reservadas): várias tarefas correm em simultâneo enquanto houver recursos.

**Monitor de cada trabalho** (processo próprio, duplo fork): lança o shim (`pkagent_tasks.py shim`, numa sessão nova, que corre o comando, grava `jobs/<id>.exit` e mata o comando se morrer — `PR_SET_PDEATHSIG`); stdout → `.log`, stderr → `.err`; lê as linhas `##pk-progress {json}` (`pct`, `msg`, `step`, `total`, `eta`, `metrics`) → `progress`; impõe timeout, cancelamento (`stop()` → `cancel_requested` + SIGTERM ao monitor → SIGTERM ao grupo; SIGKILL ao fim de 30 s), memória (RSS da sessão a cada 2 s acima do limite), saída (> 512 MB). `stop_reason`: `timeout` / `cancelled` / `memory` / `output`. Processo morto por um sinal de fora (OOM killer, kill) → `lost` (o Job Manager reporta `interrupted`).

**Identificação persistente e recuperação.** O registo guarda `{pid, start (ticks de /proc/<pid>/stat), boot (boot_id)}` do monitor e do processo: um PID reutilizado (outro início ou outro arranque do servidor) não é confundido com o trabalho. `recover()` corre ao arrancar o agente e a cada minuto (também sem PK; `pk_aiimage_worker.py recover`): monitor morto + processo/contentor vivo → **novo monitor** que o adopta (`adopted`); terminou entretanto → fecha com o código do `.exit`; sem rasto → `lost`. Um SIGTERM ao monitor sem pedido de cancelamento (paragem do serviço) faz o monitor sair **sem** parar o trabalho, que é retomado depois.

**Demonstração** (`assets/aiimage/packages/pkdemo`, sem modelos de IA): `cpu_burn` (CPU em W processos, ops/s), `cpu_burn_docker` (o mesmo num contentor), `gpu_check` (GPUs atribuídas por `nvidia-smi`; carga de multiplicação de matrizes se houver CuPy/PyTorch), `file_process` (venv; hash/tamanho/linhas de uma pasta de datasets com checkpoint e retoma), `long_run` (passos com checkpoint; `fail_at` e `mem_mb` para testar falhas e o limite de memória).

### 4.12 Escalonador leve (PK, schema 8)

Sem Kubernetes nem Ray: o escalonador vive no `api/aiimage.php` (funções puras `ai_sched_*`) e corre dentro do heartbeat de cada agente.

- **Visão global**: em cada heartbeat o PK guarda a visão desse servidor (`aiimg_servers.sched_json`: capacidade do agente, GPUs livres com memória total/usada/utilização, CPUs e RAM livres, disco livre, modelos instalados, dados em cache) e planeia **todas** as tarefas em fila contra as visões de **todos** os servidores com heartbeat recente (`ai_sched_plan`). Cada tarefa fica reservada para o melhor servidor (`planned_server_id`, `planned_gpus`, `sched_note` com o porquê); a reserva desconta CPUs, RAM, disco e **GPUs concretas** da visão desse servidor antes de planear a seguinte, por isso duas tarefas nunca contam com o mesmo recurso. Um servidor só recebe no seu heartbeat as tarefas planeadas para ele; a oferta leva as GPUs escolhidas (o agente usa-as se ainda estiverem livres e reporta as que usou).
- **Elegibilidade** (obrigatória): permissões, manutenção, plugin instalado/disponível, capacidade do agente, **VRAM por GPU de um único servidor** (total ≥ pedida e livre real = total − usada por outros processos ≥ pedida; nunca se soma memória de GPUs diferentes nem de servidores diferentes — um modelo que não cabe numa GPU espera), RAM e CPUs livres, disco livre (`disk_mb`), modelos (`models: ["nome", "nome:versão"]`), etiquetas, servidor que recusou a tarefa há < 2 min.
- **Pontuação**: afinidade com dados em cache (+30 por entrada: `dataset:<nome>`, `model:<nome>`, prefixos `s3:`/`url:`/`path:` registados com `ctx.mark_cached()`; +60 no servidor com o checkpoint da execução anterior), encaixe da VRAM em lote/treino (menos VRAM desperdiçada → guarda as GPUs grandes), utilização das GPUs e da CPU, tarefas a correr; interactivas preferem o servidor ouvido há menos tempo e mais livre; treinos espalham-se. Uma reserva que o servidor escolhido não recebeu dentro do prazo de entrega (`handoff`) é re-planeada noutro.
- **Selecção**: automática por omissão; manual = `server_id` na criação (`pin_server_id`) — a tarefa espera por esse servidor.
- **Categorias** (`category`): `interactive` (inferência interactiva), `batch` (lote; por omissão), `training` (treino prolongado; por omissão para plugins `kind: train`). Ordem da fila: interactivas primeiro, depois prioridade 0–9 + envelhecimento (+1 por `aging_min` em fila, máx. +3). Limites de concorrência por categoria: no total, por utilizador e por servidor (por omissão: 4 interactivas e 2 treinos por utilizador, 1 treino por servidor); `reserve_gpus` guarda as últimas N GPUs livres de cada servidor para interactivas. Configuração em `aiimg_settings.sched_config` (UI: Jobs → Escalonador, só administradores; `sched_config` GET/POST).
- **Baixa latência sem interromper treinos**: durante 10 min depois de criada uma interactiva (ou enquanto houver interactivas em fila) o heartbeat dos agentes desce para 5 s. Uma interactiva sem lugar há mais de `preempt_after` s pode suspender **um lote marcado como interrompível** (`preemptible`) se isso lhe der lugar: o PK marca `preempt_requested`, o agente pára-o como um cancelamento (SIGTERM → o plugin grava o checkpoint), e o relatório final põe-no de novo em fila com `recover_of` (retoma do checkpoint, preferindo o mesmo servidor); no máximo 3 suspensões por lote. **Treinos e lotes não interrompíveis nunca são parados pelo escalonador.**
- **Limitações**: o plano usa o último heartbeat de cada servidor (até `stale_s` = 120 s de idade); a admissão final é sempre do agente (`Refused` → `rejected` → volta à fila e evita esse servidor 2 min). A retoma de um lote suspenso só encontra o checkpoint se voltar ao mesmo servidor (os resultados locais não são copiados).

### 4.13 Supervisão: métricas, alertas, registos incrementais e serviços (PK schema 9, agente 2.6)
- **Métricas** (`aiimg_metrics`, PK `(server_id, res, bucket, gpu)`; `gpu` = −1 é o servidor, 0… cada GPU): em cada heartbeat **um único** `INSERT … ON DUPLICATE KEY UPDATE` de várias linhas acumula no balde de 5 min (`res` 0) e no de 1 h (`res` 1): amostras, soma e máximo do uso (CPU ou GPU), máximo da RAM/VRAM usada, máxima temperatura, mínimo do disco livre, máximo de trabalhos/processos. Sem amostras por heartbeat; o tamanho fica limitado por servidor × GPUs × baldes.
- **Retenção** (`monitor_config`, admin): baldes de 5 min `m5_days` (2), horários `h1_days` (90), alertas resolvidos e acções de serviço `alerts_days` (30). A limpeza corre no máximo de 10 em 10 min e o varrimento de alertas de 60 em 60 s, em qualquer pedido `agent_poll`/`list`, com um compare-and-set em `aiimg_settings` (`ai_mon_turn`) para não correr em paralelo — não há cron nem processo de fundo.
- **Gráficos** (`metrics&server_id&range=6h|24h|7d|30d|90d`): 6 h/24 h lêem os baldes de 5 min, 7 d+ os horários; o browser desenha SVG simples (média do uso, máximos de memória/temperatura, mínimo do disco, linha do limite de alerta).
- **Alertas** (`aiimg_alerts`): servidor offline (sem heartbeat há `offline_min`, fora de manutenção), pouco disco (`disk_pct` % e/ou `disk_gb`), temperatura de GPU/CPU (`gpu_temp_c` / `cpu_temp_c`; crítico a +10 °C), instalação falhada (até ser repetida com sucesso, ≤ 7 dias) e tarefa interrompida. Cada condição tem uma chave (`srv:<id>:disk`, `srv:<id>:gpu<i>`, `off:<id>`, `job:<uuid>`, `inst:<id>`) única enquanto aberta (`open_key`); fecham sozinhos quando a condição passa, com histerese (temperatura −5 °C, disco +2 pontos). "Visto" (`alert_ack`) só os tira da contagem de novos. Cada tipo liga-se/desliga-se na configuração.
- **Registos incrementais** (feature `log_inc`): o agente envia só pedaços novos `{"off", "len", "text"}` por fluxo (stdout `out`, stderr `err`, instalação `out`) com offsets em bytes do ficheiro local; o PK junta por offset (ignora repetidos, corta sobreposições, marca lacunas), tira do stdout as linhas `##pk-progress`, guarda o fim (256 KB por fluxo) e confirma em `log_ack` até onde tem. Sem confirmação o agente reenvia do último ack (resposta perdida não duplica nem perde). Enquanto corre só envia linhas completas (≤ 32 KB por pedaço; se ficar > 1 MB para trás salta para o fim, com marca de lacuna). O browser pede `job_log&uuid&stream&from=<bytes>` / `install_log&id&from` e só recebe o que mudou desde `from` (a cada 3 s enquanto corre, 15 s com a página escondida). Agentes antigos: continua o fim completo em `log` (substituído em cada relatório).
- **Serviços** (feature `services`): lista fixa no agente — `agent` (sempre; o agente sai com o código 75 e o supervisor arranca-o de novo; os trabalhos continuam), `docker`, `containerd`, `nvidia-persistenced` (só se autorizados **no próprio servidor**: `agent.json → "allow_services"`, ou `pk_aiimage_worker.py services --allow docker`; `sudo -n systemctl restart`). O PK (`service_request`) aceita só serviços que o agente reporta como autorizados; serviços do sistema só para administradores; o agente recusa docker/containerd com trabalhos do agente em contentor e, sem `force`, docker com outros contentores a correr. Nunca há comandos livres.
- **Custo no PK**: um upsert de métricas + no máximo uma leitura de alertas abertos do servidor por heartbeat; o varrimento global é limitado no tempo; a interface continua a ler o `list` de 20 s em 20 s e só os registos abertos fazem polling próprio (texto novo apenas).

### 4.14 Armazenamento MinIO partilhado (PK schema 10, agente 2.7, feature `objstore`)
Uma única instância MinIO (S3) para todos os servidores emparelhados, configurada em **Storage** (`api/aiimage_store.php`, puro; acções `store_*` em `api/aiimage.php`).
- **Buckets** (criados por "Criar buckets em falta", nunca apagados nem esvaziados): `ai-raw` (dados originais), `ai-datasets` (manifestos e anotações), `ai-derived` (thumbnails, embeddings, derivados), `ai-models` (pesos), `ai-experiments` (experiências e treino). Versões activas no `ai-raw`; em todos, uma regra de ciclo de vida só aborta envios multipart incompletos ao fim de 7 dias (não apaga objectos). O prefixo `_pk/` é reservado (sonda do teste em `ai-experiments/_pk/probe`).
- **Disposição: 5 buckets ou um bucket com pastas.** Com **Bucket único** (`bucket`, e opcional `prefix`) na configuração, os 5 nomes passam a pastas dentro de um bucket já existente: `<bucket>/[<prefix>/]ai-raw/…`, `…/ai-datasets/…`, etc. — para access keys que só podem usar um bucket (sem `CreateBucket`, `ListBuckets` nem `HEAD` dos outros, que dão 403). Todo o resto (índice `aiimg_store_objects`, permissões, refs `ai-raw/…`/`s3:ai-datasets/…`, manifestos, agentes) continua com os nomes lógicos; a tradução para o bucket/chave físicos é só em `aiimage_store.php` (`ai_st_phys`, usado por `ai_st_s3`, `ai_st_presign(_h)`, `ai_st_list` — que devolve chaves sem a pasta base — e pela origem do `CopyObject`). Nesse modo o **Testar** valida com uma listagem da pasta base e a sonda de escrita; **Preparar bucket** não cria buckets (só o próprio, se não existir), tenta activar versões no bucket (valem para o bucket inteiro; não apagam nada) e só põe a regra de ciclo de vida, filtrada pela pasta base, se o bucket ainda não tiver regras (nunca as substitui). O uso por bucket lógico calcula-se pela listagem de cada pasta. Mudar o bucket/pasta com objectos já indexados pede confirmação (o PK passa a procurá-los no sítio novo; não move nada).
- **Credenciais**: endpoint, região, access key e opções em `aiimg_settings.store_config`; a secret cifrada (`bk_encrypt`) em `store_secret`. Só o PK as usa: o browser recebe `has_secret` e os agentes só URLs pré-assinados de curta duração (`url_ttl`, 300–43 200 s) para um objecto/parte concretos. `agent_endpoint` (opcional) é o endereço com que os agentes chegam ao MinIO — o URL assinado inclui o host, por isso é assinado com esse endereço.
- **Imutabilidade**: o PK nunca envia DELETE. Em `ai-raw` a chave é o conteúdo: `sha256/<aa>/<bb>/<sha256>` (`ai_st_key_problem` recusa outra). Em todos os buckets uma chave existente só é aceite com o mesmo SHA-256 (`exists`); outro conteúdo → 409. O PUT assinado leva `x-amz-checksum-sha256` (o MinIO recusa outro conteúdo) e, quando o teste confirma que o MinIO respeita (`cond_put`), `If-None-Match: *` (nunca substitui, mesmo em corrida). Os resultados das tarefas nunca vão para `ai-raw`.
- **Duplicados**: índice `aiimg_store_objects` (bucket, chave, SHA-256, tamanho, nome original, quem/servidor/execução). Mesmo SHA-256 noutro sítio (≤ 5 GiB) → `CopyObject` no MinIO (`copied`, nada é transferido). O agente calcula o SHA-256 antes de pedir.
- **Multipart** (acima de `part_mb`, 8–512 MB; a parte sobe para caber em 10 000 partes): o agente envia o SHA-256 de cada parte; o PK faz o `CreateMultipartUpload` (`x-amz-checksum-algorithm: SHA256`) e devolve um *ticket* sem estado (HMAC com uma chave derivada da secret; 1 dia simples, 7 dias multipart) + URLs de até 200 partes (`parts` pede mais / renova). `done` conclui com o checksum de cada parte, faz HEAD (tamanho e `x-amz-meta-sha256`) e só então indexa. O agente usa 4 threads, guarda o estado em `cache/uploads/<hash>.json` (retoma só as partes que faltam) e repete partes com erro.
- **Transferências directas**: os dados vão do agente para o MinIO e do MinIO para o agente; o PK só assina e verifica. O explorador da página Storage descarrega pelo PK até 256 MB (`store_download`); acima disso mostra o comando do worker.
- **Cache local** em cada servidor (`data/cache/objects/<aa>/<sha256>`, só leitura, `.meta` com tamanho/mtime; LRU até `cache_gb`): ligações físicas para o destino; uma entrada com tamanho/mtime alterado é descartada. Downloads retomam com `Range` e verificam o SHA-256 (ficheiro temporário; só é movido para o destino se bater certo). Os objectos lidos ficam em `cache/index.json` (`s3:<bucket>/<chave>`) para a afinidade do escalonador.
- **Permissões** (`aiimg_store_perms`: utilizador ou 0 = todos × bucket ou `*` → none/read/write): utilizador + bucket › utilizador + `*` › todos + bucket › todos + `*` › omissão (leitura em `ai-raw`/`ai-datasets`/`ai-models`, escrita em `ai-derived`/`ai-experiments`). Administradores têm sempre escrita. Pedidos de um agente usam as permissões de quem criou a tarefa (`run_id` activo nesse servidor) ou, sem tarefa (worker à mão), as do dono do servidor. `job_create` verifica as referências `s3:` (`ai_st_refs_problem`).
- **Tarefas**: entradas `s3:ai-datasets/<ds>/<versão>/manifest.jsonl` (o manifesto e os originais do `ai-raw`, pelo SHA-256, em `files/<caminho>`), `s3:<bucket>/<prefixo>/` ou um objecto; resultados `s3:<bucket>/<prefixo>/` (com `{uuid}` / `{run_id}`). O processo monitor (`pkagent_tasks._stage`) transfere as entradas para `workdir/inputs/<n>` antes de o plugin arrancar (não numa adopção) e envia `workdir/outputs/<n>` depois de terminar bem; o plugin vê os caminhos em `ctx.inputs[i]["path"]` / `ctx.outputs[i]["path"]`. Falha na transferência → `failed` com `stop_reason` "stage". Os resultados (ref, SHA-256, tamanho, estado) ficam em `result.outputs`.
- **Saúde e capacidade**: o agente verifica `GET <endpoint>/minio/health/live` de 5 em 5 min (parte lenta `objstore` do heartbeat: ok, erro, tempo, cache). "Testar" verifica credenciais, buckets, escrita (+ `If-None-Match`), versões e a API de administração; "Capacidade" usa `admin/v3/info` (discos) e `datausageinfo` (por bucket) com recurso à listagem (limitada no tempo, marcada parcial). Cache de 1 h; recalcular só para administradores.

### 4.15 Projects (PK schema 11)
Projectos com proprietário, colaboradores (utilizadores do PK), papéis, permissões por projecto, etiquetas e referências para datasets, modelos, pipelines e experiências (`api/aiimage_projects.php`; SQL portável MySQL/SQLite; acções `projects`, `project_get/save/archive/delete/owner/member/perms/audit`, `asset_save/share/unlink`, `audit`).
- **Criar**: qualquer utilizador do PK; fica proprietário. Nome único (sem distinguir maiúsculas), descrição, até 20 etiquetas.
- **Referências**: cada registo pertence a um projecto de origem e aponta para um objecto ou prefixo no bucket do tipo (dataset → `ai-datasets`, modelo → `ai-models`, pipeline/experiência → `ai-experiments`, opcional); chaves validadas com `ai_st_key_problem`; SHA-256/tamanho copiados do índice do Storage quando a chave é um objecto conhecido.
- **Partilha** (datasets e modelos): precisa de `share` na origem e `edit_refs` no destino; cria só uma linha em `aiimg_project_refs` (o mesmo registo, os mesmos ficheiros). Só se altera na origem (o destino vê a alteração); retira-a quem gere as referências do destino ou quem partilha na origem. Apagar o registo na origem exige retirar antes as partilhas.
- **Arquivar**: só leitura (ver, histórico, reactivar, transferir, apagar). **Apagar**: proprietário/admin, só arquivado, com o nome escrito, sem partilhas para outros projectos; apaga só os registos (membros, referências, registos de origem) — os ficheiros no MinIO ficam; o histórico fica.
- **Transferir**: o novo proprietário deixa de ser membro; o anterior fica gestor. Um gestor não muda o próprio papel.
- **Auditoria** (`aiimg_audit`): project.create/update/archive/unarchive/delete/owner, member.add/role/remove, perms.update (com as alterações), asset.create/update/share/share_in/unshare/delete, store.perms (Storage), denied. Histórico do projecto para quem tem `view_audit` (100 de cada vez); global só para administradores (com IP e filtro de recusas).

### 4.16 Dataset Manager (PK schema 12)
Metadados em MySQL, ficheiros no MinIO (`api/aiimage_datasets.php`, SQL portável MySQL/SQLite; acções `ds_overview`, `collection_get/save/import/items_meta/items_remove`, `dataset_get/save/delete`, `ds_draft_create/discard`, `ds_version_get`, `ds_members_add/remove`, `ds_split_set/auto`, `ds_publish`, `ds_verify`, `ds_manifest`).
- **Colecções vs datasets**: uma colecção regista os originais de uma aquisição tal como estão no `ai-raw` (só referências por SHA-256; o original tem de estar no índice do Storage). Um dataset é uma selecção lógica de itens de uma ou mais colecções (de projectos que o utilizador vê) com ontologia e versões. A mesma imagem pode estar em várias colecções, datasets e versões sem cópia.
- **Importar**: do índice do Storage por prefixo do nome original (o caminho relativo do `store ingest`) ou de linhas JSONL (`sha256` + nome e agrupamento; aceita o `manifest.jsonl` do `store ingest` e o de uma versão publicada). Modelo de caminho `{campaign}/{site}/{date}/{video}/{sequence}/{frame}/{*}` e valores por omissão. Até 20 000 por pedido; repetidos não duplicam.
- **Versões**: cada dataset tem no máximo uma versão de trabalho (acrescentar/retirar por filtro, mudar split, divisão automática). Publicar: sem imagens sem split, sem fugas (ou aceites explicitamente, o que fica no manifesto e na auditoria), gera o manifesto, grava-o em `ai-datasets/datasets/<id>/v<n>/manifest.jsonl` com checksum e `If-None-Match` (se a chave já existir com outro conteúdo — publicação interrompida — usa o número seguinte; nunca substitui), guarda SHA-256/tamanho, actualiza o registo do Projects (`version = v<n>`, `okey` = manifesto) e cria logo a versão de trabalho seguinte com os mesmos membros. Uma versão publicada não aceita alterações (409, também para administradores); os itens que estão numa versão publicada não se retiram da colecção nem mudam o agrupamento.
- **Manifesto** (JSONL, determinístico): 1.ª linha = cabeçalho `{"type": "pk-aiimage-dataset", "schema": 1, dataset (nome, descrição, modalidade, projecto, proprietário, etiquetas, proveniência), version, base_version, notes, ontology, items, splits, group_by, split, leakage_accepted, raw_bucket, raw_key, published_by/at}` (sem `sha256`); depois uma linha por imagem ordenada por SHA-256: `sha256, path = <split>/<sha256>.<ext>, size, split, name, collection, campaign, site, acq_date, video, sequence, frame`. É o formato que o agente já prepara como entrada de uma tarefa (`s3:ai-datasets/datasets/<id>/v<n>/manifest.jsonl` → o manifesto + `files/train|val|test/…` descarregados do `ai-raw` por SHA-256). `ds_verify`/`ds_manifest` regeneram-no da BD e conferem o SHA-256 com o publicado e com o objecto no MinIO (HEAD).
- **Fugas de dados**: a divisão automática (proporções, semente, até 3 campos de agrupamento, opcionalmente só as imagens sem split) põe cada grupo inteiro no mesmo split — grupos grandes primeiro, depois pela ordem determinística da semente, no split mais longe da proporção alvo. Um campo vazio é mais um valor da combinação; uma imagem sem nenhum valor é um grupo próprio; imagens com o mesmo SHA-256 ficam sempre juntas. O relatório mostra, por campo, os grupos em mais de um split, os grupos da combinação usada (bloqueia a publicação) e as imagens iguais em splits diferentes (bloqueia).
- **Auditoria**: collection.create/update/import/meta/remove, dataset.create/update/draft/discard/add/remove/split/autosplit/publish/delete e `denied`.

### 4.7 Execução independente
Os trabalhos (comandos, treino, plugins) nunca são filhos do agente: `launch()` faz duplo fork + `setsid`; um processo monitor pequeno segue o comando (através do shim) e regista o estado final; se o monitor morrer, o agente retoma-o (§4.11). O serviço usa `KillMode=process`: `systemctl restart/stop` só termina o supervisor (que termina o filho do agente); os trabalhos continuam. O filho do agente termina se o supervisor morrer (não fica órfão a duplicar heartbeats). Serviços de utilizador antigos são corrigidos no arranque (`check_unit`); os de sistema aparecem em Installations como "trabalhos param com o serviço" até serem reinstalados.

### 4.17 Anotações (PK schema 13)
Formato interno único `pk-aiimage-annotation` 1.0, especificado em [AIIMAGE_ANNOTATION_FORMAT.md](AIIMAGE_ANNOTATION_FORMAT.md): um documento por imagem original com anotações de 10 tipos (classificação, caixa, caixa orientada, polígonos com buracos, máscara de instância, segmentação semântica, pontos-chave, atributos, relações, contagens), cada uma com id, revisão, imagem, classe da ontologia do dataset, origem (`human`/`model`/`import`), autor, modelo e versão, confiança e estado de validação (`pending`/`validated`/`rejected`). Categoria derivada: humana, proposta automática, corrigida (`derived_from`), rejeitada, validada. Coordenadas sempre em píxeis da imagem original.
- **Validadores**: `api/aiimage_annotation_format.php` (PK) e `assets/aiimage/pk_annotation.py` (agentes/plugins, stdlib; também na linha de comandos), com os mesmos erros (caminho + código estável) e a mesma forma canónica; JSON Schema `assets/aiimage/schemas/annotation-1.0.schema.json` para ferramentas externas. `pk_annotation.py` não faz parte da release do agente (que leva só `pkagent_*.py`): os plugins copiam-no ou importam-no do PK até entrar numa release.
- **Gravação** (`api/aiimage_annotations.php`, acções `an_*`): cada alteração é uma revisão nova (`revision` = actual + 1, senão 409; reenvio igual não cria revisão); o servidor decide autor das humanas, `created_at`, `review` e `derived_from`; validar/rejeitar/reabrir exige `review`; a imagem tem de estar no dataset e as classes na ontologia; dimensões da imagem fixas.
- **Máscaras**: RLE pequeno no documento; PNG (`data` em base64 na entrada) e RLE > 20 000 números gravados pelo PK em `ai-datasets/annotations/masks/sha256/<aa>/<bb>/<sha256>.png|.rle.json` (If-None-Match, checksum, índice); referências enviadas pelos agentes (`ai-datasets/…`/`ai-derived/…`) são confirmadas no MinIO (existe, mesmo SHA-256).
- **Versões do schema**: 1.m mais recente → campos desconhecidos com aviso e preservados (exportado com a mesma versão); 2.x recusado; bytes canónicos do documento de referência congelados (`tests/aiimage/fixtures/annotations/golden-1.0.canonical.json`).

### 4.18 Importação e exportação de datasets (PK schema 14, pacote `pkio`)
Plugins Python assinados do pacote `assets/aiimage/packages/pkio/` (só stdlib, agente 2.7+), executados pelo Job Manager: `pkio.ds_import` e `pkio.ds_export`. O PK cria as tarefas, lê os relatórios e aplica; nunca corre conversões nem comandos.
- **Origens**: pasta do servidor emparelhado (`path`, relativo a `data/datasets`, verificado pelo agente), MinIO (`ai-*/prefixo/`, descarregado pelo monitor), ligação S3 externa (o PK lista o prefixo com as credenciais guardadas, até 50 000 objectos, e grava em `ai-derived/imports/<uuid>/request/urls.json` URLs pré-assinados de leitura válidos por 24 h: o segredo não sai do PK), ZIP/TAR (no servidor ou no MinIO; recusa `..`, caminhos absolutos, ligações e dispositivos; limites de tamanho e de ficheiros) e Git/Git LFS (só `https` sem credenciais no URL, `--depth 1`, hooks desligados, sem credential helper, protocolos restritos; ficheiros LFS por transferir são assinalados).
- **Formatos**: COCO (caixas, polígonos, RLE, pontos-chave), YOLO (detecção, segmentação, OBB, pose; `data.yaml` lido sem PyYAML), Pascal VOC, LabelMe e imagens sem anotação; `auto` reconhece pelo conteúdo e diz porquê.
- **Importação** (`io_import`, exige `edit_refs` + `run` no projecto; dataset do próprio projecto): a tarefa verifica cada imagem (PNG/JPEG/GIF/BMP/WebP/TIFF: vazia, corrompida, truncada, não-imagem; dimensões e rotação EXIF contra as anotações), calcula o SHA-256, junta duplicados (guarda todos os caminhos), envia os originais únicos para o `ai-raw` tal como estão (endereçados pelo conteúdo) e também os ficheiros de anotação da origem (proveniência), converte para `pk-aiimage-annotation` 1.0 (origem `import`, `ext.source` com ficheiro, id e classe originais), valida com `pk_annotation.py` e recusa as inválidas. Coordenadas até `clip_px` fora da imagem são encostadas à margem e os valores originais ficam em `ext.source.original`. Saída em `ai-derived/imports/<uuid>/`: `report.json` (resumo, classes da origem, problemas com código estável — duplicados, ficheiros inválidos, anotações inconsistentes, classes desconhecidas ou com dois nomes), `images.jsonl`, `annotations.jsonl`, `classes.json`, `sources.jsonl`. "Só analisar" faz o relatório sem enviar nada (e não se aplica).
- **Classes nunca alteradas automaticamente**: o relatório mostra as classes da origem tal como estão; ao aplicar, uma classe cujo id existe no dataset com outro nome, ou que não existe, é um conflito (409 com a lista) até o utilizador escolher: mapear explicitamente (`class_map`) ou acrescentar à ontologia as que faltam (`add_missing_classes`, auditado como `dataset.update`). Nada é renomeado, fundido ou renumerado sem pedido; `ext.source.class` guarda sempre a classe original.
- **Aplicar** (`io_apply`, `edit_refs`; por páginas de 2000 imagens, repetir até `done`): regista os originais na colecção (nova ou existente), acrescenta-os à versão de trabalho do dataset (criada a partir da última publicada, se não houver) com o split escolhido e grava as anotações pela API `an_*` (blocos de 100; uma a uma se um bloco falhar). Segunda aplicação recusada; reimportar a mesma origem dá os mesmos ids (sem duplicar).
- **Exportação** (`io_export`, `run` no projecto do dataset ou num projecto com que está partilhado; só versões publicadas): o PK grava o pedido (`spec.json` com a ontologia e `annotations.jsonl` com as anotações actuais das imagens da versão, por omissão `pending`+`validated`) e a tarefa recebe o manifesto imutável + o pedido. Formatos COCO, YOLO (exige classes 0…n-1, ou `yolo_remap` que renumera só no ficheiro e grava `yolo_classes_map.json`), Pascal VOC, LabelMe, só imagens e formato interno; um directório por split; ZIP, TAR.GZ ou pasta; `pk_export.json` com a proveniência. Anotações que o formato não representa são contadas em `skipped_by_type`. O arquivo fica em `ai-derived/exports/<uuid>/out/` e transfere-se por `io_download` (permissão do projecto, até 256 MB; maiores com `pk_aiimage_worker.py store get`).
- **Interface**: página Datasets → "Importar" (vista geral e dataset), lista de importações/exportações com o estado da tarefa, relatório (resumo, classes da origem e plano de classes, problemas paginados por tipo/gravidade) e "Aplicar"; "Exportar" nas versões publicadas.
- `assets/aiimage/packages/pkio/pk_annotation.py` é uma cópia de `assets/aiimage/pk_annotation.py` (os pacotes não importam do PK); `tests/aiimage/test_pkio.py` falha se divergirem.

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
  "status_only": 0,

  "features": ["packages", "plugins"],                                         // ── a partir da 2.1 ──
  "packages": {"imgtools": {"version": "1.0.0", "sha": "<sha256 do manifesto>", "active": true, "failed": ["0.9.0"]}},
  "plugins": [{"id": "imgtools.image_stats", "package": "imgtools", "version": "1.0.0", "kind": "infer", "description": "…"}],
  "storage": {"disk": {"total": 1e12, "free": 4e11},
              "areas": {"datasets": {"bytes": 0, "files": 0, "complete": true}, "models": {…}, "results": {…}, "cache": {…}},
              "scanned_at": 1765880100},
  "models": {"count": 1, "items": [{"name": "yolo", "version": "1", "framework": "onnx", "size": 12345, "created": 1765880100}]},
  "install": {"mode": "user|system|none", "kill_mode": "process|control-group|null", "systemd": true},

  "features": ["packages", "plugins", "delta", "inventory", "maintenance", "reserve"],   // ── a partir da 2.2 ──
  "digests": {"packages": "<sha256>", "plugins": "…", "storage": "…", "models": "…", "install": "…", "inventory": "…"},
  "inventory": {"schema": 1, "cpu": {…}, "memory": {…}, "storage": {"filesystems": […]}, "os": {…},
                "gpu": {"source": "nvml|nvidia-smi|null", "count": 2, "driver": "550.54.14", "devices": [{"index": 0, "name": "…", "uuid": "…",
                        "vram_mb": 24564, "compute_cap": "8.9", "power_limit_w": 450}]},
                "cuda": {"driver_max": "12.4", "toolkit": "12.6", "runtime_libs": ["12"], "cudnn": ["9"], "usable": true, "notes": […]},
                "containers": {"docker": {"version", "daemon", "runtimes", "gpu"}, "podman"?, "nvidia_toolkit": {"ctk", "cli", "runtime", "cdi"}, "apptainer"?},
                "python": {"agent": {"version", "pip", "venv", "frameworks"}, "interpreters": ["3.10"], "conda": "24.7.1", "envs": [{"type", "name", "python"}]}},
  "maintenance": false
}
```
Na 2.2 `busy` traz também `per_gpu: {"0": {"procs", "mem"}}` e `reserved: {gpus, cpus, mem_mb, vram_mb, jobs}`; `jobs[].reserve`; `metrics.gpus[].power_w`. Com `delta`, as partes lentas (e o `inventory`) só aparecem quando o digest muda.
Os trabalhos (`jobs[]`) da 2.1 trazem também `kind: "plugin"|…`, `plugin` (id) e `progress {pct, msg}`.
Unidades: memória/disco em bytes, `mem_used`/`mem_total` das GPUs em MiB, `temp` em °C, tempos em segundos Unix. `status_only: 1` (`--status`) não altera o estado no PK nem recebe ofertas.

Tipos de evento do agente: `adopted`, `installed`, `healthy`, `deferred`, `failed`, `rollback` (`version` = para onde voltou, `from` = a que falhou), `crash`. O PK acrescenta os seus: `paired`, `test`, `paused`, `resumed`, `retry`, `revoked`. Eventos repetidos (mesmo `id`) são confirmados mas não têm efeito.

Resposta:
```json
{"ok": true, "interval": 30, "ack_events": ["<id>", "…"],
 "clear_failed": "2.0.1",
 "release": {"version": "2.0.2", "manifest": "<texto JSON assinado>", "signature": "<base64 64 bytes>", "urgent": false}}
```
`clear_failed` e `release` são opcionais. O agente remove do `state.json` os eventos em `ack_events`.
Agentes 2.2: `"delta": true`, `"resend": ["inventory"]` (opcional), `"maintenance": {"on": false, "note": ""}`, `"inventory_refresh": true` (opcional).
Para agentes com a feature `packages` (sem pausas nem manutenção): `"packages_wanted": ["imgtools"]`, `"packages": [{"name": "imgtools", "version": "1.0.0", "manifest": "<texto assinado>", "signature": "<base64>"}]` e, opcional, `"clear_pkg_failed": true`.

Agentes 2.3 (feature `recipes`): o corpo traz `"installs": [{"id": 12, "mode": "apply", "status": "running|done|failed", "progress": {"pct", "msg"}, "started", "ended", "log": "<fim do log>", "result": {…}}]` (só operações ainda não confirmadas; `result` no fim: `ok`, `mode`, `params`, `requirements[]`, `deps[]`, `steps[{id,title,op,status: ok|done|planned|skipped|blocked,detail}]`, `verify[]`, `changed`, `would_change`, `recovered[]`, `notes[]`, `error`). A resposta pode trazer `"install_ack": [12]` e `"installs": [{"id", "mode", "recipe": "<texto assinado>", "signature", "deps": [{"recipe", "signature"}], "params": {}, "recover_of": null}]`.

Agentes 2.4 (feature `jobs`): o corpo traz `"djobs": [{"uuid", "run_id", "status": "accepted|running|completed|failed|cancelled|interrupted|rejected", "local_id", "progress": {"pct", "msg"}, "exit_code", "error", "started", "ended", "log": "<fim>", "result": {…}}]`, `"djobs_cap": {"max": 2, "running": 1, "free_gpus": [1], "accepting": true, "cpus_total": 16, "cpus_free": 12.5, "mem_free_mb": 50000, "docker": true}` (os 4 últimos a partir da 2.5; um relatório `failed` pode trazer `"no_retry": true`; `plugins` traz `runtime`, `params`, `additional_params`, `resources`, `timeout`, `image`, `unavailable` e as entradas inválidas como `{"id", "invalid"}`) e, depois de uma falha de ligação, `"djobs_reconnect": {"offline_secs": 420}`. A resposta pode trazer `"job_offers": [{"uuid", "run_id", "type": "pacote.plugin", "name", "params": {}, "priority", "requirements": {"gpus", "vram_mb", "mem_mb", "cpus", "tags"}, "timeout", "inputs": [{"kind", "ref", "name"}], "outputs": […], "recover_of": null, "attempt", "lease"}]`, `"job_cancel": [{"uuid", "run_id", "reason"}]`, `"job_abort": [{"run_id", "reason"}]` e `"job_ack": ["<run_id>"]`.

Supervisão (PK schema 9, agente 2.6, features `log_inc` e `services`): `metrics` traz também `cpu_temp` (°C) e `gpu_procs: [{"pid", "name", "mem" (MiB), "gpu"}]` (≤ 30); o corpo traz `"services": [{"id", "title", "allowed", "state"}]` e `"service_results": [{"id", "status": "done|failed|refused", "detail"}]`; os relatórios `djobs[]`/`installs[]` trazem `"logs": {"out": {"off", "len", "text"}, "err": {…}}` em vez de `log` quando o PK respondeu `"log_inc": 1`. Resposta: `"log_ack": {"job:<run_id>": {"out": 12345, "err": 0}, "inst:<id>": {"out": …}}`, `"service_actions": [{"id", "service", "force"}]`, `"service_ack": [id…]`.

Escalonador (PK schema 8, agente 2.5): a oferta traz também `"category": "interactive|batch|training"` e `"gpus": [0]` (GPUs reservadas pelo plano; o agente usa-as se ainda estiverem livres), `requirements` pode trazer `disk_mb` e `models`; o relatório de uma execução activa traz `"gpus"` (as que o agente usou); `storage.cached` lista o que o servidor já tem (`dataset:<nome>`, `model:<nome>:<versão>`, `s3:`/`url:`/`path:` de `cache/index.json`, ≤ 12 000 caracteres); `job_cancel` serve também para suspender um lote interrompível (`reason` "suspensa pelo escalonador"); `interval` pode descer a 5 s quando há tarefas interactivas (agentes anteriores: mínimo 10 s).

### Receita (texto assinado)
`{"product": "pk-aiimage-recipe", "recipe": {"id", "version", "title", "description", "requires", "params", "depends", "privileged", "operations", "steps": [{"id", "op", "args", "title", "when", "only_if_changed"}], "verify": [{"check", "args", "title"}], "recover": {"undo", "auto", "notes"}}}`. `args` podem usar `{parâmetro}`.

### `agent_poll` — agente 1.0 (sem `proto`)
Pedido: `{"hostname", "os", "user", "version": "1.0", "template_sha", "metrics", "update_error"?}`
Resposta: `{"ok": true, "interval": 30, "ack_events": [], "update": {"version": "2.0.0", "sha256": "<sha256 do script>"}}` (`update` opcional).

### `agent_release_file`
`{"version": "2.0.2", "name": "pk_aiimage_worker.py"}` → `200 application/octet-stream` (bytes exactos do manifesto) · `404` se a release não estiver `testing`/`approved` ou o ficheiro não existir.

### `agent_package_file` (2.1+)
`{"name": "imgtools", "version": "1.0.0", "file": "imgtools.py"}` → `200 application/octet-stream` · `404` se o pacote não estiver `approved` ou o ficheiro não existir.

### `agent_store` (2.7+, feature `objstore`)
Corpo `{"op", "run_id"?, …}` com o token do agente; erros `{"error"}` com 400/403/404/409/413/502. Nenhuma resposta contém credenciais — só URLs assinados e os cabeçalhos a enviar com eles.
- `health` → `{"health": URL, "endpoint", "part_mb", "cache_gb"}`
- `put {"bucket", "key"?, "sha256", "size", "name"?, "content_type"?, "part_size"?, "part_sha"?: {"1": sha256 base64, …}}` (`ai-raw`: sem `key`, é a do conteúdo) → `{"status": "exists"|"copied", "bucket", "key", "size", "sha256"}` ou `{"status": "upload", "mode": "single", "url", "headers", "ticket"}` / `{"status": "upload", "mode": "multipart", "part_size", "parts": n, "ticket", "urls"?}` (com `part_size` diferente do calculado pelo PK → `{"status": "part_size", "part_size"}` e o agente recalcula os SHA-256 das partes)
- `parts {"ticket", "part_sha": {…}}` (≤ 200) → `{"urls": {"<n>": {"url", "headers"}}}` · `done {"ticket", "parts"?: [{"n", "etag", "sha"}…]}` → `{"status": "stored", "bucket", "key", "size", "sha256"}` depois de o PK verificar o objecto (HEAD: tamanho e `x-amz-meta-sha256`)
- `get` / `stat {"bucket", "key"}` ou `{"sha256"}` (sem bucket ou `ai-raw` → chave do conteúdo; outro bucket → índice) → URL assinado de GET + tamanho/SHA-256 · `list {"bucket", "prefix", "token"?}` → `{"objects": [{"key", "size"}], "next"}` (≤ 1000, sem `_pk/`)

Heartbeat: a resposta do `agent_poll` traz `"objstore": {"enabled", "health", "part_mb", "cache_gb", "verify_tls"}` (`{"enabled": false}` sem configuração) (guardado em `objstore.json`); a parte lenta `objstore` traz `{"ok", "error", "ms", "at", "cache": {"bytes", "files", "max"}}`.

### Manifesto de pacote (texto assinado)
```json
{"product": "pk-aiimage-package", "schema": 1, "name": "imgtools", "version": "1.0.0", "description": "…",
 "created_at": "…", "files": [{"name": "imgtools.py", "sha256": "…", "size": 4100}],
 "requires": {"python": "3.6", "agent": "2.1.0", "min_free_mb": 5},
 "plugins": {"image_stats": {"module": "imgtools", "function": "image_stats", "kind": "infer", "description": "…"}}}
```
Gerado por `ai_build_package_manifest()`.

### `agent_update` (só 1.0)
`{}` → `200 text/x-python` + header `X-PK-Agent-Sha256` · `409` sem alvo.

### Manifesto (texto assinado)
```json
{"product": "pk-aiimage-agent", "schema": 1, "version": "2.0.2", "entry": "pk_aiimage_agent.py",
 "created_at": "2026-12-16T21:58:16+00:00",
 "files": [{"name": "pk_aiimage_agent.py", "sha256": "…", "size": 43912},
           {"name": "pk_aiimage_worker.py", "sha256": "…", "size": 6120},
           {"name": "pkagent_comm.py", "sha256": "…", "size": 4200}, "… (um por módulo)"],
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
| `~/.local/share/pk-aiimage/pk_aiimage_agent.py` | supervisor estável (o que o systemd arranca), com os módulos embebidos |
| `~/.local/share/pk-aiimage/releases/<v>/` | bootstrap + `pkagent_*.py` + worker + `manifest.json` + `manifest.sig` (guarda actual, anterior e pendente) |
| `~/.local/share/pk-aiimage/packages/<nome>/<versão>/`, `…/<nome>/current`, `packages/index.json` | pacotes instalados, versão activa, estado (`version`, `sha`, `previous`, `active`, `failed{v: motivo}`) |
| `~/.local/share/pk-aiimage/data/{datasets,models,results,cache}/` | dados; `models/<nome>/<versão>/model.json`; `results/<job>/` (saída dos plugins) |
| `~/.local/share/pk-aiimage/current` | symlink → `releases/<actual>` (caminho estável do worker) |
| `~/.local/share/pk-aiimage/jobs/<id>.json` / `.log` (stdout) / `.err` (stderr) / `.exit` (código gravado pelo shim) / `.spec.json` / `.params.json` / `.result.json` | `{id, name, kind, cmd, cwd, status: starting|running|done|failed|lost, pid (shim), pgid, ident{pid,start,boot}, monitor{pid,start,boot}, started, ended, exit_code, worker, reserve{gpus,cpus,mem_mb,vram_mb}, limits{cpuset,mem_mb,log_mb,grace}, timeout, runtime{type: process|docker, container?}, stop_reason?, cancel_requested?, adopted?, forced, plugin?, package?, package_version?, package_dir?, workdir?, progress{pct,msg,step,total,eta,metrics}?}` |
| `~/.local/share/pk-aiimage/installs/<id>.json` / `.req.json` / `.journal.json` | pedido recebido (estado, `acked`), receita e parâmetros, diário do que foi alterado (fica para recuperação; os outros apagam-se 30 dias depois do ack) |
| `~/.local/share/pk-aiimage/djobs/<run_id>.json` | execução de uma tarefa do Job Manager: `uuid`, `run_id`, `type`, `status` (`accepted/running/completed/failed/cancelled/interrupted/rejected`), `local_id` (o trabalho em `jobs/`), `gpus`, `cancel`, `acked` (apagado 7 dias depois do ack) |
| `~/.local/share/pk-aiimage/data/envs/<nome>/` | ambientes Python criados pelas receitas ou pelo executor (`create: true`; marcador `.pk-venv`) |
| `~/.config/systemd/user/` ou `/etc/systemd/system/pk-aiimage-agent.service` | serviço (`Restart=always`, `RestartPreventExitStatus=3`, `KillMode=process`) |

Variáveis para testes: `PK_AIIMAGE_CONFIG_DIR`, `PK_AIIMAGE_INSTALL_DIR`.

## 7. Interface (barra lateral interna)

- URL: `index.php?tab=aiimage#/<módulo>?<params>`; secção desconhecida → Overview; refresh mantém a secção (hash).
- `core.js`: ao mudar de hash chama `destroy()` do módulo anterior, carrega `assets/aiimage/app/<id>.js?v=<filemtime>` uma vez, chama `render(el, AIIMG.data, params)`. A cada 20 s, com a página visível e sem modal aberto, `AIIMG.refresh()` (acção `list`) chama `onData(data)` do módulo actual.
- Barra lateral: preferência em `localStorage['aiimg.sidebar']`; módulos `collapse` (Annotation Studio, Pipelines) recolhem-na ao entrar sem mudar a preferência; < 768 px fica só com ícones.
- Modal partilhado: `AIIMG.modal()` limpa o `onclick` anterior. Cada módulo prende os listeners a um `div` próprio (o contentor `#aiimgMain` é reutilizado).
- Como adicionar módulos: `CLAUDE.md` (secção AI Image).

Compatibilidade verificada: a navegação antiga (página única) foi substituída; não restam listeners globais além do de copiar (`[data-copy]`, limitado a `#aiimg`/`#aiModal`) e um único timer de polling, que pára quando o PK troca de separador (o elemento sai do DOM). As ligações entre módulos usam `#/…` (sem recarregar o PK).

### 7.0a Servers
Cartões com estado operacional (disponível / ocupado / manutenção / offline), descrição, tags (clicáveis para filtrar), resumo das capacidades (núcleos, RAM, GPUs×VRAM, CUDA, Docker+GPU) e barras de disponibilidade (uso actual a azul, reservado a roxo); procura por nome/GPU/SO/tag. Detalhe: capacidades completas (CPU, RAM, SO, driver NVIDIA e fonte NVML/nvidia-smi, CUDA e avisos, Docker, NVIDIA Container Toolkit, Python, ambientes, frameworks, tabela de GPUs, sistemas de ficheiros), disponibilidade por GPU (processos, reserva), "Recolher de novo", modo de manutenção com motivo, nome/descrição/tags/utilizador do serviço.

### 7.0b Installations
Receitas publicadas (descrição, root/sem root, operações autorizadas, dependências; admin: publicar as novas do disco, retirar versões), matriz servidor × receita (última verificação/instalação: ✓ versão, ✗ falhou, desfeita; operação em curso com progresso; clicar abre o modal com passos, verificações, recuperação, requisitos e parâmetros e os botões Dry-run / Verificar / Pedir instalação), Operações (estado, progresso, erro, quem pediu/aprovou; "Rever e aprovar" mostra o plano do dry-run e exige marcar a confirmação; Ver mostra requisitos, passos, verificação, recuperação e o log, actualizado a cada 3 s enquanto corre; "Pedir recuperação" numa instalação que alterou algo) e a tabela do agente (versão, release, serviço, pacotes).

### 7.0c Jobs
Job Manager: botão **Nova tarefa** (tipo = plugins dos servidores com agente 2.4+ — com o ambiente, a reserva mínima, o tempo máximo e os servidores onde está indisponível —, nome, parâmetros num formulário gerado do esquema do plugin ou em JSON, prioridade, servidor fixo ou qualquer compatível, timeout, tentativas, GPUs/VRAM/RAM/CPUs/etiquetas, entradas e resultados `tipo:referência`, recuperação automática; um UUID por formulário), filtros Activas / Terminadas / Todas, tabela (estado, progresso com passo/total e ETA, servidor, tentativas, duração, cancelar/repetir) e detalhe (ambiente, requisitos, referências, métricas, execuções com `run_id`, lease, resultado, log com stdout e stderr; Cancelar, Recuperar, Repetir noutro servidor, Duplicar, prioridade se em fila; actualiza a cada 3 s enquanto activa). Em baixo, recolhidos: os processos que cada agente reporta (inclui os lançados à mão com o worker), com o ambiente (processo/Docker), a reserva, o motivo de paragem e a marca "retomado" quando o agente adoptou o processo.

### 7.0d Storage
Ligação ao MinIO (admin: endpoint, endpoint dos agentes, região, access key, secret só de escrita, partes, validade dos URLs, cache, path-style, TLS; Guardar / Testar com os passos / Criar buckets em falta / Remover secret), Capacidade e buckets (discos, ocupado e objectos por bucket, a permissão do utilizador, Recalcular), Ligação dos agentes ao MinIO (acessível/erro, cache local), Explorar (bucket, pastas, SHA-256/nome original/quem do índice, descarregar ≤ 256 MB ou comando do worker, procurar por SHA-256 ou nome), Permissões por bucket (admin: todos + utilizadores × buckets) e Como usar (comandos `store ingest/put/get/ls/cache` e referências das tarefas).

Com **Bucket único** e **Pasta** preenchidos, o botão passa a **Preparar bucket** e a tabela da capacidade mostra onde fica cada pasta (`lab/pk/ai-raw/`).

### 7.0e Projects
Lista dos projectos que o utilizador vê (procurar por nome/etiqueta/proprietário, arquivados escondidos por omissão; contagens por tipo e colaboradores; o meu papel). Projecto: cabeçalho (Editar, Arquivar/Reactivar, Transferir, Apagar — só os que o papel permite), separadores Referências (por tipo: registar, alterar, partilhar com um projecto onde se podem acrescentar referências, retirar; origem e com quem está partilhado), Colaboradores (acrescentar com papel, mudar papel, retirar; o próprio papel não se muda), Permissões (matriz capacidades × papéis; caixas nas ajustáveis), Histórico. Administradores: **Auditoria global**.

### 7.0f Datasets
Vista geral: datasets (projecto, partilhado, modalidade, etiquetas, proprietário, última versão, rascunho) e colecções de originais (origem, imagens, tamanho). Colecção: proveniência, intervalo de datas, filtros por campanha/local/data/vídeo/sequência (com contagens) e nome/SHA-256, importar originais (índice do Storage ou JSONL, modelo de caminho), definir agrupamento, retirar, "Acrescentar a um dataset" (com o filtro), uso de cada imagem (cadeado = numa versão publicada). Dataset: metadados, ontologia, separadores por versão; versão de trabalho com barra de splits, relatório de fugas, acrescentar (colecção ou reutilizar uma versão publicada, mantendo ou não os splits), divisão automática, mudar split (filtro ou por imagem), retirar, publicar (só com `publish`), descartar; versão publicada com a referência `s3:` (copiar), SHA-256, descarregar o manifesto, verificar, nova versão de trabalho a partir dela.

### 7.0 Agent Updates
Releases (versão, estado, **verificações** ✓ n/n com o detalhe de cada uma ao passar o rato, teste no canário, notas, acções Testar em…/Aprovar/Retirar, e Reactivar nas retiradas), Pacotes (idem) e Servidores: **Instalada** (`release_version`, "sem assinatura" se veio do instalador), **Disponível** (alvo deste servidor; se não houver, a última aprovada com o motivo: suspenso, falhou, incompatível…), **Estado** (actualizado / a actualizar / a verificar / adiada (ocupado) / falhou / suspenso + pacotes), **Última actualização / erro** (`last_ok` / `last_error` de `ai_last_events`: último `healthy|installed|adopted|pkginstalled` e último `failed|rollback|pkgfailed|crash`, a vermelho se for mais recente que o sucesso), Histórico completo, Tentar de novo, Repetir pacotes, Suspender/Retomar.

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
7. **systemd**: com `KillMode=process` (2.1) os trabalhos sobrevivem a `systemctl restart/stop`, mas ficam no cgroup do serviço (limites de memória/CPU do serviço aplicam-se-lhes). Se forem precisos limites próprios, usar `systemd-run --user --scope` no `pkagent_tasks.launch`.
8a. **NVML sem teste automático**: o caminho `ctypes` só corre com driver NVIDIA real; os testes cobrem o `nvidia-smi`. Qualquer função da NVML que falhe é ignorada (campo vazio) e, sem NVML, usa-se o `nvidia-smi`.
8. **Pacotes**: não têm canário nem rollback automático (um plugin partido só falha os seus trabalhos; retira-se a versão no PK). Correm com o utilizador do agente: um pacote aprovado é código executado nos servidores — a mesma confiança que uma release.
9. **Serviços de sistema antigos** (`/etc/systemd/system`, instalados com a 2.0) mantêm `KillMode=control-group` até serem reinstalados com sudo: aí parar o serviço termina os trabalhos lançados a partir dele.
10. **Manutenção**: o código de emparelhamento está repetido em `api/shell.php`, `api/broker.php` e `api/aiimage.php`; colunas antigas (`agent_sha`, `update_fail_sha`, `update_msg`) ficam por compatibilidade.
11. **UI**: erros do polling (ex.: sessão expirada) não aparecem; só a acção seguinte mostra o erro.

12. **Installation Manager**: as receitas privilegiadas precisam de `sudo -n` com comandos (apt-get, install, rm, systemctl…) que, como root, equivalem a root; o PK limita *o que* o agente pede (operações fixas, argumentos validados, receitas assinadas e aprovadas por um admin), mas quem tiver o token do agente e a chave de assinatura do PK pode pedir essas operações. Os pacotes apt/pip vêm dos repositórios oficiais sem fixação de versões exactas (só mínimas): duas instalações em dias diferentes podem instalar versões diferentes. A recuperação não remove dependências trazidas pelo apt/pip nem dados (`/var/lib/docker`). Testado com ferramentas simuladas (sem root/GPU); não testado em Ubuntu/Debian reais nem com `download.pytorch.org` real.
13. **Job Manager**: o lease (300 s) é o compromisso entre detectar cedo um servidor perdido e não marcar como interrompida uma tarefa durante uma falha curta; com `auto_recover`, uma tarefa sem notícias há mais de 2 leases pode correr noutro servidor enquanto a original continua no servidor isolado (a antiga é parada quando voltar, mas os dois correram ao mesmo tempo) — sem `auto_recover` isto só acontece com Repetir explícito. O PK não copia entradas/resultados (são referências para o plugin). Só tipos que sejam plugins de pacotes assinados. As capacidades vêm do agente (GPUs livres = não reservadas por trabalhos; processos alheios na GPU não contam). O caminho com MySQL (`ai_jobs_poll`, acções web) só foi verificado com `php -l` e casos escritos em `test_api_integration.py` que ainda não correram; a lógica de decisão (`ai_job_spec`, `ai_job_match`, `ai_job_decide`) está testada sem BD e o agente ponta a ponta com um PK simulado.
14. **Executor — limites**: a memória é medida pelo RSS da sessão a cada 2 s (não é um cgroup): um pico rápido pode passar antes de o monitor reagir, e o limite do kernel/serviço continua a ser o último recurso; no Docker o `--memory` é imposto pelo kernel. A CPU é limitada por afinidade (não por quota) fora do Docker. A identificação dos processos e o `PR_SET_PDEATHSIG` são específicos de Linux (`/proc`). A admissão é local a cada agente; o PK só a aproxima com os recursos livres do último heartbeat (uma oferta que já não cabe volta à fila como `rejected`).
15. **Executor — Docker não testado com contentores reais aqui**: os testes verificam o comando gerado e a indisponibilidade sem Docker; a execução, `docker logs -f`, `docker stop` e a adopção de um contentor depois de o monitor morrer precisam de um servidor com Docker (e, para GPU, o NVIDIA Container Toolkit). A imagem é puxada no 1.º uso (`pull: missing`), o que conta para o timeout da tarefa.
18. **Supervisão — sem notificações externas**: os alertas só aparecem na interface (Overview/Servers); não há e-mail/chat. O alerta de servidor offline só é avaliado quando algum agente comunica ou alguém abre a página (sem cron). A temperatura do CPU depende de `/sys/class/hwmon` (máquinas virtuais normalmente não a têm). O reinício de serviços do sistema precisa de `sudo -n` sem palavra-passe para `systemctl restart <serviço>` (instalação em modo sistema); sem isso o pedido falha com a mensagem do sudo.
17. **Escalonador — plano por heartbeat**: não há processo de fundo no PK; o plano corre quando um agente comunica (com 100+ servidores × 300 tarefas em fila, cada heartbeat percorre todas — aceitável a esta escala, não para milhares). A memória das GPUs nunca é agregada entre servidores: um modelo que não cabe numa GPU espera indefinidamente (a nota diz porquê). A suspensão de lotes depende de o plugin gravar o checkpoint ao receber SIGTERM (`ctx.save_state`); se não o fizer, o lote recomeça do zero.
19. **Armazenamento MinIO — testado só com um MinIO simulado**: o simulador segue a documentação do S3, mas não foi confirmado num MinIO real que o checksum SHA-256 assinado é verificado em PUTs pré-assinados (simples e partes), que `If-None-Match: *` é respeitado (o teste do PK detecta-o e desliga `cond_put` se não for), nem o formato da API de administração (`admin/v3/info`, `datausageinfo`) — com outra versão a capacidade dos discos pode não aparecer (fica o uso por bucket pela listagem). Os caminhos com MySQL (`AiStPdoRepo`, acções `store_*`) só passaram `php -l`; a transferência numa tarefa foi testada com o executor real (processo monitor, plugin `python`), não em Docker nem a partir do Job Manager do PK. Sem `cond_put`, dois agentes a enviar a mesma chave nova ao mesmo tempo podem ambos escrever (mesmo SHA-256 garantido pelo checksum; em `ai-raw` o conteúdo é igual por definição, e as versões guardam as duas). Objectos escritos no MinIO por fora do PK não ficam no índice (sem SHA-256 no explorador) e não são duplicados conhecidos. O PK não apaga nada: limpar `ai-derived`/`ai-experiments` é feito por um administrador directamente no MinIO.
20. **Projects — ficheiros**: pertencer a um projecto não dá acesso aos ficheiros no MinIO (continua a ser por bucket, página Storage), e retirar alguém de um projecto não lhe tira esse acesso. Os registos não verificam se a chave existe no MinIO (só copiam o SHA-256 se o objecto estiver no índice). Os datasets do Dataset Manager usam estes registos; ainda não há páginas Models/Pipelines/Experiments nem uso das capacidades `annotate`/`run`.
21. **Dataset Manager — sem MySQL nem MinIO reais**: testado com o código real sobre SQLite e um MinIO simulado (`If-None-Match`, checksum); a escrita do manifesto pelo PK (`s3_request` PUT + HEAD + índice) e as consultas em MySQL só passaram `php -l`. Os itens não verificam que o original ainda existe no MinIO (o `ai-raw` nunca apaga, mas um administrador pode apagar directamente). Importações e acções em massa estão limitadas a 20 000 linhas por pedido e as listas a 100 por página; colecções de milhões de imagens funcionam, mas a divisão automática e o manifesto lêem a versão inteira de uma vez (memória do PHP). As anotações (§4.17) ainda não entram no manifesto das versões publicadas.
16. **Executor — venv sem dependências**: o executor só cria ambientes vazios (sem rede); plugins com dependências precisam de uma receita `python-venv` do Installation Manager com os pacotes pip.

22. **Anotações — sem MySQL nem MinIO reais e sem interface**: formato, validadores e API testados sobre SQLite com MinIO simulado; a gravação das máscaras pelo PK no MinIO real e as consultas MySQL (ENUMs, `ascii_bin`) só passaram `php -l`. Ainda não há página (o Annotation Studio é o próximo passo) nem as anotações no manifesto das versões publicadas (a exportação, §4.18, lê-as à parte). O PK só confere o cabeçalho dos PNG (dimensões e tipo de cor), não o conteúdo. `pk_annotation.py` ainda não vai na release do agente.
23. **Importação/exportação — sem MySQL, MinIO, S3 nem agente reais**: os plugins `pkio` correm de verdade nos testes (ficheiros, ZIP/TAR, `git clone` local) e a API sobre SQLite com MinIO simulado, incluindo o plugin a correr com os parâmetros escritos pelo PK; não foram testados a listagem e a pré-assinatura numa ligação S3 externa real, o envio para o MinIO real pelo agente, Git LFS real nem as consultas MySQL. Os URLs pré-assinados (24 h) ficam em `ai-derived/imports/<uuid>/request/urls.json`: quem lê o `ai-derived` no Storage pode lê-los nesse prazo. `io_apply` lê `images.jsonl`/`annotations.jsonl` inteiros em cada página (memória do PHP com centenas de milhares de anotações). O pacote `pkio` tem de ser publicado/assinado por um administrador (Agent Updates → Pacotes) e instalado nos servidores; as tarefas só correm em servidores do criador (ou de qualquer um, se for administrador).

## 9. Testes

| Teste | O que usa | Corre sem MySQL |
|---|---|---|
| `tests/aiimage/test_agent_e2e.py` | processos reais (com um `nvidia-smi` falso para o inventário de GPU; a NVML não é testada sem GPU): 1.0 → 2.1 e 2.0.0 → 2.1, actualizações/rollback, pacotes, plugin, reconstrução pelo supervisor estável; PK simulado com o contrato de §5; manifestos, módulos embebidos e assinaturas do PHP real (`sign_helper.php`); Job Manager: ofertas idempotentes por `run_id`, GPU reservada, tarefa a continuar com o PK inacessível, `djobs_reconnect`, `ctx.resume`, cancelamento, abort, timeout, erro do plugin, tipo em falta, processo perdido, manutenção | sim (≈ 5 min) |
| `tests/aiimage/test_api_integration.py` | `api/aiimage.php` real servido por `php -S` com uma BD de teste MySQL/MariaDB (releases, pacotes, normalização, permissões, canal 1.0) + agente real instalado pelo instalador da API, que recebe a release e um pacote | não — precisa de `PK_TEST_DB_*`, `pdo_mysql`, `sodium` |
| `tests/aiimage/test_release_checks.php` | `ai_release_checks`/`ai_package_checks`/`ai_stored_problem`/`ai_compat_problem` com cópias dos ficheiros reais (incl. o pacote `pkdemo` e o seu manifesto assinado com runtime/esquema/recursos): aceita os actuais e recusa ficheiros em edição, cortados, com conflitos, sem placeholders, com erro de sintaxe/import/selftest, adulterados na BD | sim |
| `tests/aiimage/test_monitor.php` | supervisão (puro, sem MySQL): configuração limitada, linhas de métricas por servidor/GPU, médias dos baldes, alertas de disco/temperatura com histerese e desligados, junção dos pedaços de registo (repetido, sobreposição, lacuna, progresso, inválidos, UTF-8), SQL do registo (ordem das colunas) | sim |
| `tests/aiimage/test_sched.php` | escalonador (puro, sem MySQL): VRAM por GPU sem agregação entre GPUs/servidores, VRAM livre real, encaixe, reservas de GPU/RAM/CPU entre tarefas do mesmo plano, disco, modelos com versão, afinidade com cache (dataset, prefixo s3, checkpoint anterior), servidores sem heartbeat/manutenção, selecção manual, permissões, recusa recente, re-planeamento após o prazo de entrega, interactivas à frente, prioridade + envelhecimento, limites global/por utilizador/por servidor, GPUs guardadas para interactivas, preempção só de lotes interrompíveis (nunca treinos), lote suspenso → em fila com `recover_of`, especificação e configuração | sim |
| `tests/aiimage/test_executor.py` | executor com o pacote `pkdemo` e processos reais: manifesto inválido, validação de parâmetros (limites, tipos, desconhecidos, caminho fora da área), stdout/stderr, progresso estruturado com métricas, afinidade de CPU, duas tarefas em simultâneo e a 3.ª recusada por CPUs, timeout, cancelamento com checkpoint, retoma do checkpoint, limite de memória, monitor morto → adoptado, terminou sem monitor → código do shim, shim morto → comando não fica órfão, SIGTERM ao monitor não pára o trabalho, PID reutilizado / outro boot_id, venv criado e usado, `file_process` parado e retomado, GPU (`nvidia-smi` simulado, `CUDA_VISIBLE_DEVICES`), comando Docker (execução real só se houver Docker), manutenção | sim (≈ 1,5 min) |
| `tests/aiimage/test_jobs.php` | regras do Job Manager e do executor sem BD (manifestos dos plugins, esquema dos parâmetros, recursos do plugin e CPUs/memória livres na correspondência, `no_retry`, progresso estruturado): validação do pedido (tipo, parâmetros, prioridade, timeout, requisitos, referências), correspondência servidor ↔ tarefa (permissão, fixação, manutenção, capacidade, GPUs/VRAM livres, RAM, CPUs, etiquetas) e a reconciliação (`ai_job_decide`: lease, retry automático, cancelamento, execuções substituídas, retoma depois de reconexão, relatórios repetidos) | sim |
| `tests/aiimage/test_recipes.py` | as 7 receitas reais verificadas e assinadas pelo PHP real e executadas pelo motor real do agente (receive → trabalho → report → ack) com `sudo`, `apt-get`, `dpkg-query`, `systemctl`, `docker`, `nvidia-ctk`, `usermod`, `id` e `pip` simulados (`fixtures/fake_sys.py`) e ficheiros de sistema numa pasta temporária: dry-run sem alterações, idempotência, conflitos, sudo em falta, driver NVIDIA recusado, reinício do Docker com contentores, recuperação automática e a pedido, dependências, variante CUDA, argumentos com metacaracteres, operação `shell` recusada | sim (≈ 1 min) |
| `tests/aiimage/test_store.php` | armazenamento MinIO (puro): configuração, chaves do `ai-raw` e inválidas, precedência das permissões, tamanho/número de partes, XML de conclusão, checksum base64, tickets (expirado, outra secret, alterado), URL assinado com cabeçalhos (`s3_presign_h`), referências das tarefas | sim |
| `tests/aiimage/test_store_e2e.py` | MinIO simulado que verifica SigV4 (cabeçalho e URLs assinados), checksums SHA-256 (objecto e partes), `If-None-Match`, multipart, CopyObject, Range, ListObjectsV2, versões, ciclo de vida e API de administração + `api/aiimage_store.php` real (`php -S`, `store_router.php`, índice num ficheiro) + `pkagent_objstore.py` real: teste/buckets/capacidade, ingest com duplicados e manifesto, multipart com parte falhada e retoma após cancelamento, cópia no servidor, recusa de substituição e de chaves inválidas, URL assinado com outro conteúdo/checksum/sem If-None-Match, ticket alterado, cache (só leitura, alterada → descartada), conteúdo adulterado, ligação cortada → Range, permissões por execução, entradas manifesto/prefixo e resultados (funções e uma tarefa completa pelo executor e monitor reais, incl. resultado recusado → `failed`/"stage"), nenhum DELETE, a secret nunca chega ao agente | sim (≈ 20 s) |
| `tests/aiimage/test_projects.php` | Projects com o código real sobre SQLite em memória: papéis e capacidades, permissões por projecto (só as ajustáveis), 404 para quem não pertence, recusas no histórico, validação (nomes, etiquetas, localizações), partilha sem duplicar registos, arquivo só de leitura, transferir, apagar (arquivado, confirmação, partilhas), histórico paginado e global | sim |
| `tests/aiimage/test_datasets.php` | Dataset Manager com o código real sobre SQLite e MinIO simulado: validação (modelo de caminho, datas, linhas, ontologia, proporções), divisão automática (grupos inteiros, proporções, semente), importar do índice e JSONL (só originais no `ai-raw`), permissões por papel e 404, versões de trabalho e publicadas (imutáveis até para o administrador), manifesto (cabeçalho, ordem, formato do agente, SHA-256), If-None-Match → número seguinte, verificar (BD e MinIO alterados), fugas bloqueiam a publicação / aceites ficam registadas, campos vazios no agrupamento, reutilizar entre datasets sem duplicar, partilha só de leitura, apagar, arquivo, auditoria | sim |
| `tests/aiimage/test_annotations.php` | anotações com o código real sobre SQLite e MinIO simulado: os casos partilhados e os bytes canónicos, autor/estado/derived_from decididos no servidor, permissões (annotate, review, partilhado só leitura, 404), imagem fora do dataset, dimensões fixas, ontologia, conflitos de revisão, reenvio igual, propostas → correcção → validação/rejeição/reabrir (revisões intactas), PNG e RLE grandes no MinIO (nada em base64 na BD), referências confirmadas no MinIO, relações com anotações gravadas, 1.2 preservado/2.0 recusado, exportação estável, auditoria | sim |
| `tests/aiimage/test_annotation_compat.py` | compatibilidade do formato: os 80 casos de `fixtures/annotations/cases.json` dão os mesmos erros/avisos (caminho + código) e a mesma forma canónica em PHP e Python; bytes canónicos congelados do documento de referência (10 tipos, 5 categorias), idempotência, coordenadas intactas, 1.1 lido por um leitor 1.0 (avisos, campos preservados), 2.0 recusado, RLE grande só na entrada, JSON Schema coerente (e validado com `jsonschema` se existir), linha de comandos | sim |
| `tests/aiimage/test_pkio.py` | plugins `pkio` reais sobre ficheiros gerados: detecção dos formatos, leitores COCO/YOLO/VOC/LabelMe (incl. RLE, OBB, pose, `data.yaml`), imagens inválidas/truncadas/duplicadas, EXIF, margem com originais guardados, classes conflituosas, validação com `pk_annotation.py`, ZIP/TAR inseguros e limites, `git clone` de um repositório local e ponteiros LFS, exportação COCO/YOLO/VOC/LabelMe/imagens/interno com ida e volta, `yolo_remap`, cópia de `pk_annotation.py` igual | sim |
| `tests/aiimage/test_io.php` | API `io_*` real sobre SQLite + MinIO simulado, com o plugin real a correr os parâmetros escritos pelo PK: permissões (edit_refs+run, de fora 404, partilhado só leitura), origens e validação, URLs S3 pré-assinados, relatório e problemas, conflitos de classes (409) → mapeamento/acrescentar, aplicação por páginas, reimportação idempotente, exportação só de versões publicadas, projecto de destino de um dataset partilhado, transferência, auditoria | sim |
| `tests/aiimage/test_pk_stats.php` | `ai_pk_stats()` com um `/proc` simulado (médias, rede, cache, reinício) e com o `/proc` real | sim |
| `tests/aiimage/ui_harness.py` | `tabs/aiimage.php` + módulos com API simulada (Projects e Datasets: backend real sobre SQLite via `projects_cli.php`, com MinIO simulado numa tabela e dados de exemplo, utilizador com `?uid=1..6`), servido em 127.0.0.1 para testar no browser | sim (manual) |
| `tests/aiimage/run_all.sh` | lint + todos os anteriores excepto o harness (o da API é saltado, código 77, sem BD) | — |
