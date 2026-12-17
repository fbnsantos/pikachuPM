# DINOv3 — licença e origem (verificado em 2026-12-17)

Este pacote (`pkdino`) **não inclui nem redistribui** código ou pesos do DINOv3. Usa a implementação oficial só através do
ambiente do modelo (`transformers >= 4.56`, ou o repositório oficial clonado pelo administrador).

* Código/pesos: <https://github.com/facebookresearch/dinov3> · pesos em Hugging Face `facebook/dinov3-*-pretrain-lvd1689m|sat493m`
  (acesso condicionado: é preciso aceitar os termos da Meta) ou pelo formulário da Meta
  (<https://ai.meta.com/resources/models-and-libraries/dinov3-downloads/>).
* Licença: **DINOv3 License** (Meta, última actualização 19-08-2025). Pontos a respeitar (leitura do texto; não é aconselhamento jurídico —
  a decisão sobre uso comercial é da organização):
  * licença não exclusiva, mundial, intransmissível e isenta de royalties para usar, reproduzir, distribuir, modificar e criar derivados;
  * **qualquer redistribuição** dos materiais (pesos incluídos) exige fornecer uma cópia do acordo;
  * publicações com resultados obtidos com os materiais têm de reconhecer essa utilização;
  * cumprimento das leis e controlos de exportação; **proibido** uso militar/de guerra/nuclear/espionagem/armas e engenharia inversa;
  * a Meta mantém a propriedade dos materiais; a licença termina se se processar a Meta por PI dos materiais; indemnização à Meta por
    reclamações de terceiros; garantia «AS IS»; lei da Califórnia; a Meta pode alterar o acordo.
  * o texto não usa a expressão «commercial» nem limita o campo de utilização, mas **não se confirma uma autorização comercial explícita**:
    por isso o manifesto do modelo regista `license.commercial = null` (desconhecido).
* Como usar: o administrador obtém os pesos aceitando a licença, importa a pasta (config.json, preprocessor_config.json, model.safetensors) para o
  MinIO com «Importar pesos» (Models → Servidores), regista o manifesto (modelos/dinov3-*.json, `license.spdx = "dinov3-license"`) e aprova-o.
  Aprovar o manifesto no PK equivale a declarar que a organização aceitou a licença.

Variantes publicadas (patch 16, 4 registos): ViT-S/16 (384), ViT-S+/16 (384), ViT-B/16 (768), ViT-L/16 (1024), ViT-H+/16 (1280), ViT-7B/16 (4096),
ConvNeXt T/S/B/L (dimensões não verificadas). Pré-processamento oficial: redimensionar para size×size, escala 0–1, normalizar
(LVD-1689M: média 0.485/0.456/0.406, desvio 0.229/0.224/0.225; SAT-493M: média 0.430/0.411/0.296, desvio 0.213/0.156/0.143).
Não verificado na fonte: layout exacto de `last_hidden_state` (o código confirma o nº de tokens = 1 CLS + registos + patches e recusa se não bater).
