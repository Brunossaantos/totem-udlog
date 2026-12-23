<?php

namespace App\Rn;

use App\Dao\AtendimentoDao;
use App\Dao\IntegracaoLogDao;
use Util\LogCatalogo;
use Util\LogSistema;
use Util\TextoExterno;

class SicRn
{
    public const NOME_MOTORISTA_MAX = 60;
    public const NOME_AJUDANTE_MAX = 50;

    public function __construct(
        private SicClient $sicClient,
        private AtendimentoDao $atendimentoDao,
        private TalentRn $talentRn,
        private ?IntegracaoLogDao $integracaoLog = null
    ) {}

    /**
     * Envio UNICO ao SIC, so depois de o Talent ter confirmado o check-in. Nunca lanca para o
     * chamador por falha do SIC e nunca altera o estado do Talent.
     *
     * @return string DESATIVADO|NAO_CONFIGURADO|JA_TRATADO|ENVIADO|ERRO|NAO_ENVIADO_PRE_REQUISITO
     */
    public function enviarAposTalent(array $atendimento, array $empresa, array $notas, int $idTotem): string
    {
        if (!SicClient::envioAtivo()) {
            return 'DESATIVADO';
        }

        $idAtendimento = (int) ($atendimento['id_atendimento'] ?? 0);
        $tipo = ($atendimento['tipo'] ?? null) === 'recebimento' ? 'recebimento' : 'expedicao';

        if (!$this->sicClient->configurado()) {
            self::registrarFalha($idAtendimento, $idTotem, $tipo, null, 'config_ausente', null);

            return 'NAO_CONFIGURADO';
        }

        if ($idAtendimento < 1 || !$this->atendimentoDao->iniciarEnvioSic($idAtendimento)) {
            return 'JA_TRATADO';
        }

        try {
            $atual = $this->atendimentoDao->buscarPorId($idAtendimento) ?? $atendimento;
            $payload = $this->montarPayload($this->talentRn->montarPayloadSemAnexos($atual, $notas, $empresa));
        } catch (\Throwable $e) {
            return $this->encerrarSemEnvio($idAtendimento, $idTotem, tipo: $tipo, motivo: 'payload_invalido');
        }

        $motivo = self::motivoPreRequisitoAusente($payload);
        if ($motivo !== null) {
            return $this->encerrarSemEnvio($idAtendimento, $idTotem, tipo: $tipo, motivo: $motivo);
        }

        $inicioHttp = microtime(true);
        try {
            $resultado = $this->sicClient->enviar($payload);
        } catch (\Throwable $e) {
            $resultado = ['sucesso' => false, 'http' => null, 'categoria' => 'excecao', 'codigo' => null, 'id_fac' => null, 'ja_existia' => null];
        }
        $this->registrarLogSic($idAtendimento, $payload, $inicioHttp, $resultado);
        unset($payload);

        if (($resultado['sucesso'] ?? false) === true) {
            $this->atendimentoDao->gravarResultadoEnvioSic($idAtendimento, 'ENVIADO', $resultado['http'] ?? 200, null, $resultado['id_fac'] ?? null, $resultado['ja_existia'] ?? null);

            return 'ENVIADO';
        }

        $categoria = is_string($resultado['categoria'] ?? null) && in_array($resultado['categoria'], LogCatalogo::CATEGORIAS_ERRO_SIC, true) ? $resultado['categoria'] : 'excecao';
        $codigo = is_string($resultado['codigo'] ?? null) && in_array($resultado['codigo'], LogCatalogo::CODIGOS_SIC, true) ? $resultado['codigo'] : null;
        $http = is_int($resultado['http'] ?? null) ? $resultado['http'] : null;

        $this->atendimentoDao->gravarResultadoEnvioSic($idAtendimento, 'ERRO', $http, $codigo ?? $categoria, null, null);
        self::registrarFalha($idAtendimento, $idTotem, $tipo, $http, $categoria, $codigo);

        return 'ERRO';
    }

    /**
     * Log de Web Service da Gestao (tb_integracao_log): 1 linha por chamada real ao SIC, logo apos o retorno
     * do HTTP. Sem linha quando nao houve chamada (config ausente / payload invalido / pre-requisito) e,
     * como o SIC so e chamado apos o Talent confirmar, tambem quando o Talent falhou. Nunca lanca.
     *
     * @param array $resultado retorno de SicClient::enviar()
     */
    private function registrarLogSic(int $idAtendimento, array $payload, float $inicioHttp, array $resultado): void
    {
        if ($this->integracaoLog === null) {
            return;
        }
        try {
            $fim = microtime(true);
            $categoria = is_string($resultado['categoria'] ?? null) ? $resultado['categoria'] : null;
            if (in_array($categoria, ['config_ausente', 'payload_invalido'], true)) {
                return;
            }
            if (($resultado['sucesso'] ?? false) === true) {
                $status = 'sucesso';
            } elseif (in_array($categoria, ['timeout', 'erro_indeterminado'], true)) {
                $status = 'indeterminado';
            } else {
                $status = 'erro';
            }
            $captura = $this->sicClient->ultimaChamada();
            $this->integracaoLog->registrar(
                'sic',
                $this->sicClient->endpoint(),
                $idAtendimento,
                $payload,
                $inicioHttp,
                $fim,
                $status,
                is_int($resultado['http'] ?? null) ? $resultado['http'] : ($captura['http'] ?? null),
                $captura['corpo'] ?? null,
                $status === 'sucesso' ? null : $categoria
            );
        } catch (\Throwable $e) {
            error_log('SicRn: log_integracao_falhou id_atendimento=' . $idAtendimento);
        }
    }

    public function montarPayload(array $talent): array
    {
        $motorista = is_array($talent['motorista'] ?? null) ? $talent['motorista'] : [];
        $veiculo = is_array($talent['veiculo'] ?? null) ? $talent['veiculo'] : [];

        $sicMotorista = [];
        $nome = TextoExterno::limpar($motorista['nome'] ?? null, self::NOME_MOTORISTA_MAX);
        if ($nome !== null) {
            $sicMotorista['nome'] = $nome;
        }
        if (is_string($motorista['nrCNH'] ?? null) && $motorista['nrCNH'] !== '') {
            $sicMotorista['nrCNH'] = $motorista['nrCNH'];
        }
        $validade = self::validadeBrParaIso($motorista['validadeCNH'] ?? null);
        if ($validade !== null) {
            $sicMotorista['validadeCNH'] = $validade;
        }

        $sicVeiculo = [];
        if (is_string($veiculo['placa'] ?? null) && $veiculo['placa'] !== '') {
            $sicVeiculo['placa'] = $veiculo['placa'];
        }
        if (is_string($veiculo['tipo'] ?? null) && $veiculo['tipo'] !== '') {
            $sicVeiculo['tipo'] = $veiculo['tipo'];
        }

        $payload = [];
        if (is_string($talent['tipoEmbDesemb'] ?? null)) {
            $payload['tipoEmbDesemb'] = $talent['tipoEmbDesemb'];
        }
        if (is_string($talent['cnpjDepositante'] ?? null)) {
            $payload['cnpjDepositante'] = $talent['cnpjDepositante'];
        }
        $payload['veiculo'] = $sicVeiculo;
        $payload['motorista'] = $sicMotorista;

        $transportadora = TextoExterno::limpar($talent['nomeTransportadora'] ?? null, TalentRn::TRANSPORTADORA_MAX);
        if ($transportadora !== null) {
            $payload['nomeTransportadora'] = $transportadora;
        }

        $reboque = is_array($talent['reboque'] ?? null) ? $talent['reboque'] : [];
        if (is_string($reboque['placa'] ?? null) && $reboque['placa'] !== '') {
            $sicReboque = ['placa' => $reboque['placa']];
            if (is_string($reboque['tipo'] ?? null) && $reboque['tipo'] !== '') {
                $sicReboque['tipo'] = $reboque['tipo'];
            }
            $payload['reboque'] = $sicReboque;
        }

        $ajudantes = [];
        foreach (is_array($talent['ajudantes'] ?? null) ? $talent['ajudantes'] : [] as $ajudante) {
            if (!is_array($ajudante)) {
                continue;
            }
            $item = [];
            $nomeAjudante = TextoExterno::limpar($ajudante['nome'] ?? null, self::NOME_AJUDANTE_MAX);
            if ($nomeAjudante !== null) {
                $item['nome'] = $nomeAjudante;
            }
            if (is_string($ajudante['cpf'] ?? null) && $ajudante['cpf'] !== '') {
                $item['cpf'] = $ajudante['cpf'];
            }
            if ($item !== []) {
                $ajudantes[] = $item;
            }
        }
        if ($ajudantes !== []) {
            $payload['ajudantes'] = $ajudantes;
        }

        if (is_bool($talent['temPernoite'] ?? null)) {
            $payload['temPernoite'] = $talent['temPernoite'];
        }

        $doctos = [];
        foreach (is_array($talent['doctos'] ?? null) ? $talent['doctos'] : [] as $docto) {
            if (is_array($docto) && is_string($docto['nrDocto'] ?? null) && trim($docto['nrDocto']) !== '') {
                $doctos[] = ['nrDocto' => $docto['nrDocto']];
            }
        }
        if ($doctos !== []) {
            $payload['doctos'] = $doctos;
        }

        return $payload;
    }

    public static function motivoPreRequisitoAusente(array $payload): ?string
    {
        if (!in_array($payload['tipoEmbDesemb'] ?? null, ['Embarque', 'Desembarque'], true)
            || preg_match('/\A[0-9]{14}\z/D', (string) ($payload['cnpjDepositante'] ?? '')) !== 1
            || trim((string) ($payload['motorista']['nome'] ?? '')) === '') {
            return 'dados_obrigatorios';
        }
        if (preg_match('/\A[A-Z0-9]{7}\z/D', (string) ($payload['veiculo']['placa'] ?? '')) !== 1) {
            return 'placa_invalida';
        }
        if (trim((string) ($payload['motorista']['nrCNH'] ?? '')) === '') {
            return 'sem_nrcnh';
        }

        return null;
    }

    public static function validadeBrParaIso(mixed $br): ?string
    {
        if (!is_string($br) || preg_match('/\A(\d{2})\/(\d{2})\/(\d{4})\z/D', $br, $m) !== 1 || !checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return null;
        }

        return $m[3] . '-' . $m[2] . '-' . $m[1];
    }

    private function encerrarSemEnvio(int $idAtendimento, int $idTotem, string $tipo, string $motivo): string
    {
        $this->atendimentoDao->gravarResultadoEnvioSic($idAtendimento, 'NAO_ENVIADO_PRE_REQUISITO', null, $motivo, null, null);
        self::registrarFalha($idAtendimento, $idTotem, $tipo, null, $motivo, null);

        return 'NAO_ENVIADO_PRE_REQUISITO';
    }

    private static function registrarFalha(int $idAtendimento, int $idTotem, string $tipo, ?int $http, string $categoria, ?string $codigo): void
    {
        if ($idAtendimento < 1 || $idTotem < 1) {
            return;
        }
        $ctx = ['id_atendimento' => $idAtendimento, 'id_totem' => $idTotem, 'tipo' => $tipo, 'categoria_erro_sic' => $categoria];
        if ($http !== null) {
            $ctx['http'] = $http;
        }
        if ($codigo !== null) {
            $ctx['codigo_sic'] = strtolower($codigo);
        }
        LogSistema::registrar('sic_falha', $ctx);
    }
}
