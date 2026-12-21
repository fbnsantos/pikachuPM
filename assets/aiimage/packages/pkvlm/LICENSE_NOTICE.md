# pkvlm — licença e pesos

Este pacote contém apenas código do PK. **Não inclui nem redistribui pesos.**

O manifesto de exemplo (`models/qwen2.5-vl-7b-instruct.json`) aponta para `Qwen/Qwen2.5-VL-7B-Instruct`. Verificado em 2026-12-21 na página do modelo:

* Licença declarada: **apache-2.0** (etiqueta da página; o repositório não tem um ficheiro LICENSE). Por isso o manifesto leva `commercial: null` até a organização confirmar.
* A página não indica a versão mínima do `transformers` (só «a mais recente») nem a VRAM. Os 20 GB do manifesto são uma estimativa (16,6 GB de pesos): acertar depois de medir.
* Um administrador obtém os pesos, envia-os para o MinIO (Models → «Enviar pesos do computador») e aprova o manifesto (aprovar = aceitar a licença).

Serve qualquer modelo que `AutoModelForImageTextToText` carregue sem código remoto e que tenha chat template. As respostas de um VLM não são factos: só filtram ou
criam propostas por validar.
