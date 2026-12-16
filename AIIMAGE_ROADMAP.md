# AI Image — roadmap

Arquitectura e contratos: [AIIMAGE_ARCHITECTURE.md](AIIMAGE_ARCHITECTURE.md). Estado em 2026-12-16.

## Implementado

### Aplicação (Infraestrutura → AI Image)
- [x] Uma só entrada no menu do PK; barra lateral interna recolhível (WORKSPACE / INTELLIGENCE / INFRASTRUCTURE)
- [x] Navegação por hash sem recarregar o PK, secção mantida após refresh, carregamento a pedido dos módulos
- [x] **Overview** — servidores (online/offline/por emparelhar), GPUs (uso, VRAM), trabalhos, estado dos agentes, CPU 1/5/15 min e memória do servidor do PK
- [x] **Servers** — emparelhamento (instalador de uso único), monitorização (CPU, load, memória, disco, GPUs NVIDIA, ocupação), editar, re-emparelhar, revogar, remover
- [x] **Installations** — versão do agente, release, assinatura, sistema, Python e utilizador por servidor; estrutura de ficheiros
- [x] **Jobs** — trabalhos do worker reportados pelos servidores (em curso e recentes)
- [x] **Agent Updates** — releases assinadas, teste num servidor, aprovação (normal/urgente), retirar, pausa global e por servidor, "Tentar de novo", histórico por servidor
- [x] Placeholders "Em desenvolvimento" para os outros módulos

### Agente e infraestrutura
- [x] Agente Python só com stdlib; serviço systemd (utilizador ou sistema com `--user`); `--status`, `--uninstall`
- [x] Heartbeat de 30 s com métricas baratas (`/proc`, `nvidia-smi`)
- [x] Recursos do servidor do PK com custo mínimo: load average 1/5/15 min separado do CPU efectivamente utilizado (`/proc/stat`, agora e médias de 1/5/15 min), iowait/steal, memória disponível e swap, disco, tráfego de rede; cache num ficheiro no tmp, sem MySQL nem processos extra
- [x] Releases versionadas e imutáveis, manifesto com SHA-256, tamanho e requisitos, assinatura Ed25519
- [x] Validação antes de instalar (assinatura, requisitos, sha256, sintaxe, selftest), instalação atómica
- [x] Verificação de saúde, rollback automático, versões falhadas não repetidas
- [x] Actualização adiada durante treino/inferência; modo urgente sem terminar processos
- [x] Supervisor / agente de comunicação / worker separados
- [x] Migração automática dos agentes 1.0 mantendo o emparelhamento
- [x] Testes de integração (agente ponta a ponta; API real com MySQL de teste; simulador da UI)

## Previsto (módulos placeholder)

| Módulo | Ideia | Depende de |
|---|---|---|
| Projects | agrupar datasets, modelos e experiências | modelo de dados de projectos |
| Datasets | conjuntos de imagens, versões, divisões treino/val/teste | armazenamento (S3 do PK) |
| Data Explorer | pesquisa/filtragem de imagens e metadados | Datasets |
| Annotation Studio | caixas, polígonos, máscaras, classes (barra lateral recolhida) | Datasets |
| Models | registo de modelos, versões, métricas, pesos | Storage |
| AI Assistant | ajuda a explorar dados, sugerir anotações, configurar treinos | Datasets, Models |
| Active Learning | escolher as imagens mais informativas para anotar | Models, Annotation |
| Pipelines | Pipeline Builder (barra lateral recolhida) | Training |
| Training | lançar treinos a partir do PK nos servidores | ver abaixo |
| Experiments | comparar execuções, hiperparâmetros, métricas | Training |
| Storage | datasets/modelos no Object Storage S3 do PK | `api/s3_lib.php` |
| Settings | preferências da aplicação | — |

### Próximos passos técnicos
1. **Lançar trabalhos a partir do PK** (base de Training/Pipelines): fila de trabalhos no PK, entregue no heartbeat; o agente chama o worker (de preferência com `systemd-run --user --scope`, para o trabalho sobreviver a um reinício do serviço); saída por blocos para o PK.
2. **Assinatura fora do PK**: chave privada offline; o PK só guarda o manifesto e a assinatura (riscos 1 e 2 da arquitectura).
3. **Rotação de chave**: manifesto com `next_pubkey` assinado pela chave actual.
4. Mostrar na UI quando o polling falha (sessão expirada, PK sem BD).
5. Juntar o emparelhamento comum de Shell remota / MQTT & WebRTC / AI Image numa biblioteca.
6. Remover as colunas antigas da 1.0 quando não houver agentes 1.0.

## Precisa de validação num servidor real

Nada disto foi testado fora de WSL com PK simulado:

- [ ] `tests/aiimage/test_api_integration.py` contra uma BD MySQL/MariaDB de teste. Ainda não correu: esta máquina não tem MySQL nem `pdo_mysql`. Valida a API real, a migração do esquema, as permissões, a normalização, o canal 1.0 e um agente real instalado pelo instalador.
- [ ] A API em produção: versão do MySQL/MariaDB (ENUM, `INSERT IGNORE`, `REPLACE`), extensão **sodium** no PHP, permissão de escrita em `files/aiimage/`, cópia de segurança da chave.
- [ ] Apache/nginx + PHP-FPM a passar `Authorization` ou `X-PK-Agent-Token`, HTTPS com certificado real e `X-Forwarded-Proto` atrás de proxy (o URL do instalador vem de `HTTP_HOST` + `SCRIPT_NAME`).
- [ ] Instalação com systemd: serviço de utilizador (com `loginctl enable-linger`), serviço de sistema com `--user`/`--create-user`, arranque depois de reboot, `--uninstall`.
- [ ] Migração de um agente 1.0 **já instalado como serviço** para a 2.x (o teste cobre o processo, não o systemd).
- [ ] `nvidia-smi` em máquinas reais: várias GPUs, MIG, drivers sem `temperature.gpu`, processos de outros utilizadores em `--query-compute-apps`, máquinas sem GPU.
- [ ] Treino longo real durante uma actualização normal (adia) e urgente (não interrompe); trabalhos do worker lançados por SSH num servidor com serviço de sistema.
- [ ] Rede instável / PK em baixo nos 5 min a seguir a uma actualização (deve reverter e recuperar com "Tentar de novo").
- [ ] Disco cheio, `~/.local` noutra partição, home em NFS (`rename` atómico, `flock`).
- [ ] A página dentro do PK real: estilos do PK vs barra lateral, versão do Bootstrap e dos ícones carregada pelo `index.php`, permissões de utilizadores com módulos limitados.
- [ ] Carga: vários browsers abertos e dezenas de servidores (consultas por `list` e por heartbeat).
- [ ] macOS (métricas parciais; sem `/proc`).
- [ ] Monitorização do PK em produção: `sys_get_temp_dir()` gravável pelo PHP-FPM (com `PrivateTmp` cada serviço tem o seu tmp — não faz mal), nomes das interfaces de rede reais (filtro `AI_NET_SKIP`), PK dentro de um contentor (vê o `/proc` do anfitrião para CPU mas a rede do contentor).
