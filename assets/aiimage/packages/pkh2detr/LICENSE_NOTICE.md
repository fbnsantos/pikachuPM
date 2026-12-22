# H2-DETR: SÓ USO NÃO COMERCIAL

Este pacote (`pkh2detr`) contém só código do PK. **Não inclui pesos nem código do H2-DETR.** O administrador envia os dois ficheiros do modelo base, depois de aceitar a licença:

* `h2detr_s.pth` (ou `m`, `l`, `x`), das releases de `capsule2077/H2-DETR`;
* `H2-DETR-decdc730f7b0a711d5f36fcd1bb0b4713b73b694.zip`, o código oficial nessa versão exacta. O pacote confirma o conteúdo por SHA-256 e recusa qualquer outra versão.

Verificado em 2026-12-22 (`LICENSE.md` do repositório `Intellindust-AI-Lab/H2-DETR`, commit `decdc730`):

* **H2-DETR License: só uso não comercial** (investigação, ensino, avaliação). Vale para o código, para os pesos e para os modelos treinados a partir deles. Produtos e serviços pagos precisam de uma licença comercial dos autores.
* Quem redistribuir o código, os pesos ou um modelo derivado tem de incluir a licença.
* Traz componentes de terceiros com licença própria: D-FINE (Apache-2.0) e DINOv3 (DINOv3 License).
* Cada modelo treinado no PK leva consigo o `.zip` do código (`h2detr-source.zip`), porque sem ele não se consegue carregar. No Model Registry fica sempre `LicenseRef-H2-DETR-NonCommercial` e `commercial: false`.
