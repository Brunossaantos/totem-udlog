# SIC: envio único após o check-in no Talent

Integração chamada no `finalizar` (`public/api/atendimento.php?acao=finalizar`), logo depois da baixa da OC, nos casos `ENVIADO` e `JA_ENVIADO` do Talent. Código: `app/Rn/SicClient.php` (HTTP), `app/Rn/SicRn.php` (payload e orquestração), `AtendimentoDao::iniciarEnvioSic`/`gravarResultadoEnvioSic` (estado). Contrato: `docs/doc_sic.html` (Swagger embutido, API SIC v1.5.0, ambiente de **homologação**). Legenda: **[C]** código, **[T: nome]** teste, **[A]** ambiente/terceiro, **[P]** pendente.

## Regras de negócio (decisões do usuário) **[C]**

- O SIC (sistema de controle de acesso que replica o Talent) recebe **um** POST, **uma única vez**, e **só depois** de o Talent confirmar o check-in (`talent_checkin_status='ENVIADO'`). Talent com erro, indeterminado, sem registro ou desligado: **zero** requisições ao SIC.
- Falha do SIC **não** desfaz, altera nem repete o Talent e **não** falha a resposta do `finalizar` (a senha é devolvida e a impressão segue).
- **Sem reenvio, sem cron, sem fila.** Timeout ou erro de conexão = resultado indeterminado: registrado e nunca reenviado.
- Sem duplicidade: a reserva é um UPDATE atômico `sic_status 'NAO_ENVIADO' -> 'ENVIANDO'` com `talent_checkin_status='ENVIADO'` (`AtendimentoDao::iniciarEnvioSic`); só quem vence faz o POST. Concorrência, `finalizar` repetido e `JA_ENVIADO` não reenviam. Um `ENVIANDO` preso por morte do processo também não é reenviado.
- **`SIC_ENVIO_ATIVO` fail-closed**: só o literal `true` liga. Ausente/vazio/outro = nada acontece (nem a reserva). Ligada sem `SIC_API_URL` válida ou sem `SIC_API_TOKEN` (ou com URL `http` fora de localhost): nada é enviado, o estado não é consumido e é registrado o log `sic_falha` (`categoria_erro_sic=config_ausente`).
- Atendimentos já `ENVIADO` no Talent antes da flag ligar e ainda `sic_status='NAO_ENVIADO'` são enviados ao SIC se o `finalizar` for chamado de novo (caminho `JA_ENVIADO`); concluído é terminal, então na prática só acontece em atendimento ainda em andamento.

## Requisição **[C]**

- `POST` em `SIC_API_URL` (homologação: `https://www.f4fsic.com.br/apitotem/api_sic.php`), JSON UTF-8, header `X-Api-Token: <SIC_API_TOKEN>`. Token nunca no corpo, URL, log, resposta ou código.
- cURL: `CURLOPT_CONNECTTIMEOUT=2`, `CURLOPT_TIMEOUT=4`, sem redirecionamento, só http/https. Uma tentativa. O `finalizar` espera o SIC no máximo ~4 s (decisão do usuário, antes 3 s/8 s) antes de devolver a senha ao totem; estourar o tempo = resultado indeterminado (`sic_codigo='timeout'`), sem retry, Talent inalterado. Constantes `SicClient::CONNECT_TIMEOUT_SEGUNDOS` e `TIMEOUT_SEGUNDOS`.
- Payload = subconjunto montado por `SicRn::montarPayload` a partir de `TalentRn::montarPayloadSemAnexos` (as mesmas regras e fontes do Talent, sem duplicar regra): campos indisponíveis são **omitidos** (nunca `null`/`''`).

| Campo SIC | Origem |
|---|---|
| `tipoEmbDesemb`, `cnpjDepositante` | iguais ao Talent (`Embarque`/`Desembarque`; 14 dígitos) |
| `veiculo.placa`, `veiculo.tipo` | placa do cavalo normalizada; tipo do catálogo do Talent (`veiculo_tipo_talent`, ou `crlv_tipo_veiculo` com `VEICULO_CARRETA_ATIVO` desligado) |
| `motorista.nome` (máx 60), `motorista.nrCNH`, `motorista.validadeCNH` | `motorista_nome`, `cnh_numero`, `cnh_validade` em **ISO `AAAA-MM-DD`** (o Talent continua em `dd/mm/aaaa`). O CPF do motorista **não** é enviado |
| `nomeTransportadora` (máx 50) | só Expedição; `transportadora_nome` da OC |
| `reboque.placa`, `reboque.tipo` | só com carreta (`VEICULO_CARRETA_ATIVO` + `exige_carreta=1`); omitido sem carreta |
| `ajudantes[]` `{nome (máx 50), cpf}` | só com ajudante |
| `temPernoite` | `tb_cliente.tem_pernoite` por CNPJ (booleano; o SIC o ignora). Segue a flag `TALENT_ENVIAR_PESAGEM_PERNOITE` |
| `doctos[]` `{nrDocto}` | sem `tipo`; Expedição: a OC; Recebimento: os números das notas (o SIC só usa o 1º no Embarque) |

Nunca enviados: `anexos`, `cnpjArmazem`, `exigePesagem`, `veiculo.uf/rntc/anoLicenciamento`, `reboque.uf/rntc/anoLicenciamento`, `motorista.cpf`.

Exemplo fictício (Expedição com carreta e ajudante):

```json
{
  "tipoEmbDesemb": "Embarque",
  "cnpjDepositante": "22518066000100",
  "veiculo": { "placa": "FIC1A23", "tipo": "Cavalo Mecânico" },
  "motorista": { "nome": "MOTORISTA FICTICIO", "nrCNH": "12345678901", "validadeCNH": "2030-12-20" },
  "nomeTransportadora": "TRANSPORTADORA FICTICIA LTDA",
  "reboque": { "placa": "REB1A23", "tipo": "Sider" },
  "ajudantes": [ { "nome": "AJUDANTE FICTICIO", "cpf": "52998224725" } ],
  "temPernoite": false,
  "doctos": [ { "nrDocto": "OC-0001" } ]
}
```

## Pré-requisitos do SIC (sem eles a API devolve 400 e avisa o suporte por e-mail) **[C]**

Obrigatórios: `tipoEmbDesemb`, `veiculo.placa` (7 letras/números), `cnpjDepositante` (14 dígitos), `motorista.nome` e `motorista.nrCNH`. Se faltar qualquer um, o SIC **não é chamado**: `sic_status='NAO_ENVIADO_PRE_REQUISITO'` e `sic_codigo` com um motivo fixo (`sem_nrcnh`, `placa_invalida`, `dados_obrigatorios` ou `payload_invalido`), sem dado pessoal. `nrCNH` é opcional no Talent (campo digitado/lido do VIO); por isso atendimentos sem número da CNH não chegam ao SIC.

## Resposta e registro **[C]**

- Sucesso = HTTP 200 **e** `sucesso===true`: `sic_status='ENVIADO'`, `sic_http_status=200`, `sic_id_fac`, `sic_ja_existia`.
- Qualquer outro resultado = `sic_status='ERRO'`: `sic_http_status` (se houve resposta) e `sic_codigo` = código do SIC (lista fixa: `CORPO_VAZIO`, `JSON_INVALIDO`, `TIPO_INVALIDO`, `PLACA_INVALIDA`, `CNPJ_INVALIDO`, `MOTORISTA_INVALIDO`, `NAO_AUTORIZADO`, `PRE_ENTRADA_NAO_ENCONTRADA`, `PRE_ENTRADA_AMBIGUA`, `UPDATE_NAO_APLICADO`, `CLIENTE_NAO_CADASTRADO`, `METODO`, `BANCO_INDISPONIVEL`, `ERRO_INTERNO`, `NAO_CONFIGURADO`) ou, se ausente/desconhecido, a categoria interna (`timeout`, `erro_conexao`, `erro_indeterminado`, `resposta_ilegivel`, `erro_validacao`, `erro_autenticacao`, `nao_encontrado`, `conflito`, `regra_negocio`, `erro_servidor`, `erro_http`, `excecao`).
- O corpo bruto e o texto `erro` do SIC **não** são guardados em `tb_atendimento` nem em `tb_log_sistema`. Desde 2026-12-23, por decisão do usuário, a mensagem enviada e a retornada ficam **só** em `tb_integracao_log` (tela Web Service da Gestão, só `admin`, sem retenção; o token nunca é gravado; ver fluxo 17). O log `sic_falha` (`tb_log_sistema`, nível ERRO) leva só `id_atendimento`, `id_totem`, `tipo`, `http`, `categoria_erro_sic` e `codigo_sic` (enums/inteiros).
- A resposta do `finalizar` ao totem não carrega nenhum dado do SIC.

## Homologação e limites **[A]** **[P]**

- A homologação grava em `BD_SYS_HOMOLOGA`, exige uma PRE-FAC aberta **hoje** para a placa do cavalo e cliente cadastrado pelo CNPJ, e o acesso é liberado por IP (n8n). Erros disparam e-mail ao suporte da UDLOG (efeito real).
- A SIC de **produção** (URL e token) **não está definida**; a flag segue `false`.
- Validação ponta a ponta com `200` e `id_fac` real exige uma PRE-FAC do dia criada no SIC: não validada. Em 2026-12-11 (2 chamadas reais, dados fictícios): Embarque completo direto pelo `SicClient` e via `finalizar` (banco `qa_`, Talent mock, SIC real) responderam `404 PRE_ENTRADA_NAO_ENCONTRADA` (sem PRE-FAC do dia), gravando `sic_status='ERRO'`, `sic_http_status=404`, `sic_codigo='PRE_ENTRADA_NAO_ENCONTRADA'`, sem afetar o Talent nem a resposta do `finalizar`. Provado: TLS/autenticação/URL/cabeçalho aceitos e a API lê o payload até a busca da pré-entrada. Não provado: aceite do payload com 200 e `id_fac`.

## Testes **[T]**

`tests/manual/teste_sic_envio_unico.php` (banco `qa_`, Talent e SIC = `php -S` local, token falso; ~1 min). Chamada real opcional à homologação: `tests/manual/teste_sic_homologacao_real.php` (exige `--confirmo-chamadas-reais`; no máximo 2 chamadas, por padrão 1 — Embarque completo com o token do `.env`; `--com-token-invalido` e `--com-desembarque` somam 1 cada; dados fictícios, token sem imprimir; `SIC_TESTE_CA_BUNDLE` aponta o bundle de CA).
