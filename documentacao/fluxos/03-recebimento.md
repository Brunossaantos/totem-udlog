# 03 - Recebimento

Índice: [fluxos](README.md) | API: [totem-api-interna](../apis/totem-api-interna.md) | [regras de negócio](../regras-negocio.md) | [banco de dados](../banco-dados.md)

## Objetivo

Check-in do motorista que vai **entregar** carga: digitalizar as notas fiscais (qualquer quantidade, sem limite máximo e sem informar a quantidade antes), identificar o cliente, validar CNH e CRLV, confirmar, enviar ao Talent e imprimir etiquetas. O Recebimento **não** consulta nem baixa OC. `[CÓDIGO]`

## Atores

Motorista; quiosque com scanner Netum SD-2000 (câmera USB) e Tesseract.js no navegador; backend; vio.api.br; Talent; serviço local de impressão. `[AMBIENTE-TERCEIRO]` para scanner e externos.

## Pré-condições

Aceite LGPD válido ([01](01-lgpd-e-inicio-atendimento.md)); totem ativo com empresa ATIVA. `[CÓDIGO]`

## Etapas do motorista

```mermaid
flowchart TD
    A[rec_placa_qtd: placa] -->|Avancar| C[rec_digitaliza]
    C --> D[rec_revisao_numeros]
    D -->|Adicionar outra nota| C
    D -->|Continuar| E{cliente identificado?}
    E -->|sim| F[rec_cnh_qr]
    E -->|nao| G[rec_cliente]
    G --> F
    F --> H[rec_crlv_qr]
    H --> I[rec_aguarde_documentos]
    I --> J[rec_confirma]
    J --> K[rec_ajudante]
    K --> L[rec_impressao]
```

1. `rec_placa_qtd` (nome interno da etapa; hoje só pede a placa): placa (campo sem texto de exemplo; aceita no máximo 7 caracteres, inclusive pelo teclado virtual, e o front exige exatamente 7, com a mensagem "A placa deve ter 7 caracteres"; o backend não valida o formato) e o botão **Avançar**, que leva direto à inclusão das notas. Não existe mais a pergunta "quantas notas" ("5 ou menos" / "Mais de 5") nem a tela `rec_bloqueado` no fluxo normal. `[CÓDIGO]`
2. `rec_digitaliza`: captura cada nota, sem limite máximo (detalhes no fluxo [04](04-notas-e-ocr.md)); o botão que encerra a inclusão é **Finalizar digitalização** e habilita com 1 nota ou mais. Após salvar cada nota aparece uma faixa azul com a orientação seguinte ("Nota N salva! Coloque a próxima nota no scanner ou toque em Finalizar digitalização."), sem "de 5" e sem mensagem de limite; ver [04](04-notas-e-ocr.md). `[CÓDIGO]`
3. `rec_revisao_numeros`: confirma o número de cada nota; "Continuar" só habilita com todas confirmadas.
4. `rec_cliente` (somente se o cliente não foi identificado pelo OCR): busca manual a partir de 3 caracteres, com **no máximo uma** sugestão. A sugestão só aparece quando exatamente um cliente ativo casa com o termo (CNPJ por prefixo, se o termo tem só dígitos; senão, nome por trecho; acentos, espaços e caixa são normalizados); com nenhum ou mais de um, nenhuma sugestão. O motorista toca na sugestão para confirmar, e só aceita cliente **selecionado**. O front descarta respostas de um termo já substituído. `[CÓDIGO]` `[TESTE: teste_busca_cliente_unica, cliente_teclado_virtual.js]`
5. `rec_cnh_qr`, `rec_crlv_qr`, `rec_aguarde_documentos`: fluxo [05](05-cnh-crlv-qr-vio.md); os títulos dos QR aparecem em faixa de destaque (azul na CNH, grafite no CRLV), como na Expedição. `[CÓDIGO]`
6. `rec_confirma`, `rec_ajudante`, `rec_impressao`: como na [Expedição](02-expedicao.md), com Cliente somente leitura na confirmação. Na tela manual da CNH e na confirmação valem os mesmos filtros de nome (só letras e espaço), CPF (só números, 11) e validade (`DD-MM-AAAA`) da Expedição; no ajudante, o CPF exige exatamente 11 números. `[CÓDIGO]`

## Processamento interno

- `iniciar` (recebimento): sem consulta de OC; responde `proxima_tela=digitalizacao_notas` (antes `quantidade_notas`, valor que o front ignorava e que nenhum teste usava). `salvar-etapa` `digitalizacao_notas` (exige etapa `placa`) leva a etapa para `digitalizacao_notas`; é o que o botão Avançar chama. O backend não recebe nem grava quantidade prevista de notas. `[CÓDIGO]` `[TESTE: teste_recebimento_sem_limite_notas]`
- Sem limite de notas: o backend não conta nem recusa notas por quantidade (nem em `nota.php?acao=processar` nem em `concluir-digitalizacao`); a ordem da nota é a primeira posição livre. O único teto restante é técnico: a coluna `tb_atendimento_nota.ordem` é `TINYINT UNSIGNED`, então a nota de ordem 256 é recusada com 400 "Quantidade maxima de notas fiscais por atendimento atingida" (e `ordem` informada acima de 255 ou abaixo de 1 = 400 "Ordem da nota invalida"), sem erro de SQL e sem gravar nada. `bloquear-excesso-notas` continua existindo (compatibilidade), mas o front não o chama mais. `[CÓDIGO]`
- `concluir-digitalizacao` define a próxima etapa: `rec_cnh` se o cliente foi identificado (grava o cliente do atendimento), senão `cliente`. `[CÓDIGO]`
- `salvar-etapa` `cliente`: exige etapa `cliente`, valida o CNPJ e o cadastro ATIVO em `tb_cliente`; grava nome e CNPJ do **banco** e avança para `rec_cnh`. Texto livre envia CNPJ nulo e é recusado (400 "Cliente invalido ou nao cadastrado"). `[CÓDIGO]`
- Sequência de documentos: `rec_cnh` -> `rec_crlv` -> `rec_aguarde_documentos` -> `rec_confirmacao`. A confirmação do Recebimento exige `cliente_nome`. `[CÓDIGO]`
- `finalizar`: exige todas as notas com `numero_nota` (422 `NOTAS_SEM_NUMERO`); o Talent recebe um documento `NOTA_FISCAL` por nota e o PDF de cada nota como anexo (`anexosGZip`: `nome` "Nota Fiscal NN.pdf", `valueBase64` = PDF em gzip + base64). `[CÓDIGO]`

## Endpoints envolvidos

`atendimento.php`, `nota.php`, `cliente.php?acao=buscar`, `documento.php`, `impressao.php`. Ver [totem-api-interna](../apis/totem-api-interna.md).

## Mudanças de estado

`placa` -> `digitalizacao_notas` -> (`cliente` ->) `rec_cnh` -> `rec_crlv` -> `rec_aguarde_documentos` -> `rec_confirmacao` -> `impressao`/`concluido`. O bloqueio `status=bloqueado`/`etapa=balcao_portaria` só existe se `bloquear-excesso-notas` for chamado (o front atual não chama). `[CÓDIGO]`

## Integrações

Tesseract.js (cliente), `tb_cliente` local, vio.api.br, Talent, impressão. `[AMBIENTE-TERCEIRO]`

## Conclusão

Igual à Expedição: senha (`nrRegAcesso`) e etiquetas; `status=concluido`. Se o Talent responder 2xx sem número de registro, o atendimento é cancelado (fotos das notas em quarentena) e o motorista vai ao guichê da portaria ([07](07-checkin-talent.md), [08](08-impressao-etiquetas.md)). `[CÓDIGO]`

## Cancelamento

Ver [09](09-cancelamento-e-abandono.md). Cancelar ou abandonar move as fotos das notas para quarentena. Se o `salvar-etapa` `digitalizacao_notas` (botão Avançar) falha depois do `iniciar`, o front cancela o atendimento recém-criado e volta ao termo (o aceite já foi consumido). A tela da placa tem inatividade de 15 s. `[CÓDIGO]`

## Falhas e alternativas

- Foto da nota no Talent: a foto guardada no servidor continua a original; só o anexo enviado ao Talent é uma cópia reduzida, gerada no `finalizar` (alvo de 300 KiB, maior lado de 1600 a 2000 px; ver fluxo [04](04-notas-e-ocr.md)). CNH e CRLV não mudam. `[CÓDIGO]`
- Muitas notas: não há mais bloqueio por quantidade. O volume grande de notas aumenta o tamanho do payload do Talent (cada nota vira um PDF em gzip + base64; ~3x o tamanho das fotos em memória no `finalizar`) e o tempo do envio (timeout total de 100 s no `TalentClient`); ver `tests/manual/medicao_recebimento_payload_notas.php`. `[CÓDIGO]` `[PENDENTE DE CONFIRMAÇÃO]`
- Cliente não identificado: `rec_cliente`. Cliente inativo não identifica. `[CÓDIGO]`
- Falhas de documento, Talent e impressão: fluxos 05, 07 e 08.

## Pendências conhecidas

- **`finalizar` não exige cliente no Recebimento**: um registro de 02/10 dizia que o `finalizar` exigiria também o cliente; no código só a confirmação (`camposObrigatoriosAusentes`) exige `cliente_nome`. O CNPJ do depositante é validado ao montar o payload do Talent (falha vira `ERRO_REPROCESSAVEL`/`erro_montagem_payload`). `[CÓDIGO]`
- `CONCLUIR_EXIGE_NUMERO_NOTA`: padrão `false`; em produção está `true` (conferido em 2026-10-16): ver fluxo 04.
- O backend não valida o formato da placa; só o front limita (7 caracteres no Recebimento). Observação de comportamento, não pendência de produto.
- Papel emitente/destinatário não implementado: ver fluxo 04.
- Captura de notas sem interrupção (P01 a P16): implementações 2 e 3 não iniciadas; testes físicos pendentes. `[PENDENTE DE CONFIRMAÇÃO]`
- Chave de acesso da nota é sempre nula no payload (P26).
