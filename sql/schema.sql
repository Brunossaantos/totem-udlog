-- Estrutura COMPLETA e ATUAL do banco do totem. Equivale a aplicar, sobre um
-- banco vazio, todas as migrations historicas ate a 023 (inclusive); as
-- migrations antigas foram removidas do repositorio e este arquivo e a unica
-- fonte da estrutura. Aplicar so este arquivo numa instalacao nova.
-- Referencias "migration NNN" nos comentarios abaixo sao apenas historico.

-- Empresa/armazem do Talent (Portaria/Checkin) — cnpjArmazem do payload
-- enviado ao Talent vem EXCLUSIVAMENTE daqui, via tb_totem.id_empresa,
-- nunca do frontend. Ver sql/migrations/008_tb_empresa_totem_vinculo.sql.
CREATE TABLE tb_empresa (
    id_empresa  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nome        VARCHAR(100) NOT NULL,
    cnpj        VARCHAR(14) NOT NULL UNIQUE,
    ativo       TINYINT(1) NOT NULL DEFAULT 1,
    criado_em   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Totens cadastrados: e isso que deixa o sistema pronto pra multi-totem
CREATE TABLE tb_totem (
    id_totem      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo        VARCHAR(64) NOT NULL UNIQUE,
    nome          VARCHAR(100) NOT NULL,
    localizacao   VARCHAR(150) NULL,
    id_empresa    INT UNSIGNED NULL,
    token_api     CHAR(64) NOT NULL UNIQUE,
    ativo         TINYINT(1) NOT NULL DEFAULT 1,
    criado_em     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- Gestao de totens (migration 022, demanda gestao-totem F2): quem criou, ultima
    -- alteracao, ultima regeracao do HASH da URL e contador de regeracoes. A chave
    -- estrangeira de criado_por (tb_gestao_usuario) e adicionada mais abaixo, depois
    -- da criacao dessa tabela.
    criado_por       INT UNSIGNED NULL,
    atualizado_em    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    url_regerada_em  DATETIME NULL,
    url_versao       INT UNSIGNED NOT NULL DEFAULT 1,
    FOREIGN KEY (id_empresa) REFERENCES tb_empresa(id_empresa),
    KEY idx_totem_empresa_ativo (id_empresa, ativo),
    UNIQUE KEY uk_totem_empresa_nome (id_empresa, nome)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Diretorio local de clientes (autocomplete do recebimento + casamento por
-- CNPJ via chave da NF + identificacao automatica de cliente via OCR nas
-- notas do Recebimento, NotaFiscalRn::identificarCliente). Os tres fluxos
-- leem a MESMA tabela (decisao intencional, ver
-- sql/migrations/003_tb_cliente_razao_normalizada.sql). Coluna
-- razao_social_normalizada guarda o "nome" ja normalizado pelo mesmo
-- algoritmo de Util\RazaoSocialMatcher::normalizar(), usada pelo fuzzy
-- match para nao precisar normalizar a listagem inteira a cada chamada.
CREATE TABLE tb_cliente (
    id_cliente               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nome                     VARCHAR(150) NOT NULL,
    razao_social_normalizada VARCHAR(150) NULL,
    cnpj                     VARCHAR(20) NOT NULL UNIQUE,
    ativo                    TINYINT(1) NOT NULL DEFAULT 1,
    exige_pesagem            TINYINT(1) NOT NULL DEFAULT 0,
    tem_pernoite             TINYINT(1) NOT NULL DEFAULT 0,
    criado_em                DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_nome (nome),
    INDEX idx_cnpj (cnpj),
    INDEX idx_razao_social_normalizada (razao_social_normalizada)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Registro temporario do aceite do Aviso de Privacidade/LGPD emitido pelo
-- totem antes de existir atendimento (token_hash = SHA-256 do token opaco; o
-- token bruto nunca e gravado). tb_atendimento.id_aceite_lgpd referencia
-- id_aceite logicamente, sem FOREIGN KEY (decisao da migration 014).
CREATE TABLE tb_lgpd_aceite (
    id_aceite      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    token_hash     CHAR(64) NOT NULL UNIQUE,
    id_totem       INT UNSIGNED NOT NULL,
    versao_termo   VARCHAR(20) NOT NULL,
    hash_termo     CHAR(64) NOT NULL,
    criado_em      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expira_em      DATETIME NOT NULL,
    usado_em       DATETIME NULL,
    status         ENUM('PENDENTE_USO', 'USADO') NOT NULL DEFAULT 'PENDENTE_USO',
    FOREIGN KEY (id_totem) REFERENCES tb_totem(id_totem),
    INDEX idx_lgpd_aceite_totem_status (id_totem, status),
    INDEX idx_lgpd_aceite_status_expira (status, expira_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Tipos de veiculo exibidos no select do totem. veiculo_tipo_talent/reboque_tipo_talent
-- sao os textos enviados ao Talent (reboque NULL = sem carreta); qtd_placas 1 = veiculo,
-- 2 = veiculo + carreta. tb_atendimento.id_tipo_veiculo referencia id logicamente, sem FOREIGN KEY.
CREATE TABLE tb_tipo_veiculos (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    tipo_veiculo        VARCHAR(50) NOT NULL COMMENT 'Nome exibido no select do totem',
    veiculo_tipo_talent VARCHAR(30) NOT NULL COMMENT 'Texto enviado em veiculo.tipo',
    reboque_tipo_talent VARCHAR(30) NULL DEFAULT NULL COMMENT 'Texto enviado em reboque.tipo; NULL = sem carreta',
    qtd_placas          TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1 = veiculo; 2 = veiculo + carreta',
    ordem               SMALLINT NOT NULL DEFAULT 0 COMMENT 'Ordem no select',
    status              TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = ativo (aparece no totem); 0 = inativo',
    login               VARCHAR(50) NULL DEFAULT NULL COMMENT 'Quem cadastrou/alterou',
    criado_em           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_tipo_veiculo (tipo_veiculo),
    KEY idx_tipo_veiculo_status_ordem (status, ordem)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO tb_tipo_veiculos (tipo_veiculo, veiculo_tipo_talent, reboque_tipo_talent, qtd_placas, ordem, status, login) VALUES
    ('Truck', 'Truck', NULL, 1, 1, 1, 'ajuste-tipos-talent'),
    ('Toco', 'Toco', NULL, 1, 2, 1, 'ajuste-tipos-talent'),
    ('Cavalo Mecânico', 'Cavalo Mecânico', NULL, 1, 3, 1, 'ajuste-tipos-talent'),
    ('VAN', 'VAN', NULL, 1, 4, 1, 'ajuste-tipos-talent'),
    ('Utilitário', 'Utilitário', NULL, 1, 5, 1, 'ajuste-tipos-talent'),
    ('Carreta', 'Carreta', NULL, 1, 6, 1, 'ajuste-tipos-talent'),
    ('3/4', '3/4', NULL, 1, 7, 1, 'ajuste-tipos-talent'),
    ('Moto (coleta)', 'Moto (coleta)', NULL, 1, 8, 1, 'ajuste-tipos-talent'),
    ('Veículo passeio', 'Veículo passeio', NULL, 1, 9, 1, 'ajuste-tipos-talent'),
    ('Pick-up', 'Pick-up', NULL, 1, 10, 1, 'ajuste-tipos-talent'),
    ('Furgão', 'Furgão', NULL, 1, 11, 1, 'ajuste-tipos-talent'),
    ('Bitruck', 'Bitruck', NULL, 1, 12, 1, 'ajuste-tipos-talent'),
    ('Outros', 'Outros', NULL, 1, 13, 1, 'ajuste-tipos-talent'),
    ('Aberta', 'Cavalo Mecânico', 'Aberta', 2, 14, 1, 'ajuste-tipos-talent'),
    ('Fechada/Baú', 'Cavalo Mecânico', 'Fechada/Baú', 2, 15, 1, 'ajuste-tipos-talent'),
    ('Granelera', 'Cavalo Mecânico', 'Granelera', 2, 16, 1, 'ajuste-tipos-talent'),
    ('Porta Container', 'Cavalo Mecânico', 'Porta Container', 2, 17, 1, 'ajuste-tipos-talent'),
    ('Sider', 'Cavalo Mecânico', 'Sider', 2, 18, 1, 'ajuste-tipos-talent'),
    ('Grade Baixa', 'Cavalo Mecânico', 'Grade Baixa', 2, 19, 1, 'ajuste-tipos-talent'),
    ('Silo', 'Cavalo Mecânico', 'Silo', 2, 20, 1, 'ajuste-tipos-talent'),
    ('Container 20', 'Cavalo Mecânico', 'Container 20', 2, 21, 1, 'ajuste-tipos-talent'),
    ('Container 40', 'Cavalo Mecânico', 'Container 40', 2, 22, 1, 'ajuste-tipos-talent'),
    ('Bitrem', 'Cavalo Mecânico', 'Bitrem', 2, 23, 1, 'ajuste-tipos-talent'),
    ('Rodotrem Graneleiro', 'Cavalo Mecânico', 'Rodotrem Graneleiro', 2, 24, 1, 'ajuste-tipos-talent'),
    ('Rodotrem Porta Container', 'Cavalo Mecânico', 'Rodotrem Porta Container', 2, 25, 1, 'ajuste-tipos-talent'),
    ('Rodotrem Sider', 'Cavalo Mecânico', 'Rodotrem Sider', 2, 26, 1, 'ajuste-tipos-talent'),
    ('Rodotrem Porta Container 20', 'Cavalo Mecânico', 'Rodotrem Porta Container 20', 2, 27, 1, 'ajuste-tipos-talent'),
    ('Rodotrem Porta Container 40', 'Cavalo Mecânico', 'Rodotrem Porta Container 40', 2, 28, 1, 'ajuste-tipos-talent');

-- Sessao de atendimento: funciona como state machine.
-- Se o totem travar/reiniciar no meio do fluxo, retoma daqui em vez de perder tudo
CREATE TABLE tb_atendimento (
    id_atendimento    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    codigo_publico    CHAR(36) NOT NULL UNIQUE,
    id_totem          INT UNSIGNED NOT NULL,
    id_aceite_lgpd    BIGINT UNSIGNED NULL,
    tipo              ENUM('expedicao','recebimento') NOT NULL,
    etapa_atual       VARCHAR(40) NOT NULL DEFAULT 'placa',
    status            ENUM('em_andamento','concluido','cancelado','bloqueado') NOT NULL DEFAULT 'em_andamento',

    placa             VARCHAR(8) NULL,
    ordem_coleta      VARCHAR(50) NULL,
    cliente_nome      VARCHAR(150) NULL,
    cliente_cnpj      VARCHAR(20) NULL,
    transportadora_nome VARCHAR(150) NULL,

    motorista_nome    VARCHAR(150) NULL,
    motorista_cpf     VARCHAR(14) NULL,
    cnh_validade      DATE NULL,
    cnh_numero        VARCHAR(20) NULL,
    -- Origem/status/timestamp da validacao de CNH via VIO Decode (Serpro,
    -- QR Code) ou preenchimento manual. Ver sql/migrations/005_vio_decode_cnh_crlv.sql.
    cnh_origem_validacao  ENUM('VIO_TRIAL','VIO_VALIDADO','MANUAL','NAO_VALIDADO','VIO_CACHE','VIO_API_BR') NOT NULL DEFAULT 'NAO_VALIDADO',
    cnh_status_revisao    ENUM('OK','PENDENTE_REVISAO') NOT NULL DEFAULT 'OK',
    cnh_validado_em       DATETIME NULL,
    -- Snapshot do valor EXATO retornado pelo VIO/cache no momento em que
    -- cnh_origem_validacao foi gravado como VIO_TRIAL/VIO_VALIDADO — nunca
    -- atualizado por edicao manual posterior, usado so para decidir o
    -- rebaixamento para MANUAL quando o atendente edita a tela exp_confirma.
    -- NULL quando a origem gravada e MANUAL. Ver
    -- sql/migrations/006_snapshot_vio_cnh_crlv.sql.
    cnh_snapshot_nome     VARCHAR(150) NULL,
    cnh_snapshot_cpf      VARCHAR(14) NULL,
    cnh_snapshot_validade DATE NULL,
    -- Processamento ASSINCRONO de CNH (demanda expedicao-vio-cnh-crlv,
    -- REPLANEJAMENTO 2026-09-09): campo ORTOGONAL a cnh_origem_validacao —
    -- responde "o backend terminou de tentar" (nao "com que resultado").
    -- tentativa_id/processamento_iniciado_em protegem contra respostas
    -- "zumbi" e timeout. Ver sql/migrations/007_status_processamento_assincrono_vio.sql.
    cnh_status_processamento      ENUM('PENDENTE','PROCESSANDO','ENVIANDO','PROCESSANDO_LEITURA','PROCESSANDO_COMPARACAO','CONCLUIDO','ERRO','INDETERMINADO') NOT NULL DEFAULT 'PENDENTE',
    cnh_modo_captura              ENUM('FISICA','DIGITAL') NULL DEFAULT NULL,
    cnh_processamento_iniciado_em DATETIME NULL,
    cnh_tentativa_id              VARCHAR(32) NULL,
    cnh_vio_api_id                VARCHAR(128) NULL,
    cnh_vio_api_enviado_em        DATETIME NULL,
    cnh_vio_api_fingerprint       CHAR(64) NULL,
    cnh_vio_api_fingerprint_versao TINYINT UNSIGNED NULL,
    crlv_ano          SMALLINT NULL,
    -- UF do veiculo (obrigatoria pelo Talent, veiculo.uf) — extraida de
    -- data.uf da resposta VIO Decode do CRLV ou preenchida manualmente
    -- (dropdown fechado de 27 UFs). Ver
    -- sql/migrations/009_talent_checkin_uf_idempotencia.sql.
    crlv_uf           VARCHAR(2) NULL,
    -- RNTC (Registro Nacional de Transportador Rodoviario de Cargas) e tipo
    -- de veiculo (obrigatorios pelo Talent, veiculo.rntc/veiculo.tipo,
    -- confirmado em teste real de Producao em 2026-09-10) — extraidos de
    -- data.rntrc/data.tipo da resposta VIO Decode do CRLV (a chave real na
    -- resposta da VIO e `rntrc`, nao `rntc` — divergencia de nomenclatura
    -- entre origem e destino, ver App\Rn\DocumentoRn) ou preenchidos
    -- manualmente. Ver sql/migrations/010_talent_rntc_tipo_veiculo.sql.
    crlv_rntc         VARCHAR(20) NULL,
    crlv_tipo_veiculo VARCHAR(60) NULL,
    crlv_origem_validacao ENUM('VIO_TRIAL','VIO_VALIDADO','MANUAL','NAO_VALIDADO','VIO_CACHE','VIO_API_BR') NOT NULL DEFAULT 'NAO_VALIDADO',
    crlv_status_revisao   ENUM('OK','PENDENTE_REVISAO') NOT NULL DEFAULT 'OK',
    crlv_validado_em      DATETIME NULL,
    crlv_snapshot_placa      VARCHAR(8) NULL,
    crlv_snapshot_exercicio  SMALLINT NULL,
    crlv_snapshot_uf         VARCHAR(2) NULL,
    crlv_snapshot_rntc         VARCHAR(20) NULL,
    crlv_snapshot_tipo_veiculo VARCHAR(60) NULL,
    crlv_status_processamento      ENUM('PENDENTE','PROCESSANDO','ENVIANDO','PROCESSANDO_LEITURA','PROCESSANDO_COMPARACAO','CONCLUIDO','ERRO','INDETERMINADO') NOT NULL DEFAULT 'PENDENTE',
    crlv_processamento_iniciado_em DATETIME NULL,
    crlv_tentativa_id              VARCHAR(32) NULL,
    crlv_vio_api_id                VARCHAR(128) NULL,
    crlv_vio_api_enviado_em        DATETIME NULL,
    crlv_vio_api_fingerprint       CHAR(64) NULL,
    crlv_vio_api_fingerprint_versao TINYINT UNSIGNED NULL,

    -- Tipo de veiculo escolhido (snapshot do cadastro de tb_tipo_veiculos) e, quando
    -- exige_carreta = 1, os dados do CRLV da carreta (reboque), espelhando os campos crlv_*.
    id_tipo_veiculo       INT UNSIGNED NULL,
    tipo_veiculo_nome     VARCHAR(50) NULL,
    veiculo_tipo_talent   VARCHAR(30) NULL,
    reboque_tipo_talent   VARCHAR(30) NULL,
    exige_carreta         TINYINT(1) NULL DEFAULT NULL,
    placa_reboque         VARCHAR(8) NULL,
    crlv_reboque_ano      SMALLINT NULL,
    crlv_reboque_uf       VARCHAR(2) NULL,
    crlv_reboque_rntc     VARCHAR(20) NULL,
    crlv_reboque_tipo_veiculo VARCHAR(60) NULL,
    crlv_reboque_origem_validacao ENUM('VIO_TRIAL','VIO_VALIDADO','MANUAL','NAO_VALIDADO','VIO_CACHE','VIO_API_BR') NOT NULL DEFAULT 'NAO_VALIDADO',
    crlv_reboque_status_revisao   ENUM('OK','PENDENTE_REVISAO') NOT NULL DEFAULT 'OK',
    crlv_reboque_validado_em      DATETIME NULL,
    crlv_reboque_snapshot_placa      VARCHAR(8) NULL,
    crlv_reboque_snapshot_exercicio  SMALLINT NULL,
    crlv_reboque_snapshot_uf         VARCHAR(2) NULL,
    crlv_reboque_snapshot_rntc         VARCHAR(20) NULL,
    crlv_reboque_snapshot_tipo_veiculo VARCHAR(60) NULL,
    crlv_reboque_status_processamento      ENUM('PENDENTE','PROCESSANDO','ENVIANDO','PROCESSANDO_LEITURA','PROCESSANDO_COMPARACAO','CONCLUIDO','ERRO','INDETERMINADO') NOT NULL DEFAULT 'PENDENTE',
    crlv_reboque_processamento_iniciado_em DATETIME NULL,
    crlv_reboque_tentativa_id              VARCHAR(32) NULL,
    crlv_reboque_vio_api_id                VARCHAR(128) NULL,
    crlv_reboque_vio_api_enviado_em        DATETIME NULL,
    crlv_reboque_vio_api_fingerprint       CHAR(64) NULL,
    crlv_reboque_vio_api_fingerprint_versao TINYINT UNSIGNED NULL,

    possui_ajudante   TINYINT(1) NOT NULL DEFAULT 0,
    ajudante_nome     VARCHAR(150) NULL,
    ajudante_cpf      VARCHAR(14) NULL,

    pasta_documentos  VARCHAR(255) NULL,
    dados_brutos_json JSON NULL,

    talent_enviado_em DATETIME NULL,
    talent_senha      VARCHAR(20) NULL,
    talent_protocolo  VARCHAR(60) NULL,
    -- Idempotencia de 5 estados do envio ao Talent (Portaria/Checkin) — ver
    -- App\Dao\AtendimentoDao::iniciarEnvioTalent/gravarResultadoEnvioTalent/
    -- marcarEnvioTalentObsoletoComoIndeterminado e
    -- sql/migrations/009_talent_checkin_uf_idempotencia.sql. Estas colunas NAO guardam
    -- corpo de resposta do Talent: o JSON enviado e o retornado ficam so em tb_integracao_log
    -- (decisao do usuario de 2026-12-23, so admin, sem retencao).
    talent_checkin_status ENUM('NAO_ENVIADO','ENVIANDO','ENVIADO','ERRO_REPROCESSAVEL','ENVIO_INDETERMINADO') NOT NULL DEFAULT 'NAO_ENVIADO',
    talent_tentativa_id VARCHAR(32) NULL,
    talent_status_iniciado_em DATETIME NULL,

    -- Envio UNICO ao SIC apos o Talent (sem reenvio). Ver sql/migrations/025_tb_atendimento_sic_transportadora.sql.
    -- Estas colunas guardam so o resultado (status, http, codigo, id_fac), sem corpo nem payload.
    -- O JSON enviado/retornado do SIC fica so em tb_integracao_log (decisao do usuario de 2026-12-23).
    -- O token do SIC nunca e gravado em lugar nenhum.
    sic_status       ENUM('NAO_ENVIADO','ENVIANDO','ENVIADO','ERRO','NAO_ENVIADO_PRE_REQUISITO') NOT NULL DEFAULT 'NAO_ENVIADO',
    sic_tentativa_em  DATETIME NULL,
    sic_http_status   SMALLINT NULL,
    sic_codigo        VARCHAR(40) NULL,
    sic_id_fac        VARCHAR(30) NULL,
    sic_ja_existia    TINYINT(1) NULL,

    criado_em         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    FOREIGN KEY (id_totem) REFERENCES tb_totem(id_totem),
    INDEX idx_placa (placa),
    INDEX idx_status (status),
    INDEX idx_atendimento_aceite_lgpd (id_aceite_lgpd)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Notas fiscais do recebimento (1 atendimento pode ter varias)
CREATE TABLE tb_atendimento_nota (
    id_nota               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_atendimento        BIGINT UNSIGNED NOT NULL,
    ordem                 TINYINT UNSIGNED NOT NULL,
    client_uid            VARCHAR(64) NULL,
    arquivo              VARCHAR(255) NOT NULL,
    chave_acesso          CHAR(44) NULL,
    -- numero_nota/numero_nota_origem: numero da NF-e (OCR confirmado ou
    -- digitado manualmente), sempre normalizado no backend (sem zero a
    -- esquerda, so digitos) antes de gravar. Usado para montar doctos[]
    -- (tipo NOTA_FISCAL) no envio ao Talent. Ver
    -- sql/migrations/012_talent_doctos_finalizacao_checkin.sql.
    numero_nota           VARCHAR(20) NULL,
    numero_nota_origem    ENUM('OCR','MANUAL') NULL,
    cnpj_emitente         VARCHAR(20) NULL,
    cliente_identificado  TINYINT(1) NOT NULL DEFAULT 0,
    -- status_ocr/processado_em: identificacao de cliente via OCR client-side
    -- (Tesseract.js) + endpoint sincrono nota.php?acao=identificar-cliente
    -- (demanda recebimento-leitura-notas). Ver sql/migrations/002_status_ocr_atendimento_nota.sql
    -- para instalacoes ja existentes.
    status_ocr            ENUM('PENDENTE','PROCESSANDO','IDENTIFICADA','NAO_IDENTIFICADA','ERRO')
                           NOT NULL DEFAULT 'PENDENTE',
    processado_em         DATETIME NULL,
    criado_em             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (id_atendimento) REFERENCES tb_atendimento(id_atendimento),
    INDEX idx_chave (chave_acesso),
    INDEX idx_status_ocr (status_ocr),
    UNIQUE KEY uk_atendimento_ordem (id_atendimento, ordem),
    UNIQUE KEY uk_atendimento_numero_nota (id_atendimento, numero_nota),
    UNIQUE KEY uk_atendimento_client_uid (id_atendimento, client_uid)
)ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Registro de auditoria interno (banco do TOTEM) para o cenario "Talent
-- aceitou o check-in, mas o UPDATE de status da ordem de coleta para
-- INATIVA (banco externo de gestao de coletas) falhou" — NUNCA guarda
-- payload/corpo bruto/CPF/CNH/token, so os 2 identificadores + timestamps.
-- UNIQUE(id_atendimento) torna a gravacao idempotente (replay do CAS de
-- idempotencia do Talent nao duplica linha). Sem cron de reconciliacao
-- automatica nesta demanda (fora de escopo, so registro de auditoria). Ver
-- sql/migrations/012_talent_doctos_finalizacao_checkin.sql.
CREATE TABLE tb_ordem_coleta_pendente_baixa (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_atendimento      BIGINT UNSIGNED NOT NULL,
    numero_ordem_coleta VARCHAR(50) NOT NULL,
    criado_em           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolvido_em        DATETIME NULL,
    UNIQUE KEY uk_ordem_coleta_pendente_baixa_atendimento (id_atendimento),
    FOREIGN KEY (id_atendimento) REFERENCES tb_atendimento(id_atendimento)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Controle de taxa (rate limit) por totem para nota.php?acao=identificar-cliente.
-- Janela fixa de 60s (janela = FLOOR(unix_timestamp/60)), incremento atomico
-- via INSERT ... ON DUPLICATE KEY UPDATE contra a PK composta. Ver
-- sql/migrations/004_tb_rate_limit_ocr.sql para o raciocinio completo
-- (limite de 30 chamadas/totem/janela, escolhido em 2026-09-08).
CREATE TABLE tb_rate_limit_ocr (
    id_totem       INT UNSIGNED NOT NULL,
    janela         INT UNSIGNED NOT NULL,
    contador       SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    atualizado_em  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_totem, janela),
    FOREIGN KEY (id_totem) REFERENCES tb_totem(id_totem)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Cache local de CNH/CRLV ja validados pela VIO Decode (Serpro), chaveado
-- por HMAC-SHA256 do QR bruto (identificador_qr) — o QR bruto/hex NUNCA e
-- persistido, so o hash. UNIQUE(identificador_qr, ambiente) impede cruzar
-- cache entre trial/producao. Ver sql/migrations/005_vio_decode_cnh_crlv.sql.
CREATE TABLE tb_vio_cache_cnh (
    id_cache        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    identificador_qr CHAR(64) NOT NULL,
    ambiente        ENUM('trial','production') NOT NULL,
    nome_cifrado    VARBINARY(512) NOT NULL,
    cpf_cifrado     VARBINARY(512) NOT NULL,
    data_validade   DATE NOT NULL,
    origem          ENUM('VIO_TRIAL','VIO_VALIDADO') NOT NULL,
    data_validacao  DATETIME NOT NULL,
    valido_ate      DATETIME NOT NULL,
    criado_em       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_qr_ambiente (identificador_qr, ambiente),
    INDEX idx_valido_ate (valido_ate)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tb_vio_cache_crlv (
    id_cache        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    identificador_qr CHAR(64) NOT NULL,
    ambiente        ENUM('trial','production') NOT NULL,
    placa           VARCHAR(8) NOT NULL,
    exercicio       SMALLINT NOT NULL,
    -- UF do veiculo — cache SEM uf (gravado antes desta coluna existir) e
    -- tratado como INCOMPLETO por VioCacheDao::buscarCrlvValido() (nunca um
    -- cache-hit valido). Ver sql/migrations/009_talent_checkin_uf_idempotencia.sql.
    uf              VARCHAR(2) NULL,
    -- RNTC/tipo de veiculo — cache SEM esses campos (gravado antes desta
    -- coluna existir) e tratado como INCOMPLETO por
    -- VioCacheDao::buscarCrlvValido() (nunca um cache-hit valido). Ver
    -- sql/migrations/010_talent_rntc_tipo_veiculo.sql.
    rntc            VARCHAR(20) NULL,
    tipo_veiculo    VARCHAR(60) NULL,
    origem          ENUM('VIO_TRIAL','VIO_VALIDADO') NOT NULL,
    data_validacao  DATETIME NOT NULL,
    valido_ate      DATETIME NOT NULL,
    criado_em       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_qr_ambiente (identificador_qr, ambiente),
    INDEX idx_valido_ate (valido_ate)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Cache local de CNH/CRLV validados pela vio.api.br, chaveado por fingerprint
-- HMAC-SHA256 do QR (o QR bruto nunca e persistido); dados pessoais cifrados.
CREATE TABLE tb_vio_api_cache_cnh (
    id_cache                      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fingerprint                   CHAR(64) NOT NULL,
    hmac_versao                   TINYINT UNSIGNED NOT NULL,
    fornecedor                    ENUM('VIO_API_BR') NOT NULL DEFAULT 'VIO_API_BR',
    versao_mapeamento             SMALLINT UNSIGNED NOT NULL,
    nome_cifrado                  VARBINARY(512) NOT NULL,
    cpf_cifrado                   VARBINARY(512) NOT NULL,
    data_validade                 DATE NOT NULL,
    resumo_comparacao_reliable    TINYINT(1) NOT NULL,
    resumo_comparacao_mismatched  SMALLINT UNSIGNED NOT NULL,
    estado                        ENUM('VALIDO','REVOGADO') NOT NULL DEFAULT 'VALIDO',
    origem_original                ENUM('VIO_API_BR') NOT NULL DEFAULT 'VIO_API_BR',
    validado_em                   DATETIME NOT NULL,
    revalidar_apos                DATETIME NULL,
    expira_em                     DATETIME NOT NULL,
    criado_em                     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em                 DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_fingerprint_versao_cnh (fingerprint, hmac_versao, fornecedor, versao_mapeamento),
    INDEX idx_expira_em_cnh (expira_em),
    INDEX idx_estado_cnh (estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tb_vio_api_cache_crlv (
    id_cache                      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fingerprint                   CHAR(64) NOT NULL,
    hmac_versao                   TINYINT UNSIGNED NOT NULL,
    fornecedor                    ENUM('VIO_API_BR') NOT NULL DEFAULT 'VIO_API_BR',
    versao_mapeamento             SMALLINT UNSIGNED NOT NULL,
    placa                         VARCHAR(8) NOT NULL,
    exercicio                     SMALLINT NOT NULL,
    uf                            VARCHAR(2) NULL,
    rntc                          VARCHAR(32) NULL,
    tipo_veiculo                  VARCHAR(60) NULL,
    renavam_cifrado                VARBINARY(512) NULL,
    resumo_comparacao_reliable    TINYINT(1) NOT NULL,
    resumo_comparacao_mismatched  SMALLINT UNSIGNED NOT NULL,
    estado                        ENUM('VALIDO','REVOGADO') NOT NULL DEFAULT 'VALIDO',
    origem_original                ENUM('VIO_API_BR') NOT NULL DEFAULT 'VIO_API_BR',
    validado_em                   DATETIME NOT NULL,
    revalidar_apos                DATETIME NULL,
    expira_em                     DATETIME NOT NULL,
    criado_em                     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em                 DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_fingerprint_versao_crlv (fingerprint, hmac_versao, fornecedor, versao_mapeamento),
    INDEX idx_expira_em_crlv (expira_em),
    INDEX idx_estado_crlv (estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- (tb_fila_envio, a fila de reenvio ao Talent, foi removida pela migration 019)
-- Rate limit PROPRIO do polling de documento.php?acao=status-processamento,
-- chave por (id_atendimento, tipo_documento, janela) — diferente de
-- tb_rate_limit_ocr (chave por id_totem) porque o polling e por
-- documento/atendimento. Ver sql/migrations/007_status_processamento_assincrono_vio.sql.
CREATE TABLE tb_rate_limit_vio_status (
    id_atendimento  BIGINT UNSIGNED NOT NULL,
    tipo_documento  ENUM('cnh','crlv','crlv_reboque') NOT NULL,
    janela          INT UNSIGNED NOT NULL,
    contador        SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    atualizado_em   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_atendimento, tipo_documento, janela),
    FOREIGN KEY (id_atendimento) REFERENCES tb_atendimento(id_atendimento)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Gestao Totem (area administrativa /gestao), demanda gestao-totem, fase F1
-- (2026-10-06). Estas tabelas tambem sao criadas, de forma idempotente, pelas
-- migrations 020 (usuario, sessao e tentativas de login) e 021 (auditoria
-- append-only). Ver os cabecalhos dessas migrations para o raciocinio e a
-- reversao.
CREATE TABLE tb_gestao_usuario (
    id_usuario         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    login              VARCHAR(60) NOT NULL,
    nome               VARCHAR(100) NOT NULL,
    perfil             ENUM('admin','usuario') NOT NULL DEFAULT 'usuario',
    senha_hash         VARCHAR(255) NOT NULL,
    ativo              TINYINT(1) NOT NULL DEFAULT 1,
    deve_trocar_senha  TINYINT(1) NOT NULL DEFAULT 1,
    tentativas_falhas  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    bloqueado_ate      DATETIME NULL,
    ultimo_login_em    DATETIME NULL,
    senha_alterada_em  DATETIME NULL,
    senha_versao       INT UNSIGNED NOT NULL DEFAULT 1,
    criado_em          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    criado_por         INT UNSIGNED NULL,
    UNIQUE KEY uk_gestao_usuario_login (login),
    KEY idx_gestao_usuario_perfil_ativo (perfil, ativo),
    CONSTRAINT fk_gestao_usuario_criado_por FOREIGN KEY (criado_por) REFERENCES tb_gestao_usuario(id_usuario)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tb_gestao_sessao (
    id_sessao         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    id_usuario        INT UNSIGNED NOT NULL,
    csrf_token        CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    criado_em         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ultimo_acesso_em  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expira_em         DATETIME NOT NULL,
    ua_hash           CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    KEY idx_gestao_sessao_usuario (id_usuario),
    KEY idx_gestao_sessao_expira (expira_em),
    CONSTRAINT fk_gestao_sessao_usuario FOREIGN KEY (id_usuario) REFERENCES tb_gestao_usuario(id_usuario) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tb_gestao_login_tentativa (
    ip_hash        CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    janela         INT UNSIGNED NOT NULL,
    contador       SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    atualizado_em  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (ip_hash, janela),
    KEY idx_gestao_login_tentativa_atualizado (atualizado_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tb_gestao_auditoria (
    id_auditoria  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_usuario    INT UNSIGNED NULL,
    acao          VARCHAR(40) NOT NULL,
    alvo_tipo     VARCHAR(30) NULL,
    alvo_id       BIGINT UNSIGNED NULL,
    resultado     ENUM('PENDENTE','OK','SEM_EFEITO','ERRO') NOT NULL DEFAULT 'PENDENTE',
    detalhe       VARCHAR(255) NULL,
    ip            VARBINARY(16) NULL,
    criado_em     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_gestao_auditoria_data (criado_em),
    KEY idx_gestao_auditoria_usuario (id_usuario, criado_em),
    KEY idx_gestao_auditoria_acao (acao, criado_em),
    KEY idx_gestao_auditoria_alvo (alvo_tipo, alvo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Gestao de totens (migration 022, demanda gestao-totem F2): chave estrangeira de
-- tb_totem.criado_por, adicionada aqui porque tb_gestao_usuario e criada depois de
-- tb_totem. Mesmo nome e regra da migration 022.
ALTER TABLE tb_totem
    ADD CONSTRAINT fk_totem_criado_por FOREIGN KEY (criado_por) REFERENCES tb_gestao_usuario(id_usuario) ON DELETE SET NULL;

-- Log central do sistema (migration 023, demanda gestao-totem F3a): alimentado so por
-- Util\LogSistema a partir do catalogo fechado Util\LogCatalogo. Sem IP, sem texto livre,
-- sem FK. Retencao de 90 dias (cron/limpar-logs-gestao.php). Ver o cabecalho da migration.
CREATE TABLE tb_log_sistema (
    id_log             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nivel              ENUM('INFO','AVISO','ERRO') NOT NULL,
    origem             ENUM('API','RECEBIMENTO','EXPEDICAO','CRON','GESTAO') NOT NULL,
    categoria          VARCHAR(40) NOT NULL,
    mensagem           VARCHAR(160) NOT NULL,
    id_atendimento     BIGINT UNSIGNED NULL,
    id_totem           INT UNSIGNED NULL,
    detalhe            VARCHAR(255) NULL,
    dedup_chave        CHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    janela             DATETIME NOT NULL,
    contador           INT UNSIGNED NOT NULL DEFAULT 1,
    criado_em          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ultima_ocorrencia  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_log_sistema_dedup (dedup_chave, janela),
    KEY idx_log_sistema_origem (origem, ultima_ocorrencia),
    KEY idx_log_sistema_nivel (nivel, ultima_ocorrencia),
    KEY idx_log_sistema_totem (id_totem, ultima_ocorrencia),
    KEY idx_log_sistema_atendimento (id_atendimento),
    KEY idx_log_sistema_criado (criado_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Log de chamadas aos Web Services Talent e SIC (migration 026, 2026-12-23). DECISAO DO USUARIO: guarda o
-- JSON ENVIADO e o corpo RETORNADO com TODOS os dados (CPF, CNH, nomes, sem mascara), SEM retencao e SEM
-- limpeza (nunca apagar), visivel so para admin na Gestao (tela Web Service). Nunca grava o header de
-- autenticacao nem o valueBase64 dos anexos (cada anexo vira nome + tamanhoKb). O corpo retornado e cortado
-- em 64 KB (retornada_truncada). Sem FOREIGN KEY de proposito: o log e permanente e id_atendimento e so
-- referencia logica (nao bloqueia a exclusao de atendimentos). Escrita por App\Dao\IntegracaoLogDao,
-- que e tolerante a tabela ausente (falha do log nunca afeta o finalizar). Leitura: App\Dao\WebServiceLogDao.
CREATE TABLE tb_integracao_log (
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
