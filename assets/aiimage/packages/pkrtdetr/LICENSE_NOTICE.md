# RT-DETR: licença

Este pacote (`pkrtdetr`) contém só código do PK. **Não inclui pesos nem código de terceiros.** O ciclo de treino foi escrito para o PK, com as opções de optimização publicadas pelos autores.

Verificado em 2026-12-21 (repositório `lyuwenyu/RT-DETR`, transformers 4.57.1, páginas dos modelos no Hugging Face):

* **Código original: Apache-2.0.** Implementação no `transformers` (`rt_detr` e `rt_detr_v2`): Apache-2.0.
* **Pesos** `PekingU/rtdetr_r50vd` e `PekingU/rtdetr_v2_r18vd`: declarados `apache-2.0`. Permite uso comercial, mantendo os avisos de licença e atribuição.
* Foram treinados em COCO 2017 (algumas variantes também em Objects365). Os termos das imagens do COCO não se conseguiram ler (página gerada no browser): **por verificar**.
* `scipy`, `numpy` e `torch` têm licenças BSD.
* Os modelos treinados no PK herdam a licença do modelo base no Model Registry.
