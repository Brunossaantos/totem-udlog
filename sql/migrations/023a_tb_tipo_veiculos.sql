-- Migration 023a - cria tb_tipo_veiculos (catalogo de tipos de veiculo/reboque do totem).
--
-- Numeracao: as migrations 001-023 ja existiram e foram aplicadas em producao (removidas do
-- repositorio na higienizacao de 2026-10-09). Por isso o conjunto de upgrade da branch
-- feature/tipo-veiculo-carreta usa 023a..023e (ordem alfabetica = ordem de aplicacao, todas
-- antes da 024) e NAO reutiliza 021/022/023 (que colidiriam com as historicas).
--
-- Ordem de aplicacao em producao (partindo do banco de `main` de5d52f):
--   023a -> 023b -> 023c -> 023d -> (023e: catalogo, DECISAO DO USUARIO) -> 024 -> 025
-- BANCO ANTES DO CODIGO: aplicar tudo ANTES de publicar o codigo da branch.
--
-- Aditiva: tabela NOVA; nao altera nem apaga nada existente. Sem FOREIGN KEY
-- (tb_atendimento.id_tipo_veiculo referencia id logicamente). Com VEICULO_CARRETA_ATIVO=false
-- o fluxo nao usa o catalogo; a tabela vazia e segura.
--
-- Nao e idempotente (reaplicar falha com "table already exists"; nada e alterado). Conferir
-- antes (deve retornar 0):
--   SELECT COUNT(*) FROM information_schema.TABLES
--    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tb_tipo_veiculos';
-- Conferencia depois (deve retornar 10):
--   SELECT COUNT(*) FROM information_schema.COLUMNS
--    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tb_tipo_veiculos';
-- Backup: nada a salvar (tabela nova); por seguranca, mysqldump do banco inteiro antes do
-- conjunto 023a-025.
-- Rollback: DROP TABLE tb_tipo_veiculos;  (o codigo de `main` ignora a tabela; so executar se
-- a 023e/ativacao da flag nao tiver criado dados que se queira manter).
-- Compativel com MySQL 5.7 e MariaDB. Tabela vazia: sem bloqueio relevante.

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
