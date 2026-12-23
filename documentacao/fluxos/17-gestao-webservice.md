# 17 - Gestão: Web Service / log de acesso

Tela `/gestao/webservice.php` (só `admin`): uma linha por chamada que o totem fez ao **Talent** (`POST {base}/Portaria/Checkin`) ou ao **SIC** (`SIC_API_URL`), com a mensagem enviada e a mensagem retornada completas. Equivale à tela "Web Service / Integração / log de acesso" do Talent. A VIO não faz parte.

## Decisões do usuário (2026-12-23)

- Gravar o JSON enviado ao Talent e ao SIC e a resposta, **com todos os dados**: CPF, CNH e nomes do motorista e do ajudante aparecem **sem máscara**. Isto muda a regra anterior do projeto ("nunca guardar corpo/payload"): a regra vale agora para todas as demais tabelas e logs; esta tabela é a exceção deliberada.
- **Não apagar nunca**: sem retenção, sem cron de limpeza.
- **Só `admin`** vê a lista, o detalhe e o JSON do detalhe.
- Dos anexos só o **nome e o tamanho em KB**; o `valueBase64` não é guardado.
- Chamadas anteriores à criação da tabela não existem no log (sem backfill).

## Banco

Tabela `tb_integracao_log` (`sql/schema.sql`, migration `sql/migrations/026_tb_integracao_log.sql`; ver `documentacao/banco-dados.md`). Sem FK para `tb_atendimento`: o log é permanente e não pode impedir (nem sofrer) a exclusão de um atendimento; `id_atendimento` é só índice.

## Gravação

- `app/Dao/IntegracaoLogDao::registrar()` é chamado **depois** do retorno do HTTP e **antes** de gravar o status do Talent/SIC, em `TalentRn::processarCheckin` (`registrarLogTalent`) e `SicRn::enviarAposTalent` (`registrarLogSic`). Uma linha por tentativa (reenvio = nova linha; `item` = nº da tentativa do atendimento naquele serviço).
- **Nunca derruba o envio**: `registrar()` captura `Throwable` e devolve `false`; só `error_log` com serviço, `id_atendimento` e classe da exceção (sem mensagem, sem corpo, sem dado pessoal). Tabela ausente (banco ainda não migrado) é tratada como qualquer outra falha do log: o `finalizar`, os status do Talent/SIC e a resposta ao totem ficam idênticos.
- Captura do corpo: `TalentClient::checkin()` e `SicClient::enviar()` guardam `http` e corpo (limitado a 64 KB + 1) numa propriedade privada exposta por `ultimaChamada()`. A assinatura e o retorno de `checkin()`/`enviar()` não mudaram (há dublês de teste que sobrescrevem esses métodos).
- Mensagem enviada: o payload real; cada item de `anexosGZip` vira `{"nome":"...","tamanhoKb":N}` (KB de 1024 bytes do **texto base64** já em gzip, 1 casa decimal). Teto 256 KB. Retornada: corpo bruto, teto 64 KB (`*_truncada=1` quando cortado, sem partir caractere UTF-8; bytes inválidos viram U+FFFD). O header de autenticação nunca é gravado.
- Status: Talent `sucesso` = nrRegAcesso utilizável; `indeterminado` = timeout, resposta truncada, erro indeterminado ou 2xx sem `nrRegAcesso`; `erro` = os demais. SIC: `sucesso` (inclui `ja_existia`), `indeterminado` = timeout/erro indeterminado, `erro` = os demais. Em timeout ou resposta truncada o curl não devolve o corpo parcial: `mensagem_retornada` fica `NULL` e `erro_categoria` explica.
- Sem linha quando não há chamada: SIC desligado, sem token/URL, sem `nrCNH` (pré-requisito), ou Talent com erro (o SIC só roda após sucesso do Talent).

## Mapeamento das colunas (interpretação do totem)

| Coluna da tela | Origem |
|---|---|
| Dt. início / Dt. fim acesso | `iniciado_em` / `finalizado_em` (segundos, fuso -03:00); a duração aparece sob o fim ("8,4 s", "420 ms") |
| Web Service | `servico`: Talent ou SIC |
| Endpoint | `/Portaria/Checkin` (Talent) ou o caminho de `SIC_API_URL`, sem host nem query |
| Nr. docto integração | primeiro `doctos[0].nrDocto` do payload. Expedição: número da ordem de coleta. Recebimento: só a primeira nota (a lista completa está na mensagem enviada) |
| Item | nº da tentativa daquele atendimento naquele serviço (1, 2, ...). Não existe "item" real no contrato |
| CNPJ acesso | Talent: `cnpjArmazem`; SIC: `cnpjDepositante` (o payload do SIC não tem armazém) |
| Status | Sucesso / Erro / Indeterminado (texto + ícone + forma; paleta UDLOG, sem verde/vermelho) |

## Tela

- Filtros por GET com lista permitida: período De/Até (padrão últimos 30 dias; `de=&ate=` vazios = todo o período; atalhos Hoje, 7, 30 e 90 dias), Web Service, Status, Nr. docto (prefixo, usa índice), CNPJ (prefixo de dígitos), nº do atendimento (exato), linhas por página (25/50/100).
- Ordenação clicável com `aria-sort` e whitelist SQL: início (padrão, decrescente), fim, serviço, status (ordem do ENUM) e docto. `TETO_CONTAGEM` 10.000 ("mais de 10.000") e `MAX_PAGINA` 400. Contador "Mostrando de X até Y de N registros." A **lista não lê as colunas de mensagem**.
- Aviso permanente (`gestao-nota-permanente`): mensagens completas com dados pessoais, só admin, sem prazo de exclusão.
- **Visualizar**: link para `/gestao/webservice-chamada.php?id=N`. Com JavaScript, `gestao.js` abre o modal "Mensagens da chamada" (`<dialog>`, foco no Fechar, ESC, fundo e X fecham, foco volta ao link, conteúdo rola por dentro) buscando o mesmo endereço com `Accept: application/json`; todo texto entra por `textContent`. Sem JavaScript, o link abre a página de detalhe com o mesmo conteúdo. Escolhido buscar sob demanda (e não embutir o JSON na lista) para não enviar até 100 mensagens com dados pessoais em cada página e porque a CSP (`script-src 'self'`) proíbe script inline.
- Tabela inexistente: mensagem amigável (200) na lista e no detalhe; erro de banco: 500 amigável sem SQL.

## Arquivos

`app/Dao/IntegracaoLogDao.php` (escrita), `app/Dao/WebServiceLogDao.php` (leitura), `app/Controller/GestaoWebServiceController.php`, `app/Views/gestao/webservice.php`, `webservice-chamada.php`, `public/gestao/webservice.php`, `webservice-chamada.php`, `util/IntegracaoLogMensagem.php`, trechos novos em `gestao.css`, `gestao.js`, `_helpers.php` (ícone) e `GestaoContexto::MENU`.

## Testes

`tests/manual/teste_integracao_log_webservice.php` (gravação, 81 verificações), `teste_gestao_webservice.php` (tela, 93), `gestao_webservice_layout.js` (navegador, 196). Mocks locais; nunca o Talent/SIC reais.

## Pendências

- Auditoria: "ver mensagem de chamada" não está no catálogo fechado `AuditoriaDao::ACOES`; a tela expõe dado pessoal sem máscara. Decisão do usuário.
- Crescimento sem retenção: ver riscos em `documentacao/banco-dados.md`.
- A migration 026 é aplicada à mão em produção, banco antes do código.
