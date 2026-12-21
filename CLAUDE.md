# pikachuPM — Referência para Claude

Projecto PHP 8+ de gestão de projectos/equipa. Sem framework; tudo em PHP puro, PDO/MySQL, Bootstrap 5, vanilla JS.

---

## Estrutura de ficheiros

```
pikachuPM/
├── index.php               # Router principal — carrega tab via include
├── config.php              # Credenciais DB ($db_host, $db_name, $db_user, $db_pass)
├── login.php / logout.php  # Autenticação
├── setup_database.php      # Script de criação de todas as tabelas base
└── tabs/
    ├── rh_imputacao.php    # Alocação RH (~3300 linhas); tabelas criadas inline no topo
    ├── projectos.php       # Gestão de projectos
    ├── todos.php           # Tarefas/Kanban
    ├── sprints.php         # Sprints
    ├── financeiro.php      # Financeiro
    ├── equipa.php          # Equipa
    ├── dashboard.php       # Dashboard
    └── prototypes/
        └── prototypesv2.php  # Protótipos (~6500 linhas); tabelas criadas inline no topo
```

### Como index.php carrega um tab

```php
$tab = $_GET['tab'] ?? 'dashboard';
include __DIR__ . '/tabs/' . $tab . '.php';   // e.g. tabs/prototypes/prototypesv2.php
```

O utilizador está sempre autenticado (sessão PHP); `$_SESSION['user_id']` e `$_SESSION['username']` estão sempre disponíveis.

---

## Padrões de código

### Migrações inline

Cada tab usa `SHOW COLUMNS LIKE` para adicionar colunas quando ainda não existem:

```php
try {
    if (!$pdo->query("SHOW COLUMNS FROM tabela LIKE 'nova_coluna'")->fetch())
        $pdo->exec("ALTER TABLE tabela ADD COLUMN nova_coluna TIPO DEFAULT valor");
} catch (PDOException $e) {}
```

### AJAX — módulo RH (`rh_imputacao.php`)

Gate no topo do ficheiro via `in_array($action, [...])`. Para adicionar uma nova acção AJAX, adicionar o nome ao array:

```php
$is_json = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
        || in_array($action, ['get_campaign_data','get_resumo_pk','get_resumo_proj', /* + novo */], true)
        || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
```

### AJAX — módulo Protótipos (`prototypesv2.php`)

POST com campo `_ajax=1`. Em cada `case` do switch:

```php
case 'nome_accao':
    $protoId = (int)($_POST['prototype_id'] ?? 0);
    // ... lógica DB ...
    if (!empty($_POST['_ajax'])) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => 1, 'milestones' => loadMilestonesJson($pdo, $protoId)]);
        exit;
    }
    header("Location: ?tab=prototypes/prototypesv2&prototype_id=$protoId#roadmap-section");
    exit;
```

Se a acção não precisa de devolver milestones, basta `json_encode(['ok' => 1])`.

### Helper de milestones

```php
loadMilestonesJson($pdo, $protoId)
// devolve array de milestones com ->stories[] e ->projects[] em cada milestone
```

---

## Estados importantes

| Campo | Valores activos | Valores fechados |
|---|---|---|
| `todos.estado` | `aberta`, `em execução`, `suspensa` | `concluída`, `completada`, `fechada`, `concluida` |
| `user_stories.status` | `open` | `closed` |
| `sprints.estado` | `aberta`, `em execução` | `concluída`, `fechada` |
| `prototypes.estado` | `ativo` | `fechado` |
| `financeiro_transacoes.estado` | `pendente` | `pago`, `cancelado` |

---

## Schema da base de dados

### Autenticação e utilizadores

| Tabela | Colunas chave | Notas |
|---|---|---|
| `user_tokens` | `id`, `user_id`, `username`, `email`, `token`, `role`, `active` | Utilizadores do sistema |
| `admin_users` | `user_id` FK | Marca utilizadores como admin |

### Projectos

| Tabela | Colunas chave | Notas |
|---|---|---|
| `projects` | `id`, `title`, `short_name`, `description`, `status` | Projectos |
| `user_project_access` | `user_id`, `project_id` | Controlo de acesso por projecto |

### Tarefas / Todos

| Tabela | Colunas chave | Notas |
|---|---|---|
| `todos` | `id`, `title`, `description`, `estado`, `project_id`, `assigned_to`, `created_by`, `due_date`, `priority` | Tarefa |
| `project_todos` | `project_id`, `todo_id` | Associação tarefa ↔ projecto |
| `task_checklist` | `id`, `todo_id`, `item_text`, `is_checked`, `position` | Checklist dentro de uma tarefa |
| `task_files` | `id`, `todo_id`, `file_name`, `file_path`, `file_size`, `uploaded_by` | Ficheiros anexos a tarefas |

### User Stories

| Tabela | Colunas chave | Notas |
|---|---|---|
| `user_stories` | `id`, `story_text`, `moscow_priority`, `status`, `completion_percentage`, `story_type` (Story/Bug/Feature), `created_by`, `closed_at` | Story. `status` = open/closed |
| `project_stories` | `project_id`, `story_id` | Associação story ↔ projecto |
| `user_story_tasks` | `story_id`, `task_id` | Associação story ↔ todo (via `todos.id`) |
| `story_attachments` | `id`, `story_id`, `file_name`, `file_path`, `file_size`, `uploaded_by` | Ficheiros nas stories |

### Sprints

| Tabela | Colunas chave | Notas |
|---|---|---|
| `sprints` | `id`, `nome`, `estado`, `responsavel_id`, `start_date`, `end_date` | Sprint |
| `sprint_stories` | `sprint_id`, `story_id` | Associação sprint ↔ story |
| `user_story_sprints` | `story_id`, `sprint_id` | Criado inline em prototypesv2.php; mesmo fim que sprint_stories |

### Protótipos

| Tabela | Colunas chave | Notas |
|---|---|---|
| `prototypes` | `id`, `name`, `parent_id`, `responsavel_id`, `estado` (ativo/fechado), `prototype_type` | Protótipo |
| `prototype_members` | `prototype_id`, `user_id`, `role` | Equipa do protótipo |
| `prototype_media` | `id`, `prototype_id`, `tipo` (link/ficheiro/imagem), `url`, `label` | Recursos anexados |
| `prototype_notes` | `id`, `prototype_id`, `user_id`, `note_text` | Notas livres |
| `prototype_note_images` | `id`, `note_id`, `file_path` | Imagens dentro de notas |
| `prototype_versions` | `id`, `prototype_id`, `version_name`, `released_at`, `notes` | Versões de release |
| `version_stories` | `version_id`, `story_id` | Stories incluídas numa versão |
| `story_tasks` | `story_id`, `todo_id` | Associação story ↔ tarefa (contexto protótipo) |

#### Roadmap de protótipos

| Tabela | Colunas chave | Notas |
|---|---|---|
| `prototype_milestones` | `id`, `prototype_id`, `title`, `description`, `target_date`, `color`, `completed` | Milestone no roadmap |
| `milestone_stories` | `milestone_id`, `story_id` | Stories associadas ao milestone |
| `milestone_projects` | `milestone_id`, `project_id` | Projectos associados ao milestone |

#### Inquéritos externos (parceiros)

| Tabela | Colunas chave | Notas |
|---|---|---|
| `prototype_surveys` | `id`, `prototype_id`, `token`, `title`, `intro_text`, `video_links`, `questions`, `is_active` | Inquérito público por token |
| `survey_responses` | `id`, `survey_id`, `respondent_name`, `respondent_email`, `answers`, `converted_to_story`, `story_id` | Resposta ao inquérito |

#### GitLab (integração opcional)

| Tabela | Colunas chave | Notas |
|---|---|---|
| `prototype_gitlab_tokens` | `user_id`, `prototype_id`, `encrypted_token`, `gitlab_base_url` | Token GitLab cifrado |
| `gitlab_cache` | `user_id`, `prototype_id`, `cache_key`, `data`, `expires_at` | Cache da API GitLab |
| `gitlab_project_paths` | `user_id`, `prototype_id`, `project_path` | Path do projecto no GitLab |

### RH / Imputação (tabelas criadas inline em `rh_imputacao.php`)

| Tabela | Colunas chave | Notas |
|---|---|---|
| `rh_campaigns` | `id`, `plan_name`, `type` (contratados/bolseiros), `months_json`, `created_by` | Plano de RH; `months_json` é array de strings de mês |
| `rh_persons` | `id`, `campaign_id`, `rh_code`, `full_name`, `tipo_ligacao`, `user_token_id`, `sort_order` | Pessoa no plano |
| `rh_person_projects` | `id`, `person_id`, `project_code`, `project_name`, `pm_orc`, `pm_exe`, `project_id`, `sort_order` | Projecto associado à pessoa |
| `rh_monthly_alloc` | PK(`person_project_id`, `year`, `month`), `percentage` | % de alocação mensal |

### Comercial / CRM

| Tabela | Colunas chave | Notas |
|---|---|---|
| `comercial_contactos` | `id`, `tipo` (cliente/fornecedor/parceiro/outro), `empresa`, `pessoa_contacto`, `email`, `telefone`, `nif`, `estado` (ativo/inativo/potencial) | Contacto CRM |
| `comercial_interacoes` | `id`, `contacto_id`, `tipo` (reuniao/email/telefone/proposta/negociacao/outro), `assunto`, `data_interacao`, `proximo_followup`, `user_id` | Interacção com contacto |

### Financeiro

| Tabela | Colunas chave | Notas |
|---|---|---|
| `financeiro_categorias` | `id`, `nome`, `tipo` (receita/despesa), `cor`, `icone`, `ativa` | Categoria financeira |
| `financeiro_transacoes` | `id`, `tipo`, `categoria_id`, `valor`, `descricao`, `data_transacao`, `estado` (pendente/pago/cancelado), `projeto_id` | Transacção |
| `financeiro_orcamentos` | `id`, `ano`, `categoria_id`, `valor_mensal` | Orçamento mensal por categoria e ano |
| `financeiro_emprestimos` | `id`, `user_id`, `valor`, `descricao`, `data_emprestimo`, `estado` (pendente/reembolsado/parcial), `valor_reembolsado` | Empréstimo a colaborador |
| `financeiro_reembolsos` | `id`, `emprestimo_id`, `valor`, `data_reembolso`, `metodo_pagamento` | Reembolso parcial/total de empréstimo |

---

## Resumo funcional por módulo

### `rh_imputacao.php` — Alocação RH
Gestão de planos de afectação de RH (contratados e bolseiros) a projectos. Importa dados via Excel (SheetJS no cliente), guarda em `rh_campaigns` + `rh_persons` + `rh_person_projects` + `rh_monthly_alloc`. Exibe grelha interactiva de % de alocação mensal. Tem resumos por pessoa e por projecto. AJAX via GET `?action=`.

### `projectos.php` — Gestão de Projectos
CRUD de projectos. Associação de stories, tarefas e membros. Vista de roadmap própria (diferente do roadmap de protótipos).

### `prototypes/prototypesv2.php` — Protótipos
Gestão de protótipos (produtos/iniciativas). Cada protótipo tem:
- Stories (user stories com MoSCoW, tipo, % conclusão)
- Roadmap com milestones (datas, cor, marcação de concluído)
- Notas com imagens
- Media (links/ficheiros)
- Versões de release
- Inquéritos externos (link público por token)
- Integração GitLab (opcional)
AJAX via POST `_ajax=1`. Sem recarregamento de página em operações de milestone/story.

### `todos.php` — Tarefas/Kanban
Vista Kanban por estado. Tarefas com checklist, ficheiros, assignee. `todos.estado` tem valores activos e fechados — ver tabela de estados acima.

### `sprints.php` — Sprints
Lifecycle: planning → execution → review → retrospective. Stories e tarefas associadas a sprints.

### `financeiro.php` — Financeiro
Transacções receita/despesa por categoria. Orçamentos mensais. Gestão de empréstimos a colaboradores e reembolsos.

### `equipa.php` — Equipa
Vista de membros, funções e disponibilidade.

### `dashboard.php` — Dashboard
Agregação de métricas de projectos, sprints e tarefas.

### `remote_shell.php` + `api/shell.php` + `assets/shell/pk_shell_agent.py` — Shell remota (Infraestrutura)
Relay HTTP (sem WebSockets): o agente Python (stdlib, Linux/macOS, `pty`) faz long-poll a `api/shell.php?action=agent_poll` (20 s; agente ≥ 1.2 pede `wait` 25) e envia output com `agent_output`; o browser usa xterm.js (jsDelivr xterm@5.3.0 + xterm-addon-fit@0.8.0), `input`/`resize`/`close` em POST e long-poll `output` (15 s). Tabelas inline: `shell_devices` (pair_code de uso único 24h → token `pkd_…`, só o sha256 fica em `token_hash`), `shell_sessions` (pending→open→closing→closed), `shell_io` (MEDIUMBLOB, apagado quando confirmado: input via `ack` do agente, output via `since` do browser). Instalador = template com `__PK_API_URL__`/`__PK_PAIR_CODE__`/`__PK_DEVICE__` servido por `?action=installer&code=`. Web só com sessão PHP (tokens da PWA não servem) e POST exige header `X-PK-Shell: 1`. `shell_devices.shared` (default 1): partilhado → qualquer utilizador do PK vê e abre shells (cada sessão com o seu `user_id` no histórico); privado → só o dono (tornar privado fecha as shells de outros). `sh_device(..., $need)`: `owner` (editar/re-emparelhar), `manage` = dono ou admin (revogar/apagar/actualizar), `shell`, `view`. Instalador/pair_code só é enviado ao dono e aos admins. Browser sem ler 90 s ou sessão inactiva 2 h → fecha o PTY. Agente: `--install` (systemd user; com sudo → serviço de sistema com `User=`), `--user NOME` / `--create-user`, `--status`, `--uninstall`, `--run`; sai com código 3 quando revogado (`RestartPreventExitStatus=3`). `shell_devices.run_as` (utilizador sugerido no PK) entra no instalador como `__PK_RUN_AS__` e muda os comandos para `sudo … --install --user X`; utilizador por omissão com sudo = `SUDO_USER`.
Actualização remota: botão no PK põe `update_requested=1`; quando o agente não tem shells abertas, `agent_poll` devolve `update:{version, sha256}`, o agente descarrega `agent_update` (script gerado com o token do dispositivo), confere sha256 + `compile()`, guarda `.bak`, substitui-se e faz `os.execv(… --run)`. O pedido limpa-se quando o agente reporta `VERSION` igual à do template (`sh_latest_version()` lê `VERSION = "x"` de `assets/shell/pk_shell_agent.py`) ou envia `update_error`. **Ao alterar o agente, sobe `VERSION`** para o PK mostrar "Atualização disponível".
Rede/carga (agente 1.2 + `api/shell_lib.php`, funções puras): o agente usa **uma ligação HTTP(S) persistente por thread** (`http.client` keep-alive, respeita `https_proxy`/`no_proxy`) com **DNS em cache 5 min**; intervalo mínimo entre polls (0,05 s com trabalho; resposta vazia rápida → 0,5 s com shells / 2 s sem), **recuo exponencial com jitter** (1→120 s) quando o PK falha, estados `inactivo` / `sessão activa` / `PK indisponível` no log (só nas transições), output agrupado (janela 30 ms, ≥ 50 ms entre envios, até 8 MB retido com o PK em baixo), estatísticas (`stats`: pedidos/h, ligações, DNS, CPU, threads) a cada 10 min → `shell_devices.agent_stats`, mostradas nos detalhes. Sessões: o leitor do PTY usa `select` e acaba a sessão quando a shell termina mesmo que um processo de fundo (`setsid …&`) segure o PTY — na 1.1 isto deixava a sessão presa e o PK respondia `close` em ciclo (≈ 1 pedido + 1 ligação + 1 DNS + 1 thread de kill por volta: a causa dos ~130 000 DNS/h); um só `kill` por sessão. PK: `close` já enviado só volta a acordar o long-poll ao fim de 15 s (`shell_sessions.close_sent`; sem confirmação em 10 min → `closed`), fechos de sessões desconhecidas não acordam, input só para sessões que o agente tem, sessões `open` que o agente já não reporta → fechadas, consulta à BD a cada 0,15 s com shells / 0,5 s sem. **Actualização automática**: agente com versão antiga e sem shells recebe `update` sozinho (`update_offered_at`; volta a tentar ao fim de 6 h; se o agente voltar com a versão antiga em < 120 s → "Falhou", sem ciclo); o token/agent.json mantém-se. Desligar: `$shell_auto_update = false;` no config.php. Agentes 1.1 com uma sessão presa só se actualizam depois de reiniciar o serviço (o agente 1.1 recusa actualizar com sessões), mas o PK novo já os trava (~1 400 pedidos/h em vez de ~1,5 M/h). Testes: `php tests/shell/test_shell_lib.php` e `python3 -I tests/shell/test_shell_agent.py` (agente real contra um PK falso; `PK_SHELL_LONG=600` para repouso de 10 min).

### `broker.php` + `api/broker.php` + `api/broker_lib.php` + `assets/broker/pk_broker_agent.py` — MQTT & WebRTC (Infraestrutura)
Gestão de vários servidores Mosquitto (MQTT) + MediaMTX (WebRTC). Mesmo padrão de relay/emparelhamento da Shell remota (pair_code 24h → token `pkb_…`, só sha256 guardado; web só com sessão PHP e POST com header `X-PK-Broker: 1`; actualização remota com `update_requested` + `agent_update`; **ao alterar o agente, sobe `VERSION`**). Todos os utilizadores do tab vêem/gerem todos os servidores; re-emparelhar/revogar/apagar = dono ou admin.
- Tabelas inline: `broker_servers` (mqtt_json/webrtc_json, `dirty`, `config_rev`/`applied_rev`, `apply_ok/apply_msg`, `status_json`, `extra_services`), `broker_users` (`mosq_hash` = `$7$101$` PBKDF2-SHA512, `mtx_hash` = `sha256:`+b64; `pass_enc` = password cifrada AES-256-GCM `v1:`+b64(iv|tag|ct) para se poder ver/copiar no PK via `user_password` (POST); chave = constante `PK_BROKER_KEY` no config.php ou `files/broker/secret.php` gerado na 1.ª utilização, fora do git — se se perder, as passwords deixam de se ver mas os hashes continuam válidos), `broker_groups`, `broker_user_groups`, `broker_topics` (só documentação/árvore), `broker_acls` (service mqtt|webrtc, subject user|group|all|anon, target, subtree, access), `broker_paths`, `broker_commands` (restart|logs|status|reapply).
- `api/broker_lib.php` = funções puras (defaults, validação, hashes, `bk_bundle()` que gera `conf.d/pk.conf`, `pk_passwd`, `pk_acl` e `mediamtx.yml`); testável sem MySQL. Regras MQTT: `all`/grupos expandidos por utilizador, `%u` substituído, `%c` só em regras "Todos" (linha `pattern`), deny primeiro, admin = `readwrite #`.
- Fluxo: editar no PK marca `dirty`; "Aplicar configuração" faz `config_rev+1`; o agente vê `config_rev > applied_rev` no `agent_poll`, pede `agent_config`, escreve só ficheiros alterados (backup em `/var/lib/pk-broker/backup`), reload (só passwd/acl) ou restart, verifica `is-active` e faz rollback se falhar; reporta `config_result`.
- Agente (root, serviço systemd `pk-broker-agent`, arranque com a máquina, sai com 3 quando revogado): `--install [--install-deps]` (apt mosquitto + MediaMTX do GitHub com unit `mediamtx`), `--status`, `--uninstall`. Segurança local em `/etc/pk-broker/agent.json`: `allowed_dirs`, `allowed_services`, `allow_run_hooks` (recusa `runOn*` no YAML), `allow_mosquitto_plugins`. Testes: `PK_BROKER_ROOT` (raiz falsa) + `PK_BROKER_FAKE_SYSTEMD=1`.
- Utilizadores por serviço: `broker_users.services` (`mqtt,webrtc` por omissão; `bk_user_services()`); só entram em `pk_passwd`/`pk_acl` com `mqtt` e no `mediamtx.yml` com `webrtc` (e só se tiverem alguma regra WebRTC ou forem admin). O separador WebRTC tem a secção "Utilizadores WebRTC"; `user_save` aceita `webrtc_access`/`webrtc_path` para criar logo uma regra.
- Certificado TLS: `broker_servers.cert_pem` (PEM, pode ter cadeia) + `cert_key_enc` (chave cifrada com `bk_encrypt`) via `cert_save` (validação em `bk_cert_validate()`: PEM, chave sem password, chave = certificado, não expirado; chave vazia = mantém a anterior) / `cert_delete` (deixa de gerir; ficheiros ficam). Com certificado, `bk_bundle` envia-o nos ficheiros do mosquitto para `certfile`/`keyfile` (por omissão `<conf_dir>/certs/server.crt|key`) — rollback normal se o mosquitto não arrancar. Listeners TLS: `tls_port` (mqtts) e `wss_port` (WebSockets/TLS, preciso para browsers em https, ex: ShellMQ).
- Let's Encrypt (agente ≥1.3): campos `acme_*` no `mqtt_json` (domínios, email, método `standalone`|`webroot`, `acme_webroot`, `acme_staging`), gravados por `acme_save` (exige `agree` aos termos; `disable` desliga). É exclusivo com o certificado carregado (cada um limpa o outro). `bk_bundle` envia `acme` {cert_name `pk-mosquitto`, domains, certfile, keyfile…}; o agente (`acme_obtain`) instala o certbot por apt se faltar, corre `certbot certonly --keep-until-expiring --cert-name pk-mosquitto --deploy-hook /etc/pk-broker/acme-deploy-mosquitto.sh` e põe `fullchain.pem`/`privkey.pem` no plano de ficheiros (rollback normal). O hook copia nas renovações automáticas (timer do certbot) e reinicia o mosquitto; ao desligar no PK o hook passa a `exit 0`. Se o certbot falhar mas já houver certificado, aplica com aviso; sem certificado, recusa a configuração. Comando `acme_renew` = `certbot renew --cert-name`. `status.acme` = timer + certificado em `live/`. Local: `allow_acme` em agent.json. Testes: com `PK_BROKER_ROOT` passa `--config-dir/--work-dir/--logs-dir` dentro da raiz falsa.
- Agente ≥1.2 envia em `status`: `disk` (statvfs por sistema de ficheiros das pastas relevantes, com inodes), `big_files` (logs do mosquitto, `mosquitto.db`, journal) e `certs` (cada `certfile` do mosquitto: subject/issuer/`not_after`/sha256 — o sha256 compara com `bk_cert_info()['sha256']` para mostrar "instalado"). Falhas de arranque acrescentam `disk_warning()` quando o disco está cheio.
- coturn / separador TURN (agente ≥1.4): `broker_servers.turn_json` (`bk_turn_defaults()`), serviço `coturn` entra em `bk_services` quando `enabled`. `bk_bundle` gera `turnserver.conf` (`$out['coturn']`): `lt-cred-mech` com os utilizadores que têm o serviço `turn` (`user=nome:0x<md5(user:realm:pass)>`, a partir de `pass_enc`; quem não tem password cifrada é saltado) + utilizador interno `pk-mediamtx` (`mtx_pass`), ou `use-auth-secret` + `static-auth-secret` (`secret`); ambos gerados em `save_server` se vazios. Por omissão `denied-peer-ip` para redes privadas (`allow_private` desliga), `no-cli`, `syslog`. TLS: `tls_source` `mqtt` reutiliza o certificado do PK em `/etc/coturn/certs/turn.crt|key` (carregado → ficheiros no bundle; Let's Encrypt → `acme.extra[]`, que o agente valida antes de escrever o hook e instala com grupo `turnserver`) ou `files` (caminhos `cert`/`pkey`). Com `mtx_ice` e sem `turn_url` manual, o MediaMTX recebe o TURN em `webrtcICEServers2` (`AUTH_SECRET` no modo secret). Agentes instalados antes da 1.4 não têm `/etc/turnserver.conf`, `/etc/coturn` nem `coturn` nas listas locais: `sudo python3 /opt/pk-broker/pk_broker_agent.py --enable-coturn` instala o coturn (apt), põe `TURNSERVER_ENABLED=1` em `/etc/default/coturn` e autoriza-o (o PK não altera as listas sozinho).

### `shellmq.php` + `api/shellmq.php` — ShellMQ (Infraestrutura)
Cliente web para dispositivos com [ShellMQ](https://github.com/fbnsantos/ShellMQ) (shell PTY sobre MQTT; serviço `mole` no dispositivo). Sem relay no PK: o browser liga-se directamente a **todos** os brokers configurados com mqtt.js@5.3.4 por WebSocket (xterm@5.3.0 + fit@0.8.0, jsDelivr) e fala o protocolo do `Python/web_client.py`: `shell/+/presence` (retained; `online`, `sessions[]`), `control/new|attach|close|keepalive` (30 s), `control/announce/<sid>`, `session/<sid>/in|out|resize|replay/<reply_id>`. Uma sessão por dispositivo no browser (chave `broker|device`); "Sessões" larga a sessão sem a matar (retoma-se com replay dos últimos 64 KB); "Fechar sessão" mata a shell.
- `api/shellmq.php` (sessão PHP, POST com header `X-PK-ShellMQ: 1`): tabelas `shellmq_brokers` (ws_url, username, `pass_enc` cifrada com `bk_encrypt` de `api/broker_lib.php`, mqtt_host/port/tls só para gerar o comando de instalação, `shared` default 1) e `shellmq_devices` (alias/notas por `broker_id`+`device_id`). Acções `list`, `creds` (devolve a password ao browser — necessário para o login MQTT), `save`, `delete` (dono/admin), `device_save`.
- Página em https → só `wss://` (o browser bloqueia ws://; a UI avisa). O utilizador MQTT precisa de readwrite em `shell/#`.

### `s3.php` + `api/s3.php` + `api/s3_lib.php` — Object Storage (S3) (Infraestrutura)
Explorador de buckets S3-compatíveis (pensado para o Object Storage on-premises do INESC TEC; funciona com Ceph RGW, MinIO, AWS…). Sem SDK: `api/s3_lib.php` implementa AWS SigV4 (`s3_sign`, `s3_presign`, validado contra os exemplos da documentação AWS)  e os pedidos com curl (`s3_request`, com `sink` para stream e `upload` para PUT a partir de ficheiro; sem a extensão curl usa os streams do PHP, `s3_request_streams`). `s3_presign_h` assina também cabeçalhos (checksum, `If-None-Match`, metadados) num URL pré-assinado — usado pelo armazenamento MinIO do AI Image.
- `api/s3.php` (sessão PHP, POST com header `X-PK-S3: 1`): tabela `s3_connections` (endpoint, região, `bucket` fixo opcional, `root_prefix` opcional que limita a ligação a uma pasta, access key, `secret_enc` cifrada com `bk_encrypt`, `path_style`, `verify_tls`, `readonly`, `shared`). A secret nunca vai para o browser: o PK faz proxy de `ls` (ListObjectsV2 com delimiter `/`, `encoding-type=url` → `urldecode`), `download` (stream; `inline=1` só para imagens/pdf/texto/vídeo com CSP sandbox), `upload` (multipart → PUT; HEAD antes e 409 se a chave já existir — nunca substitui; limite = `upload_max_filesize`/`post_max_size`), `mkdir` (objecto `pasta/`, 409 se existir), `presign` (link temporário GET, máx. 7 dias — só funciona para quem chega ao endpoint), `buckets`, `test`. Editar/apagar ligação = dono ou admin.
- **Por decisão do utilizador, não é possível apagar nem substituir ficheiros pelo PK**: não há acção de apagar e `s3_request` recusa `DELETE` e `POST ?delete`. Não reintroduzir sem pedido explícito.
- Espaço livre (topo do tab, um cartão por ligação): acção `usage` com cache em `s3_usage` (1 h; `refresh=1` recalcula). `s3_bucket_usage()` tenta primeiro `HEAD bucket?read-stats=true` (Ceph RGW: `X-RGW-Bytes-Used`, `X-RGW-Object-Count`, quotas `X-RGW-Quota-User-Size`/`X-RGW-Quota-Bucket-Size`); noutros S3 (ou com `root_prefix`) soma a listagem, ~8 s por pedido, guardando `cont_token` para o pedido seguinte continuar; o browser repete enquanto `pending` (ligações em paralelo, botões parar/continuar). Parcial com erro não fica `pending` (evita ciclo); o botão recalcular recomeça. Quota: `s3_connections.quota_bytes` (campo "Quota" na ligação, `s3_parse_size`) > quota da conta RGW > soma das quotas dos buckets; sem nenhuma, mostra só o ocupado. O S3 padrão não expõe espaço livre.
- UI: escolha de ligação/bucket, breadcrumb, filtro, upload de ficheiros/pastas (botões ou arrastar, fila com progresso via XHR), estado no hash `#s3=<id>&b=<bucket>&p=<prefixo>`.

### `aiimage.php` + `api/aiimage.php` + `assets/aiimage/` — AI Image (Infraestrutura)
Uma só entrada no menu do PK (Infraestrutura → AI Image); dentro, uma aplicação modular com barra lateral própria (não criar submenus no PK).

Arquitectura, contratos PK↔agente e revisão: `AIIMAGE_ARCHITECTURE.md`; implementado/previsto/validação pendente: `AIIMAGE_ROADMAP.md`. Testes: `tests/aiimage/run_all.sh` (agente ponta a ponta sem MySQL; `test_api_integration.py` precisa de `PK_TEST_DB_*` com uma BD de teste). Ao mudar tabelas sobe `AI_SCHEMA` em `api/aiimage.php` (as migrações só correm quando muda). Dados vindos dos agentes passam por `ai_norm_metrics`/`ai_norm_runtime` — campos novos têm de ser acrescentados lá.

**Interface** — `tabs/aiimage.php` (registo `$AIIMG_NAV` + barra lateral + área central + modal partilhado `#aiModal`) e `assets/aiimage/app/core.js` (router por hash `index.php?tab=aiimage#/<módulo>?param=…`, que sobrevive ao refresh; carrega `assets/aiimage/app/<módulo>.js` a pedido com `?v=filemtime`; `AIIMG.data` = `api/aiimage.php?action=list`, actualizado a cada 20 s com a página visível e sem modal aberto). Barra lateral recolhível (preferência em `localStorage['aiimg.sidebar']`); módulos com `collapse` recolhem-na ao entrar (Annotation Studio, Pipelines). Módulos com ficheiro: `overview`, `projects` (Projects), `datasets` (Dataset Manager), `servers` (emparelhamento, monitorização), `installations`, `jobs`, `storage` (MinIO partilhado), `updates` (Agent Updates). Os outros são placeholders "Em desenvolvimento" gerados pelo core a partir de `desc`.

**Como adicionar um módulo**
1. Em `tabs/aiimage.php`, `$AIIMG_NAV`: `'meu-id' => ['Rótulo', 'icone-bootstrap-icons', ['file' => true, 'collapse' => false, 'desc' => '…']]` na secção certa (WORKSPACE / INTELLIGENCE / INFRASTRUCTURE). Sem `'file' => true` (ou sem o ficheiro) fica placeholder.
2. Criar `assets/aiimage/app/meu-id.js`:
   ```js
   (function () {
     const A = window.AIIMG, esc = A.esc;
     let el = null;
     function render(container, data, params) {        // params = query do hash (#/meu-id?x=1)
       el = container.appendChild(document.createElement('div'));   // listeners neste div: o contentor é reutilizado
       onData(data);
     }
     function onData(d) { if (el) el.innerHTML = `<h4>…</h4>`; }   // opcional: chamado no polling
     A.register('meu-id', {render, onData, destroy() { el = null; }});
   })();
   ```
   Helpers: `A.api(action, body?, params?)` (POST com `X-PK-AIImage: 1`), `A.refresh()`, `A.go(id, params)`, `A.modal(título, html, 'sm'?)` → body, `A.closeModal()`, `A.esc`, `A.ago`, `A.dur`, `A.gb`, `A.bar`, `A.row`, `A.stateOf`, `A.server(id)`, `A.cmdBlock`; `[data-copy]` copia para a área de transferência. Links internos: `href="#/outro-modulo"`.
3. Dados/acções novos: acrescentar `case` em `api/aiimage.php` (web só com sessão PHP; acções de escrita em POST; verificar permissões com `ai_server(..., $manage)` / `ai_need_admin()`). Se o módulo precisar dos dados no `list`, acrescentar lá (é chamado a cada 20 s — manter barato).
4. Permissões: a entrada do PK continua a ser só `aiimage` (`tabs/admin.php`); restrições dentro da app fazem-se na API (o `list` devolve `is_admin`).

**Servidores e agente** — emparelhamento igual à Shell remota: pair_code 24 h → token `pka_…` (só sha256 em `aiimg_servers.token_hash`); instalador = bootstrap da última release aprovada (ou do disco, se não houver) com `__PK_API_URL__`/`__PK_PAIR_CODE__`/`__PK_DEVICE__`/`__PK_RUN_AS__`/`__PK_PUBKEY__`/`__PK_BUNDLE__` (os outros ficheiros da release, embebidos) preenchidos — continua a ser um só ficheiro. Web só com sessão PHP, POST com `X-PK-AIImage: 1`; todos vêem todos os servidores, gerir = dono ou admin; releases e pausa global = admins. Heartbeat `agent_poll` a cada 30 s (online < 90 s): `metrics` (CPU % por delta de `/proc/stat`, load, memória, disco, GPUs via `nvidia-smi`), `busy`, `jobs`, `release`, `events`. Recursos do servidor do PK (Overview, campo `pk_cpu` de `list`): `ai_pk_stats()` separa o load average (`/proc/loadavg`) do CPU efectivamente utilizado (diferença entre leituras de `/proc/stat`, agora + médias exactas de 1/5/15 min), e mostra memória disponível/swap, disco da pasta do PK e tráfego de rede (`/proc/net/dev`, sem lo/bridges/veth). As amostras ficam num JSON pequeno no tmp (`ai_stat_file()`, ≤ 1 escrita / 10 s, ≤ 20 min, sem MySQL nem processos extra); os heartbeats acrescentam amostras com `ai_pk_tick()` (só um `stat()` se a última tiver < 30 s). Teste: `tests/aiimage/test_pk_stats.php`.
- **Agente modular (2.1)**: `pk_aiimage_agent.py` é só o **bootstrap** (stdlib; caminhos, config/estado, emparelhamento, supervisor + rollback, módulos embebidos em `BUNDLE`, carregamento dos módulos) e as responsabilidades estão em `assets/aiimage/pkagent_*.py`: `comm` (heartbeat/despacho), `updates` (Ed25519, validação, instalação, saúde), `monitor`, `install` (systemd, `KillMode=process`), `tasks` (trabalhos em processos próprios), `storage` (`data/`), `models` (registo local), `packages` (pacotes do PK), `plugins` (correm sempre como trabalhos), `recipes` (Installation Manager), `djobs` (Job Manager), `executor` + `runner` (executor genérico), `objstore` (MinIO). Release = `pk_aiimage_agent.py`, `pk_aiimage_worker.py`, `pkmodel.py` e todos os `pkagent_*.py` de `assets/aiimage/` (`ai_agent_files()`; **um módulo novo com outro nome fica fora da release e o `--selftest` falha com ModuleNotFoundError** — acrescenta-o a `ai_agent_files()` e a `AI_REQUIRED`), com nomes **sem `/`** (a 2.0 recusa-os — não mudar). Sem dependências de IA. Novo módulo: criar `pkagent_<x>.py`, importá-lo em `pkagent_comm` (para o heartbeat/selftest) e normalizar os campos novos em `ai_norm_runtime`.
- **Inventário e recursos (2.2)**: `pkagent_inventory` (CPU, RAM, discos, SO, GPUs/VRAM/driver/CUDA via `pkagent_gpu` = NVML por ctypes ou `nvidia-smi`, Docker, NVIDIA Container Toolkit, Python/venv/conda/frameworks sem os importar), recolhido 1×/h. Heartbeat **delta**: partes lentas (`packages`, `plugins`, `storage`, `models`, `install`, `inventory`) só como `digests` e completas quando mudam; o PK guarda `digests_json`/`inventory_sha` e pede `resend`. Campo novo numa parte lenta → muda o digest sozinho; parte nova → acrescentar a `SLOW` (pkagent_comm) e `AI_SLOW` (api). Recursos: físicos (inventário), disponíveis (métricas), reservados (`busy.reserved`, de `worker run --gpus/--cpus/--mem/--vram`). Servidor: descrição (`notes`), `tags`, **modo de manutenção** (`server_maintenance`: worker recusa trabalhos sem `--force`, sem actualizações/pacotes automáticos).
- **Installation Manager (2.3)**: receitas declarativas em `assets/aiimage/recipes/<id>.json` (requires, params, depends, privileged, operations, steps, verify, recover), executadas por `pkagent_recipes.py`. **Nunca** acrescentar uma operação que execute comandos livres (shell, script, URL arbitrário): novas operações/verificações são código em `pkagent_recipes.py` (`OPS`/`CHECKS`, argumentos validados em `_concrete`) e em `AI_RECIPE_OPS`/`AI_RECIPE_CHECKS` no PHP. Drivers NVIDIA e kernel nunca (`FORBIDDEN_APT` / `AI_FORBIDDEN_APT`, também na simulação apt). Publicar = versão nova (imutável, assinada, `aiimg_recipes`); `aiimg_installs`: dry-run/verificação em fila logo; instalação exige dry-run ok (mesmos parâmetros, 24 h) + `install_approve` de um admin; um pedido de cada vez por servidor no heartbeat (`installs` / `install_ack`); corre como trabalho `install`. Teste: `tests/aiimage/test_recipes.py` (ferramentas simuladas em `fixtures/fake_sys.py`).
- **Job Manager distribuído (2.4)**: `aiimg_jobs` (UUID) + `aiimg_job_runs` (`run_id` por atribuição); o tipo é **sempre** um plugin de pacote assinado (`pacote.plugin`) — nunca acrescentar tipos que executem comandos livres. Tudo vai no heartbeat (`djobs`/`djobs_cap`/`djobs_reconnect` → `job_offers`/`job_cancel`/`job_abort`/`job_ack`), tratado por `ai_jobs_poll`; regras puras em `ai_job_spec`/`ai_job_match`/`ai_job_decide` (testadas em `tests/aiimage/test_jobs.php`). Só se aceitam relatórios da execução actual; transições condicionais (`WHERE status=? AND run_id <=> ?`); o agente (`pkagent_djobs.py`) grava o registo antes de arrancar, ignora run_ids conhecidos e **nunca** pára uma tarefa por falta de PK (o lease é só do lado do PK: `interrupted` + reconciliação).
- **Supervisão (PK schema 9, agente 2.6)**: métricas só agregadas (`aiimg_metrics`, um upsert por heartbeat; nunca gravar amostras brutas) com limpeza limitada no tempo (`ai_mon_turn`); alertas por chave única enquanto abertos (`ai_alerts_sync`); registos incrementais por offsets com `log_ack` (`ai_log_merge` — no SQL, a coluna de texto antes de `_total`, porque o MySQL avalia o SET da esquerda para a direita). Serviços: **lista fixa** em `pkagent_services.SERVICES`, serviços do sistema só com opt-in local (`allow_services` no `agent.json`) e só administradores no PK — nunca acrescentar nomes vindos do PK, argumentos ou comandos livres. Teste: `tests/aiimage/test_monitor.php`.
- **Projects (PK schema 11)**: lógica e acções em `api/aiimage_projects.php` (`ai_pj_api`, chamado por `api/aiimage.php` depois da sessão; SQL portável para `tests/aiimage/test_projects.php` correr em SQLite), página `assets/aiimage/app/projects.js`. Regras a manter: **todas** as acções verificam a capacidade no servidor com `ai_pj_need` (a interface só esconde botões); quem não pertence ao projecto recebe 404; papéis = admin do PK, proprietário, e por projecto gestor/investigador/anotador/consulta; os gestores só ajustam `AI_PJ_TUNABLE` para investigador/anotador/consulta; partilhar datasets/modelos é uma linha em `aiimg_project_refs` (nunca copiar ficheiros nem registos); apagar projectos/registos nunca apaga ficheiros no MinIO; operações relevantes e recusas vão para `aiimg_audit` (`ai_pj_audit`, também usado por `store_perms`). Projectos não dão acesso aos ficheiros: isso continua a ser das permissões por bucket do Storage.
- **Dataset Manager (PK schema 12)**: `api/aiimage_datasets.php` (`ai_ds_api`, chamado por `api/aiimage.php`; o PK injecta `put`/`head` do MinIO), página `assets/aiimage/app/datasets.js`, testes `tests/aiimage/test_datasets.php` (SQLite + MinIO simulado). Regras a manter: permissões do projecto de origem verificadas no servidor (`ai_ds_need`; `publish` para publicar); um dataset partilhado é só de leitura no destino; colecções só referenciam originais do `ai-raw` por SHA-256 (nunca copiar); splits são atributos em `aiimg_ds_members`; uma versão publicada nunca muda (nem os membros, nem o agrupamento dos itens que tem) e o manifesto em `ai-datasets/datasets/<id>/v<n>/manifest.jsonl` nunca é substituído (`If-None-Match`); o manifesto tem de se regenerar byte a byte da BD (`ai_ds_manifest_line` com ordem de campos fixa) e manter o formato que o agente prepara (`sha256`, `path`, `size`; cabeçalho sem `sha256`); nenhuma acção apaga ficheiros no MinIO.
- **Anotações (PK schema 13)**: formato interno único `pk-aiimage-annotation` 1.x especificado em `AIIMAGE_ANNOTATION_FORMAT.md`; validadores `api/aiimage_annotation_format.php` (PK) e `assets/aiimage/pk_annotation.py` (agentes/plugins, só stdlib) que **têm de concordar** (mesmos erros caminho+código e mesma forma canónica — `tests/aiimage/test_annotation_compat.py` sobre `tests/aiimage/fixtures/annotations/`); JSON Schema em `assets/aiimage/schemas/annotation-1.0.schema.json` (manter coerente); API `an_*` em `api/aiimage_annotations.php`. Regras a manter: coordenadas sempre em píxeis da imagem original; revisões imutáveis (nunca UPDATE do conteúdo nem DELETE; rejeitar = revisão com status `rejected`); autor das humanas, `created_at`, `review` e `derived_from` decididos no servidor; validar/rejeitar só com a capacidade `review`; máscaras PNG e RLE grandes no MinIO (`ai-datasets/annotations/masks/sha256/…`, endereçadas pelo conteúdo), nunca em base64 na BD; mudar a forma canónica (bytes de `golden-1.0.canonical.json`) ou o significado de um campo exige versão principal nova — numa 1.m só se acrescentam campos opcionais; campos desconhecidos de um 1.m mais recente preservam-se.
- **Importação/exportação de datasets (PK schema 14)**: plugins do pacote assinado `assets/aiimage/packages/pkio/` (`pkio.ds_import`, `pkio.ds_export`, só stdlib) executados pelo Job Manager; API `io_*` em `api/aiimage_io.php` (tabela `aiimg_io`). Por decisão do utilizador, **as classes originais nunca são alteradas automaticamente**: não renomear, fundir nem renumerar classes da origem ou da ontologia sem escolha explícita (conflito 409 → `class_map` ou `add_missing_classes`); `ext.source.class` guarda sempre a original; a renumeração YOLO (`yolo_remap`) só existe no ficheiro exportado. Originais imutáveis no `ai-raw`; credenciais S3 externas nunca saem do PK (só URLs pré-assinados). `packages/pkio/pk_annotation.py` é cópia de `assets/aiimage/pk_annotation.py` — mudar os dois juntos (o teste compara). Ver `AIIMAGE_ARCHITECTURE.md` §4.18. Envio de ZIP/TAR do browser só pelo PK (`io_upload_*`, multipart no MinIO feito pelo PK; o browser nunca recebe credenciais nem fala com o MinIO). Ver `AIIMAGE_ARCHITECTURE.md` §4.18.
- **Ontologias, cobertura e datasets agregados (PK schema 15)**: `api/aiimage_ontology.php` (`ont_*`, `map_*`, `cov_*`, `agg_*`), página `assets/aiimage/app/ontologies.js`. Por decisão do utilizador: **a ausência de anotação nunca é ausência de objectos** — sem registo de cobertura uma imagem sem anotações é "não anotada" (nunca negativa); só `cov_set` (uma pessoa) ou uma importação marcada explicitamente como exaustiva declaram classes ausentes ou "sem objectos", e a exportação para formatos sem "não anotada" (YOLO/VOC/LabelMe) só leva, por omissão, imagens totalmente conhecidas. **As anotações e classes originais preservam-se**: um agregado lê as origens por referência (sem copiar imagens nem anotações; ids prefixados e proveniência em `ext.pk_aggregate` só na leitura), não se retiram classes com anotações ou correspondências, e **as propostas de correspondência nunca se aplicam sem decisão humana** (nem por ids iguais). Ver `AIIMAGE_ARCHITECTURE.md` §4.19.
- **Imagens para o browser (PK schema 16)**: `api/aiimage_media.php` (`md_*`, entrega em `md_get`), pacote `assets/aiimage/packages/pkmedia` (plugin `pkmedia.prepare`, ambiente `pk-ai` da receita `pillow`), página `assets/aiimage/app/explorer.js` (Data Explorer). **Todo o processamento de imagens corre nos servidores emparelhados**; o PHP só transmite em blocos (nunca uma imagem inteira em memória). A cache é do PK (`aiimg_media`: original + variante + receita): não pedir de novo o que está pronto, em fila ou não aplicável. O browser nunca fala com os servidores de processamento; com o MinIO só por URL assinado com uma **chave só de leitura própria** (nunca a do PK) e se o administrador escolher esse modo; por omissão o PK transmite (ou o nginx, com `X-Accel-Redirect`). Permissões verificadas em cada `md_get`. Ver `AIIMAGE_ARCHITECTURE.md` §4.20.
- **Annotation Studio (PK schema 19)**: `api/aiimage_studio.php` (`as_*`) + `assets/aiimage/app/annotation.js` (Konva.js do jsdelivr). Coordenadas sempre em píxeis da imagem original. Concorrência pelo estado da imagem (conflito, nunca sobrescrever em silêncio) e pela revisão de cada anotação. Retirar = revisão `rejected` (as próprias com «anotar», as dos outros só com «rever» via `an_review`). Imagem vazia = cobertura «verificada sem objectos». 2.ª versão: polígonos/vértices/buracos, caixas orientadas, pontos-chave, pincel/borracha em máscaras de instância e mapa semântico (`annotation_raster.js`, rasters esparsos), unir/separar, camadas, tiles; máscaras do MinIO só pelo PK (`as_mask`); sem modelos de IA. Testes da interface: `tests/aiimage/test_ui.py` (Chrome sem janela). Ver `AIIMAGE_ARCHITECTURE.md` §4.23.
- **Data Explorer (PK schema 18)**: `api/aiimage_explorer.php` (`ex_*`) + `assets/aiimage/app/explorer.js`. Sem FiftyOne. O PK só filtra/regista/serve; trabalho pesado (derivados, embeddings, lotes) nos servidores por plugins assinados. Filtros sempre no servidor (acções sobre «todas» recalculam o filtro). Tags = etiquetas de trabalho (não alteram anotações/classes). Subconjuntos = agregados por referência, só de versões publicadas ou colecções. Ausência de anotação nunca é «sem objectos». Ver `AIIMAGE_ARCHITECTURE.md` §4.22.
- **Contexto de trabalho (PK schema 17)**: `api/aiimage_context.php` (`ctx_get`/`ctx_save`, tabela `aiimg_user_prefs`) e a barra de contexto do `core.js` (módulos com `'ctx' => true` em `tabs/aiimage.php`; URL `p`, `ds`, `dv`, `srv`). **O PK revalida o contexto em cada leitura** (permissões e disponibilidade) e retira o que deixou de ser acessível sem revelar nomes; o contexto nunca substitui as verificações de cada acção. Módulos novos que dependem de projecto/dataset/versão/servidor devem ler `A.ctx` (e `A.ctxServer()`), chamar `A.ctxFollow` quando abrem outro recurso e não usar `p`/`ds`/`dv`/`srv` como parâmetros próprios. Não mexer no menu principal do Pikachu. Ver `AIIMAGE_ARCHITECTURE.md` §4.21.
- **Fluxo colaborativo de anotação e revisão (PK schema 20)**: `api/aiimage_workflow.php` (`wf_*`, tabelas `aiimg_wf_tasks|items|events|comments`), módulo `assets/aiimage/app/tasks.js` (Tasks & Review) e biblioteca partilhada `tasks_lib.js` (`AIIMG_WF`, carregada com `await A.wf()`), integrada em Datasets (progresso/qualidade, publicação com prontidão), Data Explorer (Criar tarefa, filtros por estado do fluxo, estado no visualizador) e Annotation Studio (barra `#asWf`). Regras a manter: criar/atribuir/decidir/actualizar exigem a capacidade `review`, anotar/submeter/comentar `annotate` (verificado no servidor); uma imagem só está numa tarefa aberta de cada dataset; os estados `unlabelled`/`in_progress`/`proposed` são **calculados** das anotações (`ai_wf_auto`), `review`/`approved`/`rejected` são decisões de pessoas (UPDATE condicional por estado, histórico em `aiimg_wf_events`); **aprovar nunca valida propostas automáticas em silêncio** (bloqueia, a não ser `reject_proposals`) e quem só anota nunca valida (adopta a proposta como sua via `an_put`; `retract_proposals` só para rejeitar propostas); devolver exige nota; `four_eyes` impede decidir sobre as próprias imagens; gravar no Studio reabre imagens em revisão/aprovadas/devolvidas (`ai_wf_touch`); criou/corrigiu/validou deriva das revisões imutáveis (`ai_wf_provenance`, nada se apaga); comparação humanas↔automáticas por IoU de caixas (`ai_wf_match`). `wf_publish` verifica `ai_wf_ready` (bloqueios: imagens por aprovar em tarefas abertas, propostas por decidir; `strict`: anotações por validar/imagens não anotadas) antes de chamar `ds_publish`, e o manifesto leva o resumo `review` (`complete` calculado no servidor, nunca vindo do cliente); `ds_publish` directo continua a existir sem esse gate. Testes: `tests/aiimage/test_workflow.php` (não corridos ainda: sem PHP na máquina de desenvolvimento).
- **Model Registry + Model Runtime (PK schema 22, agente 2.8)**: registo em `api/aiimage_models.php` (`mr_*`, tabelas `aiimg_mr_models|versions|cmds|server`), página `assets/aiimage/app/models.js`; runtime no agente em `pkagent_modelrt.py` (+ `pkagent_modelserver.py`, o servidor que corre **dentro** do ambiente do modelo, e `pkmodel.py`, o SDK comum `ModelPlugin`: `load(ctx)`/`predict(task, inputs, ctx)`/`unload()`/`memory()`/`healthcheck()`, esquemas `norm_schema`/`validate`). Regras a manter: o manifesto (id, versão, licença SPDX, origem, pesos com sha256/tamanho/`ai-models/<chave>`, `entry{package,module,class}`, `runtime` python|venv|docker, dependências informativas, `requirements` GPU/VRAM/RAM/CPU, tarefas, `io` por tarefa, `params`, `policy`) é **assinado** pelo PK ao aprovar (Ed25519, produto `pk-aiimage-model`, imutável; mudar = versão nova) e o agente só o aceita verificado; **o código do modelo vem sempre de um pacote assinado** já instalado (`entry.package`, adaptador `pkmodel.ModelPlugin`) — o PK nunca envia código, comandos, URLs ou opções do `docker run`, e o agente base não leva dependências de IA (as do modelo ficam no venv/imagem; o pip é do Installation Manager); a validação do manifesto está **duplicada** em `ai_mr_norm_manifest` (PHP) e `pkagent_modelrt.norm_manifest` (Python) — mudar uma obriga a mudar a outra; pesos só do MinIO (download com a cache por SHA-256 do `pkagent_objstore`, nunca substituídos nem apagados; remover apaga só os ficheiros locais); instalar/verificar/actualizar/carregar/descarregar/remover/importar/política = dono do servidor ou admin, inferir = admin, dono ou membro de projecto (gestor/investigador), definir/aprovar/retirar = admin; resultados de inferência só os vê quem pediu, o dono do servidor e os admins. Pedidos PK→agente pelo heartbeat (`model_cmds`/`model_ack`, feature `modelrt`, relatório `modelrt`; reenvio até 3×). Cada modelo carregado é um trabalho do `pkagent_tasks` (kind `other`, `meta.model`) com reserva de GPU/VRAM/CPU/RAM; **a VRAM é sempre por GPU** (nunca somada); protocolo por ficheiros em `workdir` (`req/`→`res/`, `status.json`). Políticas: inactividade, `keep_loaded`/fixar, `max_requests`, `max_rss_mb`, erros seguidos, orçamento de VRAM por servidor (`mr_server_set`), despejo LRU por falta de VRAM (nunca fixados nem com pedidos em curso), reinício após falha com disjuntor (3 em 10 min), sem sinal de vida >30 s → terminado. Servidores de modelo **não contam como «ocupado»** em `busy_info` (não adiam actualizações do agente). Imagens de entrada só por `{"sha256"}` do `ai-raw` (nunca caminhos locais). Testes: `tests/aiimage/test_modelrt.py` (processos reais, MinIO simulado), `tests/aiimage/test_models.php` (SQLite; **não corrido ainda: sem PHP na máquina de desenvolvimento**). Pacote de exemplo/teste: `assets/aiimage/packages/pkmodels_demo`. Ver `AIIMAGE_ARCHITECTURE.md` §4.24.
- **Embeddings DINOv3, índices FAISS e pesquisa visual (PK schema 23)**: pacote assinado `assets/aiimage/packages/pkdino` (plugins `pkdino.embed|index|analyze` + adaptador `adapters.Dinov3(ModelPlugin)` para o Model Runtime; manifestos de exemplo em `models/`; receita `recipes/dinov3.json` = transformers + faiss-cpu + numpy no ambiente `pk-ai`), API `api/aiimage_embeddings.php` (`emb_*`, tabelas `aiimg_emb_runs|indexes|versions|analyses`), UI em `assets/aiimage/app/explorer_vis.js` (lib do Data Explorer: botão «Pesquisa visual», «visual» no visualizador, ícone por anotação = «objectos semelhantes», também noutros datasets). Regras a manter: **o PK nunca calcula vectores nem pesquisa** — só gera pedidos (`items.jsonl` com imagens e caixas das anotações correntes não rejeitadas), cria trabalhos do Job Manager e lê `result.json`; embeddings/índices vivem em `ai-derived/emb/runs|indexes|analyses/<uuid>/…` (versões de índice imutáveis, `If-None-Match`, nada se apaga); cada embedding regista modelo, versão, parâmetros (`run.json` + `config_json`), imagem (sha256), região/anotação e execução (`meta-*.jsonl`); só se juntam execuções do mesmo espaço vectorial (`ai_emb_space_key`, validado também em `vindex.same_embedding_space`); **acesso**: pesquisa devolve só itens de execuções de projectos que o utilizador vê (`allowed_runs` aplicado no plugin e outra vez em `ai_emb_filter_result`), duplicados/clusters/outliers exigem acesso a todas as origens, consultas por imagem exigem acesso ao dataset; o backend `fake` do plugin só existe com `PK_DINO_ALLOW_FAKE=1` (testes) e é recusado pelo PK; sem FAISS (receita não instalada) a pesquisa é exacta (`flat`). **Licença**: os pesos DINOv3 (DINOv3 License, Meta) nunca são redistribuídos pelo pacote nem pelo PK — o administrador obtém-nos aceitando a licença, importa-os para `ai-models` e aprova o manifesto (aprovar = aceitar a licença; `commercial` desconhecido → `null`); ver `packages/pkdino/LICENSE_NOTICE.md`. Layout de saída do modelo (CLS + registos + patches) assumido e verificado em execução (recusa se o nº de tokens não bate). Pesquisas interactivas são trabalhos (latência de ~1 heartbeat). **Envio de pesos pelo browser**: `mr_upload_start` (só admins; `api/aiimage_io.php`, partes e conclusão = `io_upload_part`/`io_upload_done`) envia ficheiros para `ai-models/models/<id>/<versão>/<nome>` pelo PK; nunca substitui um objecto (409 → versão nova); o SHA-256 do ficheiro inteiro calcula-o o browser (`models_upload.js`, SHA-256 incremental, verificado contra Web Crypto) e o agente volta a conferi-lo ao instalar. Models → «Enviar pesos do computador» e o guia DINOv3 usam-no e abrem o manifesto com `weights` preenchido; o servidor GPU descarrega do MinIO ao «Instalar». **Mapa de embeddings (schema 24)**: plugin `pkdino.project` (`projection.py`: PCA — numpy ou Python puro — ou UMAP se `umap-learn` existir, sem alternativa silenciosa; clusters k-means, outliers por z robusto, suspeitas de classe errada por votação dos vizinhos e semelhança entre centróides de classe, tudo calculado no servidor) → `projection.json` em colunas (`pkdino-projection/1`) em `ai-derived/emb/projections/<uuid>/out/`; `emb_project` cria uma **versão nova imutável** (`aiimg_emb_projections`, `rev` por versão de índice), `emb_projection_data` transmite o ficheiro **sem o decodificar no PK**; exige acesso a todas as origens do índice (como clusters/outliers). Os atributos origem/estado/confiança/modelo são o **instantâneo** do momento dos embeddings (`emb_run_create` passa-os dos registos de anotação). UI: `assets/aiimage/app/explorer_proj.js` (Apache ECharts 5.5.1 do jsDelivr; colorir por classe/dataset/origem/modelo/estado/tipo/execução/suspeita/cluster/confiança/outlier; selecção por rectângulo/laço; abas Selecção/Clusters/Outliers/Classes suspeitas/Classes parecidas). **A selecção de pontos nunca altera anotações nem classes**: «Usar na grelha»/«Criar subconjunto»/«Criar tarefa de revisão» passam as imagens (só as do dataset aberto) para a selecção do Explorer e reutilizam `ex_subset` e `WF.createTask` (com as suas permissões). Testes: `tests/aiimage/test_dino.py` (backend de teste, sem torch/FAISS), `tests/aiimage/test_embeddings.php` (regras puras; **não corrido: sem PHP na máquina de desenvolvimento**).
- **SAM 3 — segmentação assistida (PK schema 25)**: pacote assinado `assets/aiimage/packages/pksam3` (`sam3_core.py` = prompts, RLE, cache LRU de embeddings, sessões, cancelamento cooperativo, estatísticas p50/p95, conversão para `pk-aiimage-annotation`, backends `transformers` (por omissão: `Sam3Model` texto/exemplos + `Sam3TrackerModel` cliques/caixa) e `official` (repositório `sam3`: só texto, exemplos se a versão expuser `add_geometric_prompt`); `adapters.Sam3` = adaptador do Model Runtime com tarefas `segment|segment_batch|session` e `max_concurrency` 2 para o cancelar não esperar pela GPU; plugin `pksam3.batch` = lotes grandes do Job Manager com retoma, `proposals-NNNNN.jsonl`), manifesto de exemplo `models/sam3.json`, receita `recipes/sam3.json`, API `api/aiimage_sam3.php` (`sam_*`, tabelas `aiimg_sam_runs|policy|batches`), UI `assets/aiimage/app/annotation_assist.js` (ferramenta «SAM 3», tecla S, do Annotation Studio) e `models_sam3.js` (manifesto, desempenho, medição, política, lote; botões em Models). **Licença** («SAM License» da Meta, 19/11/2025): pesos nunca redistribuídos; acesso com aprovação no Hugging Face; uso comercial **não referido** → `commercial: null`; aprovar o manifesto = aceitar a licença (`packages/pksam3/LICENSE_NOTICE.md`). VRAM, versão mínima do transformers e ficheiros de pesos **não vêm indicados** nas páginas oficiais: medem-se (Models → Desempenho SAM 3). Regras a manter: **tudo o que o modelo produz é proposta** (origin `model`, status `pending`); o PK decide origin/status/autor/revisão (`ai_sam_sanitize`, nunca confia no agente), revalida cada máscara com o validador do formato e só grava por `an_put`; a pré-visualização no Studio não grava nada — `sam_commit` grava as escolhidas (só quem pediu, com «anotar»); **validar automaticamente só com uma política explícita por dataset** (`sam_policy_set`, exige «rever», registada com quem a definiu e auditada; aplica-se como esse utilizador e só se ele ainda puder rever; confiança mínima ≥ 0,5; classes opcionais; propostas sem confiança nunca); corrigir = as ferramentas normais do Studio (revisão nova com `derived_from`). O PK nunca corre o modelo (inferência por `mr_cmd infer` com imagens só por `sha256` do `ai-raw`; lotes por Job Manager); a VRAM é por GPU; a cache de embeddings vive no processo do modelo (por imagem, dentro de uma sessão `u<uid>-<id>` com TTL) e é despejada por pressão de VRAM (`vram_limit_mb`) sem tocar nas sessões abertas; o resultado de cada pedido cabe em 150 kB (as de menor confiança saem, `dropped`) — para muitas instâncias usa o lote. Cancelar: `sam_cancel` (pedido ainda em fila → cancela-o; em curso → tarefa `session`/`cancel` com o `request_id`, parando entre prompts). Métricas por servidor/modelo (`sam_metrics`: p50/p95 de total/embedding/prompt/ponta-a-ponta, cache, arranques a frio, VRAM de pico) a partir de `aiimg_sam_runs` (execuções reais + medições «bench» do Studio). Testes: `tests/aiimage/test_sam3.py` (backend de teste `PK_SAM3_ALLOW_FAKE=1`, sem torch) e `test_sam3.php` (**não corrido: sem PHP na máquina de desenvolvimento**). **Não validado em GPU real**: os nomes das classes/chamadas do `transformers`/`sam3` seguem a documentação oficial lida, mas a primeira execução num servidor tem de confirmar (o `session info` e Desempenho mostram backend, tipos de prompt suportados e VRAM).
- **Grounding DINO — detecção open-vocabulary (PK schema 26)**: pacote assinado `assets/aiimage/packages/pkgrounding` (`gd_core.py` = frases→legenda «a. b.», NMS por classe, conversão para `type: bbox` `origin: model` `status: pending` com `model{name:grounding-dino,version,ref,run_id}`, `confidence`, `attributes{gd_prompt,gd_phrase}`, `ext.grounding{limiares,nms_iou,backend}`; backends `transformers` (por omissão), `official` e `fake` só com `PK_GD_ALLOW_FAKE=1`; `adapters.GroundingDino` = Model Runtime, tarefas `detect|detect_batch|session`; `gd_batch.py` = plugin `pkgrounding.batch` do Job Manager, `pkgrounding-batch/1`), API `api/aiimage_grounding.php` (`gd_*`, tabelas `aiimg_gd_runs|batches`), UI `assets/aiimage/app/annotation_ground.js` (ferramenta «Grounding DINO», tecla G) e `models_grounding.js`. Código Apache-2.0; pesos HF apache-2.0 mas os `.pth` do GitHub sem licença separada → `commercial: null`; pesos nunca redistribuídos (`LICENSE_NOTICE.md`). Regras a manter: **tudo o que o modelo produz é proposta automática** separada das anotações humanas validadas — **não existe política de validação automática** para o Grounding DINO (só uma pessoa com «rever» valida); o PK decide origin/status/modelo (`ai_gd_sanitize`, nunca confia no agente) e revalida cada caixa com o validador do formato, só grava por `an_put`; cada previsão regista modelo, versão, prompt, parâmetros e confiança; `gd_to_sam` usa as caixas escolhidas (≤ 16) como prompts `box` de um pedido SAM 3 normal (mesmas permissões, resultado também proposta); filtro «origem» do Studio (`view.src`) separa propostas automáticas (origin model + pending) das humanas/validadas; o PK nunca corre o modelo. Teste: `tests/aiimage/test_grounding.py` (sem torch) e `test_grounding.php` (**não corrido: sem PHP na máquina de desenvolvimento**). **Não validado em GPU real** (nomes de classes/argumentos do transformers e conversão de caixas do backend `official` a confirmar na 1.ª execução).
- **Armazenamento MinIO (PK schema 10, agente 2.7)**: uma instância partilhada; regras em `api/aiimage_store.php` (puro, testado em `tests/aiimage/test_store.php` e `test_store_e2e.py`), acções `store_*` + `agent_store` em `api/aiimage.php`, agente em `pkagent_objstore.py`. Regras a manter: as credenciais do MinIO **nunca** vão para o browser nem para os agentes (só URLs pré-assinados de curta duração, com o checksum SHA-256 assinado); o PK **nunca** apaga nem substitui objectos (sem DELETE; chave existente só com o mesmo SHA-256); `ai-raw` é endereçado pelo conteúdo (`sha256/<aa>/<bb>/<sha256>`) e imutável — resultados de tarefas nunca vão para lá; dados grandes vão directamente entre o agente e o MinIO (o PK só faz download ≤ 256 MB no explorador). Permissões por utilizador × bucket (`aiimg_store_perms`), pedidos de agentes com as do criador da tarefa ou do dono do servidor. Disposição física: 5 buckets ou, com `bucket`/`prefix` na configuração, um bucket existente com as 5 pastas `<bucket>/<prefix>/ai-raw/…` — **todos** os pedidos a objectos passam por `ai_st_s3`/`ai_st_presign(_h)`/`ai_st_list` (nunca `s3_request` directo com um bucket lógico); o resto do PK e os agentes só conhecem os nomes lógicos.
- **Escalonador (PK, schema 8)**:- **Escalonador (PK, schema 8)**: funções puras `ai_sched_*` em `api/aiimage.php` (testadas em `tests/aiimage/test_sched.php`); o plano corre no heartbeat (`ai_jobs_poll`) contra `aiimg_servers.sched_json` de todos os servidores. Regras a manter: a VRAM é **sempre por GPU de um só servidor** (nunca somar memória de GPUs ou servidores); o escalonador **nunca** interrompe treinos nem lotes sem `preemptible` — só suspende lotes interrompíveis para interactivas, e eles voltam à fila com `recover_of`; sem Kubernetes/Ray nem processo de fundo no PK.
- **Executor genérico (2.5)**: `pkagent_executor.py` (validação do manifesto e dos parâmetros, ambientes `python` / `venv` / `docker`, reserva + admissão de recursos) e `pkagent_runner.py` (corre o plugin no processo do trabalho; **só biblioteca padrão**, porque corre também no venv e no contentor). O comando é **sempre** `<python> -I pkagent_runner.py <spec>` — nunca acrescentar um runtime, campo de manifesto ou parâmetro que permita escolher o comando, o interpretador fora de `python3[.X]`, ou opções arbitrárias do `docker run`. Campos do manifesto (`runtime`, `venv`, `docker`, `params`, `additional_params`, `resources`, `timeout`) validados em **dois sítios com as mesmas regras**: `ai_plugin_spec`/`ai_param_check` (PHP, verificação obrigatória do pacote + `job_create`) e `norm_plugin`/`validate` (agente) — mudar um obriga a mudar o outro. `pkagent_tasks`: monitor + shim por trabalho (stdout/stderr, `##pk-progress`, timeout, cancelamento, limites, identificação `{pid, start, boot}`), `recover()` no arranque e a cada minuto; um SIGTERM ao monitor sem `cancel_requested` não pára o trabalho. Teste: `tests/aiimage/test_executor.py` (pacote de demonstração `pkdemo`).
- **Pacotes** (`assets/aiimage/packages/<nome>/package.json` + ficheiros; `aiimg_packages`/`aiimg_package_files`): Agent Updates → Criar pacote (versão nova, manifesto `pk-aiimage-package` assinado com a mesma chave) → Aprovar → oferecido no heartbeat aos agentes com `features: ["packages"]`; o agente instala em `packages/<nome>/<versão>/` sem reiniciar; Retirar → desactivado; Reactivar (releases e pacotes retirados) → volta a rascunho com o mesmo conteúdo, a aprovar de novo. Plugins declarados em `package.json` (`plugins: {id: {module, function, kind, description, runtime?, params?, resources?, timeout?}}`) → `pk_aiimage_worker.py plugin <pacote>.<id> --params JSON`. Exemplos: `imgtools`, `pkdemo` (demonstração do executor).
- Supervisor/filho: **supervisor** (`--run`, o que o systemd arranca, em `~/.local/share/pk-aiimage/pk_aiimage_agent.py`) + **agente de comunicação** (`--agent`, processo filho, a partir de `releases/<versão>/`; `current` → release actual). Estado em `~/.config/pk-aiimage/state.json` (current/previous/pending/failed/deferred/events, com `flock`). **Worker** (`pk_aiimage_worker.py`, mesma release): `run --name X --kind train|infer -- cmd` lança o trabalho em sessão própria (duplo fork; não é filho do agente nem do serviço), regista em `jobs/<id>.json|log`; o agente só lê esses ficheiros.
- **Releases** (`aiimg_releases` + `aiimg_release_files`, conteúdo imutável na BD): "Criar release" lê os ficheiros de `ai_agent_files()`, exige `VERSION` maior que todas as existentes **e que passem as verificações obrigatórias** (`ai_release_checks`: ficheiros base presentes, nomes planos, texto completo sem conflitos, nenhum ficheiro alterado há < 10 s, VERSION, placeholders, `--selftest` real num tmp isolado quando há python3 no PK; resultado em `checks_json`; falha → 422 e nada é criado — pacotes: `ai_package_checks`). Testar/aprovar revalida assinatura e sha256 do que está na BD (`ai_stored_problem`); o instalador só usa ficheiros do disco se ainda não houver release aprovada e eles passarem nas verificações; o PK não oferece releases/pacotes incompatíveis com o Python/versão reportados (`ai_compat_problem`). Teste: `tests/aiimage/test_release_checks.php`. Depois, gera o manifesto `{product, schema, version, entry, created_at, files[{name,sha256,size}], requires{python,platform,min_free_mb}}` (`REQUIRES_*` lidos do agente) e assina-o com Ed25519 (sodium). Chave privada: `PK_AIIMAGE_SIGNING_KEY` (config.php, base64 de 64 bytes) ou `files/aiimage/signing.php` (gerada na 1.ª utilização, fora do git — **guardar cópia**: se se perder, os agentes só aceitam releases novas depois de re-emparelhados). O agente fixa a chave pública no `pair`/instalador (`agent.json: release_pubkey`) e verifica em Python puro (RFC 8032, sem pacotes).
- Fluxo: draft → `release_test` (canário: só esse servidor a recebe) → `release_approve` (exige `test_ok` ou `force`; `urgent` opcional) → todos os servidores não suspensos → `release_retire` (voltam à aprovada anterior). Pausa global `aiimg_settings.updates_paused`, por servidor `updates_paused`. Alvo de cada servidor: `ai_target()`; oferecido quando `manifest_sha` ≠ `release_sha` reportado.
- No agente: verifica assinatura, produto/versão, requisitos, sha256 + tamanho + `compile()` de cada ficheiro, `--selftest` da release nova; instala em `releases/.new-*` → `rename` para `releases/<v>` (atómico), marca `pending` e sai com 75; o supervisor arranca-a; o 1.º heartbeat com sucesso + selftest confirma (`healthy`, promove o supervisor estável, guarda a anterior para rollback). **Rollback automático**: sem confirmação em 300 s, 2 arranques falhados, ou a release actual terminar 3× em 10 min → volta à anterior e marca a versão `failed` (não repete até "Tentar de novo" → `clear_failed`). Actualização normal **adiada** enquanto houver trabalhos do worker ou processos na GPU; `urgent` instala na mesma sem terminar esses processos.
- Histórico por servidor: eventos do agente (`installed`, `healthy`, `rollback`, `failed`, `deferred`, `adopted`, `crash`, `pkginstalled`, `pkgfailed`, `pkgremoved`) + do PK (`paired`, `test`, `paused`, `resumed`, `retry`, `revoked`) em `aiimg_history` (dedupe por `eid`; o PK devolve `ack_events`). Eventos `healthy`/`failed`/`rollback`/`deferred` do canário actualizam `test_ok`/`test_result`.
- **Compatibilidade 1.0**: agentes sem `proto` recebem a release alvo pelo canal antigo (`update{version, sha256}` → `agent_update` com placeholders preenchidos); a 2.x arranca como supervisor, regista-se (`adopted`, mesmo token/config) e o PK reenvia-lhe a release assinada. Editar os ficheiros em `assets/aiimage/` já **não** actualiza os servidores: é preciso criar e aprovar uma release (sobe `VERSION`).

### `publication_venues.php` — Onde Publicar (submenu "Research")
Menu "Research" = `research_ideas` + `publication_venues`. Tabela `publication_venues` (criada inline): type ENUM(journal, conference, special_issue, workshop), name/acronym/publisher/url, ranking (Q1–Q4 ou A*/A/B/C, texto livre), impact_factor, open_access, location/country/event_start/event_end (só conferências/workshops), abstract/submission/notification/camera_ready, topics, notes, created_by. POST com `pv_action` = save|delete e PRG para `?tab=publication_venues&msg=`. Filtro por tipo, pesquisa e ordenação (deadline, nome, ranking, IF, evento, local, recentes) feitos no cliente sobre `data-*` das linhas; preferências em localStorage `pv_prefs`. Quem tem `research_ideas` em `user_tab_access` vê também esta página (index.php).

---

### Chat — `tabs/chat.php` + `api/chat.php` + `assets/chat/pkchat.{js,css}`
Chat estilo Teams. Canais = sprints, protótipos e leads; membros = `responsavel_id` + `sprint_members` / `prototype_members` / `lead_members` (admins acedem a tudo). Entidade fechada → canal arquivado (só leitura), histórico mantém-se.
- `api/chat.php`: autentica por sessão (web) ou `Authorization: Bearer <token>` (PWA). Acções GET `channels|unread|messages|poll|members|pinned|files|search|file|export`, POST `send|edit|delete|react|pin|read|typing`. Tabelas criadas inline: `chat_messages`, `chat_attachments`, `chat_reactions`, `chat_reads`, `chat_typing`. Ficheiros em `files/chat/YYYYMM/` (servidos só via `?action=file`, com `.htaccess` deny).
- `assets/chat/pkchat.js`: widget partilhado — `PKChat.mount(el, {api, token, mode:'full'|'embedded', channel, theme})` e `PKChat.watchUnread(...)`. Polling adaptativo: 1 s com conversa activa (mensagem ou "a escrever" no último minuto), 3 s normal, 15 s em segundo plano; após enviar faz poll imediato (`kickPoll`).
- Secção "Conversa da equipa" no fim de sprint/protótipo/lead via `tabs/chat_embed.php` → `pk_chat_embed($type, $id, $closed)`.
- PWA: botão 💬 no cabeçalho + 💬 nas linhas de sprints/leads; carrega `../assets/chat/pkchat.*` (pré-cache no `sw.js`).
- **Web Push** (notificações com a app fechada): chaves VAPID geradas e guardadas em `chat_push_config`; subscrições em `chat_push_subs`. Cada `send` faz push **sem payload** aos membros (`chat_push_users`, curl_multi, depois de responder ao cliente). O `sw.js` recebe o push, chama `POST ?action=push_inbox {endpoint}` (o endpoint identifica o utilizador) e mostra a notificação; o URL da API está na cache `pk-chat-cfg`. Requer HTTPS e extensões `openssl` + `curl`. iPhone: só com a PWA instalada no ecrã principal (iOS 16.4+).
- Som: Web Audio em `pkchat.js` (`PKChat.ding`); preferência em `localStorage.pkchat_sound`.
- Badge no ícone da app (Badging API): `chatSetAppBadge` em `PWA/app.js` (a partir do contador de não lidas) e `navigator.setAppBadge(unread_total)` no `sw.js` ao receber push. Funciona em PWA instalada no Windows/macOS/ChromeOS (Chrome/Edge) e iOS 16.4+; no Android o launcher mostra ponto/contagem a partir das notificações.
- Lab Chat (canal `lab:1`): cada mensagem tem `topic_id` → `lab_issues` (obrigatório ao enviar). A API devolve `topic_title`; `topics` lista abertos + fechados que já têm mensagens (`closed`); `set_topic` (POST, autor ou admin) muda o assunto. No widget: etiqueta 🏷️ clicável em cada mensagem (filtra), "🏷️ Mudar assunto" no menu ⋯, e com filtro activo o poll ignora mensagens de outros assuntos.
- Filtros da lista de canais (cabeçalho da barra lateral, ao lado de 🔊🔔): 🔵 só canais com mensagens por ler, @ só canais com menções por ler (`c.mentions`). São interruptores (clicar no activo volta a "todos"); o canal aberto nunca desaparece; preferência em `localStorage.pkchat_list_mode`.
- Visualizador de anexos: `.md/.markdown` (marked@12 + DOMPurify@3, carregados do jsDelivr só ao abrir o 1.º .md; `ALLOW_DATA_ATTR:false` para o ficheiro não injectar `data-act`), `.txt/.log` (texto), `.json` (formatado) e `.csv` (tabela, até 2000 linhas) e `.pdf` (PDF.js 3.11 do jsDelivr, `isEvalSupported:false`, páginas em canvas desenhadas/libertadas por IntersectionObserver, zoom −/+, até 40 MB) abrem numa janela dentro do chat, com botões "texto original" e descarregar. Acima de 2 MB ou outros tipos → download. Sem alterações na API (lê o ficheiro via `file` como blob).
- Canal `phd` (Doutoramentos, 🎓): `channel_id` = `user_id` do doutorando (`phd_info.user_id`). Membros = doutorando + `phd_members` (co-orientadores escolhidos dos utilizadores do PK, em phd_kanban → Editar); admins também acedem. `phd_info.ativo = 0` → canal fechado (arquivado, só leitura). O seletor de phd_kanban mostra só os doutoramentos ativos (interruptor "Mostrar todos" → `&all=1`). O chat é embebido no fim de `tabs/phd_kanban.php` via `pk_chat_embed('phd', $selected_user, !$phd_is_active)`. A pesquisa global (`tabs/links.php`) também cobre estes canais.
- "🔵 Marcar como não lida" (menu ⋯ de mensagens de outros): `mark_unread` (POST, `message_id`) põe `chat_reads.last_read_id` = id da mensagem anterior do canal (sem GREATEST). No widget, `S.holdRead` impede o `markRead()` automático até mudar de canal ou enviar uma mensagem.
- Vídeo/áudio nos anexos (mp4/m4v/webm/mov/ogv, mp3/m4a/aac/wav/ogg/opus): botão ▶ abre um leitor `<video>/<audio>` dentro da mensagem (blob com o MIME certo, porque a API envia octet-stream; funciona com token na PWA). `S.media` guarda os leitores abertos e `renderMessages()` re-insere os elementos vivos no mesmo ciclo, por isso a reprodução não pára quando chegam mensagens. Na vista "Ficheiros" abrem no visualizador.
- Versão da PWA: subir em conjunto `?v=` no `index.html`, `CACHE`/`V` no `sw.js` e `APP_VER` no `app.js`.

---

## Notas de ambiente

- **PWA / Android Chrome**: nunca usar `window.location.reload()` para forçar update de SW. Usar navegação com `?_sw=timestamp`.
- **PHP sem binário local**: não é possível validar sintaxe PHP com `php -l` na máquina de desenvolvimento.
- **Credenciais**: `config.php` não está no repositório. O schema está em `setup_database.php`.
