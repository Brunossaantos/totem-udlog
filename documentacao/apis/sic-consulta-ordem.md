# API de consulta de ordens de coleta (para o SIC)

Documento para entrega ao SIC. Descreve a API do totem UDLOG que informa, a partir da placa de uma pré-entrada, se existe ordem de coleta ativa para ela.

Índice: [APIs](README.md) | [implantação](../implantacao.md)

## Resumo

| Item | Valor |
|---|---|
| URL | `https://totem.udlog.online/api/sic-consulta-ordem.php` |
| Método | `GET` (qualquer outro método responde 405) |
| Autenticação | `Authorization: Bearer <SUA_CHAVE>` (chave entregue pela UDLOG por canal seguro) |
| Parâmetro | `placa` (query string, obrigatório) |
| Formato | JSON UTF-8 |
| Protocolo | somente HTTPS (HTTP responde 403) |
| Efeito | **somente leitura**: não baixa a ordem nem altera status |

## Regras de negócio

- A API devolve **somente ordens com status `ATIVA`** cuja data de criação esteja nos **últimos 10 dias**. Ordens com mais de 10 dias, mesmo que ainda não tenham sido inativadas pela rotina automática da UDLOG, não aparecem. Ordens inativas (por exemplo, já usadas no check-in do totem) não aparecem.
- Pode haver **mais de uma ordem para a mesma placa** (já ocorreram até 3). Todas são devolvidas, da **mais recente para a mais antiga** (`criado_em` decrescente; em empate, a de cadastro mais recente primeiro).
- **Teto de 5 ordens por resposta.** Se houver mais, vêm as 5 mais recentes e a resposta informa `total_encontradas` (quantas existem) e `truncado: true`. Nada é omitido sem aviso.
- A situação do cadastro do cliente (ativo ou inativo) **não** filtra: a ordem aparece de qualquer forma.
- **Nenhuma ordem para a placa não é erro:** responde `200` com `total: 0` e `ordens: []`.
- A placa é aceita em maiúscula ou minúscula, com ou sem hífen (`ABC1D23`, `abc1d23`, `ABC-1D23`, `abc-1234`). Ela é comparada com a placa gravada na ordem sem diferenciar maiúsculas de minúsculas e sem considerar o hífen.
- A API **nunca devolve CNH** nem identificadores internos da UDLOG.

## Autenticação

Envie o cabeçalho `Authorization: Bearer <SUA_CHAVE>` em toda chamada. A chave é secreta, exclusiva do SIC e só trafega por HTTPS; não a coloque em URL nem em logs. Se for exposta, avise a UDLOG para trocá-la.

Tentativas com chave inválida são limitadas: **10 falhas em 15 minutos** bloqueiam novas chamadas com `429` (`Retry-After: 900`) durante a janela, inclusive com a chave correta. Chamadas corretas não contam.

## Requisição

```
GET /api/sic-consulta-ordem.php?placa=ABC1D23
Authorization: Bearer <SUA_CHAVE>
```

`placa`: 7 letras/números (padrão antigo `ABC1234` ou Mercosul `ABC1D23`), com hífen opcional depois do terceiro caractere. Curingas (`%`, `_`, `*`), espaços, acentos, tamanho diferente de 7 ou valor repetido (`placa[]=...`) respondem `422`.

## Resposta de sucesso (200)

```json
{
  "sucesso": true,
  "dados": {
    "total": 2,
    "total_encontradas": 2,
    "truncado": false,
    "ordens": [
      {
        "numero_ordem_coleta": "OC-2026-000123",
        "criado_em": "2026-12-16T09:41:07-03:00",
        "transportadora": { "nome": "TRANSPORTES EXEMPLO LTDA", "cnpj": "12345678000199" },
        "motorista_nome": "JOAO DA SILVA EXEMPLO",
        "placa": "ABC1D23",
        "cliente": { "nome": "CLIENTE EXEMPLO S.A.", "cnpj": "98765432000110" },
        "pdf": {
          "disponivel": true,
          "nome": "OC-2026-000123.pdf",
          "tamanho_bytes": 48213,
          "sha256": "3f2a...(64 caracteres hexadecimais)...9c1d",
          "base64": "JVBERi0xLjQK...(PDF codificado em base64)..."
        }
      },
      {
        "numero_ordem_coleta": "OC-2026-000098",
        "criado_em": "2026-12-12T15:02:44-03:00",
        "transportadora": { "nome": null, "cnpj": null },
        "motorista_nome": "MARIA EXEMPLO",
        "placa": "ABC1D23",
        "cliente": { "nome": "CLIENTE EXEMPLO S.A.", "cnpj": "98765432000110" },
        "pdf": { "disponivel": false, "motivo": "nao_disponivel" }
      }
    ]
  }
}
```

Sem ordem para a placa:

```json
{ "sucesso": true, "dados": { "total": 0, "total_encontradas": 0, "truncado": false, "ordens": [] } }
```

### Campos de `dados`

| Campo | Tipo | Descrição |
|---|---|---|
| `total` | inteiro | Quantidade de ordens nesta resposta (`ordens.length`). |
| `total_encontradas` | inteiro | Quantas ordens ativas, dentro de 10 dias, existem para a placa. |
| `truncado` | booleano | `true` quando `total_encontradas` é maior que `total` (teto de 5 ordens; vêm as mais recentes). |
| `ordens` | lista | Da mais recente para a mais antiga. |

### Campos de cada ordem

| Campo | Tipo | Descrição |
|---|---|---|
| `numero_ordem_coleta` | texto | Número da ordem. |
| `criado_em` | texto | Data/hora de criação da ordem, ISO 8601 com fuso `-03:00` (horário de Brasília). |
| `transportadora.nome` / `.cnpj` | texto ou `null` | Transportadora prevista. CNPJ só com dígitos. |
| `motorista_nome` | texto ou `null` | Nome do motorista previsto. |
| `placa` | texto | Placa da ordem, maiúscula e sem hífen. |
| `cliente.nome` / `.cnpj` | texto ou `null` | Cliente da ordem. CNPJ só com dígitos. |
| `pdf` | objeto | PDF da ordem; ver abaixo. |

Campo sem valor cadastrado vem como `null` (nunca é inventado nem omitido). Novos campos poderão ser acrescentados no futuro; ignore campos desconhecidos.

### PDF

O PDF da ordem vai **dentro do JSON, em base64**.

- `pdf.disponivel: true`: traz `nome`, `tamanho_bytes` (do arquivo decodificado), `sha256` (hash do arquivo decodificado, em minúsculas) e `base64`. Confira o `sha256` depois de decodificar.
- `pdf.disponivel: false`: traz `motivo`:
  - `nao_disponivel`: a ordem não tem PDF anexado, o arquivo não está mais disponível ou não passou na verificação de integridade;
  - `limite_resposta`: o PDF existe, mas ultrapassaria os tetos (por arquivo, 5 MiB; por resposta, 10 MiB somados). A ordem continua na resposta, só sem o PDF. Os PDFs são incluídos na ordem da lista, da mais recente para a mais antiga.
- A ordem **sempre** aparece com seus dados, mesmo sem PDF.
- Uma resposta com PDFs pode chegar a cerca de 14 MB (10 MiB em base64); configure o cliente HTTP com timeout e limite de tamanho de resposta compatíveis.

## Erros

Formato: `{ "sucesso": false, "erro": "<mensagem>", "codigo": "<CODIGO>", "dados": [] }`.

| HTTP | `codigo` | Quando | O que fazer |
|---|---|---|---|
| 401 | `NAO_AUTORIZADO` | Cabeçalho `Authorization` ausente, sem `Bearer` ou chave errada. | Corrigir a chave. Falhas repetidas levam ao 429. |
| 403 | `HTTPS_OBRIGATORIO` | Chamada sem HTTPS. | Usar `https://`. |
| 405 | `METODO_NAO_PERMITIDO` | Método diferente de `GET` (resposta traz `Allow: GET`). | Usar `GET`. |
| 422 | `PLACA_INVALIDA` | `placa` ausente, vazia, repetida, com curinga ou fora do formato de 7 caracteres. | Corrigir a placa; não repetir a mesma chamada. |
| 429 | `MUITAS_TENTATIVAS` | Limite de falhas de autenticação excedido (traz `Retry-After`, em segundos). | Aguardar o `Retry-After` e corrigir a chave. |
| 500 | `ERRO_INTERNO` | Falha inesperada do lado da UDLOG (a resposta não detalha a causa). | Tentar de novo mais tarde; se persistir, avisar a UDLOG. |
| 503 | `INDISPONIVEL` | A API ainda não foi habilitada no servidor (sem chave configurada). | Avisar a UDLOG. |

Ordem de verificação: método, HTTPS, chave e, só então, a placa. Toda resposta leva `Cache-Control: no-store` e `X-Content-Type-Options: nosniff`. A API não habilita CORS (uso servidor a servidor, não pelo navegador).

## Exemplos

Consulta simples (sem exibir o PDF):

```bash
curl -sS -G "https://totem.udlog.online/api/sic-consulta-ordem.php" \
  --data-urlencode "placa=ABC1D23" \
  -H "Authorization: Bearer <SUA_CHAVE>"
```

Salvar o PDF da primeira ordem (requer `jq`):

```bash
curl -sS -G "https://totem.udlog.online/api/sic-consulta-ordem.php" \
  --data-urlencode "placa=ABC1D23" \
  -H "Authorization: Bearer <SUA_CHAVE>" \
| jq -r '.dados.ordens[0].pdf.base64' | base64 -d > ordem.pdf
```

Sem ordem para a placa:

```bash
curl -sS -G "https://totem.udlog.online/api/sic-consulta-ordem.php" \
  --data-urlencode "placa=ZZZ9Z99" -H "Authorization: Bearer <SUA_CHAVE>"
# {"sucesso":true,"dados":{"total":0,"total_encontradas":0,"truncado":false,"ordens":[]}}
```

## Observações

- A API é **somente leitura**. A baixa (inativação) da ordem continua acontecendo no check-in do totem; consultar não altera nada.
- Dados pessoais: a CNH prevista da ordem **não** é devolvida. Os nomes e CNPJs devolvidos devem ser usados só para a finalidade da pré-entrada.
- A UDLOG não registra placa, CNPJ, nomes nem número de ordem nos logs desta API; registra só o código HTTP e o motivo das recusas.
- O limite de tentativas inválidas é contado pelo endereço IP visto pelo servidor da UDLOG (sem restrição de IP de origem).
