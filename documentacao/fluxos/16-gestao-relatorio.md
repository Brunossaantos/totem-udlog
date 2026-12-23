# 16 - Gestão: relatório de atendimentos

Índice: [fluxos](README.md) | [regras de negócio](../regras-negocio.md) | [banco de dados](../banco-dados.md) | Fluxos de origem: [02 Expedição](02-expedicao.md) e [03 Recebimento](03-recebimento.md)

Telas `public/gestao/atendimentos.php` (lista) e `public/gestao/atendimentos-exportar.php` (CSV). Menu: "Relatório".

## Objetivo

Listar tudo o que passou pelo totem em Recebimento e Expedição, em tabela própria (sem biblioteca de terceiros; a CSP da Gestão é `script-src 'self'; style-src 'self'`), com resumo, filtros, ordenação, paginação e exportação CSV.

## Perfil

Somente `admin`. Usuário comum e anônimo são recusados como nas demais telas de admin. Rotas só `GET`.

## Interpretações (decisão do orquestrador; o usuário pode corrigir)

1. "Os que passaram" = atendimentos com `status = 'concluido'`. Cancelados, em andamento e bloqueados não entram.
2. Colunas: Data/hora (conclusão), Placa, Cliente (só o nome) e Tipo (selo Recebimento/Expedição). Não aparecem motorista, ajudante, CPF, CNH, CNPJ, transportadora, notas, senha, FAC, totem nem a placa do reboque.
3. Data/hora de conclusão = `COALESCE(talent_enviado_em, atualizado_em)`. O código só grava `status='concluido'` junto com `talent_enviado_em = NOW()` (`AtendimentoDao.php:830`), então o fallback é defensivo.

## Tela

- Cartões-resumo: Total, Recebimentos, Expedições (do filtro aplicado). Acima de 10.000 registros o total mostra "mais de 10.000" e a divisão por tipo mostra "—".
- Filtros (GET, lista permitida): período de/até (padrão últimos 30 dias; atalhos Hoje, 7, 30, 90 dias; campos vazios = todo o período), tipo, placa (normalizada: maiúscula, sem hífen/espaço, parcial, até 8), cliente (trecho, sem caixa e sem acento, até 100), linhas por página (25/50/100). Valor inválido: mensagem no campo e filtro ignorado.
- Tabela: ordenação clicável por Data/hora (padrão, decrescente), Placa, Cliente e Tipo, com `aria-sort` e whitelist no SQL; desempate por `id_atendimento DESC`. Cabeçalho fixo no desktop; até 1099 px as linhas viram cartões com rótulo.
- Paginação Anterior/Próxima, `MAX_PAGINA` 400 (página maior redireciona à última), contador "Exibindo X a Y de N registros", estado vazio com link para limpar.

## CSV

`atendimentos-exportar.php` com os mesmos filtros e a mesma ordem. UTF-8 com BOM, separador `;`, cabeçalho `Data/hora;Placa;Cliente;Tipo`, datas `dd/mm/aaaa HH:MM`, células iniciadas por `= + - @`, tab ou CR recebem `'` na frente. Teto de 20.000 linhas; se truncar, a última linha avisa. Leitura em streaming (cursor sem buffer na conexão, restaurado ao final). Cabeçalhos: `Content-Disposition: attachment; filename="relatorio-atendimentos-AAAAMMDD.csv"`, `Cache-Control: no-store, private`, `X-Content-Type-Options: nosniff`. A exportação e a consulta não gravam auditoria (o catálogo de ações é fechado).

## Segurança

PDO com prepared statements (nenhum texto do usuário vai ao SQL), escape com `h()`, nenhum dado pessoal além de placa e nome do cliente, sem script ou estilo inline. Falha de banco: página 500 e `error_log` apenas com o nome da classe da exceção.

## Desempenho e riscos

`tb_atendimento` não tem índice por data nem por tipo; as consultas fazem varredura limitada por `status` (`idx_status`). Custo contido por: contagem com teto 10.000, `MAX_PAGINA` 400 e CSV 20.000. Produção tem cerca de 70 atendimentos; reavaliar índice se o volume crescer muito. Sem migration.

## Testes

`tests/manual/teste_gestao_relatorio.php` (125 verificações) e `tests/manual/gestao_relatorio_layout.js` (222, larguras 360 a 1920 px); `gestao_responsivo.js` inclui a rota.
