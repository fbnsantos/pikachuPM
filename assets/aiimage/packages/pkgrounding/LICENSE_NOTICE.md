# Grounding DINO — licença e pesos

Este pacote (`pkgrounding`) contém apenas código do PK. **Não inclui nem redistribui pesos.**

Verificado em 2026 nas páginas oficiais (repositório `IDEA-Research/GroundingDINO`, ficheiro LICENSE, model card `IDEA-Research/grounding-dino-tiny`, documentação transformers):

* Código: **Apache License 2.0** (© IDEA Research). Os pesos Hugging Face (`grounding-dino-tiny`) declaram `apache-2.0`; o README do GitHub não indica licença separada para os
  checkpoints `.pth` (`groundingdino_swint_ogc.pth`, `groundingdino_swinb_cogcoor.pth`). Por isso o manifesto leva `commercial: null` até a organização confirmar.
* Os pesos nunca vêm do hub nem do PK: um **administrador** obtém-nos, envia-os para o MinIO (Models → «Enviar pesos do computador») e aprova o manifesto (aprovar = aceitar a licença).
* Backend `transformers`: `AutoProcessor` + `AutoModelForZeroShotObjectDetection` (≈ 0,2 B parâmetros no tiny). O nome do argumento do limiar na pós-processamento difere entre a documentação
  (`threshold`) e o cartão do modelo (`box_threshold`): o pacote detecta-o pela assinatura. Backend `official`: `groundingdino.util.inference` (`load_model`/`predict`), exige compilação
  com CUDA_HOME; as caixas são convertidas de cx,cy,w,h normalizados — **confirmar na primeira execução**.
* VRAM, versão mínima do transformers e versões de Python/torch **não estão indicadas** nessas páginas: mede-se no servidor.
* O prompt tem no máximo 256 tokens (`max_text_len`): o PK limita a 32 frases / 800 caracteres.
* Os resultados são **propostas** (origin `model`, status `pending`); as detecções nunca se validam automaticamente (não há política de validação automática para o Grounding DINO).
