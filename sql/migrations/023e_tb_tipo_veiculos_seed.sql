-- Migration 023e - seed do catalogo tb_tipo_veiculos (28 linhas: 13 tipos de veiculo + 15 de reboque).
--
-- DECISAO DO USUARIO: catalogo; aplicar so junto da ativacao de VEICULO_CARRETA_ATIVO.
-- Esta migration e OPCIONAL para o upgrade estrutural: com a flag desligada o codigo nao le
-- o catalogo, e a 023a-023d + 024 + 025 sozinhas deixam a ESTRUTURA identica ao schema.sql.
-- Aplicar a 023e junto da ativacao (ou antes; nao faz mal existir). Por isso fica separada da
-- criacao da tabela (023a): a criacao e estrutural e sem decisao de produto; o conteudo do
-- catalogo (nomes enviados ao Talent em veiculo.tipo / reboque.tipo) e decisao do usuario.
--
-- Ordem de aplicacao: depois da 023a (a tabela precisa existir); pode ser antes ou depois de
-- 024/025 (independente). Linhas identicas as do INSERT de sql/schema.sql (cargas do
-- 'ajuste-tipos-talent').
--
-- Idempotente e nao destrutiva: INSERT IGNORE + UNIQUE uk_tipo_veiculo (tipo_veiculo). Reaplicar
-- nao duplica nem sobrescreve linhas ja existentes (nem edicoes feitas depois). Atencao: se
-- alguem ja tiver cadastrado manualmente um tipo com o MESMO nome, a linha do seed e ignorada.
-- Conferir antes (esperado 0) e depois (esperado 28):
--   SELECT COUNT(*) FROM tb_tipo_veiculos;
-- Backup: nada (tabela nova). Rollback (so se a tabela nao tiver edicoes que se queira manter):
--   DELETE FROM tb_tipo_veiculos WHERE login = 'ajuste-tipos-talent';
-- Os textos tem acentos: o arquivo e UTF-8 e o cliente deve usar utf8mb4 (SET NAMES abaixo;
-- no phpMyAdmin, importar com "Conjunto de caracteres do arquivo: utf-8").

SET NAMES utf8mb4;

INSERT IGNORE INTO tb_tipo_veiculos (tipo_veiculo, veiculo_tipo_talent, reboque_tipo_talent, qtd_placas, ordem, status, login) VALUES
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
