# LibreYOLO: licenças

Este pacote (`pklibre`) contém só código do PK. **Não inclui pesos nem código de terceiros**: usa a biblioteca que a receita `libreyolo` instala no ambiente `pk-libre`. É a alternativa à Ultralytics sem AGPL.

Verificado em 2026-12-22 (repositório `LibreYOLO/libreyolo`, versão 1.8.0 do PyPI, páginas dos modelos em `huggingface.co/LibreYOLO`):

* **Código do LibreYOLO: MIT.** Inclui adaptações de projectos com licença própria (Apache-2.0 e MIT). A parte do DEIMv2 traz código do DINOv3, sob a DINOv3 License.
* **Pesos**, cada ficheiro com a sua licença:

| Modelo base | Ficheiro | Licença |
|---|---|---|
| YOLOv9 t, s | `LibreYOLO9t.pt`, `LibreYOLO9s.pt` | MIT |
| YOLOX nano, tiny, s | `LibreYOLOXn.pt`, `LibreYOLOXt.pt`, `LibreYOLOXs.pt` | Apache-2.0 |
| RTMDet tiny | `LibreRTMDett.pt` | Apache-2.0 |
| PP-PicoDet S, M | `LibrePICODETs.pt`, `LibrePICODETm.pt` | Apache-2.0 |
| D-FINE N, S | `LibreDFINEn.pt`, `LibreDFINEs.pt` | Apache-2.0 |
| RF-DETR nano | `LibreRFDETRn.pt` | Apache-2.0 |
| DEIMv2 pico, N | `LibreDEIMv2pico.pt`, `LibreDEIMv2n.pt` | Apache-2.0 |
| **DEIMv2 S** | `LibreDEIMv2s.pt` | **DINOv3 License**: tem restrições de utilização |
| EdgeCrafter S | `LibreECs.pt` | Apache-2.0 |

* **EdgeCrafter:** só o ficheiro indicado. As variantes `-obj2coco` e a versão actual do projecto original são de uso não comercial.
* Os pesos foram treinados em COCO. Os termos das imagens do COCO não se conseguiram ler: **por verificar**.
* Os modelos treinados no PK herdam a licença do modelo base no Model Registry.
* O PK corre a biblioteca sem rede (`HF_HUB_OFFLINE=1`): nada se descarrega durante o treino.
* Os ficheiros `.pt` são pickle: carregar um executa código. Só se usam pesos aprovados por um administrador ou checkpoints escritos pelas próprias tarefas do treino.
