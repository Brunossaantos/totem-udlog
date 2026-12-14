-- Migration 023b - tb_atendimento: tipo de veiculo e carreta (reboque). 25 colunas novas.
--
-- Ordem de aplicacao: depois da 023a, antes da 023c (ver cabecalho da 023a). BANCO ANTES DO
-- CODIGO: aplicar ANTES de publicar o codigo da branch (o codigo novo le/grava as colunas).
--
-- Aditiva: so colunas novas; nenhuma coluna existente e alterada, nenhum dado e apagado.
-- Linhas existentes ficam com id_tipo_veiculo/tipo_veiculo_nome/veiculo_tipo_talent/
-- reboque_tipo_talent/exige_carreta/placa_reboque e todos os crlv_reboque_* = NULL, e com os
-- padroes crlv_reboque_origem_validacao = 'NAO_VALIDADO', crlv_reboque_status_revisao = 'OK' e
-- crlv_reboque_status_processamento = 'PENDENTE' (os mesmos padroes das colunas crlv_*).
-- exige_carreta NULL = decisao nao registrada (atendimentos antigos). Sem indice novo, sem FK.
-- Os campos crlv_reboque_* espelham os crlv_* (ver 005/006/007/015 historicas).
--
-- Nao e idempotente (reaplicar falha com coluna duplicada, sem efeito parcial: e um unico ALTER
-- atomico). Conferir antes (deve retornar 0):
--   SELECT COUNT(*) FROM information_schema.COLUMNS
--    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tb_atendimento'
--      AND (COLUMN_NAME LIKE 'crlv\_reboque\_%' OR COLUMN_NAME IN ('id_tipo_veiculo','tipo_veiculo_nome',
--           'veiculo_tipo_talent','reboque_tipo_talent','exige_carreta','placa_reboque'));
-- Conferencia depois (mesmo SELECT: deve retornar 25).
-- Backup: mysqldump de tb_atendimento antes. Rollback (so se a flag VEICULO_CARRETA_ATIVO nunca
-- gravou dado util; senao os dados da carreta se perdem):
--   ALTER TABLE tb_atendimento
--     DROP COLUMN id_tipo_veiculo, DROP COLUMN tipo_veiculo_nome, DROP COLUMN veiculo_tipo_talent,
--     DROP COLUMN reboque_tipo_talent, DROP COLUMN exige_carreta, DROP COLUMN placa_reboque,
--     DROP COLUMN crlv_reboque_ano, DROP COLUMN crlv_reboque_uf, DROP COLUMN crlv_reboque_rntc,
--     DROP COLUMN crlv_reboque_tipo_veiculo, DROP COLUMN crlv_reboque_origem_validacao,
--     DROP COLUMN crlv_reboque_status_revisao, DROP COLUMN crlv_reboque_validado_em,
--     DROP COLUMN crlv_reboque_snapshot_placa, DROP COLUMN crlv_reboque_snapshot_exercicio,
--     DROP COLUMN crlv_reboque_snapshot_uf, DROP COLUMN crlv_reboque_snapshot_rntc,
--     DROP COLUMN crlv_reboque_snapshot_tipo_veiculo, DROP COLUMN crlv_reboque_status_processamento,
--     DROP COLUMN crlv_reboque_processamento_iniciado_em, DROP COLUMN crlv_reboque_tentativa_id,
--     DROP COLUMN crlv_reboque_vio_api_id, DROP COLUMN crlv_reboque_vio_api_enviado_em,
--     DROP COLUMN crlv_reboque_vio_api_fingerprint, DROP COLUMN crlv_reboque_vio_api_fingerprint_versao;
-- (o codigo de `main` ignora as colunas; reverter codigo nao exige reverter o banco).
-- Compativel com MySQL 5.7 e MariaDB. Custo: o ALTER reconstroi a tabela (ADD COLUMN nao e
-- instantaneo no 5.7); DML continua permitido durante a reconstrucao. tb_atendimento em
-- producao tem dezenas de linhas (ultima contagem registrada: 37), entao e rapido.

ALTER TABLE tb_atendimento
    ADD COLUMN id_tipo_veiculo INT UNSIGNED NULL AFTER crlv_vio_api_fingerprint_versao,
    ADD COLUMN tipo_veiculo_nome VARCHAR(50) NULL AFTER id_tipo_veiculo,
    ADD COLUMN veiculo_tipo_talent VARCHAR(30) NULL AFTER tipo_veiculo_nome,
    ADD COLUMN reboque_tipo_talent VARCHAR(30) NULL AFTER veiculo_tipo_talent,
    ADD COLUMN exige_carreta TINYINT(1) NULL DEFAULT NULL AFTER reboque_tipo_talent,
    ADD COLUMN placa_reboque VARCHAR(8) NULL AFTER exige_carreta,
    ADD COLUMN crlv_reboque_ano SMALLINT NULL AFTER placa_reboque,
    ADD COLUMN crlv_reboque_uf VARCHAR(2) NULL AFTER crlv_reboque_ano,
    ADD COLUMN crlv_reboque_rntc VARCHAR(20) NULL AFTER crlv_reboque_uf,
    ADD COLUMN crlv_reboque_tipo_veiculo VARCHAR(60) NULL AFTER crlv_reboque_rntc,
    ADD COLUMN crlv_reboque_origem_validacao ENUM('VIO_TRIAL','VIO_VALIDADO','MANUAL','NAO_VALIDADO','VIO_CACHE','VIO_API_BR') NOT NULL DEFAULT 'NAO_VALIDADO' AFTER crlv_reboque_tipo_veiculo,
    ADD COLUMN crlv_reboque_status_revisao ENUM('OK','PENDENTE_REVISAO') NOT NULL DEFAULT 'OK' AFTER crlv_reboque_origem_validacao,
    ADD COLUMN crlv_reboque_validado_em DATETIME NULL AFTER crlv_reboque_status_revisao,
    ADD COLUMN crlv_reboque_snapshot_placa VARCHAR(8) NULL AFTER crlv_reboque_validado_em,
    ADD COLUMN crlv_reboque_snapshot_exercicio SMALLINT NULL AFTER crlv_reboque_snapshot_placa,
    ADD COLUMN crlv_reboque_snapshot_uf VARCHAR(2) NULL AFTER crlv_reboque_snapshot_exercicio,
    ADD COLUMN crlv_reboque_snapshot_rntc VARCHAR(20) NULL AFTER crlv_reboque_snapshot_uf,
    ADD COLUMN crlv_reboque_snapshot_tipo_veiculo VARCHAR(60) NULL AFTER crlv_reboque_snapshot_rntc,
    ADD COLUMN crlv_reboque_status_processamento ENUM('PENDENTE','PROCESSANDO','ENVIANDO','PROCESSANDO_LEITURA','PROCESSANDO_COMPARACAO','CONCLUIDO','ERRO','INDETERMINADO') NOT NULL DEFAULT 'PENDENTE' AFTER crlv_reboque_snapshot_tipo_veiculo,
    ADD COLUMN crlv_reboque_processamento_iniciado_em DATETIME NULL AFTER crlv_reboque_status_processamento,
    ADD COLUMN crlv_reboque_tentativa_id VARCHAR(32) NULL AFTER crlv_reboque_processamento_iniciado_em,
    ADD COLUMN crlv_reboque_vio_api_id VARCHAR(128) NULL AFTER crlv_reboque_tentativa_id,
    ADD COLUMN crlv_reboque_vio_api_enviado_em DATETIME NULL AFTER crlv_reboque_vio_api_id,
    ADD COLUMN crlv_reboque_vio_api_fingerprint CHAR(64) NULL AFTER crlv_reboque_vio_api_enviado_em,
    ADD COLUMN crlv_reboque_vio_api_fingerprint_versao TINYINT UNSIGNED NULL AFTER crlv_reboque_vio_api_fingerprint;
