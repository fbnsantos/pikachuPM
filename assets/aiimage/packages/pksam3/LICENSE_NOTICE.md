# SAM 3 — licença e pesos

Este pacote (`pksam3`) contém apenas código do PK. **Não inclui nem redistribui os pesos do SAM 3.**

Verificado em 2026 nas páginas oficiais (repositório `facebookresearch/sam3`, ficheiro LICENSE, model card `facebook/sam3` e documentação transformers):

* Licença: **«SAM License»** da Meta (actualizada a 19 de Novembro de 2025); o Hugging Face mostra «License: other».
* Concede licença não exclusiva, mundial, intransmissível e livre de royalties para usar, reproduzir, distribuir, copiar, criar obras derivadas e modificar os «SAM Materials»;
  quem recebe cópias tem de receber também o acordo. **O uso comercial não é referido expressamente** (nem permitido nem proibido): por isso o manifesto
  leva `commercial: null` e cabe à organização confirmá-lo com o seu jurídico antes de usar em produção.
* Restrições: cumprir leis, controlo de exportações e privacidade; sem engenharia inversa; **sem usos proibidos** (militar/guerra, nuclear, espionagem, armas, actividades ITAR);
  publicações de investigação têm de referir o uso dos SAM Materials; sem garantias; indemnização à Meta por reclamações de terceiros; a Meta pode terminar a licença por incumprimento
  (apagar os materiais) e o acordo pode ser modificado.
* **Acesso com aprovação (gated)**: os pesos só se descarregam depois de pedir acesso no Hugging Face e de aceitar a licença, autenticado com a tua conta.

Como o PK trata isto:

1. Um **administrador** obtém os pesos aceitando a licença (conta Hugging Face), envia-os para o MinIO (Models → «Enviar pesos do computador») e regista o manifesto
   `models/sam3.json` (SPDX `sam-license`, `commercial: null`).
2. **Aprovar o manifesto = aceitar a licença em nome da organização** (fica registado). Os servidores GPU descarregam os pesos do MinIO, nunca do hub e nunca do PK.
3. Os resultados são **propostas automáticas** (origin `model`, status `pending`): por defeito nenhuma é validada sem uma pessoa, e a política de validação automática é explícita,
   por dataset, definida por quem tem a capacidade «rever» (ver `AIIMAGE_ARCHITECTURE.md`, SAM 3).

Requisitos oficiais (README): Python ≥ 3.12, PyTorch ≥ 2.7, GPU CUDA com CUDA ≥ 12.6 (backend `official`); o backend `transformers` usa as classes
`Sam3Model`/`Sam3Processor` e `Sam3TrackerModel`/`Sam3TrackerProcessor` da biblioteca transformers. A versão mínima do transformers, a VRAM necessária e os ficheiros de pesos
**não estão indicados** nessas páginas: mede-se no servidor (Models → SAM 3 → Desempenho) e acerta-se `requirements.vram_mb` do manifesto. O modelo tem ~848 M de parâmetros.
