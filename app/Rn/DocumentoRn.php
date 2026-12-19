<?php

namespace App\Rn;

use App\Dao\AtendimentoDao;
use App\Dao\VioCacheDao;
use Util\CnhNumero;
use Util\CpfValidador;
use Util\LicenciamentoCrlv;
use Util\LogMotivo;
use Util\LogSistema;
use Util\Placa;
use Util\Relogio;

class DocumentoRn
{
    public function __construct(
        private VioCacheDao $cacheDao,
        private AtendimentoDao $atendimentoDao
    ) {}

    private const CAMPO_REAL_CNH_NOME = 'Nome';
    private const CAMPO_REAL_CNH_CPF = 'CPF';
    private const CAMPO_REAL_CNH_VALIDADE = 'Validade';

    private const CAMPO_REAL_CRLV_PLACA = 'Placa';
    private const CAMPO_REAL_CRLV_RENAVAM = 'Renavam';
    private const CAMPO_REAL_CRLV_EXERCICIO = 'Exercício';
    private const CAMPO_REAL_CRLV_UF = 'UF';
    private const CAMPO_REAL_CRLV_RNTRC = 'RNTRC';
    private const CAMPO_REAL_CRLV_TIPO = 'Tipo';

    private const MENSAGEM_NAO_APROVADO_CNH = 'CNH nao aprovada automaticamente pela validacao. Preencha manualmente.';
    private const MENSAGEM_NAO_APROVADO_CRLV = 'CRLV nao aprovado automaticamente pela validacao. Preencha manualmente.';

    public const MENSAGEM_PLACA_REBOQUE_IGUAL_CAVALO = 'A placa da carreta nao pode ser igual a placa do cavalo. Confira o CRLV da carreta';

    private const EXERCICIO_CRLV_MAXIMO_ARMAZENAVEL = 32767;

    public static function placaReboqueIgualCavalo(mixed $placaReboque, mixed $placaCavalo): bool
    {
        return Placa::equivalentes($placaReboque, $placaCavalo);
    }

    private const PADRAO_PLACA = '/\A[A-Z]{3}[0-9][A-Z0-9][0-9]{2}\z/';

    public const UFS_VALIDAS = [
        'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS',
        'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC',
        'SP', 'SE', 'TO',
    ];

    public function preencherManualCnh(array $atendimento, string $nome, string $cpfBruto, string $dataValidadeBruta, mixed $numeroBruto = null): array
    {
        $nome = trim($nome);
        if (mb_strlen($nome) > 60) {
            LogMotivo::documentoReprovado($atendimento, 'cnh', 'manual', 'campos_cnh_invalidos');

            return [
                'ok' => false, 'pode_avancar' => false, 'motivo' => 'Nome do motorista deve ter no maximo 60 caracteres',
                'origem' => $atendimento['cnh_origem_validacao'] ?? 'NAO_VALIDADO', 'status_revisao' => $atendimento['cnh_status_revisao'] ?? 'OK',
                'aviso_trial' => false,
            ];
        }
        $numero = CnhNumero::analisar($numeroBruto);
        if (!$numero['valido']) {
            LogMotivo::documentoReprovado($atendimento, 'cnh', 'manual', 'campos_cnh_invalidos');

            return [
                'ok' => false, 'pode_avancar' => false, 'motivo' => 'Numero da CNH deve ter somente numeros (ate ' . CnhNumero::TAMANHO_MAXIMO . ' digitos)',
                'origem' => $atendimento['cnh_origem_validacao'] ?? 'NAO_VALIDADO', 'status_revisao' => $atendimento['cnh_status_revisao'] ?? 'OK',
                'aviso_trial' => false,
            ];
        }
        $cpf = CpfValidador::normalizarEValidar($cpfBruto);
        $dataValidade = $this->normalizarData($dataValidadeBruta);

        $avaliacao = $this->avaliarCnh($atendimento, $nome, (string) $cpf, (string) $dataValidade, 'MANUAL', true, $numero['valor']);
        $avaliacao['aviso_trial'] = false;
        if (empty($avaliacao['pode_avancar']) && empty($avaliacao['conflito_estado'])) {
            LogMotivo::documentoReprovado($atendimento, 'cnh', 'manual', $avaliacao['motivo_codigo'] ?? null);
        }
        unset($avaliacao['motivo_codigo']);

        return $avaliacao;
    }

    public function preencherManualCrlv(array $atendimento, string $placaBruta, mixed $exercicioBruto, string $ufBruta, string $rntcBruto, string $tipoBruto, string $documento = 'crlv', ?array $tiposPermitidos = null): array
    {
        $prefixo = $documento === 'crlv_reboque' ? 'crlv_reboque' : 'crlv';
        $placa = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $placaBruta));
        $origemAtual = $atendimento[$prefixo . '_origem_validacao'] ?? 'NAO_VALIDADO';
        $statusRevisaoAtual = $atendimento[$prefixo . '_status_revisao'] ?? 'OK';

        try {
            $exercicioValidado = $this->validarExercicioCompleto($exercicioBruto, 'crlv_manual', 'exercicio');
        } catch (DocumentoVioTipoInvalidoException $e) {
            $this->logErroTipoVio($atendimento, 'crlv', $e);
            LogMotivo::documentoReprovado($atendimento, $prefixo, 'manual', 'exercicio_invalido');

            return [
                'ok' => false,
                'pode_avancar' => false,
                'motivo' => 'Exercicio do CRLV nao informado/invalido',
                'aviso_trial' => false,
                'origem' => $origemAtual,
                'status_revisao' => $statusRevisaoAtual,
            ];
        }

        $exercicio = is_numeric($exercicioValidado) ? (int) $exercicioValidado : 0;
        $uf = strtoupper(trim($ufBruta));
        $rntc = trim($rntcBruto);
        $tipo = trim($tipoBruto);

        if ($tiposPermitidos !== null && !in_array($tipo, $tiposPermitidos, true)) {
            LogMotivo::documentoReprovado($atendimento, $prefixo, 'manual', 'tipo_invalido_campo');

            return [
                'ok' => false,
                'pode_avancar' => false,
                'motivo' => $documento === 'crlv_reboque'
                    ? 'Selecione o tipo da carreta entre as opcoes da lista'
                    : 'Selecione o tipo do veiculo entre as opcoes da lista',
                'aviso_trial' => false,
                'origem' => $origemAtual,
                'status_revisao' => $statusRevisaoAtual,
            ];
        }

        $avaliacao = $this->avaliarCrlv($atendimento, $placa, $exercicio, $uf, $rntc, $tipo, 'MANUAL', true, $documento);
        $avaliacao['aviso_trial'] = false;
        if (empty($avaliacao['pode_avancar']) && empty($avaliacao['conflito_estado'])) {
            LogMotivo::documentoReprovado($atendimento, $prefixo, 'manual', $avaliacao['motivo_codigo'] ?? null, self::dadosExercicioParaLog($avaliacao));
        }
        if (in_array($avaliacao['motivo_codigo'] ?? null, ['crlv_vencido', 'crlv_exercicio_futuro', 'placa_reboque_igual_cavalo'], true)) {
            $avaliacao['motivo_usuario'] = $avaliacao['motivo_codigo'];
        }
        unset($avaliacao['motivo_codigo'], $avaliacao['final_digito_log']);

        return $avaliacao;
    }

    private function avaliarCnh(array $atendimento, string $nome, string $cpf, string $dataValidade, string $origem, bool $persistir = true, ?string $cnhNumero = null): array
    {
        $origemAtual = $atendimento['cnh_origem_validacao'] ?? 'NAO_VALIDADO';
        $statusRevisaoAtual = $atendimento['cnh_status_revisao'] ?? 'OK';

        if ($nome === '') {
            return ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => 'campos_cnh_invalidos', 'motivo' => 'Nome da CNH nao informado/legivel', 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
        }
        if ($origem !== 'MANUAL' && $this->ehValorPlaceholder($nome)) {
            return ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => 'placeholder', 'motivo' => 'Nome da CNH retornou dado placeholder (ambiente de demonstracao), sem dado real utilizavel', 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
        }
        if ($cpf === '') {
            return ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => 'campos_cnh_invalidos', 'motivo' => 'CPF da CNH invalido', 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
        }
        if ($dataValidade === '') {
            return ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => 'campos_cnh_invalidos', 'motivo' => 'Data de validade da CNH nao informada', 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
        }
        if ($this->cnhVencidaAlemDaTolerancia($dataValidade)) {
            $dias = $this->diasCnhVencida($dataValidade);
            $tolerancia = $this->cnhToleranciaDias();
            $motivoCnh = ($dias !== null && $tolerancia > 0)
                ? 'CNH vencida ha ' . $dias . ' dias. De acordo com o art. 162, inciso V, do CTB, so e permitido circular com a CNH vencida por ate ' . $tolerancia . ' dias'
                : 'CNH vencida';
            return ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => 'cnh_vencida', 'motivo' => $motivoCnh, 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
        }

        $statusRevisao = $origem === 'MANUAL' ? 'PENDENTE_REVISAO' : 'OK';
        if ($persistir) {
            if ($origem === 'MANUAL') {
                $gravou = $this->atendimentoDao->atualizarValidacaoCnhManual((int) $atendimento['id_atendimento'], $nome, $cpf, $dataValidade, $this->cnhLimiteValidadeAprovada(), $cnhNumero);
                if (!$gravou) {
                    return ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => 'conflito_estado', 'conflito_estado' => true, 'motivo' => 'Documento ja validado automaticamente; nao e possivel preencher manualmente', 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
                }
            } else {
                $this->atendimentoDao->atualizarValidacaoCnh((int) $atendimento['id_atendimento'], $nome, $cpf, $dataValidade, $origem, $statusRevisao, $cnhNumero);
            }
        }

        $aprovada = ['ok' => true, 'pode_avancar' => true, 'motivo' => 'CNH aprovada', 'origem' => $origem, 'status_revisao' => $statusRevisao];
        $diasTolerada = $this->cnhDiasVencidaTolerada($dataValidade);
        if ($diasTolerada !== null) {
            $aprovada['cnh_vencida_dias'] = $diasTolerada;
        }

        return $aprovada;
    }

    private function avaliarCrlv(array $atendimento, string $placa, int $exercicio, string $uf, string $rntc, string $tipoVeiculo, string $origem, bool $persistir = true, string $documento = 'crlv'): array
    {
        $prefixo = $documento === 'crlv_reboque' ? 'crlv_reboque' : 'crlv';
        $origemAtual = $atendimento[$prefixo . '_origem_validacao'] ?? 'NAO_VALIDADO';
        $statusRevisaoAtual = $atendimento[$prefixo . '_status_revisao'] ?? 'OK';

        if ($exercicio <= 0) {
            return ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => 'exercicio_invalido', 'motivo' => 'Exercicio do CRLV nao informado/invalido', 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
        }

        if (
            $origem !== 'MANUAL' && (
                $this->ehValorPlaceholder($placa) || $this->ehValorPlaceholder((string) $exercicio)
                || $this->ehValorPlaceholder($rntc) || $this->ehValorPlaceholder($tipoVeiculo)
            )
        ) {
            return ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => 'placeholder', 'motivo' => 'CRLV retornou dado placeholder (ambiente de demonstracao), sem dado real utilizavel', 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
        }

        if (!in_array($uf, self::UFS_VALIDAS, true)) {
            return ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => 'uf_invalida', 'motivo' => 'UF do CRLV nao informada/invalida', 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
        }

        if ($documento === 'crlv_reboque') {
            if (preg_match(self::PADRAO_PLACA, $placa) !== 1) {
                return ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => 'placa_invalida', 'motivo' => 'Placa da carreta nao informada/invalida no CRLV. Use o formato ABC1234 ou ABC1D23', 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
            }
            if (self::placaReboqueIgualCavalo($placa, $atendimento['placa'] ?? null)) {
                return ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => 'placa_reboque_igual_cavalo', 'motivo' => self::MENSAGEM_PLACA_REBOQUE_IGUAL_CAVALO, 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
            }
        } else {
            $placaAtendimento = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($atendimento['placa'] ?? '')));
            if ($placa === '' || $placa !== $placaAtendimento) {
                return ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => 'placa_divergente', 'motivo' => 'Placa do CRLV nao confere com a placa do atendimento', 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
            }
        }

        $motivoExercicio = $this->crlvExercicioMotivo($exercicio, $placa);
        if ($motivoExercicio !== null) {
            $prazo = LicenciamentoCrlv::prazo($this->exercicioAtual(), $placa);
            $final = Placa::digitoFinal($placa);
            if ($motivoExercicio === 'crlv_exercicio_futuro') {
                $textoMotivo = 'Exercicio do CRLV (' . $exercicio . ') nao pode ser maior que o ano atual (' . $this->exercicioAtual() . ')';
            } elseif ($prazo !== null && $exercicio === $this->exercicioAtual() - 1) {
                $textoMotivo = 'CRLV vencido: exercicio ' . $exercicio . ' com prazo de licenciamento ate ' . substr($prazo, 8, 2) . '/' . substr($prazo, 5, 2) . '/' . substr($prazo, 0, 4) . ' (placa final ' . $final . ')';
            } else {
                $textoMotivo = 'CRLV vencido: exercicio ' . $exercicio . ' fora do prazo de licenciamento (exercicio atual ' . $this->exercicioAtual() . ')';
            }
            $reprovacao = ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => $motivoExercicio, 'motivo' => $textoMotivo, 'exercicio_informado' => $exercicio, 'exercicio_atual' => $this->exercicioAtual(), 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
            if ($final !== null) {
                $reprovacao['final_digito_log'] = (int) $final;
            }
            if ($motivoExercicio === 'crlv_vencido' && $prazo !== null && $exercicio === $this->exercicioAtual() - 1) {
                $reprovacao['prazo_licenciamento'] = $prazo;
                $reprovacao['final_placa'] = $final;
            }
            return $reprovacao;
        }

        $statusRevisao = $origem === 'MANUAL' ? 'PENDENTE_REVISAO' : 'OK';
        if ($persistir) {
            if ($origem === 'MANUAL') {
                $gravou = $this->atendimentoDao->atualizarValidacaoCrlvManual((int) $atendimento['id_atendimento'], $placa, $exercicio, $uf, $rntc, $tipoVeiculo, $documento);
                if (!$gravou) {
                    return ['ok' => false, 'pode_avancar' => false, 'motivo_codigo' => 'conflito_estado', 'conflito_estado' => true, 'motivo' => 'Documento ja validado automaticamente; nao e possivel preencher manualmente', 'origem' => $origemAtual, 'status_revisao' => $statusRevisaoAtual];
                }
            } else {
                $this->atendimentoDao->atualizarValidacaoCrlv((int) $atendimento['id_atendimento'], $placa, $exercicio, $uf, $rntc, $tipoVeiculo, $origem, $statusRevisao, $documento);
            }
        }

        return ['ok' => true, 'pode_avancar' => true, 'motivo' => 'CRLV aprovado', 'origem' => $origem, 'status_revisao' => $statusRevisao];
    }

    public static function dadosExercicioParaLog(array $avaliacao): array
    {
        $dados = [];
        foreach (['exercicio_informado', 'exercicio_atual'] as $chave) {
            if (isset($avaliacao[$chave]) && is_int($avaliacao[$chave])) {
                $dados[$chave] = $avaliacao[$chave];
            }
        }
        if (isset($avaliacao['final_digito_log']) && is_int($avaliacao['final_digito_log'])) {
            $dados['final_digito'] = $avaliacao['final_digito_log'];
        }

        return $dados;
    }

    public function cnhAprovada(array $atendimento): bool
    {
        if (($atendimento['cnh_origem_validacao'] ?? 'NAO_VALIDADO') === 'NAO_VALIDADO') {
            return false;
        }

        $nome = trim((string) ($atendimento['motorista_nome'] ?? ''));
        $cpf = CpfValidador::normalizarEValidar($atendimento['motorista_cpf'] ?? null);
        $dataValidade = $atendimento['cnh_validade'] ?? null;

        if ($nome === '' || $cpf === null || $dataValidade === null) {
            return false;
        }

        return !$this->cnhVencidaAlemDaTolerancia($dataValidade);
    }

    private function extrairCampoTexto(array $dadosBrutos, string $documento, string $campo): ?string
    {
        if (!array_key_exists($campo, $dadosBrutos) || $dadosBrutos[$campo] === null) {
            return null;
        }

        $valor = $dadosBrutos[$campo];

        if (!is_string($valor)) {
            throw new DocumentoVioTipoInvalidoException($documento, $campo, get_debug_type($valor));
        }

        return $valor;
    }

    private function extrairCampoNumerico(array $dadosBrutos, string $documento, string $campo): int|float|string|null
    {
        if (!array_key_exists($campo, $dadosBrutos)) {
            return null;
        }

        return $this->validarTipoNumerico($dadosBrutos[$campo], $documento, $campo);
    }

    private function validarTipoNumerico(mixed $valor, string $documento, string $campo): int|float|string|null
    {
        if ($valor === null) {
            return null;
        }

        if (!is_int($valor) && !is_float($valor) && !is_string($valor)) {
            throw new DocumentoVioTipoInvalidoException($documento, $campo, get_debug_type($valor));
        }

        return $valor;
    }

    private function validarExercicioInteiroExato(string $documento, string $campo, int|float|string|null $valor): int|string|null
    {
        if ($valor === null) {
            return null;
        }

        if (is_int($valor)) {
            return $valor;
        }

        if (is_float($valor) || !preg_match('/^-?\d+$/', $valor)) {
            throw new DocumentoVioTipoInvalidoException($documento, $campo, 'numero_nao_inteiro_exato');
        }

        if (!$this->caberEmPhpInt($valor)) {
            throw new DocumentoVioTipoInvalidoException($documento, $campo, 'numero_fora_da_capacidade_php_int');
        }

        return $valor;
    }

    private function caberEmPhpInt(string $valorDigitos): bool
    {
        $negativo = $valorDigitos[0] === '-';
        $digitos = $negativo ? substr($valorDigitos, 1) : $valorDigitos;

        $digitosNormalizados = ltrim($digitos, '0');
        if ($digitosNormalizados === '') {
            $digitosNormalizados = '0';
        }

        $limiteMagnitude = $negativo
            ? ltrim((string) PHP_INT_MIN, '-')
            : (string) PHP_INT_MAX;

        $comprimentoValor = strlen($digitosNormalizados);
        $comprimentoLimite = strlen($limiteMagnitude);

        if ($comprimentoValor < $comprimentoLimite) {
            return true;
        }

        if ($comprimentoValor > $comprimentoLimite) {
            return false;
        }

        return strcmp($digitosNormalizados, $limiteMagnitude) <= 0;
    }

    private function validarExercicioDentroDaFaixaArmazenavel(string $documento, string $campo, int|string|null $valor): int|string|null
    {
        if ($valor === null) {
            return null;
        }

        $valorParaComparacao = (int) $valor;

        if ($valorParaComparacao > self::EXERCICIO_CRLV_MAXIMO_ARMAZENAVEL) {
            throw new DocumentoVioTipoInvalidoException($documento, $campo, 'numero_fora_da_faixa_armazenavel_crlv_ano');
        }

        return $valor;
    }

    private function validarExercicioCompleto(mixed $valorBruto, string $documento, string $campo): int|string|null
    {
        $valor = $this->validarTipoNumerico($valorBruto, $documento, $campo);
        $valor = $this->validarExercicioInteiroExato($documento, $campo, $valor);
        $valor = $this->validarExercicioDentroDaFaixaArmazenavel($documento, $campo, $valor);

        return $valor;
    }

    private function ehValorPlaceholder(string $valor): bool
    {
        $valor = strtolower(trim($valor));
        if ($valor === '') {
            return false;
        }

        if ($valor === 'string') {
            return true;
        }

        return (bool) preg_match('/^(.)\1*$/u', $valor);
    }

    private function ehDataCalendarioReal(int $ano, int $mes, int $dia): bool
    {
        return checkdate($mes, $dia, $ano);
    }

    public function crlvAprovado(array $atendimento, string $documento = 'crlv'): bool
    {
        $prefixo = $documento === 'crlv_reboque' ? 'crlv_reboque' : 'crlv';
        if (($atendimento[$prefixo . '_origem_validacao'] ?? 'NAO_VALIDADO') === 'NAO_VALIDADO') {
            return false;
        }

        if ($documento === 'crlv_reboque' && trim((string) ($atendimento['placa_reboque'] ?? '')) === '') {
            return false;
        }

        $exercicio = (int) ($atendimento[$prefixo . '_ano'] ?? 0);
        $uf = strtoupper(trim((string) ($atendimento[$prefixo . '_uf'] ?? '')));

        return $exercicio > 0 && in_array($uf, self::UFS_VALIDAS, true);
    }


    public function avaliarResultadoVioApiBrCnh(array $atendimento, array $resultado): array
    {
        $motivoCodigo = null;
        if (!$this->respostaVioApiBrAprovavel($resultado, null, $motivoCodigo)) {
            return $this->respostaVioApiBrNaoAprovada($atendimento, 'cnh', $motivoCodigo ?? 'leitura_failed');
        }

        $dados = $resultado['dados_leitura'];

        try {
            $nome = trim($this->extrairCampoTexto($dados, 'cnh_vio_api', self::CAMPO_REAL_CNH_NOME) ?? '');
            $cpf = CpfValidador::normalizarEValidar($this->extrairCampoTexto($dados, 'cnh_vio_api', self::CAMPO_REAL_CNH_CPF));
            $dataValidade = $this->normalizarData($this->extrairCampoTexto($dados, 'cnh_vio_api', self::CAMPO_REAL_CNH_VALIDADE));
        } catch (DocumentoVioTipoInvalidoException $e) {
            $this->logErroTipoVio($atendimento, 'cnh', $e);
            return $this->respostaVioApiBrNaoAprovada($atendimento, 'cnh', 'tipo_invalido_campo');
        }

        $cnhNumero = CnhNumero::extrairDeLeitura($dados);

        $avaliacao = $this->avaliarCnh($atendimento, $nome, (string) $cpf, (string) $dataValidade, 'VIO_API_BR', false);
        $avaliacao['aviso_trial'] = false;

        if (!$avaliacao['pode_avancar'] || $dataValidade === null || $this->cnhVencidaAlemDaTolerancia($dataValidade)) {
            return $avaliacao;
        }

        $tentativaId = $atendimento['cnh_tentativa_id'] ?? null;
        if (!is_string($tentativaId) || $tentativaId === '') {
            return $this->respostaVioApiBrNaoAprovada($atendimento, 'cnh');
        }

        try {
            $gravou = $this->atendimentoDao->executarEmTransacao(fn(): bool =>
                $this->atendimentoDao->atualizarValidacaoCnhVioApiBr((int) $atendimento['id_atendimento'], $tentativaId, $nome, (string) $cpf, $dataValidade, $cnhNumero)
            );
        } catch (\Throwable $e) {
            error_log('DocumentoRn: falha atomica VIO_API_BR (cnh) [' . get_class($e) . ']');
            return $this->respostaVioApiBrNaoAprovada($atendimento, 'cnh');
        }

        if (!$gravou) {
            return $this->respostaVioApiBrNaoAprovada($atendimento, 'cnh');
        }

        return $avaliacao;
    }

    public function avaliarResultadoVioApiBrCrlv(array $atendimento, array $resultado, string $documento = 'crlv'): array
    {
        $documento = $documento === 'crlv_reboque' ? 'crlv_reboque' : 'crlv';
        $motivoCodigo = null;
        if (!$this->respostaVioApiBrAprovavel($resultado, null, $motivoCodigo)) {
            return $this->respostaVioApiBrNaoAprovada($atendimento, $documento, $motivoCodigo ?? 'leitura_failed');
        }

        $dados = $resultado['dados_leitura'];

        $codigoExcecao = 'tipo_invalido_campo';
        try {
            $placaBruta = $this->extrairCampoTexto($dados, 'crlv_vio_api', self::CAMPO_REAL_CRLV_PLACA);
            $codigoExcecao = 'exercicio_invalido';
            $exercicioBruto = $this->extrairCampoNumerico($dados, 'crlv_vio_api', self::CAMPO_REAL_CRLV_EXERCICIO);
            $exercicioBruto = $this->validarExercicioInteiroExato('crlv_vio_api', self::CAMPO_REAL_CRLV_EXERCICIO, $exercicioBruto);
            $exercicioBruto = $this->validarExercicioDentroDaFaixaArmazenavel('crlv_vio_api', self::CAMPO_REAL_CRLV_EXERCICIO, $exercicioBruto);
            $codigoExcecao = 'tipo_invalido_campo';
            $ufBruta = $this->extrairCampoTexto($dados, 'crlv_vio_api', self::CAMPO_REAL_CRLV_UF);
            $rntcBruto = $this->extrairCampoTexto($dados, 'crlv_vio_api', self::CAMPO_REAL_CRLV_RNTRC);
            $tipoBruto = $this->extrairCampoTexto($dados, 'crlv_vio_api', self::CAMPO_REAL_CRLV_TIPO);
            $renavamBruto = $this->extrairCampoTexto($dados, 'crlv_vio_api', self::CAMPO_REAL_CRLV_RENAVAM);
        } catch (DocumentoVioTipoInvalidoException $e) {
            $this->logErroTipoVio($atendimento, 'crlv', $e);
            return $this->respostaVioApiBrNaoAprovada($atendimento, $documento, $codigoExcecao);
        }

        $placa = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $placaBruta ?? ''));
        $exercicio = is_numeric($exercicioBruto) ? (int) $exercicioBruto : 0;
        $uf = strtoupper(trim($ufBruta ?? ''));
        $rntc = trim($rntcBruto ?? '');
        $tipo = trim($tipoBruto ?? '');
        $renavam = trim($renavamBruto ?? '');

        $avaliacao = $this->avaliarCrlv($atendimento, $placa, $exercicio, $uf, $rntc, $tipo, 'VIO_API_BR', false, $documento);
        $avaliacao['aviso_trial'] = false;

        if (!$avaliacao['pode_avancar']) {
            return $avaliacao;
        }

        $tentativaId = $atendimento[$documento . '_tentativa_id'] ?? null;
        if (!is_string($tentativaId) || $tentativaId === '') {
            return $this->respostaVioApiBrNaoAprovada($atendimento, $documento);
        }

        try {
            $gravou = $this->atendimentoDao->executarEmTransacao(fn(): bool =>
                $this->atendimentoDao->atualizarValidacaoCrlvVioApiBr((int) $atendimento['id_atendimento'], $tentativaId, $placa, $exercicio, $uf, $rntc, $tipo, $documento)
            );
        } catch (\Throwable $e) {
            error_log('DocumentoRn: falha atomica VIO_API_BR (crlv) [' . get_class($e) . ']');
            return $this->respostaVioApiBrNaoAprovada($atendimento, $documento);
        }

        if (!$gravou) {
            return $this->respostaVioApiBrNaoAprovada($atendimento, $documento);
        }

        return $avaliacao;
    }

    private function respostaVioApiBrAprovavel(array $resultado, ?int $paginasEsperadas, ?string &$motivoCodigo = null): bool
    {
        if (($resultado['estado_leitura'] ?? null) !== 'completed') {
            $motivoCodigo = 'leitura_failed';
            return false;
        }
        if (($resultado['qr_type'] ?? null) !== 'vio') {
            $motivoCodigo = 'qr_type_inesperado';
            return false;
        }
        if (!is_array($resultado['dados_leitura'] ?? null)) {
            $motivoCodigo = 'vio_result_ausente';
            return false;
        }

        if ($paginasEsperadas !== null) {
            $paginasProcessadas = $resultado['pages_processed'] ?? null;
            $paginasTotais = $resultado['total_pages'] ?? null;
            if ($paginasProcessadas !== null || $paginasTotais !== null) {
                if ($paginasProcessadas !== $paginasEsperadas || $paginasTotais !== $paginasEsperadas) {
                    $motivoCodigo = 'paginas_divergentes';
                    return false;
                }
            }
        }

        return true;
    }

    private function logErroTipoVio(array $atendimento, string $documento, \Throwable $e): void
    {
        error_log('DocumentoRn: campo VIO com tipo invalido (documento=' . $documento . ')');

        $ctx = ['excecao' => $e, 'documento' => $documento, 'motivo' => 'dados_invalidos'];
        $idAtendimento = (int) ($atendimento['id_atendimento'] ?? 0);
        if ($idAtendimento > 0) {
            $ctx['id_atendimento'] = $idAtendimento;
        }
        LogSistema::registrar('vio_erro_interno', $ctx);
    }

    private function respostaVioApiBrNaoAprovada(array $atendimento, string $tipo, string $motivoCodigo = 'persistencia_nao_vigente'): array
    {
        return [
            'ok' => false,
            'pode_avancar' => false,
            'motivo_codigo' => $motivoCodigo,
            'motivo' => $tipo === 'cnh' ? self::MENSAGEM_NAO_APROVADO_CNH : self::MENSAGEM_NAO_APROVADO_CRLV,
            'aviso_trial' => false,
            'origem' => $atendimento["{$tipo}_origem_validacao"] ?? 'NAO_VALIDADO',
            'status_revisao' => $atendimento["{$tipo}_status_revisao"] ?? 'OK',
        ];
    }

    public function exercicioAtual(): int
    {
        return (int) Relogio::hoje()->format('Y');
    }

    public function crlvExercicioMotivo(int $exercicio, ?string $placa = null): ?string
    {
        return LicenciamentoCrlv::motivo($exercicio, $placa, Relogio::hoje(), ($_ENV['CRLV_VALIDA_EXERCICIO'] ?? '') !== 'false');
    }

    private function cnhLimiteValidadeAprovada(): string
    {
        return (new \DateTimeImmutable('today'))->modify('-' . $this->cnhToleranciaDias() . ' days')->format('Y-m-d');
    }

    public function cnhToleranciaDias(): int
    {
        $bruto = $_ENV['CNH_TOLERANCIA_DIAS'] ?? null;
        if ($bruto === null || $bruto === '') {
            return 30;
        }

        return preg_match('/\A\d{1,3}\z/D', (string) $bruto) === 1 ? (int) $bruto : 30;
    }

    private function diasCnhVencida(?string $dataValidadeIso): ?int
    {
        if ($dataValidadeIso === null || $dataValidadeIso === '') {
            return null;
        }

        try {
            $data = (new \DateTimeImmutable($dataValidadeIso))->setTime(0, 0);
        } catch (\Throwable $e) {
            return null;
        }

        $hoje = new \DateTimeImmutable('today');

        return $data >= $hoje ? 0 : (int) $data->diff($hoje)->days;
    }

    public function cnhVencidaAlemDaTolerancia(?string $dataValidadeIso): bool
    {
        $dias = $this->diasCnhVencida($dataValidadeIso);

        return $dias === null || $dias > $this->cnhToleranciaDias();
    }

    public function cnhDiasVencidaTolerada(?string $dataValidadeIso): ?int
    {
        $dias = $this->diasCnhVencida($dataValidadeIso);

        return ($dias !== null && $dias > 0 && $dias <= $this->cnhToleranciaDias()) ? $dias : null;
    }

    private function dataVencida(?string $dataValidadeIso): bool
    {
        if ($dataValidadeIso === null || $dataValidadeIso === '') {
            return true;
        }

        try {
            $data = new \DateTimeImmutable($dataValidadeIso);
        } catch (\Throwable $e) {
            return true;
        }

        return $data < new \DateTimeImmutable('today');
    }

    private function normalizarData(?string $bruta): ?string
    {
        if ($bruta === null || trim($bruta) === '') {
            return null;
        }

        $bruta = trim($bruta);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $bruta, $m)) {
            return $this->ehDataCalendarioReal((int) $m[1], (int) $m[2], (int) $m[3]) ? $bruta : null;
        }

        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $bruta, $m)) {
            if (!$this->ehDataCalendarioReal((int) $m[3], (int) $m[2], (int) $m[1])) {
                return null;
            }
            return "{$m[3]}-{$m[2]}-{$m[1]}";
        }

        return null;
    }
}
