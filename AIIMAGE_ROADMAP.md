# AI Image — roadmap

Arquitectura e contratos: [AIIMAGE_ARCHITECTURE.md](AIIMAGE_ARCHITECTURE.md). Estado em 2026-12-16.

## Implementado

### Aplicação (Infraestrutura → AI Image)
- [x] Uma só entrada no menu do PK; barra lateral interna recolhível (WORKSPACE / INTELLIGENCE / INFRASTRUCTURE)
- [x] Navegação por hash sem recarregar o PK, secção mantida após refresh, carregamento a pedido dos módulos
- [x] **Overview** — servidores (online/offline/por emparelhar), GPUs (uso, VRAM), trabalhos, estado dos agentes, CPU 1/5/15 min e memória do servidor do PK
- [x] **Servers** — emparelhamento (instalador de uso único), monitorização (CPU, load, memória, disco, GPUs NVIDIA, ocupação), editar, re-emparelhar, revogar, remover
- [x] **Installations** — Installation Manager (receitas, estado por servidor, dry-run, pedidos, aprovação, progresso, logs, recuperação) + versão do agente, release, serviço e pacotes por servidor
- [x] **Jobs** — Job Manager distribuído: lançar, prioridade, requisitos, cancelar, repetir, recuperar, execuções, progresso, logs, resultados; processos reportados pelos servidores
- [x] **Storage** — uma instância MinIO partilhada: ligação (credenciais só no PK), teste de conectividade, criação dos 5 buckets (`ai-raw`, `ai-datasets`, `ai-derived`, `ai-models`, `ai-experiments`), capacidade, ligação de cada agente, explorador com SHA-256 e procura, permissões por utilizador × bucket
- [x] **Projects** — proprietário, colaboradores (utilizadores do PK) com papel (gestor, investigador, anotador, consulta; administradores do PK em todos), permissões ajustáveis por projecto e verificadas no servidor, etiquetas, registos de datasets/modelos/pipelines/experiências a apontar para o MinIO, partilha de datasets e modelos entre projectos sem copiar ficheiros, arquivo, transferência, histórico de auditoria (por projecto e global)
- [x] **Datasets** — Dataset Manager: colecções de originais (referências ao `ai-raw` por SHA-256, com campanha/local/data/vídeo/sequência) e datasets lógicos (projecto, proprietário, modalidade, etiquetas, proveniência, ontologia); versão de trabalho editável e versões publicadas imutáveis com manifesto JSONL no MinIO; splits treino/validação/teste sem duplicar imagens; mesmas imagens em vários datasets; divisão automática por grupos e relatório de fugas de dados
- [x] **Formato de anotação** — `pk-aiimage-annotation` 1.0 ([AIIMAGE_ANNOTATION_FORMAT.md](AIIMAGE_ANNOTATION_FORMAT.md)): classificação, caixas (também orientadas), polígonos, máscaras de instância, segmentação semântica, pontos-chave, atributos, relações e contagens; revisões imutáveis com origem, autor, modelo/versão, confiança e estado de validação (humanas, propostas, corrigidas, rejeitadas, validadas); coordenadas no referencial da imagem original; máscaras no MinIO; validadores PHP e Python concordantes, JSON Schema e testes de compatibilidade (PK schema 13). Falta a interface (Annotation Studio).
- [x] **Importação/exportação de datasets** — pacote `pkio` (plugins Python pelo Job Manager): pastas dos servidores, MinIO, S3, ZIP/TAR, Git/Git LFS; COCO, YOLO, Pascal VOC, LabelMe e imagens sem anotação; originais imutáveis no `ai-raw` com proveniência; duplicados, ficheiros inválidos e anotações inconsistentes no relatório da página Datasets; aplicação com escolha explícita das classes (nunca alteradas automaticamente); exportação das versões publicadas para COCO/YOLO/VOC/LabelMe (PK schema 14). Por validar: S3 externo, MinIO e Git LFS reais.; na interface: sugestões de bucket/pastas S3, uma importação por pasta, envio de ZIP/TAR do computador pelo PK; várias pastas de dataset (lote/images + lote/annotations) numa só origem (`pkio` 1.2.0)
- [x] **Ontologies** — ontologias com hierarquia, aliases, sinónimos, atributos, papéis (objecto, desconhecida, ignorar) e relações; biblioteca do projecto com revisões; correspondências entre ontologias propostas pelo PK e validadas por pessoas, com conflitos; cobertura das anotações por imagem e classe (não anotada, parcial, completa, verificada ausente/sem objectos); datasets agregados por referência (versões publicadas e colecções sem anotação), com exportação que respeita a cobertura (`pkio` 1.1.0)
- [x] **Imagens para o browser / Data Explorer** — pacote `pkmedia` (miniaturas e pré-visualizações WebP, WebP integral, tiles para alta resolução, rasterização de máscaras, metadados, composição multiespectral) nos servidores emparelhados, derivados no ai-derived com cache por (original, variante, receita); galeria paginada com carregamento progressivo; entrega autenticada pelo PK (stream com Range, reverse proxy nginx ou URL assinado com chave só de leitura), cache HTTP imutável
- [x] **Annotation Studio (1.ª versão)** — Konva.js; fila de uma selecção ou versão; zoom, mão, caixas, classificação da imagem, classes e atributos, undo/redo, atalhos; gravação automática, cópia local para recuperar, histórico; conflito em vez de sobrescrever; imagens sem objectos sem modelos; testes da interface num browser sem janela
- [x] **Annotation Studio (2.ª versão)** — polígonos com buracos e edição de vértices, caixas orientadas, pontos-chave, máscaras de instância e mapa semântico (pincel, borracha), unir/separar máscaras, polígono → máscara, camadas, tiles e carregamento progressivo, centenas de objectos; sem modelos de IA
- [x] **Data Explorer** — grelha virtualizada, facetas e filtros no servidor (tags, classes, cobertura, revisão, origem, metadados, versão), selecção, anotações sobrepostas (caixas, caixas orientadas, polígonos, pontos-chave, máscaras), comparação de versões, subconjuntos (agregados), envio para anotação/revisão/lote, semelhança preparada (`pkembed/1`)
- [x] **Contexto de trabalho comum** — selectores de projecto, dataset, versão e servidor (automático ou indicado) no topo de Datasets, Data Explorer, Annotation Studio, Models, AI Assistant e Training; preservado entre páginas, guardado por utilizador, partilhável pelo URL; validado sempre no PK
- [x] **Agentic Labeling (AI Assistant)** — instrução → plano aprovado por uma pessoa → DINOv3, Grounding DINO, SAM 3 e VLM pelo Job Manager → propostas por validar com proveniência; motor próprio ou LangGraph, checkpoints, limites, cancelamento. Falta validar num servidor real: LangGraph instalado, VLM em GPU, MySQL.
- [x] **AI Assistant (conversa)** — histórico por projecto, instruções de pesquisa, anotação, segmentação, classificação, agrupamento, publicação e treino; plano com recursos, progresso, resultados intermédios, decisão das propostas, correcções, repetir e parar etapas, confirmações no PK. Falta: validar com MySQL e GPU reais
- [x] **Active Learning e controlo de qualidade** — sete estratégias combináveis (incerteza, divergência, diversidade, classes raras, outliers, erros de anotação, objectos em falta), motivos por imagem/objecto, tarefas de revisão automáticas, medição antes/depois na validação; o conjunto de teste nunca é usado. Por validar: MySQL real, modelos e datasets reais
- [x] **Training Manager** — YOLO e RT-DETR em pacotes independentes, versão publicada + modelo base aprovado, métricas, checkpoints no MinIO, retoma noutro servidor, validação e teste separados, registo automático em Models (rascunho), licenças documentadas. Por validar: treino real em GPU, MySQL e MinIO reais. Falta: várias GPUs por treino, limpeza de checkpoints
- [x] **Experiments** — treinos e lotes de inferência numa lista pesquisável, comparação (métricas, evolução, hiperparâmetros, matrizes de confusão, CSV), falsos positivos e negativos ligados ao Data Explorer e ao Annotation Studio, origem verificada; sem MLflow. Por validar: MySQL, MinIO e modelos reais. Falta: métricas por máscara
- [x] **Teacher–Student** — um ou vários professores e um estudante: pseudo-labels (comparação de professores, limiares por classe, revisão humana, treino misto) e, em separado, knowledge distillation por logits ou características; ciclos; exportação ONNX, INT8 e NCNN; medição em servidores e Raspberry Pi; comparação com frente de Pareto e limites. Por validar: bibliotecas reais, GPU, Raspberry Pi, MySQL e MinIO. Falta: formatos para NPU, máscaras
- [x] **Pipelines** — editor visual (Vue Flow) e em lista, 16 operações de um catálogo fechado, documentos JSON versionados, execução paralela com checkpoints, cache, repetição, retoma e cancelamento, disparo à mão, por horário ou por dados novos, proveniência. Por validar: MySQL, MinIO, GPU e as operações com os modelos reais
- [x] **Agent Updates** — releases assinadas, teste num servidor, aprovação (normal/urgente), retirar, pausa global e por servidor, "Tentar de novo", histórico por servidor
- [x] Placeholders "Em desenvolvimento" para os outros módulos

### Agente e infraestrutura
- [x] Agente Python só com stdlib; serviço systemd (utilizador ou sistema com `--user`); `--status`, `--uninstall`
- [x] Heartbeat de 30 s com métricas baratas (`/proc`, `nvidia-smi`)
- [x] Recursos do servidor do PK com custo mínimo: load average 1/5/15 min separado do CPU efectivamente utilizado (`/proc/stat`, agora e médias de 1/5/15 min), iowait/steal, memória disponível e swap, disco, tráfego de rede; cache num ficheiro no tmp, sem MySQL nem processos extra
- [x] Releases versionadas e imutáveis, manifesto com SHA-256, tamanho e requisitos, assinatura Ed25519
- [x] Validação antes de instalar (assinatura, requisitos, sha256, sintaxe, selftest), instalação atómica
- [x] Verificação de saúde, rollback automático, versões falhadas não repetidas
- [x] **Verificações obrigatórias no PK** antes de criar/testar/aprovar/instalar (ficheiros completos e estáveis, sem conflitos, placeholders, `--selftest` real, integridade na BD); ficheiros do disco nunca distribuídos sem passar nelas
- [x] Compatibilidade verificada no PK (Python, versão do agente para pacotes) além do agente
- [x] Agent Updates: instalada / disponível / estado / última actualização e último erro por servidor, verificações por release
- [x] **Inventário** (2.2): CPU, RAM, discos, SO, GPUs/VRAM, driver NVIDIA, CUDA (driver vs toolkit), Docker, NVIDIA Container Toolkit, Python e ambientes; NVML com `nvidia-smi` como alternativa
- [x] Recursos físicos / disponíveis / reservados por tarefas (`--gpus/--cpus/--mem/--vram`)
- [x] Heartbeat delta (partes lentas e inventário só quando mudam)
- [x] Servers: capacidades, disponibilidade, estado; descrição, tags, filtro, modo de manutenção
- [x] **Installation Manager** (2.3): receitas versionadas e assinadas (requisitos, parâmetros, dependências, operações autorizadas, verificações, recuperação) para Docker Engine, NVIDIA Container Toolkit, ambiente virtual Python, PyTorch com CUDA, OpenCV, Transformers e MinIO SDK; dry-run, progresso, logs, aprovação de um admin, verificação após instalação, idempotentes; sem shell nem drivers NVIDIA/kernel
- [x] **Job Manager distribuído** (2.4): tarefas com UUID, tipo (plugin assinado), parâmetros, prioridade, requisitos de hardware, servidor, timeout, referências de entradas/resultados; estados queued/assigned/running/completed/failed/cancelled/interrupted; entregues no heartbeat iniciado pelo agente; execuções com `run_id`, leases, ofertas e relatórios idempotentes; a tarefa continua sem PK e é reconciliada ao reconectar; retry (manual e automático) e recuperação (`ctx.resume`)
- [x] **Supervisão** (schema 9, agente 2.6): métricas por servidor e GPU agregadas em baldes de 5 min / 1 h com retenção configurável (gráficos em Servers → Detalhes), alertas configuráveis (offline, disco, temperatura de GPU/CPU, instalações falhadas, tarefas interrompidas) com histerese e "visto", processos activos, registos incrementais (só o texto novo, PK ↔ agente e PK ↔ browser), reinício só de serviços autorizados no servidor (agente; docker/containerd/nvidia-persistenced com opt-in local)
- [x] **Escalonador leve no PK** (schema 8, sem Kubernetes/Ray): plano global em cada heartbeat com reservas de GPUs/CPU/RAM/disco, VRAM por GPU nunca agregada entre servidores, modelos instalados e afinidade com dados em cache, selecção automática ou manual do servidor, categorias interactiva / lote / treino com filas, prioridade + envelhecimento e limites de concorrência, baixa latência das interactivas (heartbeat 5 s, GPUs guardadas, suspensão só de lotes interrompíveis — treinos nunca)
- [x] **Executor genérico de tarefas** (2.5): tipos registados por plugins assinados com esquema de parâmetros validado (UI, PK e agente), ambientes Python do agente / venv isolado / contentor Docker, stdout e stderr, progresso estruturado (passo, ETA, métricas), timeout, cancelamento com checkpoint, limites de CPU, memória e saída, identificação persistente dos processos, várias tarefas em simultâneo com admissão por recursos, recuperação dos processos depois de o monitor ou o agente reiniciarem; tarefas de demonstração `pkdemo` (CPU, GPU, ficheiros, execução prolongada)
- [x] Actualização adiada durante treino/inferência; modo urgente sem terminar processos
- [x] Supervisor / agente de comunicação / worker separados
- [x] **Agente modular (2.1)**: bootstrap pequeno (emparelhamento, supervisor, rollback) + módulos `pkagent_comm`, `updates`, `monitor`, `install`, `tasks`, `storage`, `models`, `packages`, `plugins`; instalador continua a ser um só ficheiro (módulos embebidos); compatível com agentes 1.0 e 2.0 instalados
- [x] **Pacotes Python versionados e assinados** distribuídos pelo PK (Agent Updates → Pacotes), instalados sem reiniciar o agente; pacote de exemplo `imgtools`
- [x] **Plugins de processamento** (`fn(params, ctx)`) a correr sempre como trabalhos independentes, com progresso e resultado
- [x] Registo local de modelos e pastas de dados (`data/`), ocupação reportada ao PK
- [x] Trabalhos sobrevivem a reinícios do serviço (`KillMode=process`; serviços de utilizador antigos corrigidos sozinhos)
- [x] Migração automática dos agentes 1.0 mantendo o emparelhamento
- [x] Testes de integração (agente ponta a ponta; API real com MySQL de teste; simulador da UI)

## Previsto (módulos placeholder)

| Módulo | Ideia | Depende de |
|---|---|---|
| Data Explorer — embeddings | pacote `pkembed` (plugin `pkembed.index`, CLIP/DINOv2 num servidor GPU) para o contrato `pkembed/1` já suportado; pesquisa por texto; filtros por EXIF/GPS | Data Explorer |
| Annotation Studio — 3.ª versão | revisão (validar/rejeitar) no estúdio; esquema de pontos-chave (nomes, esqueleto) na ontologia; máscara → polígono; ferramentas assistidas por modelos (opcionais, nos servidores remotos) | Annotation Studio |
| Models | registo de modelos, versões, métricas, pesos | Storage |
| Pipelines — 2.ª versão | ramos condicionais, repetir um nó por cada dataset ou modelo, avisar quando uma execução falha ou espera por alguém | Pipelines (1.ª versão implementada: `AIIMAGE_ARCHITECTURE.md` §4.34) |
| Imagens sintéticas — 2.ª versão | nó de Pipelines, propor anotações nas sintéticas com um modelo guardado, medir o ganho no treino com e sem elas | Imagens sintéticas (1.ª versão implementada: `AIIMAGE_ARCHITECTURE.md` §4.36) |
| Settings | preferências da aplicação | — |

### Próximos passos técnicos
1. **Job Manager**: log completo por blocos (hoje: o fim), dependências entre tarefas (`job:` como entrada → esperar), quotas por utilizador, VRAM livre real (processos alheios) na escolha das GPUs; base para Training e Pipelines.
2. **Installation Manager**: fixar versões exactas por receita (lockfile), receitas para outros sistemas (RHEL/dnf), escolher a receita a partir do inventário (sugerir o que falta), aplicar a vários servidores de uma vez.
3. **Pacotes**: teste num servidor (canário) antes de aprovar, como nas releases; dependências entre pacotes; mostrar o resultado dos plugins no PK.
4. **Modelos**: sincronizar o registo local com o Storage (S3) do PK.
5. **Assinatura fora do PK**: chave privada offline; o PK só guarda o manifesto e a assinatura (riscos 1 e 2 da arquitectura).
6. **Rotação de chave**: manifesto com `next_pubkey` assinado pela chave actual.
7. Mostrar na UI quando o polling falha (sessão expirada, PK sem BD).
8. Juntar o emparelhamento comum de Shell remota / MQTT & WebRTC / AI Image numa biblioteca.
9. Remover as colunas antigas da 1.0 quando não houver agentes 1.0.

## Precisa de validação num servidor real

Nada disto foi testado fora de WSL com PK simulado:

- [ ] **Armazenamento MinIO real** (testado só com um MinIO simulado e sem MySQL): `Testar` e `Criar buckets` num MinIO actual; confirmar que um PUT pré-assinado (simples e parte) com outro conteúdo é recusado pelo `x-amz-checksum-sha256`, que `If-None-Match: *` dá 412, `admin/v3/info`/`datausageinfo` com a access key de administração e sem ela, ciclo de vida aplicado; ingest de um dataset grande (milhares de ficheiros, um de vários GB em multipart) a partir de dois servidores, retoma depois de matar o worker, tarefa com entradas `s3:` (manifesto) e resultados em `ai-derived`; acções `store_*` e índice com MySQL; permissões de um utilizador não admin.

- [ ] Supervisão com MySQL real: crescimento de `aiimg_metrics` ao fim de dias, rollup/limpeza, alertas offline/disco/temperatura a abrir e fechar, registos incrementais de uma tarefa longa com o browser aberto, reinício do agente e do docker (com `sudo -n`) num servidor real.
- [ ] Escalonador com MySQL real e vários agentes: duas tarefas de 1 GPU em dois servidores (reserva), interactiva a suspender um lote interrompível e o lote a retomar do checkpoint, heartbeat de 5 s, limites por categoria, afinidade com `ctx.mark_cached()`.
- [ ] Executor num servidor real: `pkdemo.cpu_burn_docker` com Docker (contentor, `docker stop`, adopção do contentor depois de matar o monitor), `pkdemo.gpu_check` numa GPU NVIDIA (com e sem CuPy/PyTorch) e com Docker + NVIDIA Container Toolkit, limite de memória perto do da máquina, reinício do servidor com uma `long_run` a correr (→ interrompida → recuperar com checkpoint).
- [ ] Job Manager com MySQL real: os casos de `test_api_integration.py` (atribuição concorrente com dois servidores, leases, reconciliação, retry, recuperação automática) e um agente real com uma falha de rede de minutos (cabo/firewall) e com reinício do servidor a meio de uma tarefa.
- [ ] `tests/aiimage/test_api_integration.py` contra uma BD MySQL/MariaDB de teste. Ainda não correu: esta máquina não tem MySQL nem `pdo_mysql`. Valida a API real, a migração do esquema, as permissões, a normalização, o canal 1.0 e um agente real instalado pelo instalador.
- [ ] A API em produção: versão do MySQL/MariaDB (ENUM, `INSERT IGNORE`, `REPLACE`), extensão **sodium** no PHP, permissão de escrita em `files/aiimage/`, cópia de segurança da chave.
- [ ] Apache/nginx + PHP-FPM a passar `Authorization` ou `X-PK-Agent-Token`, HTTPS com certificado real e `X-Forwarded-Proto` atrás de proxy (o URL do instalador vem de `HTTP_HOST` + `SCRIPT_NAME`).
- [ ] Instalação com systemd: serviço de utilizador (com `loginctl enable-linger`), serviço de sistema com `--user`/`--create-user`, arranque depois de reboot, `--uninstall`.
- [ ] Migração de agentes 1.0 e 2.0.0 **já instalados como serviço** para a 2.1 modular (o teste cobre os processos, não o systemd): confirmar que o supervisor estável passa a ter os módulos embebidos e que o serviço de utilizador recebe `KillMode=process`.
- [ ] Serviço de sistema reinstalado com `sudo … --install --user …` (KillMode=process) e um treino longo a sobreviver a `systemctl restart pk-aiimage-agent`.
- [ ] NVML num servidor com GPU NVIDIA real (e no WSL com GPU): comparar o inventário/métricas com o `nvidia-smi`; confirmar que já não corre `nvidia-smi` a cada heartbeat.
- [ ] Inventário num servidor com Docker + NVIDIA Container Toolkit (grupo `docker` e sem ele) e com conda.
- [ ] **Installation Manager num Ubuntu/Debian real** (testado só com ferramentas simuladas): Docker Engine e NVIDIA Container Toolkit com `sudo -n` configurado (e sem ele), repositórios e chaves reais, `apt-get -s` real a confirmar que a guarda dos drivers não dá falsos positivos, PyTorch real de `download.pytorch.org` (tamanho/tempo; a variante escolhida pela versão CUDA do driver), OpenCV/Transformers/MinIO num venv criado com `python3-venv`, recuperação do NVIDIA Container Toolkit (daemon.json reposto). Também `recipe_publish` no PK real (validação com python3).
- [ ] "Criar release" no PK real: confirmar que o `--selftest` corre (python3 e `proc_open` disponíveis para o PHP; senão aparece "não executado") e que demora < 30 s.
- [ ] Criar/aprovar o pacote `imgtools` no PK real (pastas `assets/aiimage/packages/` legíveis pelo PHP, tamanho em `aiimg_package_files`) e correr o plugin num servidor com imagens reais.
- [ ] `nvidia-smi` em máquinas reais: várias GPUs, MIG, drivers sem `temperature.gpu`, processos de outros utilizadores em `--query-compute-apps`, máquinas sem GPU.
- [ ] Treino longo real durante uma actualização normal (adia) e urgente (não interrompe); trabalhos do worker lançados por SSH num servidor com serviço de sistema.
- [ ] Rede instável / PK em baixo nos 5 min a seguir a uma actualização (deve reverter e recuperar com "Tentar de novo").
- [ ] Disco cheio, `~/.local` noutra partição, home em NFS (`rename` atómico, `flock`).
- [ ] A página dentro do PK real: estilos do PK vs barra lateral, versão do Bootstrap e dos ícones carregada pelo `index.php`, permissões de utilizadores com módulos limitados.
- [ ] Carga: vários browsers abertos e dezenas de servidores (consultas por `list` e por heartbeat).
- [ ] macOS (métricas parciais; sem `/proc`).
- [ ] Monitorização do PK em produção: `sys_get_temp_dir()` gravável pelo PHP-FPM (com `PrivateTmp` cada serviço tem o seu tmp — não faz mal), nomes das interfaces de rede reais (filtro `AI_NET_SKIP`), PK dentro de um contentor (vê o `/proc` do anfitrião para CPU mas a rede do contentor).
- [ ] «Enviar pesos e activar» com pesos, GPU e MySQL reais: DINOv3, SAM 3 e Grounding DINO, incluindo a primeira instalação do PyTorch.
