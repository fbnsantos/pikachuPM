# pkgenimg — licenças e pesos

Este pacote contém apenas código do PK. **Não inclui nem redistribui pesos.** Verificado em 2026-12-23 nas páginas dos modelos:

* `black-forest-labs/FLUX.2-klein-4B`: **Apache-2.0** (cartão do modelo e repositório). Só a versão 4B: as 9B e a «dev» são **não comerciais** e não têm manifesto aqui.
* `Qwen/Qwen-Image-Edit-2511`: **Apache-2.0** (cartão do modelo).

O cartão do FLUX.2 klein recomenda a quem o disponibiliza filtros de conteúdo e a indicação de que a imagem é gerada. Aqui: só pessoas com permissão no projecto geram,
cada imagem leva «Synthetic image (AI-generated)» no EXIF, o PK guarda modelo, instrução e semente, e uma pessoa escolhe as que entram no dataset.

Memória: a página do FLUX.2 klein 4B indica ~13 GB de VRAM e o repositório ~8 GB. Para o Qwen a página não indica nada. As reservas do PK (FLUX.2 21 GB, ou 14 GB a
poupar memória; Qwen a 4 bits 24 GB, ou 18 GB) são **estimativas por medir**. Os ficheiros ocupam 16 GB (FLUX.2, sem o `flux-2-klein-4b.safetensors` da raiz, que não é preciso) e 58 GB (Qwen).
