# Changelog

Registro das mudanças do totem-udlog, no espírito do [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/), adaptado a este projeto.

**Adaptação:** o projeto não tem tags nem versões numeradas (`git tag` vazio; 90 commits em `main`, de 2026-09-04 a 2026-10-09). Por isso as entradas são organizadas por **marcos**, com a data e o hash reais dos commits, e não por versão. Os marcos foram agrupados a partir do histórico do Git ; os nomes dos marcos (M1 a M11) são apenas rótulos de leitura.

Categorias usadas: Adicionado, Alterado, Corrigido, Removido, Documentação.

## [Não publicado]

Documentação completa do projeto, a mudança de comportamento do check-in no Talent (decisão do usuário em 2026-10-11) e os ajustes de interface do totem descritos abaixo. O deploy de 2026-10-16 foi verificado em modo somente leitura: o servidor estava no commit `82ad36d`; os campos com filtro e máscara do motorista (itens finais de "Alterado") ainda não estavam commitados nessa data.

### Adicionado
- **Gestão: tela Web Service (`/gestao/webservice.php`, só `admin`):** log de acesso das chamadas do totem ao Talent (`/Portaria/Checkin`) e ao SIC, com Dt. início/fim, Web Service, Endpoint, Nr. docto integração, Item, CNPJ acesso e status (Sucesso/Erro/Indeterminado), filtros, ordenação, paginação e o modal "Mensagens da chamada" (mensagem enviada e retornada, JSON formatado; fallback sem JavaScript em `webservice-chamada.php`). **Decisão do usuário:** as mensagens ficam gravadas completas, **com dados pessoais sem máscara**, sem retenção (nunca apagadas) e só `admin` vê; dos anexos só nome e KB (o `valueBase64` não é guardado; o token nunca é gravado). Tabela nova `tb_integracao_log` (migration `026_tb_integracao_log.sql`, aplicar à mão em produção ANTES do código); a gravação (`IntegracaoLogDao`) nunca derruba o `finalizar`. `TalentClient`/`SicClient` ganharam `ultimaChamada()` (somente leitura; assinatura e retorno inalterados). Fluxo 17.
- **Gestão: tela Relatório (`/gestao/atendimentos.php`, só `admin`):** lista dos atendimentos concluídos no totem (Recebimento e Expedição) com Data/hora, Placa, Cliente e Tipo; cartões-resumo, filtros (período padrão 30 dias, tipo, placa, cliente), ordenação, paginação 25/50/100 e exportação CSV (`atendimentos-exportar.php`, UTF-8 com BOM, `;`, proteção contra injeção de fórmula, teto 20.000 linhas, streaming). Tabela própria, sem biblioteca; sem CPF, CNH ou dados do motorista. Sem migration. Fluxo 16; testes `teste_gestao_relatorio.php` e `gestao_relatorio_layout.js`.

### Alterado
- **Foto da nota (Recebimento) reduzida só no anexo do Talent, no `finalizar` (decisão do usuário, 2026-12-23):** `TalentRn::montarAnexos` passa a embutir no PDF de cada nota um JPEG reduzido por `Util\ImagemReduzida` (GD) em vez da foto original: maior lado = mín(2000 px, original; nunca amplia), qualidades 80/70/60/50 até caber em 300 KiB; se nenhuma couber, reduz a escala em passos de x0,9 até o piso mín(1600 px, original) e, se ainda não couber, aceita o menor resultado (nunca falha por tamanho). Constantes provisórias em `Util\ImagemReduzida` (`ALVO_BYTES`, `LADO_MAX_PX`, `LADO_PISO_PX`, `QUALIDADES`, `PASSO_ESCALA`), a validar com notas reais. Idempotente: JPEG já com maior lado <= 2000 px e <= alvo vai como está (reenvios não degradam). Antes de decodificar estima a memória (largura x altura x 4 x 2 + margem) contra o `memory_limit`; sem folga, ou em qualquer falha de GD, usa o JPEG original e registra no `error_log` só id do atendimento e categoria. A foto em `storage/` e o formato do anexo (`anexosGZip`, "Nota Fiscal NN.pdf") não mudam; CNH, CRLV e "Ordem de Coleta.pdf" ficam de fora; sem mudança no front, em `UploadHelper` ou no schema. Motivo: 3 notas de ~2 MB estouraram o timeout do envio. Testes: `tests/manual/teste_imagem_reduzida_anexo.php`; medição: `tests/manual/medicao_nota_reduzida_anexo.php`.
- **Limite de tempo do envio ao Talent: 30 s -> 100 s (decisão do usuário, 2026-12-23):** `TalentClient::TIMEOUT_SEGUNDOS` (timeout total do curl do check-in; continua sem `CURLOPT_CONNECTTIMEOUT`) e `TalentRn::TIMEOUT_INDETERMINADO_SEGUNDOS` (reconciliação de `ENVIANDO` preso) 60 s -> 150 s, para que um segundo `finalizar` não marque `ENVIO_INDETERMINADO` enquanto o curl de 100 s ainda corre. Motivo: em produção um atendimento com 3 notas (~6 MB) estourou os 30 s e ficou `ENVIO_INDETERMINADO` mesmo com o Talent tendo registrado a chamada. Sem mudança no front (`finalizar` não tem timeout próprio). Risco conhecido: o Cloudflare devolve 524 após ~100 s de espera pelo servidor, então um envio que use todo o limite pode terminar com erro no navegador mesmo com o servidor concluindo. Teste `teste_sic_envio_unico` ajustado (cenário de Talent indeterminado passou a usar resposta truncada em vez de esperar o timeout; novas asserções das constantes).
- **Tela final do totem (Expedição e Recebimento) mostra a placa e não mostra mais o número de acesso:** `imprTelaConcluido()` (`public/totem/assets/impressao.js`) exibe a PLACA do veículo na caixa de destaque (`.senha-caixa`, rótulo "Placa", 40 px/700; capturada de `state.placa`/`state.dados.placa` antes do `finalizar`) no lugar do "Número de acesso"; placa indisponível mantém "Check-in registrado com sucesso.". `nrRegAcesso` continua guardado no front e no backend (só deixou de ser exibido); backend, etiqueta e inatividade (10 s + 5 s) inalterados. Teste: `tests/manual/tela_final_placa_front.js`.

### Adicionado
- **Reconciliação de atendimentos órfãos na etapa `placa` no `iniciar` (Expedição e Recebimento):** depois de criar o atendimento novo (já com o aceite LGPD consumido), o servidor cancela, do **mesmo totem**, os atendimentos `em_andamento` + `etapa_atual='placa'` + `talent_checkin_status='NAO_ENVIADO'` + `cnh/crlv/crlv_reboque_status_processamento='PENDENTE'` + sem nota, criados há mais de `AtendimentoRn::ORFAO_PLACA_MIN_SEGUNDOS` (30 s), no máximo `ORFAO_PLACA_LOTE_MAX` (10) por chamada, por UPDATE condicional por atendimento (`AtendimentoDao::listarOrfaosEmPlaca`/`cancelarOrfaoEmPlaca`; exclui o próprio atendimento novo). Log `atendimento_cancelado` com `encerrado_por=reconciliado_iniciar` (novo valor da allowlist `LogCatalogo::ENCERRADO_POR`; só o servidor o grava, `LogMotivo::origemCancelamento` não o aceita do front), 1 por cancelado, sem PII. Falha da reconciliação é registrada em `error_log` e nunca falha o `iniciar`. Cron de abandono de 24 h inalterado. Teste: `tests/manual/teste_reconciliar_orfaos_placa.php`.
- **Voltar à tela inicial cancela o atendimento (origem `voltar_inicio`):** `atendimento.php?acao=cancelar` aceita a origem `voltar_inicio` (log `atendimento_cancelado` com `encerrado_por=voltar_inicio`). Só para essa origem, se o Talent está em `ENVIANDO`/`ENVIO_INDETERMINADO` o atendimento não é cancelado (200 `{ok:true,cancelado:false}`, sem log nem quarentena; UPDATE condicional atômico, `AtendimentoDao::cancelarVoltarInicio`). Demais origens e o botão manual inalterados. Teste: `tests/manual/teste_cancelar_voltar_inicio.php`.
- Medição informativa `tests/manual/medicao_recebimento_payload_notas.php`: memória de pico e tempo de `montarPayload` + `json_encode` com 1 a 20 notas de JPEG real de 1 a 4 MB (sem impor limite novo).
- **API de consulta de ordens de coleta para o SIC (somente leitura):** `GET /api/sic-consulta-ordem.php?placa=ABC1D23` (`public/api/sic-consulta-ordem.php`, `SicConsultaOrdemController`, `SicConsultaOrdemRn`, `OrdemColetaGestaoDao::listarAtivasPorPlaca`). Devolve as ordens `ATIVA` dos últimos 10 dias da placa (mais recente primeiro; até 5 por resposta, com `total_encontradas`/`truncado`), com transportadora, motorista, placa, cliente (nome e CNPJ) e o PDF em base64 (teto de 10 MiB por resposta). Nunca devolve CNH nem ids internos. Chave própria `SIC_CONSULTA_ORDEM_API_KEY` (Bearer; sem chave = 503), HTTPS obrigatório, rate limit de falhas por IP em `storage/sic_consulta_ratelimit`. Variáveis `SIC_CONSULTA_ORDEM_MAX_ORDENS` e `SIC_CONSULTA_ORDEM_MAX_BYTES_TOTAL`; categorias de log `sic_consulta_recusada` e `sic_consulta_erro`. Documentação para entregar ao SIC: `documentacao/apis/sic-consulta-ordem.md`. Testes: `tests/manual/teste_sic_consulta_ordem.php`.
- **Retenção de ordens de coleta em 10 dias (decisão do usuário, 2026-12-16):** novo cron `cron/inativar-ordens-coleta-antigas.php` (CLI, lotes de 500, `GET_LOCK`, `--dry-run`) que inativa as ordens `ATIVA` com `criado_em` há mais de 10 dias; **nenhuma ordem é excluída**. A Gestão deixa de exibir ordens com mais de 10 dias (abas, contagens, busca, detalhe, lookups da aba Baixas). Job de log `inativar_ordens_antigas` em `LogCatalogo`. Testes: `tests/manual/teste_oc_retencao_10_dias.php`.
- **Integração SIC (envio único após o Talent):** `app/Rn/SicClient.php`, `app/Rn/SicRn.php`, colunas `tb_atendimento.sic_*` e `transportadora_nome` (migration `sql/migrations/025_tb_atendimento_sic_transportadora.sql`), variáveis `SIC_API_URL`, `SIC_API_TOKEN` e `SIC_ENVIO_ATIVO` (fail-closed), categoria de log `sic_falha`. O `finalizar` faz um segundo POST ao SIC só depois do sucesso do Talent, uma única vez (CAS), sem reenvio; falha do SIC não altera o Talent nem a resposta. Documentação: `documentacao/apis/sic-envio-unico.md`. Testes: `tests/manual/teste_sic_envio_unico.php` e `teste_sic_homologacao_real.php` (opt-in).
- `nomeTransportadora` (Expedição, da ordem de coleta) e `temPernoite` (de `tb_cliente.tem_pernoite`) no check-in do Talent e no SIC.
- Tela `guiche_portaria` em `public/totem/assets/impressao.js` (Expedição e Recebimento): "Não foi possível concluir seu check-in. / Dirija-se ao guichê da portaria.", um único botão "Voltar ao início", sem retry, ajudante nem impressão; a inatividade de 180 s volta ao início sem aviso.
- Testes: `tests/manual/teste_talent_sem_registro.php` (novo; o subprocesso `_caso_finalizar_talent_sem_registro.php` é ignorado pelo `.gitignore` e entra por `git add -f`); `teste_talent_client_parsing.php` e `vio_captura_layout.js` ampliados.
- Pasta `documentacao/` com a documentação do projeto, incluindo [`documentacao/implantacao.md`](documentacao/implantacao.md) (requisitos da hospedagem, `.env`, banco, permissões, crons, atualização, smoke, rollback e divergências), [`documentacao/banco-dados.md`](documentacao/banco-dados.md) e [`documentacao/fluxos/`](documentacao/fluxos/README.md).
- Este `CHANGELOG.md`.

### Corrigido
- **`reboque.rntc` do check-in Talent (2026-12-23, `app/Rn/TalentRn.php::montarReboque`).** Com carreta e RNTRC do reboque vazio, o `rntc` do reboque era omitido e o Talent respondeu HTTP 400 (`{"errors":{"reboque.rntc":["The rntc field is required."]}}`). Agora o `reboque.rntc` sempre é enviado: valor informado (string) ou o inteiro `0` quando vazio/ausente, a mesma regra do `veiculo.rntc`. Placa, UF, tipo e `anoLicenciamento` do reboque e o payload do SIC (não envia `rntc`) inalterados. Se o Talent aceita `rntc: 0` no reboque não foi confirmado (sem homologação). Testes ajustados: `teste_rntrc_opcional.php` (138), `teste_carreta_payload_talent.php` (106), `teste_carreta_tipos_talent.php` (116).
- **Perda do aceite LGPD na tela da placa (Expedição) e atendimento órfão em `placa` (2026-12-21, backend).** `AtendimentoController::iniciar` consumia o `token_aceite` (uso único) e criava o atendimento ANTES de consultar as ordens de coleta; placa sem OC (400) ou consulta falhando (502) deixava um atendimento `em_andamento` órfão (o front nunca recebia o id, então voltar ao início, a inatividade e o reload não o cancelavam) e a nova tentativa na mesma tela voltava ao termo (409). Agora a Expedição confere o token sem consumi-lo (`LgpdRn::aceiteUtilizavel`, `AceiteLgpdDao::existeUtilizavel`) e consulta as OCs antes de consumir e criar; falha de consulta preserva o token e não cria atendimento (o log `oc_consulta_falhou` passa a sair sem `id_atendimento`). TTL de 10 min, uso único e escopo (totem, versão e hash do termo) inalterados; Recebimento inalterado. Testes: novo `tests/manual/teste_iniciar_token_preservado.php` (22); `teste_gestao_instrumentacao.php` ajustado (iniciar/502 sem atendimento criado e log sem `id_atendimento`).

- **Brechas de inatividade e de atendimento aberto no totem (2026-12-21, front: `app.js`, `impressao.js`).** (A1) "Consultar" da Expedição ignora o segundo toque (flag de reentrância) e um 409 do `iniciar` com atendimento já aberto o cancela em segundo plano antes de voltar ao termo. (A2) `home` e `lgpd` armam 15 s (`IDLE_ACEITE_MS`), sem aviso e sem API, que descartam o aceite (token, `lgpdAceito`, checkbox): o aceite LGPD é por motorista; TTL e backend inalterados. (M1) `cancelarESair` zera a tela na hora e cancela em segundo plano (timeout de 5 s; falha mantém o id). (M2) respostas tardias de `iniciar` (Exp e Rec; o id novo é cancelado), `selecionar-ordem`, `avancar-etapa-documentos`, `salvar-etapa` do ajudante e `digitalizacao_notas` são descartadas por `atendimentoGeracao`; timeouts nas chamadas. (M3) Recebimento: falha do `salvar-etapa` `digitalizacao_notas` depois do `iniciar` cancela o id recebido e volta ao termo. (M5) o `sessionStorage` guarda uma lista (até 10 ids validados; aceita o formato antigo) e a tenta cancelar na carga e depois de cada volta ao início. (B1) `selecionar_impressora` entra na suspensão da inatividade. (B3/B4) contadores e flags zerados em `novoAtendimento()` (com época para o `finally` de chamadas antigas). (B5) qualquer toque no overlay do aviso o fecha e rearma. (B6) `pointerdown` e `touchmove` reiniciam a inatividade. Limitação: se a resposta do `iniciar` se perde, o cliente não conhece o id (o servidor reconcilia órfãos em `placa`). Teste novo: `tests/manual/inatividade_brechas_front.js` (102); `cancelar_ao_voltar_inicio_front.js` ajustado (regex do código-fonte). Detalhes em `documentacao/fluxos/09-cancelamento-e-abandono.md`.

### Alterado
- **Inatividade de 15 s na tela da placa e na tela final de impressão (2026-12-21, front).** Nas telas `exp_placa`, `rec_placa_qtd` e na tela final `concluido` de `exp_impressao`/`rec_impressao` o prazo passa a 10 s sem toque + aviso "Ainda está aí?" de 5 s (15 s no total); as demais telas mantêm 180 s + 30 s. Na placa, ao expirar, cancela o atendimento aberto (origem `inatividade`) e volta ao início; na tela final não chama `cancelar` (atendimento concluído). A consulta de placa em andamento suspende a inatividade (teto de 120 s) para não voltar ao início no meio da requisição. Arquivos: `app.js` (`idleCurtoAtivo`, `limitesIdle`, `comPlacaEmConsulta`, guarda em `cancelarESair`), `impressao.js` (`imprTelaFinalConcluida`, rearme no render de `concluido`). Teste novo: `tests/manual/inatividade_placa_final_front.js` (62); `vio_captura_layout.js` ajustado (a tela `concluido` agora usa o tempo curto). Detalhes em `documentacao/fluxos/09-cancelamento-e-abandono.md`.
- **Voltar à tela inicial cancela o atendimento em andamento (2026-12-21, front).** `novoAtendimento()` dispara `atendimento.php?acao=cancelar` com `origem: 'voltar_inicio'` em segundo plano (timeout de 5 s, erros engolidos, nunca mostra erro nem atrasa a volta); não cancela atendimento já concluído no front nem a tela do guichê da portaria; `cancelarESair` não duplica a chamada. O id do atendimento aberto fica em `sessionStorage` (`totem_atendimento_aberto`) e é cancelado na próxima carga da página (reload). Teste novo: `tests/manual/cancelar_ao_voltar_inicio_front.js`. Detalhes em `documentacao/fluxos/09-cancelamento-e-abandono.md`.
- **Anexos do check-in no Talent passam a ir em `anexosGZip` (2026-12-21).** Formato informado pelo Talent: `anexosGZip: [{nome: "Nota Fiscal 01.pdf", valueBase64: <PDF em gzip + base64>}]` (e `"Ordem de Coleta.pdf"` na Expedição), no lugar de `anexos: [{anexoBase64, descricao}]`, que deixa de ser enviado. `TalentRn` comprime cada PDF direto (sem decodificar o base64 gerado) e `montarAnexosGzip`/`FORMATO_ANEXO_ATIVO` foram removidos. Não validado em homologação (inexistente). Teste novo: `tests/manual/teste_talent_anexos_gzip.php`.
- **Seleção de ordem de coleta (Expedição): data em destaque e no formato dd/mm/aa.** Quando a placa tem 2 ou mais ordens em aberto (tela `exp_selecionar_ordem`), cada cartão mostra a data da ordem em linha própria, em azul UDLOG, negrito e 30 px, acima do cliente; o formato passa de `AAAA-MM-DD HH:MM:SS` para `dd/mm/aa` (ex.: 19/12/26), sem hora, por regex (sem `new Date`). Data ausente ou inválida não imprime nada. Só front (`app.js`, `app.css`); backend, fluxo de 1 ordem (pula a tela) e `exp_dados` inalterados. Teste: `tests/manual/data_ordem_coleta_ddmmaa_front.js`.
- **Recebimento sem limite de notas e sem a pergunta "quantas notas" (demanda 2026-12).** O motorista informa a placa, toca em **Avançar** e vai direto à inclusão das notas; o botão que encerra a inclusão é **Finalizar digitalização**. Backend: removidos o teto de 5 em `AtendimentoController::concluirDigitalizacao`, em `NotaController` (`processar`, e validação de `ordem` agora 1..255) e em `AtendimentoNotaDao::primeiraOrdemLivre` (continua reusando a menor posição livre); `iniciar` do Recebimento responde `proxima_tela=digitalizacao_notas` (antes `quantidade_notas`, ignorado pelo front); `util/NotaArquivoStorage` aceita `nota_NN.jpg` e `nota_NN.jpg.<id>.del` com NN de 01 a 255 (formato `%02d`; mantidas as âncoras e a proteção contra path traversal), de modo que exclusão, cancelar, abandono e o cron `limpar-notas-quarentena` funcionam para ordem >= 6. Teto técnico remanescente: a coluna `tb_atendimento_nota.ordem` é `TINYINT UNSIGNED` (255); a ordem 256 é recusada com 400 claro, sem erro de SQL e sem gravar (sem migration). Mantidos por compatibilidade, sem uso pelo front: endpoint `bloquear-excesso-notas` e motivo de log `excesso_notas`. Mantidas as validações legítimas (mínimo de 1 nota, 409 `OCR_EM_ANDAMENTO`, 422 `NOTAS_SEM_NUMERO`, 409 `NUMERO_NOTA_DUPLICADO`, idempotência por `uid`, limite da imagem, rate limit de `identificar-cliente`). Expedição inalterada. Testes: novo `tests/manual/teste_recebimento_sem_limite_notas.php`; ajustados `teste_hardening_exclusao`, `_r4_uid_reconciliacao`, `_concluir_422`, `_r4_ocr_em_andamento`, `_cliente`, `_cron_quarentena`, `_r4_storage_cron` e o comentário do `teste_e2e_recebimento_expedicao_mock`.
- **Preenchimento manual de CNH e CRLV livre quanto a caracteres repetidos, sem a mensagem de "placeholder/demonstração".** O filtro `DocumentoRn::ehValorPlaceholder` (feito para respostas do VIO) também barrava dados digitados no totem (nome ou RNTRC/tipo/placa/exercício de um caractere repetido, ou `string`) e mostrava "... retornou dado placeholder (ambiente de demonstração) ...". No caminho MANUAL (`origem === 'MANUAL'`, CNH e CRLV, Exp e Rec, cavalo e carreta) o filtro foi retirado por completo: nome "AAAA"/"string", RNTRC "1111"/"xxxxx"/"0" etc. são aceitos; seguem as demais validações (obrigatórios, CPF com DV, validade/tolerância, UF, placa divergente, exercício vencido/futuro, 60 caracteres do nome, 409 se já aprovado por VIO). A leitura automática (QR/VIO) não mudou e continua recusando placeholder. Arquivo: `app/Rn/DocumentoRn.php`; testes: `tests/manual/teste_documento_manual_sem_placeholder.php`, `teste_vio_api_br_regras_crlv_e_rebaixamento.php` (cenário 30 agora "aceito").
- **Etiqueta do AJUDANTE também sem número de retorno.** `ImpressaoAtendimentoController::montarPdf` (destinatário `ajudante`) passa a imprimir apenas "AJUDANTE" (22 pt negrito), o nome do ajudante (15 pt, até 3 linhas) e "Gerado em" (9 pt); o bloco do número (`talent_senha`/`nrRegAcesso`, 60 pt) foi removido, sem placa nem outro campo e sem ajuste de espaçamentos. Nenhuma etiqueta imprime mais o número. Inalterados: uso interno do número, tela final, pré-condição de `gerar-etiqueta` (`concluido` + `ENVIADO` + `talent_senha` não vazia, senão 409), 80x80 mm, margens e a etiqueta de diagnóstico (`ImpressaoTesteController`, que é outro PDF e mantém o 123456 fictício). Testes ajustados: `teste_etiqueta_ajudante`, `teste_etiqueta_ajudante_qa`, `teste_etiqueta_motorista_placa_nome`, `teste_texto_etiqueta`.
- **Comprovante (etiqueta) do MOTORISTA simplificado: placa e nome no lugar do número de retorno.** `ImpressaoAtendimentoController::montarPdf` passa a imprimir "UDLOG" (22 pt negrito), a placa do veículo (`tb_atendimento.placa`, ASCII e maiúscula; 60 pt negrito, reduzida automaticamente pelo `EtiquetaLayout` para caber em 1 linha na área útil de 48 mm), o nome do motorista (15 pt, até 3 linhas, reduzido se necessário) e "Gerado em" (9 pt). Sai somente o número de retorno (`talent_senha`/`nrRegAcesso`); o cabeçalho "UDLOG" e o "Gerado em" foram mantidos. Nada muda no uso interno do número (gravação, tela do totem, validação de `gerar-etiqueta` que continua exigindo `talent_senha`), no tamanho 80x80 mm, nas margens ou no fluxo. Etiqueta do AJUDANTE inalterada. Motorista sem placa gravada recebe 500 "Dados da etiqueta incompletos". Teste novo `tests/manual/teste_etiqueta_motorista_placa_nome.php`; ajustados `teste_etiqueta_ajudante`, `teste_texto_etiqueta` e `teste_etiqueta_ajudante_qa`.
- **Tipo do veículo e da carreta no CRLV manual passa a ser seleção do catálogo (`tb_tipo_veiculos`) com `VEICULO_CARRETA_ATIVO=true`.** Os 4 formulários manuais (cavalo e carreta, Exp e Rec) trocam o campo de texto por uma lista (`<select>`, sem teclado) com `tipos_veiculo_talent` (cavalo) ou `tipos_reboque_talent` (carreta), os mesmos tipos ativos que o modal pós-CRLV já usava (endpoint `tipos-veiculo`, sem endpoint novo). O front exige a seleção e, aprovado o CRLV manual, grava o tipo escolhido por `salvar-tipo-talent` sem reabrir o modal. O backend (`DocumentoController::preencherManualTravado` + `DocumentoRn::preencherManualCrlv`, 8º parâmetro `$tiposPermitidos`) recusa tipo fora do catálogo ativo, vazio ou em texto livre (200 `pode_avancar=false`, "Selecione o tipo do veículo/da carreta entre as opcoes da lista"; nada gravado). Com a flag desligada (catálogo não usado) o texto livre legado é mantido. Arquivos: `app/Controller/DocumentoController.php`, `app/Rn/DocumentoRn.php`, `public/totem/assets/app.js`; teste novo `tests/manual/tipo_manual_selecao_front.js`; testes `teste_carreta_*` e `teste_crlv_vencido_reescaneio` ajustados para usar tipos do catálogo no manual.
- **RNTRC deixou de ser obrigatório (backend).** `salvar-etapa` `confirmacao` e `finalizar` não recusam mais RNTRC vazio (422 `CONFIRMACAO_INCOMPLETA` só por tipo de veículo e demais campos; limite de 20 caracteres mantido quando informado). No check-in Talent, `veiculo.rntc` vai como o inteiro `0` quando vazio e como string (como antes) quando preenchido; `reboque.rntc` segue opcional e omitido quando vazio. Arquivos: `app/Rn/TalentRn.php`, `app/Rn/AtendimentoRn.php`, `app/Controller/AtendimentoController.php`; teste novo `tests/manual/teste_rntrc_opcional.php`.
- **Anexos de OC expiram em 10 dias a partir de `criado_em` da ordem** (qualquer status, inclusive ATIVA), não mais 15 dias após a inativação; órfãos, 10 dias após `criado_em` do anexo. `DIAS_RETENCAO_ORDEM` é constante única em `OrdemColetaGestaoDao`.
- **Talent 2xx sem `nrRegAcesso` cancela o atendimento e orienta o guichê.** Antes, a resposta 2xx sem número utilizável gravava `ENVIADO`/`concluido` com senha nula. Agora `TalentClient` lança `resposta_ilegivel`, `TalentRn` cancela o atendimento (`ENVIO_INDETERMINADO` + `cancelado`, sem sobrescrever `bloqueado`/`concluido`) e `finalizar` responde 422 `TALENT_SEM_REGISTRO` (`dados.acao=guiche_portaria`, sem senha). As fotos das notas vão à quarentena e, na Expedição, a OC não é baixada. Arquivos de código: `app/Rn/TalentClient.php`, `app/Rn/TalentRn.php`, `app/Dao/AtendimentoDao.php`, `app/Controller/AtendimentoController.php`, `public/totem/assets/app.js`, `public/totem/assets/impressao.js`.
- **`CONCLUIR_EXIGE_NUMERO_NOTA`:** decisão do usuário em 2026-10-11 de ativar em produção; conferida em 2026-10-16: está `true` em produção (junto com `TALENT_CHECKIN_ATIVO=true`). O padrão do código e do `.env.example` segue `false`. Documentada a diferença entre ligada (422 `NOTAS_SEM_NUMERO` na digitalização) e desligada (só o `finalizar` recusa número vazio).
- `servico-impressao-local/README.md` atualizado.
- `.env.example` revisado contra todas as leituras de variáveis em `app/`, `util/`, `public/`, `cron/`, `tools/` e `servico-impressao-local/`: organizado em OBRIGATÓRIAS e OPCIONAIS, com comentários curtos e valores fictícios (hosts `exemplo.invalid`, `TALENT_CHECKIN_ATIVO=false`, chaves vazias, `GESTAO_HASH_SALT` vazio).
- `README.md` reescrito.
- Correção da documentação (2026-10-10): registrados como confirmados pelo responsável do projeto os 5 crons em execução, PHP web 8.3, `TALENT_CHECKIN_ATIVO=true` em produção, instalação de dependências por `composer install --no-dev --optimize-autoloader` e `display_errors=Off`; removida a pendência de contrato da vio.api.br (só o comportamento comprovado por código e testes é documentado); validação de método HTTP nas APIs do totem e política de retenção de atendimentos, fotos e aceites LGPD passam a decisão de produto "não será tratado"; contagem de telas do front corrigida para 26; dump do banco externo atualizado (somente estrutura, 2026-10-10).
- Recebimento: o campo de placa passa a aceitar no máximo 7 caracteres (o front exige exatamente 7; o backend não valida o formato).
- Recebimento: a busca manual de cliente (quando o OCR não identifica) mostra no máximo uma sugestão, apenas quando o texto digitado corresponde a um único cliente ativo (CNPJ por prefixo, nome por trecho, normalizados); o motorista confirma tocando; a rota não expõe mais de um cliente nem as demais colunas.
- Totem: os títulos "Leia o QR code da CNH" e "Leia o QR code do CRLV" (Expedição e Recebimento) viram faixas de destaque, CNH em azul UDLOG e CRLV em grafite, para não haver confusão.
- Totem: removido o texto de exemplo (máscara) dos campos de placa; CPF do ajudante aceita apenas 11 números (não permite digitar mais nem confirmar com menos).
- Gestão: o texto de ajuda do login passa a "Formato: nome.sobrenome" (sem nome de pessoa).
- Recebimento: depois de salvar cada nota, o totem mostra uma faixa destacada "Nota N de 5 salva! Coloque a próxima nota no scanner ou toque em Finalizar digitalização." (na 5ª nota: "Limite de 5 notas atingido. Toque em Finalizar digitalização."), que permanece até o motorista tocar em "Capturar nota" ou "Refazer", ou até haver erro ou troca de tela. Substitui o aviso anterior de confirmação do envio; não aparece durante o envio nem após erro de upload.
- Totem (motorista): na tela manual da CNH e na tela "Confirme os dados" (Expedição e Recebimento), o nome aceita só letras (inclusive acentuadas) e espaço, e o CPF aceita só números (máximo 11; o dígito verificador continua validado apenas no backend). Nomes vindos da CNH com apóstrofo, hífen ou ponto só são alterados se o motorista editar o campo.
- Totem (motorista): a validade da CNH usa máscara `DD-MM-AAAA` (o campo insere os hífens; ex.: `20082035` vira `20-08-2035`; rótulo "Validade (DD-MM-AAAA)"). Valores vindos do sistema são exibidos nesse formato e o front envia ao backend como `AAAA-MM-DD`; o backend não mudou. Data incompleta ou inexistente não chama a API e mostra "Informe a validade no formato DD-MM-AAAA".
- Totem (ajudante): o nome aceita só letras e espaço; o CPF exige exatamente 11 números (mensagem "O CPF deve ter 11 números", sem chamar a API), sem verificação de dígito (decisão do usuário).
- Gestão: removidos o aviso fixo de retenção do PDF, a descrição da aba Ativas, a aba "Ativas há mais de 15 dias" e todo o alerta de idade de 15 dias (`DIAS_ATIVAS_ANTIGAS`, `data-idade`, estado "PDF apagado automaticamente").
- Documentação: registrados o deploy verificado em 2026-10-16 e a flag `CONCLUIR_EXIGE_NUMERO_NOTA` ativa em produção.

### Removido
- Do `.env.example`, variáveis sem consumidor no código: `DOCUMENTO_QR_HMAC_KEY`, `VIO_API_BR_CACHE_TTL_DIAS`, `VIO_API_BR_CACHE_HMAC_KEY_V1`, `VIO_API_BR_CACHE_HMAC_VERSION`, `IMPRESSORAS_PERMITIDAS` e `IMPRESSAO_TIMEOUT_MS` (as duas últimas pertencem ao `config.json` do serviço de impressão).

## M11. Higienização e encerramento (2026-10-09)

Fim da Gestão Totem; repositório higienizado.

### Alterado
- `6ac26e9` — `sql/schema.sql` completado com a estrutura atual (aceite LGPD, cache vio.api.br, colunas `vio_api`, modo de captura da CNH, `client_uid`); provado equivalente à estrutura de produção.
- `95d11c5` — a infraestrutura de teste passa a aplicar só o `schema.sql`.
- `d783768` — comentários removidos do código-fonte.

### Corrigido
- `9d44513` — o navegador do mini PC deixa de sugerir dados de motoristas anteriores nos campos de digitação do quiosque (`autocomplete="off"`).

### Removido
- `1a69a1c` — migrations (`sql/migrations/` e `sql/migrations_gestao_coletas/`) e o `favicon.ico` não referenciado da gestão; o `sql/schema.sql` é a única fonte da estrutura.
- `1d74db9` — ferramenta de recálculo da razão normalizada (recálculo descartado pelo usuário).

### Documentação
- `4188fee` — estado atualizado com a higienização e a prova do schema.

## M10. Gestão Totem: logs, ordens de coleta, cadastros (2026-10-08 a 2026-10-09)

### Adicionado
- `c4411ce` (2026-10-08) — logger central (`tb_log_sistema`, `LogSistema`) e retenção de 90 dias de logs e auditoria (`cron/limpar-logs-gestao.php`).
- `5b91bd6` (2026-10-08) — tela de logs para administrador (abas, filtros, paginação e detalhe).
- `d1ffda5` (2026-10-08) — instrumentação do `LogSistema` nos pontos de erro, com teto por categoria e throttle de escrita anônima.
- `325fe32` (2026-10-09) — ordens de coleta na gestão (lista, detalhe, ativar/inativar, baixas pendentes e PDF); o totem passa a baixar a OC por cliente e número.
- `51c7ceb` (2026-10-09) — cadastro de clientes e empresas (criar, editar, inativar, excluir) com aviso de ambiguidade do OCR.
- `2903857` (2026-10-09) — normalização de razão social sem acentos, independente de locale.

### Alterado
- `6ff47ff` (2026-10-09) — F4 oculta "Marcar como resolvida" sem OC única, mostra a data de inativação e avisa cliente inativo.

### Documentação
- `f60ebc2` (2026-10-09) — estado: deploy da F4 e verificação do usuário.
- `3be1665` (2026-10-09) — fechamento da etapa da gestão.

## M9. Gestão Totem: fundação e totens (2026-10-06 a 2026-10-08)

### Adicionado
- `fae1d05` (2026-10-06) — fundação da Gestão Totem (login, perfis, usuários, auditoria), `tools/criar-admin.php` e endurecimento da página do totem.
- `fab53ab` (2026-10-08) — tela de Totens (criar, ativar/desativar, regerar URL) com código `NOME-EMPRESA-HASH16`.
- `93f3751` (2026-10-08) — leão UDLOG na barra lateral recolhida.

### Corrigido
- `9aec6cb` (2026-10-08) — o teclado virtual passa a disparar o evento `input`, liberando o autocomplete de cliente.

### Documentação
- `785ad6f` (2026-10-06), `2c8fa93` e `93baea1` (2026-10-08) — estado atualizado (deploys, diagnóstico da busca de cliente, troca da URL do mini PC).

## M8. Anexo da OC (n8n), remoção da fila do Talent (2026-10-05 a 2026-10-06)

### Adicionado
- `3bc0497` (2026-10-05) — anexo da Ordem de Coleta enviado pelo n8n (`public/api/ordem-coleta-anexo.php`) e anexado ao check-in do Talent; cron `limpar-anexos-ordem-coleta`.

### Removido
- `6a3f353` (2026-10-05) — fila de reenvio ao Talent (`tb_fila_envio`, `FilaEnvioDao`, `cron/reenviar-fila.php`); não há reenvio automático.

### Corrigido
- `ea2c291` (2026-10-06) — impressão: listagem de impressoras via PowerShell JSON e detecção de falta de papel pelo nome base do documento.

## M7. Fluxo QR de CNH/CRLV, confirmação, etiquetas e impressão (2026-10-01 a 2026-10-04)

### Adicionado
- `deb0901`, `cea5c36` (2026-10-01) — fluxo exclusivo por QR para CNH e CRLV (backend e tela de captura).
- `c2dcd0c` (2026-10-04) — RNTRC/Tipo na confirmação, `mensagem_api` do Talent, correção do ajudante e etiqueta em ASCII/48 mm.
- `6933cbc` (2026-10-04) — leitura de QR, ajustes de tela e serviço de impressão local com tarefa de logon.
- `75e4bb1` (2026-10-04) — favicon do totem, título "Totem" e padronização dos botões do modal do número da nota.

### Corrigido
- `0a8c800`, `db7c9b1` (2026-10-01) — `motivo_usuario`, re-escaneio, dados de confirmação, progresso e modal de reprovação.

## M6. Recebimento: OCR/notas e hardening da revisão (2026-09-30 a 2026-10-01)

### Adicionado
- `3a34c9f`, `077675d`, `a21411a` (2026-09-30) — foto da nota em pé, confirmação dos números só ao finalizar a digitalização e OCR de passada única por nota.
- `b37b7fc`, `3c3c18a` (2026-10-01) — conclusão, exclusão, abandono e reconciliação de notas reforçados (quarentena de fotos e crons de abandono e limpeza).

### Corrigido
- `97ae7c9` (2026-09-30) — assets versionados no `index` para evitar cache antigo do navegador.

### Removido
- `2ec9093` (2026-09-30) — integração com o Trello; arquivos de apoio local e `docs/` deixam de ser versionados.

### Documentação
- `fb13a2f` (2026-10-01) — fecha o hardening da revisão e a identificação do cliente.

## M5. vio.api.br e CNH digital (2026-09-26 a 2026-09-28)

### Alterado
- `d56c035` (2026-09-26) — a integração direta com o Serpro é substituída pela vio.api.br, com cache seguro.

### Adicionado
- `d5212cc` (2026-09-28) — suporte à CNH digital de uma página.

### Removido
- `9da2516` (2026-09-28) — legado do Serpro; processamento de documentos reforçado.

### Corrigido
- `bd26c91` (2026-09-28) — tamanho dos botões.

### Documentação
- `5f96bfa`, `5a61c34`, `9306b1c` — ajustes finais deste marco.

## M4. LGPD (2026-09-25)

### Adicionado
- `88c6a31` — aceite LGPD na tela inicial do totem.

### Corrigido
- `30f70c0`, `4cef4a0` — interface final, termo atualizado (aprovação do DPO: ver `documentacao/regras-negocio.md`, **[PENDENTE DE CONFIRMAÇÃO]**), estilo obsoleto removido e alvo do modal ajustado.

### Alterado
- `453f44b` — testes manuais independentes de helpers órfãos.

### Documentação
- `5ad2a4e` — aprovações registradas e validação física preparada.

## M3. Hardening de integridade, JPEG, rate limit e VIO (2026-09-17 a 2026-09-20)

### Corrigido
- `a4b8e0a` (2026-09-17) — proteção da conclusão do atendimento e sanitização de falhas de banco.
- `03af1df` (2026-09-17) — validação segura de imagens JPEG.
- `1e244cc` (2026-09-19) — rate limit, bootstrap, limpeza e migrations (cron `limpar-rate-limit-ocr`).
- `997139c`, `761c0ff`, `4c8665f` (2026-09-20) — VIO: validação e sanitização sem credenciais, faixa de exercício do CRLV (QR e fluxo manual).

### Documentação
- `735390a`, `7b54de8`, `e56cd05`, `a19f4e1`, `0dcf06c`, `ac7fc1b` — ajustes finais deste marco.

## M2. Impressão (serviço local) e Talent (2026-09-14 a 2026-09-16)

### Adicionado
- `44ec896` (2026-09-14) — serviço local de impressão de etiquetas (`servico-impressao-local/`).
- `2369f96` (2026-09-15) — finalização do check-in no Talent com `doctos` e impressão.
- `853857a` (2026-09-16) — CORS/PNA de desenvolvimento e origem de produção do serviço de impressão documentada.

### Alterado
- `b6b5129` (2026-09-15) — fluxos de teste e de produção da impressão separados.

### Corrigido
- `5332a86` (2026-09-15) — validação do conflito HTTP 409 do Talent e encerramento da limpeza.

### Documentação
- `a26dba8` (2026-09-14, integração de workflow com o Trello, removida em `2ec9093`), `0859a49`, `9285147`, `d5aa514`, `a5bb08a`, `fc970a5`, `f7bbbdd`, `93dc551`, `a8a0454`, `6510634`, `effab4b`, `8ddf399`, `e4d53ea`, `1f4d3d5` — atualização de documentos internos e saneamento da lista de pendências.

## M1. Fundação: scanner, clientes, VIO/Talent e ordem de coleta (2026-09-04 a 2026-09-11)

### Adicionado
- `22eeba0` (2026-09-04) — integração com o scanner Netum para notas (Recebimento).
- `b6ab1b0` (2026-09-08) — identificação de clientes pela base local.
- `89b8b5d` (2026-09-09) — integração com a VIO e preparação do check-in no Talent.
- `bdc8d91` (2026-09-11) — consulta real de ordem de coleta por placa (Expedição).

### Documentação
- `ae7f162` (2026-09-04), `a6d668a` (2026-09-11) — atualização de documentos internos.

## Deploys registrados

Não são versões. Servidor de produção: `6a3f353` em 2026-10-05; `fab53ab` em 2026-10-08 (Gestão F0 a F2); até `9d44513` em 2026-10-09 e `4188fee` (higienização); em 2026-10-16 o servidor foi verificado em `82ad36d`.
