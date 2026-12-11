-- Migration 024 - adiciona tb_atendimento.cnh_numero (numero da CNH do motorista).
--
-- Aditiva: coluna nova NULL, sem DEFAULT e sem indice; nao altera nem apaga dado
-- existente. O valor (somente digitos, 1 a 20) vem do campo "No Registro" da leitura
-- VIO ou e digitado pelo motorista (opcional) e segue no check-in Talent como
-- motorista.nrCNH. Texto plano, como motorista_cpf. Nunca vai para log.
--
-- Ordem em producao: aplicar ESTA migration ANTES de publicar o codigo (o codigo novo
-- grava a coluna). Nao e idempotente (reaplicar falha com coluna duplicada): conferir
-- antes com o SELECT abaixo (deve retornar 0).
--   SELECT COUNT(*) FROM information_schema.COLUMNS
--    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tb_atendimento' AND COLUMN_NAME = 'cnh_numero';
-- Backup de tb_atendimento antes (mysqldump). Rollback: ALTER TABLE tb_atendimento DROP COLUMN cnh_numero;
-- (o codigo antigo ignora a coluna; reverter codigo nao exige reverter o banco).

ALTER TABLE tb_atendimento
    ADD COLUMN cnh_numero VARCHAR(20) NULL AFTER cnh_validade;
