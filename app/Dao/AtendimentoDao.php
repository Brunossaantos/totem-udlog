<?php

namespace App\Dao;

use PDO;

class AtendimentoDao
{
    public function __construct(private PDO $pdo) {}

    public function criar(int $idTotem, string $tipo, string $placa, ?int $idAceiteLgpd = null): int
    {
        $codigo = $this->gerarUuid();

        $stmt = $this->pdo->prepare('
            INSERT INTO tb_atendimento (codigo_publico, id_totem, tipo, etapa_atual, status, placa, id_aceite_lgpd)
            VALUES (:codigo, :id_totem, :tipo, :etapa, :status, :placa, :id_aceite_lgpd)
        ');
        $stmt->execute([
            'codigo'         => $codigo,
            'id_totem'       => $idTotem,
            'tipo'           => $tipo,
            'etapa'          => 'placa',
            'status'         => 'em_andamento',
            'placa'          => strtoupper($placa),
            'id_aceite_lgpd' => $idAceiteLgpd,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function buscarPorId(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tb_atendimento WHERE id_atendimento = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }


    public function iniciarTransacao(int $timeoutLockSegundos = 5): void
    {
        $this->pdo->beginTransaction();
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . max(1, $timeoutLockSegundos));
    }

    public function confirmarTransacao(): void
    {
        $this->pdo->commit();
    }

    public function desfazerTransacao(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }


    private const SQL_INATIVIDADE_SEGUNDOS = '
        TIMESTAMPDIFF(SECOND,
            GREATEST(
                a.atualizado_em,
                COALESCE(
                    (SELECT MAX(GREATEST(n.criado_em, COALESCE(n.processado_em, n.criado_em)))
                     FROM tb_atendimento_nota n WHERE n.id_atendimento = a.id_atendimento),
                    a.atualizado_em
                )
            ),
            NOW())';

    public function listarCandidatosAbandono(int $inatividadeSegundos, int $limite): array
    {
        $stmt = $this->pdo->prepare("
            SELECT a.id_atendimento
            FROM tb_atendimento a
            WHERE a.status = 'em_andamento'
              AND a.talent_checkin_status IN ('NAO_ENVIADO', 'ERRO_REPROCESSAVEL')
              AND " . self::SQL_INATIVIDADE_SEGUNDOS . " >= :inatividade
            ORDER BY a.atualizado_em ASC, a.id_atendimento ASC
            LIMIT :limite
        ");
        $stmt->bindValue(':inatividade', $inatividadeSegundos, PDO::PARAM_INT);
        $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function buscarParaAbandonoParaUpdate(int $id): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT a.id_atendimento, a.id_totem, a.tipo, a.etapa_atual, a.status, a.talent_checkin_status, a.pasta_documentos,
                   a.cnh_origem_validacao, a.crlv_origem_validacao, a.crlv_reboque_origem_validacao,
                   " . self::SQL_INATIVIDADE_SEGUNDOS . " AS inatividade_segundos
            FROM tb_atendimento a
            WHERE a.id_atendimento = :id
            FOR UPDATE
        ");
        $stmt->execute(['id' => $id]);

        return $stmt->fetch() ?: null;
    }

    public function marcarAbandonado(int $id): bool
    {
        $stmt = $this->pdo->prepare("UPDATE tb_atendimento SET status = 'cancelado' WHERE id_atendimento = :id AND status = 'em_andamento'");
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() === 1;
    }

    public function buscarPorIdParaUpdate(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tb_atendimento WHERE id_atendimento = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function gravarClienteAutomaticoSeVazio(int $id, string $nome, string $cnpj): bool
    {
        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento SET cliente_nome = :nome, cliente_cnpj = :cnpj
            WHERE id_atendimento = :id AND (cliente_cnpj IS NULL OR TRIM(cliente_cnpj) = '')
        ");
        $stmt->execute(['nome' => $nome, 'cnpj' => $cnpj, 'id' => $id]);

        return $stmt->rowCount() > 0;
    }

    public function atualizarEtapa(int $id, string $etapa): void
    {
        $stmt = $this->pdo->prepare('UPDATE tb_atendimento SET etapa_atual = :etapa WHERE id_atendimento = :id');
        $stmt->execute(['etapa' => $etapa, 'id' => $id]);
    }

    public function preencherDadosOrdem(int $id, array $ordem): void
    {
        $stmt = $this->pdo->prepare('
            UPDATE tb_atendimento
            SET ordem_coleta = :oc, cliente_nome = :cliente, cliente_cnpj = :cnpj,
                transportadora_nome = :transportadora, etapa_atual = "dados_encontrados"
            WHERE id_atendimento = :id
        ');
        $stmt->execute([
            'oc'             => $ordem['numero'],
            'cliente'        => $ordem['cliente_nome'],
            'cnpj'           => $ordem['cliente_cnpj'],
            'transportadora' => \Util\TextoExterno::limpar($ordem['transportadora_nome'] ?? null, 150),
            'id'             => $id,
        ]);
    }

    public function definirPasta(int $id, string $pastaRelativa): void
    {
        $stmt = $this->pdo->prepare('UPDATE tb_atendimento SET pasta_documentos = :pasta WHERE id_atendimento = :id');
        $stmt->execute(['pasta' => $pastaRelativa, 'id' => $id]);
    }


    public function atualizarValidacaoCnh(int $id, string $nome, string $cpf, string $dataValidade, string $origem, string $statusRevisao, ?string $cnhNumero = null): void
    {
        $ehOrigemVio = in_array($origem, ['VIO_TRIAL', 'VIO_VALIDADO', 'VIO_API_BR'], true);

        $stmt = $this->pdo->prepare('
            UPDATE tb_atendimento
            SET motorista_nome = :nome, motorista_cpf = :cpf, cnh_validade = :cnh_validade, cnh_numero = :cnh_numero,
                cnh_origem_validacao = :origem, cnh_status_revisao = :status_revisao, cnh_validado_em = NOW(),
                cnh_snapshot_nome = :snapshot_nome, cnh_snapshot_cpf = :snapshot_cpf,
                cnh_snapshot_validade = :snapshot_validade
            WHERE id_atendimento = :id
        ');
        $stmt->execute([
            'nome' => $nome,
            'cpf' => $cpf,
            'cnh_validade' => $dataValidade,
            'cnh_numero' => $cnhNumero,
            'origem' => $origem,
            'status_revisao' => $statusRevisao,
            'snapshot_nome' => $ehOrigemVio ? $nome : null,
            'snapshot_cpf' => $ehOrigemVio ? $cpf : null,
            'snapshot_validade' => $ehOrigemVio ? $dataValidade : null,
            'id' => $id,
        ]);
    }

    public function buscarPorIdParaAtualizar(int $id): ?array
    {
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 5');
        $stmt = $this->pdo->prepare('SELECT * FROM tb_atendimento WHERE id_atendimento = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    private const WHERE_MANUAL_CNH = "
        WHERE id_atendimento = :id AND status = 'em_andamento'
          AND cnh_status_processamento NOT IN ('ENVIANDO', 'PROCESSANDO_LEITURA', 'PROCESSANDO_COMPARACAO')
          AND NOT (
                cnh_origem_validacao IN ('VIO_TRIAL', 'VIO_VALIDADO', 'VIO_CACHE', 'VIO_API_BR')
                AND COALESCE(motorista_nome, '') <> '' AND COALESCE(motorista_cpf, '') <> '' AND cnh_validade >= :limite_validade
              )
    ";

    public function atualizarValidacaoCnhManual(int $id, string $nome, string $cpf, string $dataValidade, string $limiteValidadeAprovada, ?string $cnhNumero = null): bool
    {
        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET motorista_nome = :nome, motorista_cpf = :cpf, cnh_validade = :cnh_validade, cnh_numero = :cnh_numero,
                cnh_origem_validacao = 'MANUAL', cnh_status_revisao = 'PENDENTE_REVISAO', cnh_validado_em = NOW(),
                cnh_snapshot_nome = NULL, cnh_snapshot_cpf = NULL, cnh_snapshot_validade = NULL,
                cnh_status_processamento = 'CONCLUIDO'
            " . self::WHERE_MANUAL_CNH);
        $stmt->execute(['nome' => $nome, 'cpf' => $cpf, 'cnh_validade' => $dataValidade, 'cnh_numero' => $cnhNumero, 'id' => $id, 'limite_validade' => $limiteValidadeAprovada]);

        if ($stmt->rowCount() > 0) {
            return true;
        }

        $vigente = $this->pdo->prepare('SELECT 1 FROM tb_atendimento ' . self::WHERE_MANUAL_CNH);
        $vigente->execute(['id' => $id, 'limite_validade' => $limiteValidadeAprovada]);
        return $vigente->fetchColumn() !== false;
    }

    public function atualizarValidacaoCrlvManual(int $id, string $placa, int $exercicio, string $uf, string $rntc, string $tipoVeiculo, string $documento = 'crlv'): bool
    {
        $p = $this->prefixoCrlv($documento);
        $setPlacaReboque = $documento === 'crlv_reboque' ? 'placa_reboque = :placa_reboque, ' : '';
        $extraWhere = $documento === 'crlv_reboque' ? " AND COALESCE(placa_reboque, '') <> ''" : '';
        $somenteNaoEnviado = $documento === 'crlv_reboque' ? " AND talent_checkin_status = 'NAO_ENVIADO'" : '';
        $where = "
            WHERE id_atendimento = :id AND status = 'em_andamento'{$somenteNaoEnviado}
              AND {$p}_status_processamento NOT IN ('ENVIANDO', 'PROCESSANDO_LEITURA', 'PROCESSANDO_COMPARACAO')
              AND NOT (
                    {$p}_origem_validacao IN ('VIO_TRIAL', 'VIO_VALIDADO', 'VIO_CACHE', 'VIO_API_BR')
                    AND COALESCE({$p}_ano, 0) > 0 AND COALESCE({$p}_uf, '') <> ''{$extraWhere}
                  )
        ";

        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET {$setPlacaReboque}{$p}_ano = :crlv_ano, {$p}_uf = :crlv_uf, {$p}_rntc = :crlv_rntc,
                {$p}_tipo_veiculo = :crlv_tipo_veiculo, {$p}_origem_validacao = 'MANUAL',
                {$p}_status_revisao = 'PENDENTE_REVISAO', {$p}_validado_em = NOW(),
                {$p}_snapshot_placa = NULL, {$p}_snapshot_exercicio = NULL,
                {$p}_snapshot_uf = NULL, {$p}_snapshot_rntc = NULL,
                {$p}_snapshot_tipo_veiculo = NULL,
                {$p}_status_processamento = 'CONCLUIDO'
            " . $where);
        $params = [
            'crlv_ano' => $exercicio,
            'crlv_uf' => $uf,
            'crlv_rntc' => $rntc !== '' ? $rntc : null,
            'crlv_tipo_veiculo' => $tipoVeiculo !== '' ? $tipoVeiculo : null,
            'id' => $id,
        ];
        if ($documento === 'crlv_reboque') {
            $params['placa_reboque'] = $placa;
        }
        $stmt->execute($params);

        if ($stmt->rowCount() > 0) {
            return true;
        }

        $vigente = $this->pdo->prepare('SELECT 1 FROM tb_atendimento ' . $where);
        $vigente->execute(['id' => $id]);
        return $vigente->fetchColumn() !== false;
    }

    public function atualizarValidacaoCnhVioApiBr(int $id, string $tentativaId, string $nome, string $cpf, string $dataValidade, ?string $cnhNumero = null): bool
    {
        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET motorista_nome = :nome, motorista_cpf = :cpf, cnh_validade = :cnh_validade, cnh_numero = :cnh_numero,
                cnh_origem_validacao = 'VIO_API_BR', cnh_status_revisao = 'OK', cnh_validado_em = NOW(),
                cnh_snapshot_nome = :snapshot_nome, cnh_snapshot_cpf = :snapshot_cpf,
                cnh_snapshot_validade = :snapshot_validade
            WHERE id_atendimento = :id AND status = 'em_andamento'
              AND cnh_tentativa_id = :tentativa
              AND cnh_status_processamento IN ('PROCESSANDO_LEITURA', 'PROCESSANDO_COMPARACAO')
        ");
        $stmt->execute([
            'nome' => $nome, 'cpf' => $cpf, 'cnh_validade' => $dataValidade, 'cnh_numero' => $cnhNumero,
            'snapshot_nome' => $nome, 'snapshot_cpf' => $cpf, 'snapshot_validade' => $dataValidade,
            'id' => $id, 'tentativa' => $tentativaId,
        ]);

        if ($stmt->rowCount() > 0) {
            return true;
        }

        $vigente = $this->pdo->prepare("SELECT 1 FROM tb_atendimento WHERE id_atendimento = :id AND status = 'em_andamento' AND cnh_tentativa_id = :tentativa AND cnh_status_processamento IN ('PROCESSANDO_LEITURA', 'PROCESSANDO_COMPARACAO')");
        $vigente->execute(['id' => $id, 'tentativa' => $tentativaId]);
        return $vigente->fetchColumn() !== false;
    }

    private function prefixoCrlv(string $documento): string
    {
        return match ($documento) {
            'crlv' => 'crlv',
            'crlv_reboque' => 'crlv_reboque',
            default => throw new \InvalidArgumentException("Documento invalido para CRLV: {$documento}"),
        };
    }

    public function atualizarValidacaoCrlv(int $id, string $placa, int $exercicio, string $uf, string $rntc, string $tipoVeiculo, string $origem, string $statusRevisao, string $documento = 'crlv'): void
    {
        $p = $this->prefixoCrlv($documento);
        $ehOrigemVio = in_array($origem, ['VIO_TRIAL', 'VIO_VALIDADO', 'VIO_API_BR'], true);
        $setPlacaReboque = $documento === 'crlv_reboque' ? 'placa_reboque = :placa_reboque, ' : '';

        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET {$setPlacaReboque}{$p}_ano = :crlv_ano, {$p}_uf = :crlv_uf, {$p}_rntc = :crlv_rntc,
                {$p}_tipo_veiculo = :crlv_tipo_veiculo, {$p}_origem_validacao = :origem,
                {$p}_status_revisao = :status_revisao, {$p}_validado_em = NOW(),
                {$p}_snapshot_placa = :snapshot_placa, {$p}_snapshot_exercicio = :snapshot_exercicio,
                {$p}_snapshot_uf = :snapshot_uf, {$p}_snapshot_rntc = :snapshot_rntc,
                {$p}_snapshot_tipo_veiculo = :snapshot_tipo_veiculo
            WHERE id_atendimento = :id
        ");
        $params = [
            'crlv_ano' => $exercicio,
            'crlv_uf' => $uf,
            'crlv_rntc' => $rntc !== '' ? $rntc : null,
            'crlv_tipo_veiculo' => $tipoVeiculo !== '' ? $tipoVeiculo : null,
            'origem' => $origem,
            'status_revisao' => $statusRevisao,
            'snapshot_placa' => $ehOrigemVio ? $placa : null,
            'snapshot_exercicio' => $ehOrigemVio ? $exercicio : null,
            'snapshot_uf' => $ehOrigemVio ? $uf : null,
            'snapshot_rntc' => ($ehOrigemVio && $rntc !== '') ? $rntc : null,
            'snapshot_tipo_veiculo' => ($ehOrigemVio && $tipoVeiculo !== '') ? $tipoVeiculo : null,
            'id' => $id,
        ];
        if ($documento === 'crlv_reboque') {
            $params['placa_reboque'] = $placa;
        }
        $stmt->execute($params);
    }

    public function atualizarValidacaoCrlvVioApiBr(int $id, string $tentativaId, string $placa, int $exercicio, string $uf, string $rntc, string $tipoVeiculo, string $documento = 'crlv'): bool
    {
        $p = $this->prefixoCrlv($documento);
        $setPlacaReboque = $documento === 'crlv_reboque' ? 'placa_reboque = :placa_reboque, ' : '';
        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET {$setPlacaReboque}{$p}_ano = :crlv_ano, {$p}_uf = :crlv_uf, {$p}_rntc = :crlv_rntc,
                {$p}_tipo_veiculo = :crlv_tipo_veiculo, {$p}_origem_validacao = 'VIO_API_BR',
                {$p}_status_revisao = 'OK', {$p}_validado_em = NOW(),
                {$p}_snapshot_placa = :snapshot_placa, {$p}_snapshot_exercicio = :snapshot_exercicio,
                {$p}_snapshot_uf = :snapshot_uf, {$p}_snapshot_rntc = :snapshot_rntc,
                {$p}_snapshot_tipo_veiculo = :snapshot_tipo_veiculo
            WHERE id_atendimento = :id AND status = 'em_andamento'
              AND {$p}_tentativa_id = :tentativa
              AND {$p}_status_processamento IN ('PROCESSANDO_LEITURA', 'PROCESSANDO_COMPARACAO')
        ");
        $params = [
            'crlv_ano' => $exercicio, 'crlv_uf' => $uf, 'crlv_rntc' => $rntc !== '' ? $rntc : null,
            'crlv_tipo_veiculo' => $tipoVeiculo !== '' ? $tipoVeiculo : null, 'snapshot_placa' => $placa,
            'snapshot_exercicio' => $exercicio, 'snapshot_uf' => $uf,
            'snapshot_rntc' => $rntc !== '' ? $rntc : null, 'snapshot_tipo_veiculo' => $tipoVeiculo !== '' ? $tipoVeiculo : null,
            'id' => $id, 'tentativa' => $tentativaId,
        ];
        if ($documento === 'crlv_reboque') {
            $params['placa_reboque'] = $placa;
        }
        $stmt->execute($params);

        if ($stmt->rowCount() > 0) {
            return true;
        }

        $vigente = $this->pdo->prepare("SELECT 1 FROM tb_atendimento WHERE id_atendimento = :id AND status = 'em_andamento' AND {$p}_tentativa_id = :tentativa AND {$p}_status_processamento IN ('PROCESSANDO_LEITURA', 'PROCESSANDO_COMPARACAO')");
        $vigente->execute(['id' => $id, 'tentativa' => $tentativaId]);
        return $vigente->fetchColumn() !== false;
    }

    public function executarEmTransacao(callable $operacao): mixed
    {
        $propria = !$this->pdo->inTransaction();
        if ($propria) {
            $this->pdo->beginTransaction();
        }

        try {
            $resultado = $operacao();
            if ($propria) {
                $this->pdo->commit();
            }
            return $resultado;
        } catch (\Throwable $e) {
            if ($propria && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function salvarDadosMotoristaComOrigem(
        int $id,
        string $nome,
        string $cpf,
        ?string $cnhValidade,
        ?int $crlvAno,
        ?string $crlvUf,
        ?string $crlvRntc,
        ?string $crlvTipoVeiculo,
        string $cnhOrigem,
        string $cnhStatusRevisao,
        string $crlvOrigem,
        string $crlvStatusRevisao,
        ?string $cnhNumero = null
    ): void {
        $stmt = $this->pdo->prepare('
            UPDATE tb_atendimento
            SET motorista_nome = :nome, motorista_cpf = :cpf, cnh_validade = :cnh_validade, cnh_numero = :cnh_numero,
                crlv_ano = :crlv_ano, crlv_uf = :crlv_uf, crlv_rntc = :crlv_rntc,
                crlv_tipo_veiculo = :crlv_tipo_veiculo,
                cnh_origem_validacao = :cnh_origem, cnh_status_revisao = :cnh_status_revisao,
                crlv_origem_validacao = :crlv_origem, crlv_status_revisao = :crlv_status_revisao
            WHERE id_atendimento = :id
        ');
        $stmt->execute([
            'nome' => $nome,
            'cpf' => $cpf,
            'cnh_validade' => $cnhValidade,
            'cnh_numero' => $cnhNumero,
            'crlv_ano' => $crlvAno,
            'crlv_uf' => $crlvUf,
            'crlv_rntc' => $crlvRntc,
            'crlv_tipo_veiculo' => $crlvTipoVeiculo,
            'cnh_origem' => $cnhOrigem,
            'cnh_status_revisao' => $cnhStatusRevisao,
            'crlv_origem' => $crlvOrigem,
            'crlv_status_revisao' => $crlvStatusRevisao,
            'id' => $id,
        ]);
    }

    private const COLUNAS_STATUS_PROCESSAMENTO = [
        'cnh' => ['status' => 'cnh_status_processamento', 'iniciado_em' => 'cnh_processamento_iniciado_em', 'tentativa' => 'cnh_tentativa_id'],
        'crlv' => ['status' => 'crlv_status_processamento', 'iniciado_em' => 'crlv_processamento_iniciado_em', 'tentativa' => 'crlv_tentativa_id'],
        'crlv_reboque' => ['status' => 'crlv_reboque_status_processamento', 'iniciado_em' => 'crlv_reboque_processamento_iniciado_em', 'tentativa' => 'crlv_reboque_tentativa_id'],
    ];

    private function colunasStatusProcessamento(string $documento): array
    {
        return self::COLUNAS_STATUS_PROCESSAMENTO[$documento]
            ?? throw new \InvalidArgumentException("Documento invalido para status_processamento: {$documento}");
    }

    public function marcarProcessamentoConcluido(int $id, string $documento): void
    {
        $c = $this->colunasStatusProcessamento($documento);

        $stmt = $this->pdo->prepare("UPDATE tb_atendimento SET {$c['status']} = 'CONCLUIDO' WHERE id_atendimento = :id");
        $stmt->execute(['id' => $id]);
    }


    private const COLUNAS_VIO_API_BR = [
        'cnh' => [
            'status' => 'cnh_status_processamento',
            'tentativa' => 'cnh_tentativa_id',
            'iniciado_em' => 'cnh_processamento_iniciado_em',
            'vio_api_id' => 'cnh_vio_api_id',
            'enviado_em' => 'cnh_vio_api_enviado_em',
            'fingerprint' => 'cnh_vio_api_fingerprint',
            'fingerprint_versao' => 'cnh_vio_api_fingerprint_versao',
            'origem' => 'cnh_origem_validacao',
            'validado_em' => 'cnh_validado_em',
        ],
        'crlv' => [
            'status' => 'crlv_status_processamento',
            'tentativa' => 'crlv_tentativa_id',
            'iniciado_em' => 'crlv_processamento_iniciado_em',
            'vio_api_id' => 'crlv_vio_api_id',
            'enviado_em' => 'crlv_vio_api_enviado_em',
            'fingerprint' => 'crlv_vio_api_fingerprint',
            'fingerprint_versao' => 'crlv_vio_api_fingerprint_versao',
            'origem' => 'crlv_origem_validacao',
            'validado_em' => 'crlv_validado_em',
        ],
        'crlv_reboque' => [
            'status' => 'crlv_reboque_status_processamento',
            'tentativa' => 'crlv_reboque_tentativa_id',
            'iniciado_em' => 'crlv_reboque_processamento_iniciado_em',
            'vio_api_id' => 'crlv_reboque_vio_api_id',
            'enviado_em' => 'crlv_reboque_vio_api_enviado_em',
            'fingerprint' => 'crlv_reboque_vio_api_fingerprint',
            'fingerprint_versao' => 'crlv_reboque_vio_api_fingerprint_versao',
            'origem' => 'crlv_reboque_origem_validacao',
            'validado_em' => 'crlv_reboque_validado_em',
        ],
    ];

    private function colunasVioApiBr(string $documento): array
    {
        return self::COLUNAS_VIO_API_BR[$documento]
            ?? throw new \InvalidArgumentException("Documento invalido para fluxo vio.api.br: {$documento}");
    }

    public function iniciarEnvioVioApiBr(int $id, string $documento, string $tentativaId): bool
    {
        $c = $this->colunasVioApiBr($documento);

        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET {$c['status']} = 'ENVIANDO', {$c['tentativa']} = :tentativa, {$c['iniciado_em']} = NOW(),
                {$c['vio_api_id']} = NULL, {$c['enviado_em']} = NULL,
                {$c['fingerprint']} = NULL, {$c['fingerprint_versao']} = NULL
            WHERE id_atendimento = :id
              AND (
                    {$c['status']} IN ('PENDENTE', 'ERRO')
                    OR ({$c['status']} = 'CONCLUIDO' AND {$c['origem']} = 'NAO_VALIDADO' AND {$c['validado_em']} IS NULL)
                  )
        ");
        $stmt->execute(['tentativa' => $tentativaId, 'id' => $id]);

        return $stmt->rowCount() > 0;
    }

    public function reabrirCrlvVencidoParaReescaneio(int $id, string $documento, int $anoGravado, string $etapaConfirmacao): bool
    {
        $p = $this->prefixoCrlv($documento);

        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET {$p}_ano = NULL, {$p}_uf = NULL, {$p}_origem_validacao = 'NAO_VALIDADO',
                {$p}_status_revisao = 'OK', {$p}_validado_em = NULL,
                {$p}_snapshot_placa = NULL, {$p}_snapshot_exercicio = NULL,
                {$p}_snapshot_uf = NULL, {$p}_snapshot_rntc = NULL,
                {$p}_snapshot_tipo_veiculo = NULL,
                {$p}_status_processamento = 'PENDENTE'
            WHERE id_atendimento = :id AND status = 'em_andamento'
              AND etapa_atual = :etapa AND talent_checkin_status = 'NAO_ENVIADO'
              AND {$p}_ano = :ano AND {$p}_origem_validacao <> 'NAO_VALIDADO'
              AND {$p}_status_processamento NOT IN ('ENVIANDO', 'PROCESSANDO_LEITURA', 'PROCESSANDO_COMPARACAO')
        ");
        $stmt->execute(['id' => $id, 'etapa' => $etapaConfirmacao, 'ano' => $anoGravado]);

        return $stmt->rowCount() > 0;
    }

    public function gravarIdExternoVioApiBr(int $id, string $documento, string $tentativaId, string $idExterno): bool
    {
        $c = $this->colunasVioApiBr($documento);

        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET {$c['status']} = 'PROCESSANDO_LEITURA', {$c['vio_api_id']} = :vio_api_id, {$c['enviado_em']} = NOW()
            WHERE id_atendimento = :id AND {$c['tentativa']} = :tentativa AND {$c['status']} = 'ENVIANDO'
        ");
        $stmt->execute(['vio_api_id' => $idExterno, 'id' => $id, 'tentativa' => $tentativaId]);

        return $stmt->rowCount() > 0;
    }

    public function marcarEnvioComoErro(int $id, string $documento, string $tentativaId): bool
    {
        $c = $this->colunasVioApiBr($documento);

        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET {$c['status']} = 'ERRO'
            WHERE id_atendimento = :id AND {$c['tentativa']} = :tentativa AND {$c['status']} = 'ENVIANDO'
        ");
        $stmt->execute(['id' => $id, 'tentativa' => $tentativaId]);

        return $stmt->rowCount() > 0;
    }

    public function marcarEnvioComoIndeterminado(int $id, string $documento, string $tentativaId): bool
    {
        $c = $this->colunasVioApiBr($documento);

        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET {$c['status']} = 'INDETERMINADO'
            WHERE id_atendimento = :id AND {$c['tentativa']} = :tentativa AND {$c['status']} = 'ENVIANDO'
        ");
        $stmt->execute(['id' => $id, 'tentativa' => $tentativaId]);

        return $stmt->rowCount() > 0;
    }

    public function avancarParaProcessandoComparacao(int $id, string $documento): bool
    {
        $c = $this->colunasVioApiBr($documento);

        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET {$c['status']} = 'PROCESSANDO_COMPARACAO'
            WHERE id_atendimento = :id AND {$c['status']} = 'PROCESSANDO_LEITURA'
        ");
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    public function gravarResultadoFinalVioApiBr(int $id, string $documento, ?string $tentativaId, string $statusFinal): bool
    {
        if ($tentativaId === null || $tentativaId === '') {
            return false;
        }

        $c = $this->colunasVioApiBr($documento);

        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET {$c['status']} = :status_final
            WHERE id_atendimento = :id AND {$c['tentativa']} = :tentativa AND status = 'em_andamento'
        ");
        $stmt->execute(['status_final' => $statusFinal, 'id' => $id, 'tentativa' => $tentativaId]);

        return $stmt->rowCount() > 0;
    }

    public function marcarProcessamentoVioApiBrExpiradoComoIndeterminado(int $id, string $documento, int $duracaoMaximaSegundos): bool
    {
        $c = $this->colunasVioApiBr($documento);

        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET {$c['status']} = 'INDETERMINADO'
            WHERE id_atendimento = :id
              AND {$c['status']} IN ('ENVIANDO', 'PROCESSANDO_LEITURA', 'PROCESSANDO_COMPARACAO')
              AND (
                    {$c['iniciado_em']} < DATE_SUB(NOW(), INTERVAL :duracao1 SECOND)
                    OR ({$c['enviado_em']} IS NOT NULL AND {$c['enviado_em']} < DATE_SUB(NOW(), INTERVAL :duracao2 SECOND))
                  )
        ");
        $stmt->execute(['id' => $id, 'duracao1' => $duracaoMaximaSegundos, 'duracao2' => $duracaoMaximaSegundos]);

        return $stmt->rowCount() > 0;
    }

    public function reconciliarProcessamentoVioApiBrAbandonado(int $idTotem, int $idAtendimentoAtual): void
    {
        foreach (['cnh', 'crlv'] as $documento) {
            $c = $this->colunasVioApiBr($documento);

            $stmt = $this->pdo->prepare("
                UPDATE tb_atendimento
                SET {$c['status']} = 'INDETERMINADO'
                WHERE id_totem = :id_totem AND id_atendimento != :id_atual
                  AND status = 'em_andamento'
                  AND {$c['status']} IN ('ENVIANDO', 'PROCESSANDO_LEITURA', 'PROCESSANDO_COMPARACAO')
            ");
            $stmt->execute(['id_totem' => $idTotem, 'id_atual' => $idAtendimentoAtual]);
        }
    }

    public function salvarCliente(int $id, string $nome, ?string $cnpj): void
    {
        $stmt = $this->pdo->prepare('UPDATE tb_atendimento SET cliente_nome = :nome, cliente_cnpj = :cnpj WHERE id_atendimento = :id');
        $stmt->execute(['nome' => $nome, 'cnpj' => $cnpj, 'id' => $id]);
    }

    public function salvarAjudante(int $id, ?string $nome, ?string $cpf): void
    {
        $stmt = $this->pdo->prepare('
            UPDATE tb_atendimento
            SET possui_ajudante = :possui, ajudante_nome = :nome, ajudante_cpf = :cpf
            WHERE id_atendimento = :id
        ');
        $stmt->execute([
            'possui' => $nome ? 1 : 0,
            'nome'   => $nome,
            'cpf'    => $cpf,
            'id'     => $id,
        ]);
    }

    public function salvarAjudanteSeEditavel(int $id, ?string $nome, ?string $cpf): bool
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT status, talent_checkin_status FROM tb_atendimento WHERE id_atendimento = :id FOR UPDATE');
            $stmt->execute(['id' => $id]);
            $linha = $stmt->fetch();
            if (
                !$linha
                || $linha['status'] !== 'em_andamento'
                || !in_array($linha['talent_checkin_status'], ['NAO_ENVIADO', 'ERRO_REPROCESSAVEL'], true)
            ) {
                $this->pdo->rollBack();
                return false;
            }
            $this->salvarAjudante($id, $nome, $cpf);
            $this->pdo->commit();
            return true;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function salvarVeiculoEscolhido(int $id, bool $possuiCarreta, string $etapaEsperada): bool
    {
        return (bool) $this->executarEmTransacao(function () use ($id, $possuiCarreta, $etapaEsperada): bool {
            $stmt = $this->pdo->prepare('SELECT status, etapa_atual, exige_carreta FROM tb_atendimento WHERE id_atendimento = :id FOR UPDATE');
            $stmt->execute(['id' => $id]);
            $linha = $stmt->fetch();
            if (!$linha || $linha['status'] !== 'em_andamento' || $linha['etapa_atual'] !== $etapaEsperada) {
                return false;
            }

            if ($possuiCarreta) {
                $upd = $this->pdo->prepare('
                    UPDATE tb_atendimento
                    SET reboque_tipo_talent = CASE WHEN exige_carreta = 1 THEN reboque_tipo_talent ELSE NULL END,
                        exige_carreta = 1
                    WHERE id_atendimento = :id
                ');
                $upd->execute(['id' => $id]);
                return true;
            }

            $upd = $this->pdo->prepare("
                UPDATE tb_atendimento
                SET exige_carreta = 0,
                    placa_reboque = NULL,
                    reboque_tipo_talent = NULL,
                    crlv_reboque_ano = NULL,
                    crlv_reboque_uf = NULL,
                    crlv_reboque_rntc = NULL,
                    crlv_reboque_tipo_veiculo = NULL,
                    crlv_reboque_origem_validacao = 'NAO_VALIDADO',
                    crlv_reboque_status_revisao = 'OK',
                    crlv_reboque_validado_em = NULL,
                    crlv_reboque_snapshot_placa = NULL,
                    crlv_reboque_snapshot_exercicio = NULL,
                    crlv_reboque_snapshot_uf = NULL,
                    crlv_reboque_snapshot_rntc = NULL,
                    crlv_reboque_snapshot_tipo_veiculo = NULL,
                    crlv_reboque_status_processamento = 'PENDENTE',
                    crlv_reboque_processamento_iniciado_em = NULL,
                    crlv_reboque_tentativa_id = NULL,
                    crlv_reboque_vio_api_id = NULL,
                    crlv_reboque_vio_api_enviado_em = NULL,
                    crlv_reboque_vio_api_fingerprint = NULL,
                    crlv_reboque_vio_api_fingerprint_versao = NULL
                WHERE id_atendimento = :id
            ");
            $upd->execute(['id' => $id]);

            return true;
        });
    }

    public function salvarTipoTalent(int $id, string $veiculoTipo, ?string $reboqueTipo, array $etapasPermitidas): bool
    {
        return (bool) $this->executarEmTransacao(function () use ($id, $veiculoTipo, $reboqueTipo, $etapasPermitidas): bool {
            $stmt = $this->pdo->prepare('SELECT status, etapa_atual, exige_carreta FROM tb_atendimento WHERE id_atendimento = :id FOR UPDATE');
            $stmt->execute(['id' => $id]);
            $linha = $stmt->fetch();
            if (!$linha || $linha['status'] !== 'em_andamento' || !in_array($linha['etapa_atual'], $etapasPermitidas, true)) {
                return false;
            }
            $exigeCarreta = (int) $linha['exige_carreta'] === 1;
            if ($exigeCarreta !== ($reboqueTipo !== null)) {
                return false;
            }

            $upd = $this->pdo->prepare('
                UPDATE tb_atendimento
                SET veiculo_tipo_talent = :veiculo_talent, reboque_tipo_talent = :reboque_talent
                WHERE id_atendimento = :id
            ');
            $upd->execute([
                'veiculo_talent' => $veiculoTipo,
                'reboque_talent' => $reboqueTipo,
                'id'             => $id,
            ]);

            return true;
        });
    }

    public function iniciarEnvioTalent(int $id, string $tentativaId): bool
    {
        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET talent_checkin_status = 'ENVIANDO', talent_tentativa_id = :tentativa, talent_status_iniciado_em = NOW()
            WHERE id_atendimento = :id AND talent_checkin_status IN ('NAO_ENVIADO', 'ERRO_REPROCESSAVEL')
        ");
        $stmt->execute(['tentativa' => $tentativaId, 'id' => $id]);

        return $stmt->rowCount() > 0;
    }

    public function iniciarEnvioTalentRevalidando(int $id, string $tentativaId, callable $revalidar): array
    {
        return $this->executarEmTransacao(function () use ($id, $tentativaId, $revalidar): array {
            $linha = $this->buscarPorIdParaAtualizar($id);
            if ($linha === null || !in_array($linha['talent_checkin_status'], ['NAO_ENVIADO', 'ERRO_REPROCESSAVEL'], true)) {
                return ['resultado' => 'CONFLITO', 'recusa' => null, 'atendimento' => null];
            }

            $recusa = $revalidar($linha);
            if ($recusa !== null) {
                return ['resultado' => 'RECUSADO', 'recusa' => $recusa, 'atendimento' => null];
            }

            $upd = $this->pdo->prepare("
                UPDATE tb_atendimento
                SET talent_checkin_status = 'ENVIANDO', talent_tentativa_id = :tentativa, talent_status_iniciado_em = NOW()
                WHERE id_atendimento = :id AND talent_checkin_status IN ('NAO_ENVIADO', 'ERRO_REPROCESSAVEL')
            ");
            $upd->execute(['tentativa' => $tentativaId, 'id' => $id]);
            if ($upd->rowCount() === 0) {
                return ['resultado' => 'CONFLITO', 'recusa' => null, 'atendimento' => null];
            }

            $sel = $this->pdo->prepare('SELECT * FROM tb_atendimento WHERE id_atendimento = :id');
            $sel->execute(['id' => $id]);

            return ['resultado' => 'MARCADO', 'recusa' => null, 'atendimento' => $sel->fetch() ?: null];
        });
    }

    public function gravarResultadoEnvioTalent(int $id, string $tentativaId, string $statusFinal, ?string $senha, ?string $protocolo): bool
    {
        if ($statusFinal === 'ENVIADO') {
            $stmt = $this->pdo->prepare("
                UPDATE tb_atendimento
                SET talent_checkin_status = :status, status = 'concluido', etapa_atual = 'impressao',
                    talent_enviado_em = NOW(), talent_senha = :senha, talent_protocolo = :protocolo
                WHERE id_atendimento = :id AND talent_tentativa_id = :tentativa
            ");
            $stmt->execute([
                'status' => $statusFinal,
                'senha' => $senha,
                'protocolo' => $protocolo,
                'id' => $id,
                'tentativa' => $tentativaId,
            ]);
        } else {
            $stmt = $this->pdo->prepare("
                UPDATE tb_atendimento
                SET talent_checkin_status = :status
                WHERE id_atendimento = :id AND talent_tentativa_id = :tentativa
            ");
            $stmt->execute(['status' => $statusFinal, 'id' => $id, 'tentativa' => $tentativaId]);
        }

        return $stmt->rowCount() > 0;
    }

    public function cancelarPorRespostaSemRegistroTalent(int $id, string $tentativaId): bool
    {
        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET talent_checkin_status = 'ENVIO_INDETERMINADO',
                status = IF(status = 'em_andamento', 'cancelado', status)
            WHERE id_atendimento = :id AND talent_tentativa_id = :tentativa
              AND talent_checkin_status = 'ENVIANDO' AND status != 'concluido'
        ");
        $stmt->execute(['id' => $id, 'tentativa' => $tentativaId]);

        return $stmt->rowCount() > 0;
    }

    public function iniciarEnvioSic(int $id): bool
    {
        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET sic_status = 'ENVIANDO', sic_tentativa_em = NOW(),
                sic_http_status = NULL, sic_codigo = NULL, sic_id_fac = NULL, sic_ja_existia = NULL
            WHERE id_atendimento = :id AND sic_status = 'NAO_ENVIADO' AND talent_checkin_status = 'ENVIADO'
        ");
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    public function gravarResultadoEnvioSic(int $id, string $statusFinal, ?int $http, ?string $codigo, ?string $idFac, ?bool $jaExistia): bool
    {
        if (!in_array($statusFinal, ['ENVIADO', 'ERRO', 'NAO_ENVIADO_PRE_REQUISITO'], true)) {
            return false;
        }

        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET sic_status = :status, sic_http_status = :http, sic_codigo = :codigo,
                sic_id_fac = :id_fac, sic_ja_existia = :ja_existia
            WHERE id_atendimento = :id AND sic_status = 'ENVIANDO'
        ");
        $stmt->bindValue('status', $statusFinal, PDO::PARAM_STR);
        $stmt->bindValue('http', $http, $http === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue('codigo', $codigo, $codigo === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue('id_fac', $idFac, $idFac === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue('ja_existia', $jaExistia === null ? null : (int) $jaExistia, $jaExistia === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue('id', $id, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    public function marcarEnvioTalentObsoletoComoIndeterminado(int $id, int $timeoutSegundos): bool
    {
        $stmt = $this->pdo->prepare("
            UPDATE tb_atendimento
            SET talent_checkin_status = 'ENVIO_INDETERMINADO'
            WHERE id_atendimento = :id
              AND talent_checkin_status = 'ENVIANDO'
              AND talent_status_iniciado_em < DATE_SUB(NOW(), INTERVAL :timeout SECOND)
        ");
        $stmt->execute(['id' => $id, 'timeout' => $timeoutSegundos]);

        return $stmt->rowCount() > 0;
    }

    public function cancelar(int $id): bool
    {
        $stmt = $this->pdo->prepare('UPDATE tb_atendimento SET status = "cancelado" WHERE id_atendimento = :id AND status != "concluido"');
        $stmt->execute(['id' => $id]);

        if ($stmt->rowCount() > 0) {
            return true;
        }

        return $this->statusAtual($id) !== 'concluido';
    }

    public function cancelarVoltarInicio(int $id): string
    {
        $stmt = $this->pdo->prepare('UPDATE tb_atendimento SET status = "cancelado" WHERE id_atendimento = :id AND status != "concluido" AND talent_checkin_status NOT IN ("ENVIANDO", "ENVIO_INDETERMINADO")');
        $stmt->execute(['id' => $id]);

        if ($stmt->rowCount() > 0) {
            return 'cancelado';
        }

        $stmt = $this->pdo->prepare('SELECT status, talent_checkin_status FROM tb_atendimento WHERE id_atendimento = :id');
        $stmt->execute(['id' => $id]);
        $linha = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($linha)) {
            return 'protegido';
        }
        if (($linha['status'] ?? null) === 'concluido') {
            return 'concluido';
        }
        if (in_array($linha['talent_checkin_status'] ?? null, ['ENVIANDO', 'ENVIO_INDETERMINADO'], true)) {
            return 'protegido';
        }

        return 'ja_encerrado';
    }

    private const CONDICAO_ORFAO_EM_PLACA = "
        id_totem = :id_totem
        AND status = 'em_andamento'
        AND etapa_atual = 'placa'
        AND talent_checkin_status = 'NAO_ENVIADO'
        AND cnh_status_processamento = 'PENDENTE'
        AND crlv_status_processamento = 'PENDENTE'
        AND crlv_reboque_status_processamento = 'PENDENTE'
        AND criado_em < DATE_SUB(NOW(), INTERVAL :min_segundos SECOND)
        AND id_atendimento != :id_atual
        AND NOT EXISTS (SELECT 1 FROM tb_atendimento_nota n WHERE n.id_atendimento = tb_atendimento.id_atendimento)";

    public function listarOrfaosEmPlaca(int $idTotem, int $idAtual, int $minSegundos, int $limite): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id_atendimento, id_totem, tipo, etapa_atual FROM tb_atendimento WHERE ' . self::CONDICAO_ORFAO_EM_PLACA
            . ' ORDER BY id_atendimento LIMIT :limite'
        );
        $stmt->bindValue('id_totem', $idTotem, \PDO::PARAM_INT);
        $stmt->bindValue('min_segundos', $minSegundos, \PDO::PARAM_INT);
        $stmt->bindValue('id_atual', $idAtual, \PDO::PARAM_INT);
        $stmt->bindValue('limite', $limite, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function cancelarOrfaoEmPlaca(int $id, int $idTotem, int $idAtual, int $minSegundos): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE tb_atendimento SET status = 'cancelado' WHERE id_atendimento = :id AND " . self::CONDICAO_ORFAO_EM_PLACA
        );
        $stmt->bindValue('id', $id, \PDO::PARAM_INT);
        $stmt->bindValue('id_totem', $idTotem, \PDO::PARAM_INT);
        $stmt->bindValue('min_segundos', $minSegundos, \PDO::PARAM_INT);
        $stmt->bindValue('id_atual', $idAtual, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    public function bloquear(int $id): bool
    {
        $stmt = $this->pdo->prepare('UPDATE tb_atendimento SET status = "bloqueado", etapa_atual = "balcao_portaria" WHERE id_atendimento = :id AND status != "concluido"');
        $stmt->execute(['id' => $id]);

        if ($stmt->rowCount() > 0) {
            return true;
        }

        return $this->statusAtual($id) !== 'concluido';
    }

    private function statusAtual(int $id): ?string
    {
        $stmt = $this->pdo->prepare('SELECT status FROM tb_atendimento WHERE id_atendimento = :id');
        $stmt->execute(['id' => $id]);
        $status = $stmt->fetchColumn();

        return $status === false ? null : (string) $status;
    }

    public function concluirDigitalizacaoNotas(int $id, string $novaEtapa): bool
    {
        $stmt = $this->pdo->prepare('
            UPDATE tb_atendimento SET etapa_atual = :nova_etapa
            WHERE id_atendimento = :id AND status = "em_andamento" AND etapa_atual = "digitalizacao_notas"
        ');
        $stmt->execute(['nova_etapa' => $novaEtapa, 'id' => $id]);

        return $stmt->rowCount() > 0;
    }

    private function gerarUuid(): string
    {
        $dados = random_bytes(16);
        $dados[6] = chr(ord($dados[6]) & 0x0f | 0x40);
        $dados[8] = chr(ord($dados[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($dados), 4));
    }
}
