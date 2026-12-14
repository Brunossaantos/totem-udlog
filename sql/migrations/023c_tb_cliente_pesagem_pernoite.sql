-- Migration 023c - tb_cliente: flags exige_pesagem e tem_pernoite.
--
-- Ordem de aplicacao: depois da 023b, antes da 023d (ver cabecalho da 023a). BANCO ANTES DO
-- CODIGO. Em `main` (de5d52f) NENHUMA das duas colunas existe (confirmado pelo diff de
-- information_schema entre o schema de `main` e o atual).
--
-- Aditiva: duas colunas novas TINYINT(1) NOT NULL DEFAULT 0; clientes existentes ficam com 0
-- (sem pesagem e sem pernoite = comportamento atual). Nenhum dado e apagado. O Talent so
-- recebe pesagem/pernoite se TALENT_ENVIAR_PESAGEM_PERNOITE=true (ver documentacao/implantacao.md).
--
-- Nao e idempotente (reaplicar falha com coluna duplicada, sem efeito parcial). Conferir antes
-- (deve retornar 0):
--   SELECT COUNT(*) FROM information_schema.COLUMNS
--    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tb_cliente'
--      AND COLUMN_NAME IN ('exige_pesagem','tem_pernoite');
-- Conferencia depois (mesmo SELECT: deve retornar 2).
-- Backup: mysqldump de tb_cliente antes. Rollback:
--   ALTER TABLE tb_cliente DROP COLUMN exige_pesagem, DROP COLUMN tem_pernoite;
-- (perde a marcacao feita pela Gestao depois da aplicacao; o codigo de `main` ignora as colunas).
-- Compativel com MySQL 5.7 e MariaDB. tb_cliente tem dezenas de linhas (38 registradas).

ALTER TABLE tb_cliente
    ADD COLUMN exige_pesagem TINYINT(1) NOT NULL DEFAULT 0 AFTER ativo,
    ADD COLUMN tem_pernoite TINYINT(1) NOT NULL DEFAULT 0 AFTER exige_pesagem;
