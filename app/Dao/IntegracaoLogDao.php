<?php

namespace App\Dao;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Util\IntegracaoLogMensagem;

/**
 * Grava 1 linha de tb_integracao_log por chamada HTTP ao Talent ou ao SIC (log da tela "Web Service").
 *
 * Contrato de seguranca operacional: registrar() NUNCA lanca e NUNCA devolve erro ao chamador. Tabela
 * ausente (migration 026 ainda nao aplicada), banco indisponivel ou qualquer falha so geram um error_log
 * sem dado pessoal e sem corpo (apenas classe da excecao e id do atendimento). Nao altera status do
 * Talent/SIC, nao muda o que o finalizar responde e nao tem retry.
 *
 * Guarda o JSON enviado e o retornado COM todos os dados, por decisao do usuario (so admin ve; sem
 * retencao). Nunca grava header de autenticacao nem valueBase64 (ver Util\IntegracaoLogMensagem).
 */
class IntegracaoLogDao
{
    public const SERVICOS = ['talent', 'sic'];

    public const STATUS = ['sucesso', 'erro', 'indeterminado'];

    private const FUSO = '-03:00';

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param float $inicio microtime(true) antes de enviar
     * @param float $fim microtime(true) apos o retorno (ou erro/timeout)
     * @param ?string $corpoRetornado corpo bruto da resposta (null se nao houve resposta)
     */
    public function registrar(
        string $servico,
        string $endpoint,
        ?int $idAtendimento,
        array $payload,
        float $inicio,
        float $fim,
        string $status,
        ?int $http,
        ?string $corpoRetornado,
        ?string $erroCategoria
    ): bool {
        try {
            if (!in_array($servico, self::SERVICOS, true) || !in_array($status, self::STATUS, true)) {
                return false;
            }
            $fuso = new DateTimeZone(self::FUSO);
            $dtIni = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $inicio));
            $dtFim = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', max($inicio, $fim)));
            if ($dtIni === false || $dtFim === false) {
                return false;
            }
            $dtIni = $dtIni->setTimezone($fuso);
            $dtFim = $dtFim->setTimezone($fuso);
            $duracaoMs = (int) max(0, round(($fim - $inicio) * 1000));

            $enviada = IntegracaoLogMensagem::enviada($payload);
            $retornada = IntegracaoLogMensagem::retornada($corpoRetornado);
            $id = $idAtendimento !== null && $idAtendimento > 0 ? $idAtendimento : null;

            $item = 1;
            if ($id !== null) {
                $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(item), 0) + 1 FROM tb_integracao_log WHERE id_atendimento = :a AND servico = :s');
                $stmt->bindValue('a', $id, PDO::PARAM_INT);
                $stmt->bindValue('s', $servico);
                $stmt->execute();
                $item = max(1, min(65535, (int) $stmt->fetchColumn()));
            }

            $stmt = $this->pdo->prepare(
                'INSERT INTO tb_integracao_log
                    (servico, endpoint, id_atendimento, nr_docto_integracao, item, cnpj_acesso, iniciado_em, finalizado_em, duracao_ms,
                     http_status, status, erro_categoria, mensagem_enviada, mensagem_retornada, enviada_truncada, retornada_truncada)
                 VALUES
                    (:servico, :endpoint, :id, :docto, :item, :cnpj, :ini, :fim, :dur,
                     :http, :status, :cat, :env, :ret, :envt, :rett)'
            );
            $stmt->bindValue('servico', $servico);
            $stmt->bindValue('endpoint', mb_substr($endpoint, 0, 120));
            $stmt->bindValue('id', $id, $id === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $docto = IntegracaoLogMensagem::docto($payload);
            $stmt->bindValue('docto', $docto, $docto === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue('item', $item, PDO::PARAM_INT);
            $cnpj = IntegracaoLogMensagem::cnpjAcesso($servico, $payload);
            $stmt->bindValue('cnpj', $cnpj, $cnpj === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue('ini', $dtIni->format('Y-m-d H:i:s'));
            $stmt->bindValue('fim', $dtFim->format('Y-m-d H:i:s'));
            $stmt->bindValue('dur', min($duracaoMs, 4294967295), PDO::PARAM_INT);
            $httpValido = $http !== null && $http >= 100 && $http <= 599 ? $http : null;
            $stmt->bindValue('http', $httpValido, $httpValido === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $stmt->bindValue('status', $status);
            $categoria = $erroCategoria !== null && preg_match('/\A[a-z_]{1,40}\z/D', $erroCategoria) === 1 ? $erroCategoria : null;
            $stmt->bindValue('cat', $categoria, $categoria === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue('env', $enviada['texto']);
            $stmt->bindValue('ret', $retornada['texto'], $retornada['texto'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $stmt->bindValue('envt', $enviada['truncada'] ? 1 : 0, PDO::PARAM_INT);
            $stmt->bindValue('rett', $retornada['truncada'] ? 1 : 0, PDO::PARAM_INT);

            return $stmt->execute() === true;
        } catch (\Throwable $e) {
            error_log(sprintf('IntegracaoLogDao: gravacao_falhou servico=%s id_atendimento=%d classe=%s', $servico, (int) $idAtendimento, preg_replace('/[^A-Za-z0-9_\\\\]/', '', get_class($e))));

            return false;
        }
    }
}
