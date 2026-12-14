-- Migration 025 - integracao SIC (envio unico apos o Talent) e transportadora da ordem de coleta.
--
-- Aditiva: so colunas novas em tb_atendimento; nao altera nem apaga dado existente. Nenhum
-- indice novo. Valores padrao: atendimentos existentes ficam com sic_status = 'NAO_ENVIADO' e
-- demais colunas NULL.
--   transportadora_nome  nome da transportadora lido da ordem de coleta (banco externo,
--                        tb_ordens_coleta.transportadora_nome) na Expedicao; segue no check-in
--                        Talent e no SIC como nomeTransportadora (ate 50 caracteres). NULL = omitido.
--   sic_status           NAO_ENVIADO (padrao) | ENVIANDO (CAS: reserva o envio unico) | ENVIADO |
--                        ERRO | NAO_ENVIADO_PRE_REQUISITO (faltou dado obrigatorio do SIC; nada foi enviado)
--   sic_tentativa_em     data/hora da unica tentativa (gravada na reserva ENVIANDO)
--   sic_http_status      HTTP devolvido pelo SIC (NULL se nao houve resposta)
--   sic_codigo           codigo do SIC (enum fixo) ou categoria interna (timeout, erro_conexao, ...)
--   sic_id_fac / sic_ja_existia   retorno de sucesso (numero da FAC e se ja existia)
-- NUNCA guardam corpo bruto de resposta, payload, token, nome, CPF ou CNH.
--
-- Ordem em producao: aplicar ESTA migration ANTES de publicar o codigo (o codigo novo le/grava
-- as colunas; SIC_ENVIO_ATIVO=false mantem o SIC desligado, mas o UPDATE da transportadora na
-- selecao da ordem ja usa a coluna). PRODUCAO: PENDENTE DE AUTORIZACAO. URL/token do SIC de
-- producao: nao definidos.
-- Nao e idempotente (reaplicar falha com coluna duplicada): conferir antes com o SELECT abaixo
-- (deve retornar 0).
--   SELECT COUNT(*) FROM information_schema.COLUMNS
--    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tb_atendimento'
--      AND COLUMN_NAME IN ('transportadora_nome','sic_status','sic_tentativa_em','sic_http_status','sic_codigo','sic_id_fac','sic_ja_existia');
-- Conferencia posterior (deve retornar 7):
--   mesmo SELECT acima.
-- Backup de tb_atendimento antes (mysqldump). Rollback:
--   ALTER TABLE tb_atendimento DROP COLUMN transportadora_nome, DROP COLUMN sic_status,
--     DROP COLUMN sic_tentativa_em, DROP COLUMN sic_http_status, DROP COLUMN sic_codigo,
--     DROP COLUMN sic_id_fac, DROP COLUMN sic_ja_existia;
-- (o codigo antigo ignora as colunas; reverter codigo nao exige reverter o banco).

ALTER TABLE tb_atendimento
    ADD COLUMN transportadora_nome VARCHAR(150) NULL AFTER cliente_cnpj,
    ADD COLUMN sic_status ENUM('NAO_ENVIADO','ENVIANDO','ENVIADO','ERRO','NAO_ENVIADO_PRE_REQUISITO') NOT NULL DEFAULT 'NAO_ENVIADO' AFTER talent_status_iniciado_em,
    ADD COLUMN sic_tentativa_em DATETIME NULL AFTER sic_status,
    ADD COLUMN sic_http_status SMALLINT NULL AFTER sic_tentativa_em,
    ADD COLUMN sic_codigo VARCHAR(40) NULL AFTER sic_http_status,
    ADD COLUMN sic_id_fac VARCHAR(30) NULL AFTER sic_codigo,
    ADD COLUMN sic_ja_existia TINYINT(1) NULL AFTER sic_id_fac;
