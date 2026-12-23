-- Migration 026 - log de chamadas aos Web Services (Talent e SIC) para a tela "Web Service" da Gestao.
--
-- DECISAO EXPRESSA DO USUARIO (2026-12-23): gravar o JSON ENVIADO ao Talent e ao SIC e o corpo
-- RETORNADO por eles, COM TODOS OS DADOS (CPF, CNH, nomes) SEM MASCARA, SEM retencao e SEM limpeza
-- automatica (nunca apagar), visivel SO para o perfil admin da Gestao. Isto SUBSTITUI a regra antiga
-- de "nunca guardar corpo bruto/payload/dado pessoal" nas integracoes: as colunas talent_* e sic_* de
-- tb_atendimento continuam sem corpo; o corpo mora SO nesta tabela. Excecoes que continuam valendo:
--   - o header de autenticacao (Authorization do Talent, X-Api-Token do SIC) NUNCA e gravado;
--   - anexos: o `valueBase64` NUNCA e gravado; cada item de `anexosGZip` vira {"nome","tamanhoKb"}
--     (tamanhoKb = tamanho do TEXTO base64 enviado, ja em gzip, em KB de 1024 bytes, 1 casa decimal);
--   - o corpo retornado e cortado em 64 KB (retornada_truncada = 1).
--
-- Aditiva: tabela NOVA; nao altera nem apaga nada existente. Sem FOREIGN KEY de proposito: o log e
-- permanente e nao pode ser apagado nem bloquear a limpeza/exclusao de atendimentos (id_atendimento e
-- so uma referencia logica). Chamadas feitas antes desta migration NAO existem no log (sem backfill).
--
-- ORDEM EM PRODUCAO: aplicar ESTA migration ANTES de publicar o codigo (banco antes do codigo). O codigo
-- e tolerante a tabela inexistente (falha ao gravar o log so gera error_log sem PII e nunca afeta o
-- finalizar, o Talent ou o SIC; a tela mostra aviso amigavel), mas sem a tabela nada e registrado.
-- PRODUCAO: PENDENTE DE AUTORIZACAO.
--
-- Idempotente (CREATE TABLE IF NOT EXISTS): reaplicar nao altera nada. Conferencia depois (deve retornar 18):
--   SELECT COUNT(*) FROM information_schema.COLUMNS
--    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tb_integracao_log';
-- Backup: nada a salvar (tabela nova); mysqldump do banco inteiro antes, por seguranca.
-- Rollback (APAGA todo o log gravado ate ali; o codigo antigo/novo ignora a tabela ausente):
--   DROP TABLE IF EXISTS tb_integracao_log;
-- Compativel com MySQL 5.7 e MariaDB. Tabela vazia: sem bloqueio relevante.

CREATE TABLE IF NOT EXISTS tb_integracao_log (
    id_integracao_log   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    servico             ENUM('talent','sic') NOT NULL,
    endpoint            VARCHAR(120) NOT NULL,
    id_atendimento      BIGINT UNSIGNED NULL,
    nr_docto_integracao VARCHAR(60) NULL,
    item                SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    cnpj_acesso         VARCHAR(14) NULL,
    iniciado_em         DATETIME NOT NULL,
    finalizado_em       DATETIME NOT NULL,
    duracao_ms          INT UNSIGNED NOT NULL DEFAULT 0,
    http_status         SMALLINT UNSIGNED NULL,
    status              ENUM('sucesso','erro','indeterminado') NOT NULL,
    erro_categoria      VARCHAR(40) NULL,
    mensagem_enviada    MEDIUMTEXT NULL,
    mensagem_retornada  MEDIUMTEXT NULL,
    enviada_truncada    TINYINT(1) NOT NULL DEFAULT 0,
    retornada_truncada  TINYINT(1) NOT NULL DEFAULT 0,
    criado_em           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_integ_log_inicio (iniciado_em),
    KEY idx_integ_log_servico (servico, iniciado_em),
    KEY idx_integ_log_status (status, iniciado_em),
    KEY idx_integ_log_atendimento (id_atendimento, servico, item),
    KEY idx_integ_log_docto (nr_docto_integracao),
    KEY idx_integ_log_cnpj (cnpj_acesso)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
