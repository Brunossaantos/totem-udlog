-- Migration 023d - tb_rate_limit_vio_status.tipo_documento passa a aceitar 'crlv_reboque'.
--
-- Ordem de aplicacao: depois da 023c, antes da 023e/024 (ver cabecalho da 023a). BANCO ANTES DO
-- CODIGO: sem o valor no ENUM, o polling do CRLV da carreta falharia (valor invalido no
-- INSERT/UPSERT da tabela de rate limit).
--
-- Aditiva: o novo valor e ACRESCENTADO NO FIM da lista (mantem 'cnh' e 'crlv' com o mesmo indice
-- interno); coluna continua NOT NULL, sem DEFAULT. Nenhuma linha e reescrita no MySQL 5.7/MariaDB
-- (alteracao so de metadados quando o ENUM cresce no fim). A tabela e transitoria (janelas de
-- rate limit, limpa pelo cron limpar-rate-limit-ocr).
--
-- Idempotente na pratica: reaplicar apenas reescreve a mesma definicao. Conferir antes (deve
-- retornar o COLUMN_TYPE enum('cnh','crlv')) e depois (enum('cnh','crlv','crlv_reboque')):
--   SELECT COLUMN_TYPE FROM information_schema.COLUMNS
--    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tb_rate_limit_vio_status'
--      AND COLUMN_NAME = 'tipo_documento';
-- Backup: mysqldump de tb_rate_limit_vio_status antes (opcional; tabela transitoria).
-- Rollback (so se NAO houver linha com 'crlv_reboque'; senao o MODIFY falha ou trunca):
--   DELETE FROM tb_rate_limit_vio_status WHERE tipo_documento = 'crlv_reboque';
--   ALTER TABLE tb_rate_limit_vio_status MODIFY COLUMN tipo_documento ENUM('cnh','crlv') NOT NULL;
-- Compativel com MySQL 5.7 e MariaDB.

ALTER TABLE tb_rate_limit_vio_status
    MODIFY COLUMN tipo_documento ENUM('cnh','crlv','crlv_reboque') NOT NULL;
