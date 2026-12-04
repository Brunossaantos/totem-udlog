<?php

namespace App\Dao;

use PDO;

class TipoVeiculoDao
{
    public function __construct(private PDO $pdo) {}

    public function listarAtivos(): array
    {
        $stmt = $this->pdo->query('
            SELECT id, tipo_veiculo, veiculo_tipo_talent, reboque_tipo_talent, qtd_placas
            FROM tb_tipo_veiculos
            WHERE status = 1 AND qtd_placas BETWEEN 1 AND 2
            ORDER BY ordem, tipo_veiculo
        ');

        return $stmt->fetchAll();
    }

    public function listarTiposVeiculoTalent(): array
    {
        $stmt = $this->pdo->query("
            SELECT DISTINCT veiculo_tipo_talent AS valor
            FROM tb_tipo_veiculos
            WHERE status = 1 AND qtd_placas BETWEEN 1 AND 2
              AND veiculo_tipo_talent IS NOT NULL AND veiculo_tipo_talent <> ''
            ORDER BY veiculo_tipo_talent
        ");

        return array_values(array_unique(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }

    public function listarTiposReboqueTalent(): array
    {
        $stmt = $this->pdo->query("
            SELECT DISTINCT reboque_tipo_talent AS valor
            FROM tb_tipo_veiculos
            WHERE status = 1 AND qtd_placas = 2
              AND reboque_tipo_talent IS NOT NULL AND reboque_tipo_talent <> ''
            ORDER BY reboque_tipo_talent
        ");

        return array_values(array_unique(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }

    public function buscarAtivoPorId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('
            SELECT id, tipo_veiculo, veiculo_tipo_talent, reboque_tipo_talent, qtd_placas
            FROM tb_tipo_veiculos
            WHERE id = :id AND status = 1 AND qtd_placas BETWEEN 1 AND 2
        ');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch() ?: null;
    }
}
