#!/bin/sh
# Testes de integração do AI Image. Código 0 = tudo ok; o teste da API é saltado (77) sem BD de teste.
cd "$(dirname "$0")/../.." || exit 1
rc=0
echo "== lint =="
php -l api/aiimage.php >/dev/null && php -l api/aiimage_store.php >/dev/null && php -l api/aiimage_projects.php >/dev/null && php -l api/aiimage_datasets.php >/dev/null && php -l api/aiimage_annotation_format.php >/dev/null && php -l api/aiimage_annotations.php >/dev/null && php -l api/aiimage_io.php >/dev/null && php -l api/aiimage_ontology.php >/dev/null && php -l api/aiimage_media.php >/dev/null && php -l api/aiimage_context.php >/dev/null && php -l api/aiimage_explorer.php >/dev/null && php -l api/aiimage_studio.php >/dev/null && php -l api/aiimage_workflow.php >/dev/null && php -l api/aiimage_models.php >/dev/null && php -l api/aiimage_embeddings.php >/dev/null && php -l api/aiimage_sam3.php >/dev/null && php -l api/aiimage_grounding.php >/dev/null && php -l api/s3_lib.php >/dev/null && php -l tabs/aiimage.php >/dev/null || rc=1
python3 -c "import ast,sys; [ast.parse(open(f).read(), f) for f in sys.argv[1:]]" assets/aiimage/*.py assets/aiimage/packages/*/*.py tests/aiimage/*.py tests/aiimage/fixtures/fake_sys.py || rc=1
PYTHONDONTWRITEBYTECODE=1 python3 assets/aiimage/pk_aiimage_agent.py --selftest >/dev/null || rc=1
php tests/aiimage/test_api_consts.php || rc=1
echo "== recursos do servidor do PK (/proc simulado) =="
php tests/aiimage/test_pk_stats.php || rc=1
echo "== verificações obrigatórias das releases/pacotes =="
php tests/aiimage/test_release_checks.php || rc=1
echo "== Job Manager (validação, correspondência, reconciliação) =="
php tests/aiimage/test_jobs.php || rc=1
echo "== escalonador (plano global, reservas, categorias, preempção) =="
php tests/aiimage/test_sched.php || rc=1
echo "== supervisão (métricas, alertas, registos incrementais) =="
php tests/aiimage/test_monitor.php || rc=1
echo "== Model Runtime (manifesto, instalar/verificar/carregar/inferir, políticas de memória, supervisão; processos reais) =="
python3 -I tests/aiimage/test_modelrt.py || rc=1
echo "== DINOv3: embeddings, índices, pesquisa por exemplos, duplicados, clusters, outliers (pacote pkdino, backend de teste) =="
python3 -I tests/aiimage/test_dino.py || rc=1
echo "== embeddings no PK (configuração, espaço vectorial, parâmetros, filtro por acesso) =="
php tests/aiimage/test_embeddings.php || rc=1
echo "== SAM 3: prompts, cache de embeddings, sessões, cancelamento, conversão para anotações, lote (pacote pksam3, backend de teste) =="
python3 -I tests/aiimage/test_sam3.py || rc=1
echo "== SAM 3 no PK (prompts, sanitização das propostas, política explícita) =="
php tests/aiimage/test_sam3.php || rc=1
echo "== Grounding DINO: frases, limiares, NMS, conversão para anotações, lote (pacote pkgrounding, backend de teste) =="
python3 -I tests/aiimage/test_grounding.py || rc=1
php tests/aiimage/test_grounding.php || rc=1
echo "== anotar com um modelo guardado (etiquetas → classes, o que já existe, permissões, só propostas; SQLite) =="
php -l api/aiimage_detect.php >/dev/null && php tests/aiimage/test_detect.php || rc=1
echo "== imagens sintéticas (pacote pkgenimg com modelo simulado; nunca em validação/teste, por nenhum caminho; SQLite) =="
python3 -I tests/aiimage/test_genimg.py || rc=1
php -l api/aiimage_genimg.php >/dev/null && php tests/aiimage/test_genimg.php || rc=1
echo "== Agentic Labeling (motor real, PK real sobre SQLite, planos, limites, retoma, cancelamento, proveniência) =="
php -l api/aiimage_agentic.php >/dev/null && php -l tests/aiimage/agentic_cli.php >/dev/null || rc=1
python3 -I tests/aiimage/test_agentic.py || rc=1
echo "== Active Learning (estratégias, motivos, exclusão do conjunto de teste, tarefas, medição antes/depois; PK real sobre SQLite) =="
php -l api/aiimage_active.php >/dev/null || rc=1
python3 -I tests/aiimage/test_active.py || rc=1
echo "== Training Manager (pkyolo, pklibre, pkrtdetr, pkh2detr: métricas, checkpoints, retoma, avaliação, registo; PK real em SQLite, runner real) =="
python3 -I tests/aiimage/test_training.py || rc=1
python3 -I tests/aiimage/test_experiments.py || rc=1
echo "== Teacher–Student (pseudo-labels, destilação, exportação, medição, comparação; PK real em SQLite, runner real) =="
php -l api/aiimage_teacher.php >/dev/null || rc=1
python3 -I tests/aiimage/test_teacher.py || rc=1
php -l api/aiimage_pipeline_ops.php >/dev/null || rc=1
php -l api/aiimage_pipelines.php >/dev/null || rc=1
python3 -I tests/aiimage/test_pipelines.py || rc=1
echo "== Model Registry (manifesto, assinatura, permissões, fila e heartbeat; SQLite) =="
php tests/aiimage/test_models.php || rc=1
echo "== activação de modelos (versão, receitas por ordem, espera, falhas, repetir, cancelar; SQLite) =="
php -l api/aiimage_setup.php >/dev/null && php tests/aiimage/test_setup.php || rc=1
echo "== armazenamento MinIO (chaves, permissões, partes, tickets, URLs assinados) =="
php tests/aiimage/test_store.php || rc=1
echo "== armazenamento MinIO de ponta a ponta (MinIO simulado com SigV4, PK real, agente real) =="
python3 -I tests/aiimage/test_store_e2e.py || rc=1
echo "== Projects (papéis, permissões no servidor, partilha sem duplicar, auditoria; SQLite) =="
php tests/aiimage/test_projects.php || rc=1
echo "== Dataset Manager (colecções, versões imutáveis, splits sem duplicar, fugas de dados; SQLite + MinIO simulado) =="
php tests/aiimage/test_datasets.php || rc=1
echo "== anotações (formato pk-aiimage-annotation 1.x, revisões, propostas/correcções/validação, máscaras no MinIO; SQLite) =="
php tests/aiimage/test_annotations.php || rc=1
echo "== compatibilidade do formato de anotação (validadores PHP ↔ Python, bytes canónicos, versões 1.x/2.0) =="
python3 -I tests/aiimage/test_annotation_compat.py || rc=1
echo "== importação/exportação: plugins pkio (Python) =="
python3 -I tests/aiimage/test_pkio.py || rc=1
echo "== importação/exportação: API do PK (aiimage_io.php) =="
php tests/aiimage/test_io.php || rc=1
echo "== ontologias, correspondências, cobertura e agregados (aiimage_ontology.php) =="
php tests/aiimage/test_ontology.php || rc=1
echo "== imagens para o browser: plugin pkmedia (Python) =="
python3 -I tests/aiimage/test_pkmedia.py || rc=1
echo "== imagens para o browser: cache, permissões e entrega (aiimage_media.php) =="
php tests/aiimage/test_media.php || rc=1
echo "== contexto de trabalho comum (projecto, dataset, versão, servidor; aiimage_context.php) =="
php tests/aiimage/test_context.php || rc=1
echo "== Data Explorer (filtros, facetas, tags, comparação, subconjuntos, envio, semelhança; aiimage_explorer.php) =="
php tests/aiimage/test_explorer.php || rc=1
echo "== Annotation Studio (concorrência, retirar, imagens vazias, histórico, máscaras e as_mask; aiimage_studio.php) =="
php tests/aiimage/test_studio.php || rc=1
echo "== fluxo de anotação e revisão (tarefas, estados, propostas, dupla verificação, indicadores, publicação; aiimage_workflow.php) =="
php tests/aiimage/test_workflow.php || rc=1
echo "== interface (Chrome/Edge sem janela sobre o ui_harness; saltado sem browser) =="
python3 -I tests/aiimage/test_ui.py || rc=1
echo "== executor genérico (pacote pkdemo, processos reais) =="
python3 -I tests/aiimage/test_executor.py || rc=1
echo "== Installation Manager (receitas reais, ferramentas de sistema simuladas) =="
python3 -I tests/aiimage/test_recipes.py || rc=1
echo "== agente (PK simulado, ~4 min) =="
python3 -I tests/aiimage/test_agent_e2e.py || rc=1
echo "== API real + MySQL =="
python3 -I tests/aiimage/test_api_integration.py; r=$?
[ $r -eq 77 ] && echo "(saltado: sem BD de teste)" || { [ $r -ne 0 ] && rc=1; }
exit $rc
