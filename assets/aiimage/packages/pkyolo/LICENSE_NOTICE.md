# YOLO (Ultralytics): licença

Este pacote (`pkyolo`) contém só código do PK. **Não inclui nem altera código ou pesos da Ultralytics**: usa a biblioteca que a receita `ultralytics` instala.

Verificado em 2026-12-21 (repositório `ultralytics/ultralytics`, metadados do PyPI de `ultralytics-opencv-headless` 8.4.252, `ultralytics.com/license`):

* **Código: AGPL-3.0**, ou licença comercial Ultralytics Enterprise.
* **Modelos treinados:** a Ultralytics declara que ficam também sob AGPL-3.0 por omissão, mesmo treinados de raiz, em investigação ou para uso interno. É a posição do fornecedor; se o caso for importante, confirmar com apoio jurídico.
* **Pesos pré-treinados:** não encontrámos uma licença separada; tratam-se como AGPL-3.0. Foram treinados em COCO, cujos termos não conseguimos ler (página gerada no browser): **por verificar**.
* A AGPL (secção 13) obriga quem oferece uma **versão modificada** através de uma rede a dar o código-fonte aos utilizadores. Para usar num produto fechado é precisa a licença Enterprise.
* O PK guarda quem aceitou estas condições e quando, e o modelo entra no Model Registry com `AGPL-3.0` e `commercial: null` (a decidir pela organização).
* O PK define `YOLO_OFFLINE=1` e `YOLO_AUTOINSTALL=false`: sem telemetria, descargas ou instalações durante o treino.
* Os ficheiros `.pt` são pickle: carregar um executa código. Só se usam pesos aprovados por um administrador ou checkpoints escritos pelas próprias tarefas do treino.

Alternativas permissivas analisadas: RT-DETR (Apache-2.0, pacote `pkrtdetr`); YOLOX (Apache-2.0, pesos sem licença indicada); YOLO do MultimediaTechLab (MIT, pesos sem licença indicada).
