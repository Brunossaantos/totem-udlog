<?php

namespace App\Rn;

use App\Dao\AtendimentoDao;
use App\Dao\IntegracaoLogDao;
use Util\AnexoPdfHelper;
use Util\CnhNumero;
use Util\ImagemReduzida;
use Util\TextoExterno;

class TalentRn
{
    private const TIMEOUT_INDETERMINADO_SEGUNDOS = 150;

    private const CHAVE_ANEXOS = 'anexosGZip';
    private const TIPO_TALENT_MAX = 30;
    public const TRANSPORTADORA_MAX = 50;

    public function __construct(
        private TalentClient $talentClient,
        private AtendimentoDao $atendimentoDao,
        private string $caminhoBase,
        private ?AnexoOrdemColetaLeitor $leitorAnexoOrdemColeta = null,
        private ?\Closure $consultaPesagem = null,
        private ?\Closure $consultaPernoite = null,
        private ?IntegracaoLogDao $integracaoLog = null
    ) {}

    public function processarCheckin(array $atendimento, array $empresa, array $notas, ?callable $revalidar = null): array
    {
        $idAtendimento = (int) $atendimento['id_atendimento'];

        $this->atendimentoDao->marcarEnvioTalentObsoletoComoIndeterminado($idAtendimento, self::TIMEOUT_INDETERMINADO_SEGUNDOS);

        $atual = $this->atendimentoDao->buscarPorId($idAtendimento) ?? $atendimento;
        $statusAtual = $atual['talent_checkin_status'] ?? 'NAO_ENVIADO';

        if ($statusAtual === 'ENVIADO') {
            return ['status' => 'JA_ENVIADO', 'senha' => $atual['talent_senha'], 'protocolo' => $atual['talent_protocolo'], 'erro_categoria' => null];
        }
        if ($statusAtual === 'ENVIANDO') {
            return ['status' => 'EM_ANDAMENTO', 'senha' => null, 'protocolo' => null, 'erro_categoria' => null];
        }
        if ($statusAtual === 'ENVIO_INDETERMINADO') {
            return ['status' => 'INDETERMINADO_PENDENTE_MANUAL', 'senha' => null, 'protocolo' => null, 'erro_categoria' => null];
        }

        $tentativaId = bin2hex(random_bytes(16));
        $linhaMarcada = null;
        if ($revalidar !== null) {
            $iniciou = $this->atendimentoDao->iniciarEnvioTalentRevalidando($idAtendimento, $tentativaId, $revalidar);
            if ($iniciou['resultado'] === 'RECUSADO') {
                return ['status' => 'PRE_REQUISITO_INVALIDO', 'senha' => null, 'protocolo' => null, 'erro_categoria' => null, 'recusa' => $iniciou['recusa']];
            }
            if ($iniciou['resultado'] !== 'MARCADO') {
                return ['status' => 'EM_ANDAMENTO', 'senha' => null, 'protocolo' => null, 'erro_categoria' => null];
            }
            $linhaMarcada = $iniciou['atendimento'];
        } elseif (!$this->atendimentoDao->iniciarEnvioTalent($idAtendimento, $tentativaId)) {
            return ['status' => 'EM_ANDAMENTO', 'senha' => null, 'protocolo' => null, 'erro_categoria' => null];
        }

        try {
            $atual = $linhaMarcada ?? $this->atendimentoDao->buscarPorId($idAtendimento) ?? $atual;
            $payload = $this->montarPayload($atual, $notas, $empresa);
        } catch (\Throwable $e) {
            $this->atendimentoDao->gravarResultadoEnvioTalent($idAtendimento, $tentativaId, 'ERRO_REPROCESSAVEL', null, null);
            return ['status' => 'ERRO_REPROCESSAVEL', 'senha' => null, 'protocolo' => null, 'erro_categoria' => 'erro_montagem_payload'];
        }

        $inicioHttp = microtime(true);
        try {
            $resultado = $this->talentClient->checkin($payload);
        } catch (TalentClientException $e) {
            $this->registrarLogTalent($idAtendimento, $payload, $inicioHttp, $e->ehIndeterminado() || $e->categoria() === 'resposta_ilegivel' ? 'indeterminado' : 'erro', $e->categoria());
            if ($e->categoria() === 'resposta_ilegivel') {
                $cancelou = $this->atendimentoDao->cancelarPorRespostaSemRegistroTalent($idAtendimento, $tentativaId);
                return ['status' => $cancelou ? 'SEM_REGISTRO_CANCELADO' : 'SEM_REGISTRO_NAO_APLICADO', 'senha' => null, 'protocolo' => null, 'erro_categoria' => 'resposta_ilegivel'];
            }
            $statusFinal = $e->ehIndeterminado() ? 'ENVIO_INDETERMINADO' : 'ERRO_REPROCESSAVEL';
            $this->atendimentoDao->gravarResultadoEnvioTalent($idAtendimento, $tentativaId, $statusFinal, null, null);
            return ['status' => $statusFinal, 'senha' => null, 'protocolo' => null, 'erro_categoria' => $e->categoria(), 'mensagem_api' => $e->mensagemApi()];
        }

        $this->registrarLogTalent($idAtendimento, $payload, $inicioHttp, 'sucesso', null);
        $this->atendimentoDao->gravarResultadoEnvioTalent($idAtendimento, $tentativaId, 'ENVIADO', $resultado['senha'], $resultado['protocolo']);

        return ['status' => 'ENVIADO', 'senha' => $resultado['senha'], 'protocolo' => $resultado['protocolo'], 'erro_categoria' => null];
    }

    /**
     * Log de Web Service da Gestao (tb_integracao_log): 1 linha por tentativa, gravada logo apos o retorno
     * do HTTP e ANTES de gravar o status do atendimento. Nunca lanca (IntegracaoLogDao::registrar engole
     * qualquer falha, inclusive tabela ausente) e nao altera o fluxo, o payload, o timeout nem os status.
     */
    private function registrarLogTalent(int $idAtendimento, array $payload, float $inicioHttp, string $status, ?string $categoria): void
    {
        if ($this->integracaoLog === null) {
            return;
        }
        try {
            $fim = microtime(true);
            $captura = $this->talentClient->ultimaChamada();
            $this->integracaoLog->registrar(
                'talent',
                TalentClient::ENDPOINT_CHECKIN,
                $idAtendimento,
                $payload,
                $inicioHttp,
                $fim,
                $status,
                $captura['http'] ?? null,
                $captura['corpo'] ?? null,
                $categoria
            );
        } catch (\Throwable $e) {
            error_log('TalentRn: log_integracao_falhou id_atendimento=' . $idAtendimento);
        }
    }

    private function montarPayload(array $atendimento, array $notas, array $empresa): array
    {
        $payload = $this->montarPayloadSemAnexos($atendimento, $notas, $empresa);

        $payload[self::CHAVE_ANEXOS] = $this->montarAnexos($atendimento, $notas);

        return $payload;
    }

    public function montarPayloadSemAnexos(array $atendimento, array $notas, array $empresa): array
    {
        $cnpjArmazem = preg_replace('/\D/', '', (string) ($empresa['cnpj'] ?? ''));
        if (strlen($cnpjArmazem) !== 14) {
            throw new \RuntimeException('cnpj_armazem_invalido');
        }

        $cnpjDepositante = preg_replace('/\D/', '', (string) ($atendimento['cliente_cnpj'] ?? ''));
        if (strlen($cnpjDepositante) !== 14) {
            throw new \RuntimeException('cnpj_depositante_invalido');
        }

        if (!in_array($atendimento['tipo'] ?? null, ['expedicao', 'recebimento'], true)) {
            throw new \RuntimeException('tipo_atendimento_invalido');
        }
        $tipoEmbDesemb = $atendimento['tipo'] === 'expedicao' ? 'Embarque' : 'Desembarque';

        $placa = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($atendimento['placa'] ?? '')));
        $uf = strtoupper(trim((string) ($atendimento['crlv_uf'] ?? '')));
        $rntc = trim((string) ($atendimento['crlv_rntc'] ?? ''));
        $carretaAtiva = ($_ENV['VEICULO_CARRETA_ATIVO'] ?? '') === 'true';
        $tipoVeiculo = trim((string) ($atendimento[$carretaAtiva ? 'veiculo_tipo_talent' : 'crlv_tipo_veiculo'] ?? ''));
        if ($carretaAtiva && mb_strlen($tipoVeiculo) > self::TIPO_TALENT_MAX) {
            throw new \RuntimeException('veiculo_invalido');
        }
        if ($placa === '' || !in_array($uf, DocumentoRn::UFS_VALIDAS, true) || $tipoVeiculo === '') {
            throw new \RuntimeException('veiculo_invalido');
        }

        $cpfMotorista = preg_replace('/\D/', '', (string) ($atendimento['motorista_cpf'] ?? ''));
        $nomeMotorista = trim((string) ($atendimento['motorista_nome'] ?? ''));
        if (strlen($cpfMotorista) !== 11 || $nomeMotorista === '') {
            throw new \RuntimeException('motorista_invalido');
        }

        $motorista = ['cpf' => $cpfMotorista, 'nome' => $nomeMotorista];
        $nrCnh = CnhNumero::normalizar($atendimento['cnh_numero'] ?? null);
        if ($nrCnh !== null) {
            $motorista['nrCNH'] = $nrCnh;
        }
        $validadeCnh = CnhNumero::validadeParaBr($atendimento['cnh_validade'] ?? null);
        if ($validadeCnh !== null) {
            $motorista['validadeCNH'] = $validadeCnh;
        }

        $payload = [
            'cnpjArmazem' => $cnpjArmazem,
            'cnpjDepositante' => $cnpjDepositante,
            'tipoEmbDesemb' => $tipoEmbDesemb,
            'veiculo' => ['placa' => $placa, 'uf' => $uf, 'rntc' => $rntc !== '' ? $rntc : 0, 'tipo' => $tipoVeiculo],
            'motorista' => $motorista,
        ];

        $anoVeiculo = (int) ($atendimento['crlv_ano'] ?? 0);
        if ($anoVeiculo >= 1000 && $anoVeiculo <= 9999) {
            $payload['veiculo']['anoLicenciamento'] = $anoVeiculo;
        }

        $reboque = $this->montarReboque($atendimento);
        if ($reboque !== null) {
            $payload['reboque'] = $reboque;
        }

        $nomeTransportadora = $this->nomeTransportadoraParaEnvio($atendimento);
        if ($nomeTransportadora !== null) {
            $payload['nomeTransportadora'] = $nomeTransportadora;
        }

        if (!empty($atendimento['possui_ajudante']) && trim((string) ($atendimento['ajudante_nome'] ?? '')) !== '') {
            $payload['ajudantes'] = [[
                'cpf' => preg_replace('/\D/', '', (string) ($atendimento['ajudante_cpf'] ?? '')),
                'nome' => trim((string) $atendimento['ajudante_nome']),
            ]];
        }

        if (($_ENV['TALENT_ENVIAR_PESAGEM_PERNOITE'] ?? '') !== 'false') {
            $payload['exigePesagem'] = $this->clienteExigePesagem($cnpjDepositante);
            $payload['temPernoite'] = $this->clienteTemPernoite($cnpjDepositante);
        }

        $payload['doctos'] = $this->montarDoctos($atendimento, $notas);

        return $payload;
    }

    private function nomeTransportadoraParaEnvio(array $atendimento): ?string
    {
        if (($atendimento['tipo'] ?? null) !== 'expedicao') {
            return null;
        }

        return TextoExterno::limpar($atendimento['transportadora_nome'] ?? null, self::TRANSPORTADORA_MAX);
    }

    private function clienteTemPernoite(string $cnpjDepositante): bool
    {
        if ($this->consultaPernoite === null) {
            return false;
        }

        try {
            return ($this->consultaPernoite)($cnpjDepositante) === true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function clienteExigePesagem(string $cnpjDepositante): bool
    {
        $resultado = null;
        if ($this->consultaPesagem !== null) {
            try {
                $resultado = ($this->consultaPesagem)($cnpjDepositante);
            } catch (\Throwable $e) {
                $resultado = null;
            }
        }

        return $resultado === null ? true : (bool) $resultado;
    }

    private function montarReboque(array $atendimento): ?array
    {
        if (($_ENV['VEICULO_CARRETA_ATIVO'] ?? '') !== 'true' || (int) ($atendimento['exige_carreta'] ?? 0) !== 1) {
            return null;
        }

        $placa = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($atendimento['placa_reboque'] ?? '')));
        $uf = strtoupper(trim((string) ($atendimento['crlv_reboque_uf'] ?? '')));
        if ($placa === '' || !in_array($uf, DocumentoRn::UFS_VALIDAS, true)
            || DocumentoRn::placaReboqueIgualCavalo($placa, $atendimento['placa'] ?? null)) {
            throw new \RuntimeException('reboque_invalido');
        }

        $rntc = trim((string) ($atendimento['crlv_reboque_rntc'] ?? ''));
        $reboque = ['placa' => $placa, 'uf' => $uf, 'rntc' => $rntc !== '' ? $rntc : 0];

        $tipo = trim((string) ($atendimento['reboque_tipo_talent'] ?? ''));
        if ($tipo === '' || mb_strlen($tipo) > self::TIPO_TALENT_MAX) {
            throw new \RuntimeException('reboque_invalido');
        }
        $reboque['tipo'] = $tipo;

        $ano = (int) ($atendimento['crlv_reboque_ano'] ?? 0);
        if ($ano > 0) {
            $reboque['anoLicenciamento'] = $ano;
        }

        return $reboque;
    }

    private function montarDoctos(array $atendimento, array $notas): array
    {
        if ($atendimento['tipo'] === 'expedicao') {
            $ordemColeta = trim((string) ($atendimento['ordem_coleta'] ?? ''));
            if ($ordemColeta === '') {
                throw new \RuntimeException('doctos_ordem_coleta_ausente');
            }

            return [['tipo' => 'ORDEM_COLETA', 'nrDocto' => $ordemColeta]];
        }

        if (count($notas) === 0) {
            throw new \RuntimeException('doctos_notas_ausentes');
        }

        $doctos = [];
        foreach ($notas as $nota) {
            $numeroNota = trim((string) ($nota['numero_nota'] ?? ''));
            if ($numeroNota === '') {
                throw new \RuntimeException('doctos_nota_sem_numero');
            }
            $doctos[] = ['tipo' => 'NOTA_FISCAL', 'nrDocto' => $numeroNota];
        }

        return $doctos;
    }

    private function montarAnexos(array $atendimento, array $notas): array
    {
        $pasta = rtrim($this->caminhoBase, '/') . '/' . $atendimento['pasta_documentos'];
        $anexos = [];

        foreach ($notas as $nota) {
            $arquivoNota = $pasta . '/' . $nota['arquivo'];
            if (!is_file($arquivoNota)) {
                continue;
            }
            $descricao = sprintf('Nota Fiscal %02d', (int) $nota['ordem']);
            $pdfBytes = $this->gerarPdfDaNota($arquivoNota, (int) ($atendimento['id_atendimento'] ?? 0));
            $anexos[] = $this->anexoGzip($descricao, $pdfBytes);
            unset($pdfBytes);
        }

        $anexoOrdemColeta = $this->montarAnexoOrdemColeta($atendimento);
        if ($anexoOrdemColeta !== null) {
            $anexos[] = $anexoOrdemColeta;
        }

        return $anexos;
    }

    private function gerarPdfDaNota(string $arquivoNota, int $idAtendimento): string
    {
        $opcoes = ['id_atendimento' => $idAtendimento];
        $reduzida = ImagemReduzida::reduzir($arquivoNota, $opcoes);
        if ($reduzida === null) {
            return AnexoPdfHelper::gerarPdfDeImagens([$arquivoNota]);
        }

        $pastaTmp = rtrim($this->caminhoBase, '/') . '/tmp';
        $temporario = null;
        try {
            if (!is_dir($pastaTmp) && !@mkdir($pastaTmp, 0750, true) && !is_dir($pastaTmp)) {
                throw new \RuntimeException('tmp_indisponivel');
            }
            $temporario = $pastaTmp . '/' . bin2hex(random_bytes(16)) . '.jpg';
            if (@file_put_contents($temporario, $reduzida) === false) {
                throw new \RuntimeException('tmp_gravacao_falhou');
            }
            unset($reduzida);

            return AnexoPdfHelper::gerarPdfDeImagens([$temporario]);
        } catch (\Throwable $e) {
            error_log(sprintf('TalentRn: nota_reduzida_fallback_original id_atendimento=%d', $idAtendimento));

            return AnexoPdfHelper::gerarPdfDeImagens([$arquivoNota]);
        } finally {
            if ($temporario !== null && is_file($temporario)) {
                @unlink($temporario);
            }
        }
    }

    private function montarAnexoOrdemColeta(array $atendimento): ?array
    {
        if ($this->leitorAnexoOrdemColeta === null || ($atendimento['tipo'] ?? null) !== 'expedicao') {
            return null;
        }

        $idAtendimento = (int) ($atendimento['id_atendimento'] ?? 0);

        try {
            $cnpj = preg_replace('/\D/', '', (string) ($atendimento['cliente_cnpj'] ?? ''));
            $numero = trim((string) ($atendimento['ordem_coleta'] ?? ''));
            $resultado = $this->leitorAnexoOrdemColeta->buscar((string) $cnpj, $numero);

            $base64 = $resultado['base64'] ?? null;
            if (is_string($base64) && $base64 !== '') {
                $pdfBytes = base64_decode($base64, true);
                unset($base64, $resultado);
                if ($pdfBytes === false || $pdfBytes === '') {
                    $motivoLog = 'anexo_base64_invalido';
                } else {
                    try {
                        return $this->anexoGzip('Ordem de Coleta', $pdfBytes);
                    } catch (\RuntimeException $e) {
                        $motivoLog = 'anexo_gzip_falhou';
                    }
                }
                unset($pdfBytes);
                error_log(sprintf('TalentRn: anexo_ordem_coleta_omitido id_atendimento=%d motivo=%s', $idAtendimento, $motivoLog));

                return null;
            }

            $motivo = $resultado['motivo'] ?? null;
            if ($motivo === null) {
                return null;
            }
            $motivoLog = is_string($motivo) && preg_match('/\A[a-z0-9_]{1,40}\z/D', $motivo) === 1 ? $motivo : 'motivo_desconhecido';
        } catch (\Throwable $e) {
            $motivoLog = 'leitor_excecao';
        }

        error_log(sprintf('TalentRn: anexo_ordem_coleta_omitido id_atendimento=%d motivo=%s', $idAtendimento, $motivoLog));

        return null;
    }

    private function anexoGzip(string $descricao, string $pdfBytes): array
    {
        $nome = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/', ' ', $descricao));
        if ($nome === '') {
            throw new \RuntimeException('anexo_nome_invalido');
        }

        $comprimido = gzencode($pdfBytes);
        if ($comprimido === false) {
            throw new \RuntimeException('anexo_gzip_compressao_falhou');
        }

        $valueBase64 = base64_encode($comprimido);
        unset($comprimido);

        return ['nome' => $nome . '.pdf', 'valueBase64' => $valueBase64];
    }
}
