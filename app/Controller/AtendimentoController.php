<?php

namespace App\Controller;

use App\Rn\AtendimentoRn;
use App\Rn\TalentRn;
use App\Rn\SicRn;
use App\Rn\DocumentoRn;
use App\Rn\OrdemColetaClient;
use App\Rn\LgpdRn;
use App\Rn\NotaFiscalRn;
use App\Dao\AtendimentoNotaDao;
use App\Dao\ClienteDao;
use App\Dao\TipoVeiculoDao;
use App\Dao\TotemDao;
use App\Dao\EmpresaDao;
use App\Dao\OrdemColetaPendenteBaixaDao;
use Util\CnpjValidador;
use Util\LogCatalogo;
use Util\LogMotivo;
use Util\LogSistema;
use Util\Placa;
use Util\NotaArquivoStorage;
use Util\Resposta;
use Util\UploadHelper;
use PDO;

class AtendimentoController
{
    public function __construct(
        private AtendimentoRn $atendimentoRn,
        private TalentRn $talentRn,
        private AtendimentoNotaDao $notaDao,
        private ?DocumentoRn $documentoRn = null,
        private ?TotemDao $totemDao = null,
        private ?EmpresaDao $empresaDao = null,
        private ?OrdemColetaClient $ordemColetaClient = null,
        private ?OrdemColetaPendenteBaixaDao $ordemColetaPendenteBaixaDao = null,
        private ?LgpdRn $lgpdRn = null,
        private ?PDO $pdo = null,
        private ?NotaFiscalRn $notaFiscalRn = null,
        private ?ClienteDao $clienteDao = null,
        private ?NotaArquivoStorage $notaArquivoStorage = null,
        private ?SicRn $sicRn = null
    ) {}

    private function notaFiscalRn(): NotaFiscalRn
    {
        return $this->notaFiscalRn ??= new NotaFiscalRn($this->notaDao, $this->clienteDao);
    }

    private function notaArquivoStorage(): NotaArquivoStorage
    {
        return $this->notaArquivoStorage ??= new NotaArquivoStorage();
    }

    private function clienteDao(): ?ClienteDao
    {
        if ($this->clienteDao === null && $this->pdo !== null) {
            $this->clienteDao = new ClienteDao($this->pdo);
        }

        return $this->clienteDao;
    }

    public function iniciar(int $idTotem, array $entrada): void
    {
        $tipo = $entrada['tipo'] ?? null;
        $placa = $entrada['placa'] ?? null;
        $tokenAceite = $entrada['token_aceite'] ?? null;

        if (!in_array($tipo, ['expedicao', 'recebimento'], true) || empty($placa)) {
            Resposta::erro('Tipo ou placa nao informados');
        }

        if ($this->lgpdRn === null || !$this->lgpdRn->formatoValido($tokenAceite)) {
            Resposta::erro('Aceite de privacidade invalido ou expirado', 409);
        }

        if ($this->pdo === null) {
            Resposta::erro('Nao foi possivel processar o atendimento agora', 500);
        }

        $ordens = [];
        if ($tipo === 'expedicao') {
            if (!$this->lgpdRn->aceiteUtilizavel($tokenAceite, $idTotem)) {
                Resposta::erro('Aceite de privacidade invalido ou expirado', 409);
            }

            try {
                $ordens = $this->atendimentoRn->consultarOrdensAbertas($placa);
            } catch (\Throwable $e) {
                LogSistema::registrar('oc_consulta_falhou', ['id_totem' => $idTotem, 'excecao' => $e, 'http' => 502]);
                Resposta::erro('Nao foi possivel consultar as ordens de coleta agora', 502);
            }

            if (count($ordens) === 0) {
                Resposta::erro('Nenhuma ordem de coleta em aberto para essa placa');
            }
        }

        $idAtendimento = $this->consumirAceiteECriarAtendimento($idTotem, $tipo, $placa, $tokenAceite);

        try {
            $this->atendimentoRn->reconciliarOrfaosEmPlaca($idTotem, $idAtendimento);
        } catch (\Throwable $e) {
            error_log('AtendimentoController::iniciar: reconciliacao de orfaos falhou (id_totem=' . $idTotem . ')');
        }

        $pasta = UploadHelper::montarPasta($placa);
        $this->atendimentoRn->definirPasta($idAtendimento, $pasta);

        if ($tipo === 'expedicao') {
            if (count($ordens) === 1) {
                $this->atendimentoRn->selecionarOrdem($idAtendimento, $ordens[0]);
                Resposta::sucesso(['id_atendimento' => $idAtendimento, 'proxima_tela' => 'dados_encontrados', 'dados' => self::ordemParaResposta($ordens[0])]);
            }
            Resposta::sucesso(['id_atendimento' => $idAtendimento, 'proxima_tela' => 'selecionar_ordem', 'ordens' => array_map([self::class, 'ordemParaResposta'], $ordens)]);
        }

        Resposta::sucesso(['id_atendimento' => $idAtendimento, 'proxima_tela' => 'digitalizacao_notas']);
    }

    private function consumirAceiteECriarAtendimento(int $idTotem, string $tipo, string $placa, string $tokenAceite): int
    {
        $this->pdo->beginTransaction();

        try {
            $idAceite = $this->lgpdRn->consumir($tokenAceite, $idTotem);

            if ($idAceite === null) {
                $this->pdo->rollBack();
                Resposta::erro('Aceite de privacidade invalido ou expirado', 409);
            }

            $idAtendimento = $this->atendimentoRn->iniciar($idTotem, $tipo, $placa, $idAceite);

            $this->atendimentoRn->reconciliarProcessamentoAbandonado($idTotem, $idAtendimento);

            $this->pdo->commit();

            return $idAtendimento;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('AtendimentoController::iniciar: falha ao consumir aceite LGPD/criar atendimento (id_totem=' . $idTotem . ')');
            Resposta::erro('Nao foi possivel processar o atendimento agora', 500);
        }
    }

    public function selecionarOrdem(array $entrada, int $idTotem): void
    {
        $idAtendimento = (int) ($entrada['id_atendimento'] ?? 0);
        $ordemRecebida = $entrada['ordem'] ?? null;

        if (!$idAtendimento || !is_array($ordemRecebida) || empty($ordemRecebida['numero'])) {
            Resposta::erro('Dados incompletos');
        }

        $atendimento = $this->buscarAtendimentoDoTotem($idAtendimento, $idTotem);

        if ($atendimento['tipo'] !== 'expedicao') {
            Resposta::erro('Atendimento nao encontrado', 404);
        }
        if ($atendimento['status'] !== 'em_andamento') {
            Resposta::erro('Atendimento nao esta em andamento');
        }
        if ($atendimento['etapa_atual'] !== 'placa') {
            Resposta::erro('Atendimento nao esta na etapa esperada para selecionar a ordem');
        }

        $ordensReais = $this->atendimentoRn->consultarOrdensAbertas($atendimento['placa']);
        $numeroRecebido = (string) $ordemRecebida['numero'];

        $ordemReal = null;
        foreach ($ordensReais as $o) {
            if ((string) ($o['numero'] ?? '') === $numeroRecebido) {
                $ordemReal = $o;
                break;
            }
        }

        if ($ordemReal === null) {
            Resposta::erro('Ordem de coleta invalida para essa placa');
        }

        $this->atendimentoRn->selecionarOrdem($idAtendimento, $ordemReal);
        Resposta::sucesso(['proxima_tela' => 'dados_encontrados', 'dados' => self::ordemParaResposta($ordemReal)]);
    }

    private static function ordemParaResposta(array $ordem): array
    {
        unset($ordem['transportadora_nome']);

        return $ordem;
    }

    private ?TipoVeiculoDao $tipoVeiculoDao = null;

    private function carretaAtiva(): bool
    {
        return ($_ENV['VEICULO_CARRETA_ATIVO'] ?? '') === 'true';
    }

    private function exigeCrlvReboque(array $atendimento): bool
    {
        return $this->carretaAtiva()
            && in_array($atendimento['tipo'] ?? null, ['expedicao', 'recebimento'], true)
            && (int) ($atendimento['exige_carreta'] ?? 0) === 1;
    }

    private function tipoVeiculoDao(): TipoVeiculoDao
    {
        return $this->tipoVeiculoDao ??= new TipoVeiculoDao($this->pdo);
    }

    public function tiposVeiculo(): void
    {
        if (!$this->carretaAtiva() || $this->pdo === null) {
            Resposta::sucesso(['ativo' => false, 'tipos' => []]);
        }

        try {
            $tipos = $this->tipoVeiculoDao()->listarAtivos();
        } catch (\Throwable $e) {
            error_log('AtendimentoController::tiposVeiculo: falha ao listar tipos de veiculo');
            Resposta::erro('Nao foi possivel carregar os tipos de veiculo agora', 500);
        }

        $lista = array_map(static fn (array $t): array => [
            'id'         => (int) $t['id'],
            'nome'         => (string) $t['tipo_veiculo'],
            'qtd_placas'   => (int) $t['qtd_placas'],
            'veiculo_tipo' => (string) ($t['veiculo_tipo_talent'] ?? ''),
            'reboque_tipo' => (string) ($t['reboque_tipo_talent'] ?? ''),
        ], $tipos);

        try {
            $tiposVeiculoTalent = $this->tipoVeiculoDao()->listarTiposVeiculoTalent();
            $tiposReboqueTalent = $this->tipoVeiculoDao()->listarTiposReboqueTalent();
        } catch (\Throwable $e) {
            error_log('AtendimentoController::tiposVeiculo: falha ao listar tipos Talent');
            Resposta::erro('Nao foi possivel carregar os tipos de veiculo agora', 500);
        }

        Resposta::sucesso([
            'ativo' => true,
            'tipos' => $lista,
            'tipos_veiculo_talent' => $tiposVeiculoTalent,
            'tipos_reboque_talent' => $tiposReboqueTalent,
        ]);
    }

    private const ETAPAS_TIPO_TALENT = [
        'expedicao'   => ['exp_crlv', 'exp_crlv_reboque', 'exp_aguarde_documentos'],
        'recebimento' => ['rec_crlv', 'rec_crlv_reboque', 'rec_aguarde_documentos'],
    ];

    public function salvarTipoTalent(array $entrada, int $idTotem): void
    {
        if (!$this->carretaAtiva() || $this->pdo === null) {
            Resposta::erro('Recurso indisponivel no momento', 409);
        }

        $idAtendimento = (int) ($entrada['id_atendimento'] ?? 0);
        $veiculoTipo = $entrada['veiculo_tipo'] ?? null;
        $reboqueTipo = $entrada['reboque_tipo'] ?? null;

        if (!$idAtendimento || !is_string($veiculoTipo) || $veiculoTipo === '') {
            Resposta::erro('Dados incompletos');
        }
        if ($reboqueTipo !== null && !is_string($reboqueTipo)) {
            Resposta::erro('Tipo de reboque invalido');
        }

        $atendimento = $this->buscarAtendimentoDoTotem($idAtendimento, $idTotem);

        if (!in_array($atendimento['tipo'], ['expedicao', 'recebimento'], true)) {
            Resposta::erro('Atendimento nao encontrado', 404);
        }

        $etapas = self::ETAPAS_TIPO_TALENT[$atendimento['tipo']];
        if ($atendimento['status'] !== 'em_andamento' || !in_array($atendimento['etapa_atual'], $etapas, true)) {
            Resposta::erro('Atendimento nao esta na etapa esperada para informar o tipo de veiculo', 409);
        }

        $exigeCarreta = (int) ($atendimento['exige_carreta'] ?? 0) === 1;
        if ($exigeCarreta && ($reboqueTipo === null || $reboqueTipo === '')) {
            Resposta::erro('Informe o tipo da carreta');
        }
        if (!$exigeCarreta && $reboqueTipo !== null) {
            Resposta::erro('Este veiculo nao possui carreta');
        }

        try {
            $permitidosVeiculo = $this->tipoVeiculoDao()->listarTiposVeiculoTalent();
            $permitidosReboque = $exigeCarreta ? $this->tipoVeiculoDao()->listarTiposReboqueTalent() : [];
        } catch (\Throwable $e) {
            error_log('AtendimentoController::salvarTipoTalent: falha ao consultar os tipos Talent');
            Resposta::erro('Nao foi possivel salvar o tipo de veiculo agora', 500);
        }
        if (!in_array($veiculoTipo, $permitidosVeiculo, true)) {
            Resposta::erro('Tipo de veiculo invalido');
        }
        if ($exigeCarreta && !in_array($reboqueTipo, $permitidosReboque, true)) {
            Resposta::erro('Tipo de carreta invalido');
        }

        try {
            $gravou = $this->atendimentoRn->salvarTipoTalent($idAtendimento, $veiculoTipo, $exigeCarreta ? $reboqueTipo : null, $etapas);
        } catch (\Throwable $e) {
            error_log('AtendimentoController::salvarTipoTalent: falha ao gravar (id_atendimento=' . $idAtendimento . ')');
            Resposta::erro('Nao foi possivel salvar o tipo de veiculo agora', 500);
        }
        if (!$gravou) {
            Resposta::erro('Atendimento nao esta na etapa esperada para informar o tipo de veiculo', 409);
        }

        Resposta::sucesso([
            'veiculo_tipo' => $veiculoTipo,
            'reboque_tipo' => $exigeCarreta ? $reboqueTipo : '',
        ]);
    }

    public function salvarVeiculo(array $entrada, int $idTotem): void
    {
        if (!$this->carretaAtiva() || $this->pdo === null) {
            Resposta::erro('Recurso indisponivel no momento', 409);
        }

        $idAtendimento = (int) ($entrada['id_atendimento'] ?? 0);
        $possuiCarreta = $entrada['possui_carreta'] ?? null;

        if (!$idAtendimento || !is_bool($possuiCarreta)) {
            Resposta::erro('Dados incompletos');
        }

        $atendimento = $this->buscarAtendimentoDoTotem($idAtendimento, $idTotem);

        if (!in_array($atendimento['tipo'], ['expedicao', 'recebimento'], true)) {
            Resposta::erro('Atendimento nao encontrado', 404);
        }
        if ($atendimento['status'] !== 'em_andamento') {
            Resposta::erro('Atendimento nao esta em andamento');
        }
        $etapaVeiculo = $atendimento['tipo'] === 'expedicao' ? 'dados_encontrados' : 'rec_cnh';
        if ($atendimento['etapa_atual'] !== $etapaVeiculo) {
            Resposta::erro('Atendimento nao esta na etapa esperada para informar o veiculo');
        }

        try {
            $gravou = $this->atendimentoRn->salvarVeiculo($idAtendimento, $possuiCarreta, $etapaVeiculo);
        } catch (\Throwable $e) {
            error_log('AtendimentoController::salvarVeiculo: falha ao gravar (id_atendimento=' . $idAtendimento . ')');
            Resposta::erro('Nao foi possivel salvar o veiculo agora', 500);
        }
        if (!$gravou) {
            Resposta::erro('Atendimento nao esta na etapa esperada para informar o veiculo', 409);
        }

        Resposta::sucesso(['exige_carreta' => $possuiCarreta]);
    }

    public function salvarEtapa(array $entrada, int $idTotem): void
    {
        $idAtendimento = (int) ($entrada['id_atendimento'] ?? 0);
        $etapa = $entrada['etapa'] ?? null;
        $dados = $entrada['dados'] ?? [];

        if (!$idAtendimento || !$etapa) {
            Resposta::erro('Dados incompletos');
        }

        switch ($etapa) {
            case 'confirmacao':
                $atendimento = $this->buscarAtendimentoDoTotem($idAtendimento, $idTotem);

                if (!in_array($atendimento['tipo'], ['expedicao', 'recebimento'], true)) {
                    Resposta::erro('Atendimento nao encontrado', 404);
                }
                if ($atendimento['status'] !== 'em_andamento') {
                    Resposta::erro('Atendimento nao esta em andamento');
                }
                $etapaEsperadaConfirmacao = $atendimento['tipo'] === 'expedicao' ? 'exp_confirmacao' : 'rec_confirmacao';
                if ($atendimento['etapa_atual'] !== $etapaEsperadaConfirmacao) {
                    Resposta::erro('Atendimento nao esta na etapa esperada para confirmar os dados');
                }

                $ausentes = $this->atendimentoRn->camposObrigatoriosAusentes($atendimento, is_array($dados) ? $dados : []);
                if ($ausentes !== []) {
                    Resposta::erroComDados(
                        'Nao e possivel continuar: preencha ' . implode(', ', array_values($ausentes)),
                        'CONFIRMACAO_INCOMPLETA',
                        ['campos' => array_keys($ausentes), 'rotulos' => array_values($ausentes)],
                        422
                    );
                    return;
                }

                $anoCrlv = is_array($dados) ? (int) ($dados['crlv_ano'] ?? 0) : 0;
                $motivoExercicio = $this->documentoRn !== null ? $this->documentoRn->crlvExercicioMotivo($anoCrlv, (string) ($atendimento['placa'] ?? '')) : null;
                if ($motivoExercicio !== null) {
                    $futuro = $motivoExercicio === 'crlv_exercicio_futuro';
                    $dadosExercicio = ['exercicio_informado' => $anoCrlv, 'exercicio_atual' => $this->documentoRn->exercicioAtual()];
                    LogMotivo::documentoReprovado($atendimento, 'crlv', 'confirmacao', $motivoExercicio, $dadosExercicio + self::finalDigitoParaLog($atendimento['placa'] ?? null));
                    $anoGravado = (int) ($atendimento['crlv_ano'] ?? 0);
                    if ($anoGravado > 0 && $anoGravado !== $anoCrlv && $this->documentoRn->crlvAprovado($atendimento)
                        && $this->documentoRn->crlvExercicioMotivo($anoGravado, (string) ($atendimento['placa'] ?? '')) === null) {
                        $dadosExercicio['ano_gravado_valido'] = true;
                        $dadosExercicio['ano_gravado'] = $anoGravado;
                    }
                    Resposta::erroComDados(
                        $futuro
                            ? 'CRLV: o exercicio ' . $anoCrlv . ' nao pode ser maior que o ano atual ' . $this->documentoRn->exercicioAtual()
                            : 'CRLV vencido: o exercicio ' . $anoCrlv . ' esta fora do prazo de licenciamento (exercicio atual ' . $this->documentoRn->exercicioAtual() . ')',
                        $futuro ? 'CRLV_EXERCICIO_FUTURO' : 'CRLV_VENCIDO',
                        $dadosExercicio,
                        422
                    );
                    return;
                }

                if ($this->exigeCrlvReboque($atendimento)) {
                    if ($this->documentoRn === null || !$this->documentoRn->crlvAprovado($atendimento, 'crlv_reboque')) {
                        Resposta::erro('Documentos obrigatorios pendentes/invalidos');
                        return;
                    }
                    if (\App\Rn\DocumentoRn::placaReboqueIgualCavalo($atendimento['placa_reboque'] ?? null, $atendimento['placa'] ?? null)) {
                        LogMotivo::documentoReprovado($atendimento, 'crlv_reboque', 'confirmacao', 'placa_reboque_igual_cavalo');
                        Resposta::erro(\App\Rn\DocumentoRn::MENSAGEM_PLACA_REBOQUE_IGUAL_CAVALO, 422);
                        return;
                    }
                    $anoReboque = (int) ($atendimento['crlv_reboque_ano'] ?? 0);
                    $motivoReboque = $this->documentoRn->crlvExercicioMotivo($anoReboque, (string) ($atendimento['placa_reboque'] ?? ''));
                    if ($motivoReboque !== null) {
                        $futuroReboque = $motivoReboque === 'crlv_exercicio_futuro';
                        LogMotivo::documentoReprovado($atendimento, 'crlv_reboque', 'confirmacao', $motivoReboque, ['exercicio_informado' => $anoReboque, 'exercicio_atual' => $this->documentoRn->exercicioAtual()] + self::finalDigitoParaLog($atendimento['placa_reboque'] ?? null));
                        Resposta::erroComDados(
                            $futuroReboque
                                ? 'CRLV da carreta: o exercicio ' . $anoReboque . ' nao pode ser maior que o ano atual ' . $this->documentoRn->exercicioAtual()
                                : 'CRLV da carreta vencido: o exercicio ' . $anoReboque . ' esta fora do prazo de licenciamento (exercicio atual ' . $this->documentoRn->exercicioAtual() . ')',
                            $futuroReboque ? 'CRLV_EXERCICIO_FUTURO' : 'CRLV_VENCIDO',
                            ['exercicio_informado' => $anoReboque, 'exercicio_atual' => $this->documentoRn->exercicioAtual(), 'documento' => 'crlv_reboque'],
                            422
                        );
                        return;
                    }
                }

                $gravouConfirmacao = $this->atendimentoRn->salvarConfirmacao($idAtendimento, is_array($dados) ? $dados : [], $etapaEsperadaConfirmacao);
                if (!$gravouConfirmacao) {
                    Resposta::erro('Atendimento nao esta na etapa esperada para confirmar os dados', 409);
                }
                break;
            case 'cliente':
                $atendimento = $this->buscarAtendimentoDoTotem($idAtendimento, $idTotem);

                if ($atendimento['tipo'] !== 'recebimento') {
                    Resposta::erro('Atendimento nao encontrado', 404);
                }
                if ($atendimento['status'] !== 'em_andamento') {
                    Resposta::erro('Atendimento nao esta em andamento');
                }
                if ($atendimento['etapa_atual'] !== 'cliente') {
                    Resposta::erro('Atendimento nao esta na etapa esperada para identificar o cliente');
                }

                $clienteDao = $this->clienteDao();
                if ($clienteDao === null) {
                    Resposta::erro('Nao foi possivel confirmar o cliente agora', 500);
                }

                $cnpjEnviado = is_string($dados['cnpj'] ?? null) ? $dados['cnpj'] : null;
                $cnpjNormalizado = CnpjValidador::normalizarEValidar($cnpjEnviado);
                try {
                    $clienteValido = $cnpjNormalizado !== null ? $clienteDao->buscarPorCnpj($cnpjNormalizado) : null;
                } catch (\PDOException $e) {
                    error_log('salvar-etapa cliente: falha de banco ao validar o cliente (PDOException)');
                    Resposta::erro('Nao foi possivel confirmar o cliente agora', 500);
                }
                if ($clienteValido === null) {
                    Resposta::erro('Cliente invalido ou nao cadastrado');
                }

                $this->atendimentoRn->salvarCliente($idAtendimento, (string) $clienteValido['nome'], (string) $clienteValido['cnpj']);
                $this->atendimentoRn->atualizarEtapa($idAtendimento, 'rec_cnh');
                break;
            case 'ajudante':
                $atendimento = $this->buscarAtendimentoDoTotem($idAtendimento, $idTotem);

                if (!in_array($atendimento['tipo'], ['expedicao', 'recebimento'], true)) {
                    Resposta::erro('Atendimento nao encontrado', 404);
                }
                if ($atendimento['status'] === 'concluido') {
                    Resposta::erro('Atendimento ja concluido, nao pode mais ser alterado', 409);
                    return;
                }
                if ($atendimento['status'] !== 'em_andamento') {
                    Resposta::erro('Atendimento nao esta em andamento');
                }
                $etapaEsperadaAjudante = $atendimento['tipo'] === 'expedicao' ? 'exp_confirmacao' : 'rec_confirmacao';
                if ($atendimento['etapa_atual'] !== $etapaEsperadaAjudante) {
                    Resposta::erro('Atendimento nao esta na etapa esperada para informar o ajudante');
                }

                $ajudante = $this->atendimentoRn->normalizarAjudante($dados['nome'] ?? null, $dados['cpf'] ?? null);
                if ($ajudante === null) {
                    Resposta::erro('Dados do ajudante invalidos: informe o nome completo (ate 60 caracteres) e o CPF com 11 digitos', 422);
                    return;
                }
                if (!$this->atendimentoRn->salvarAjudante($idAtendimento, $ajudante['nome'], $ajudante['cpf'])) {
                    Resposta::erro('Nao e possivel alterar o ajudante: o check-in ja esta em processamento ou foi enviado', 409);
                    return;
                }
                break;
            case 'digitalizacao_notas':
                $atendimento = $this->buscarAtendimentoDoTotem($idAtendimento, $idTotem);

                if ($atendimento['tipo'] !== 'recebimento') {
                    Resposta::erro('Atendimento nao encontrado', 404);
                }
                if ($atendimento['status'] !== 'em_andamento') {
                    Resposta::erro('Atendimento nao esta em andamento');
                }
                if ($atendimento['etapa_atual'] !== 'placa') {
                    Resposta::erro('Atendimento nao esta na etapa esperada para iniciar a digitalizacao');
                }

                $this->atendimentoRn->atualizarEtapa($idAtendimento, 'digitalizacao_notas');
                break;
        }

        Resposta::sucesso(['ok' => true]);
    }

    public function bloquearPorExcessoDeNotas(array $entrada, int $idTotem): void
    {
        $idAtendimento = (int) ($entrada['id_atendimento'] ?? 0);
        $atendimento = $this->buscarAtendimentoDoTotem($idAtendimento, $idTotem);

        if ($atendimento['tipo'] !== 'recebimento') {
            Resposta::erro('Atendimento nao encontrado', 404);
        }

        if (!$this->atendimentoRn->bloquear($idAtendimento)) {
            Resposta::erro('Atendimento ja concluido, nao pode mais ser bloqueado', 409);
            return;
        }

        if (($atendimento['status'] ?? null) === 'em_andamento') {
            LogMotivo::atendimentoEncerrado($atendimento, 'excesso_notas');
        }

        Resposta::sucesso(['ok' => true]);
    }

    public function concluirDigitalizacao(array $entrada, int $idTotem): void
    {
        $idAtendimento = (int) ($entrada['id_atendimento'] ?? 0);

        if (!$idAtendimento) {
            Resposta::erro('Dados incompletos');
        }

        $atendimento = $this->buscarAtendimentoDoTotem($idAtendimento, $idTotem);

        if ($atendimento['tipo'] !== 'recebimento') {
            Resposta::erro('Atendimento nao encontrado', 404);
        }

        $exigeNumero = ($_ENV['CONCLUIR_EXIGE_NUMERO_NOTA'] ?? '') === 'true';

        $resultado = $this->concluirSobLock($idAtendimento, $idTotem, $exigeNumero);

        $http = (int) $resultado['http'];
        if ($http >= 400) {
            if (isset($resultado['codigo'])) {
                Resposta::erroComDados((string) $resultado['erro'], (string) $resultado['codigo'], (array) $resultado['dados'], $http);
                return;
            }
            Resposta::erro((string) $resultado['erro'], $http);
            return;
        }

        Resposta::sucesso($resultado['dados']);
    }

    private function concluirSobLock(int $idAtendimento, int $idTotem, bool $exigeNumero): array
    {
        $mensagemFalha = 'Nao foi possivel concluir a digitalizacao agora — tente novamente';
        $confirmou = false;

        try {
            $this->atendimentoRn->iniciarTransacao(5);
            $resultado = $this->concluirDentroDaTransacao($idAtendimento, $idTotem, $exigeNumero);

            if ($resultado['http'] < 400) {
                $this->atendimentoRn->confirmarTransacao();
                $confirmou = true;
            }

            return $resultado;
        } catch (\PDOException $e) {
            $sqlstate = (string) $e->getCode();
            error_log('concluir-digitalizacao: falha de banco (PDOException)'
                . (preg_match('/^[A-Z0-9]{5}$/', $sqlstate) === 1 ? " [SQLSTATE={$sqlstate}]" : ''));

            $codigoDriver = (int) ($e->errorInfo[1] ?? 0);
            if ($codigoDriver === 1205 || $codigoDriver === 1213) {
                return ['http' => 503, 'erro' => 'Servico ocupado no momento. Tente novamente em instantes.'];
            }

            return ['http' => 500, 'erro' => $mensagemFalha];
        } catch (\Throwable $e) {
            error_log('concluir-digitalizacao: falha nao prevista [' . get_class($e) . ']');

            return ['http' => 500, 'erro' => $mensagemFalha];
        } finally {
            if (!$confirmou) {
                try {
                    $this->atendimentoRn->desfazerTransacao();
                } catch (\Throwable $e) {
                }
            }
        }
    }

    private function corpoConclusao(array $avaliacao): array
    {
        $identificado = $avaliacao['estado'] === NotaFiscalRn::CLIENTE_IDENTIFICADO;

        $corpo = [
            'proxima_tela'   => $identificado ? 'rec_cnh' : 'rec_cliente',
            'etapa'          => $identificado ? 'rec_cnh' : 'cliente',
            'cliente_estado' => $avaliacao['estado'],
            'cliente_motivo' => $avaliacao['motivo'],
        ];

        if ($identificado && is_array($avaliacao['cliente'] ?? null)) {
            $corpo['cliente_nome'] = (string) ($avaliacao['cliente']['razao_social'] ?? '');
            $corpo['cliente_cnpj'] = (string) ($avaliacao['cliente']['cnpj'] ?? '');
        }

        return $corpo;
    }

    private function concluirDentroDaTransacao(int $idAtendimento, int $idTotem, bool $exigeNumero): array
    {
        $atendimento = $this->atendimentoRn->buscarParaUpdate($idAtendimento);

        if (!$atendimento || (int) $atendimento['id_totem'] !== $idTotem || $atendimento['tipo'] !== 'recebimento') {
            return ['http' => 404, 'erro' => 'Atendimento nao encontrado'];
        }
        if ($atendimento['status'] !== 'em_andamento') {
            return ['http' => 400, 'erro' => 'Atendimento nao esta em andamento'];
        }

        $notaRn = $this->notaFiscalRn();
        $notas = $notaRn->listarNotasAtivasTravadas($idAtendimento);

        if ($atendimento['etapa_atual'] !== 'digitalizacao_notas') {
            $avaliacao = $notaRn->avaliarClienteDoAtendimento($idAtendimento, false, true);
            $destino = $avaliacao['estado'] === NotaFiscalRn::CLIENTE_IDENTIFICADO ? 'rec_cnh' : 'cliente';

            if ($this->etapaEhAlvoOuPosterior((string) $atendimento['etapa_atual'], $destino)) {
                return ['http' => 200, 'dados' => $this->corpoConclusao($avaliacao)];
            }

            return ['http' => 400, 'erro' => 'Atendimento nao esta na etapa de digitalizacao de notas'];
        }

        $totalNotas = count($notas);

        if ($totalNotas < 1) {
            return ['http' => 400, 'erro' => 'Nenhuma nota fiscal foi digitalizada para esse atendimento'];
        }

        $classificacao = NotaFiscalRn::classificarNotasEmProcessamento($notas);
        if ($classificacao['bloqueantes'] !== []) {
            return [
                'http'   => 409,
                'erro'   => 'Ainda ha notas fiscais em processamento (OCR_EM_ANDAMENTO)',
                'codigo' => 'OCR_EM_ANDAMENTO',
                'dados'  => ['ordens_em_processamento' => $classificacao['bloqueantes']],
            ];
        }

        if ($exigeNumero) {
            $ordensPendentes = [];
            foreach ($notas as $nota) {
                if (!NotaFiscalRn::numeroNotaValido($nota['numero_nota'])) {
                    $ordensPendentes[] = (int) $nota['ordem'];
                }
            }

            if ($ordensPendentes !== []) {
                sort($ordensPendentes);

                return [
                    'http'   => 422,
                    'erro'   => 'Existem notas fiscais sem numero definido (NOTAS_SEM_NUMERO)',
                    'codigo' => 'NOTAS_SEM_NUMERO',
                    'dados'  => [
                        'ordens_pendentes' => $ordensPendentes,
                        'total_notas'      => $totalNotas,
                        'total_pendentes'  => count($ordensPendentes),
                    ],
                ];
            }
        }

        $avaliacao = $notaRn->avaliarClienteDoAtendimento($idAtendimento, false, true);
        $corpo = $this->corpoConclusao($avaliacao);
        $etapa = $corpo['etapa'];

        $venceuCas = $this->atendimentoRn->concluirDigitalizacaoNotas($idAtendimento, $etapa);

        if (!$venceuCas) {
            $atual = $this->atendimentoRn->buscar($idAtendimento);

            if ($atual !== null && $atual['status'] === 'em_andamento' && $this->etapaEhAlvoOuPosterior((string) $atual['etapa_atual'], $etapa)) {
                return ['http' => 200, 'dados' => $corpo];
            }

            return ['http' => 409, 'erro' => 'Nao foi possivel concluir a digitalizacao agora — tente novamente'];
        }

        if ($avaliacao['estado'] === NotaFiscalRn::CLIENTE_IDENTIFICADO && is_array($avaliacao['cliente'])) {
            $this->atendimentoRn->gravarClienteAutomaticoSeVazio(
                $idAtendimento,
                (string) $avaliacao['cliente']['razao_social'],
                (string) $avaliacao['cliente']['cnpj']
            );
        }

        return ['http' => 200, 'dados' => $corpo];
    }

    private const SEQUENCIA_POS_DIGITALIZACAO_RECEBIMENTO = [
        'cliente', 'rec_cnh', 'rec_crlv', 'rec_crlv_reboque', 'rec_aguarde_documentos', 'rec_confirmacao', 'impressao',
    ];

    private function etapaEhAlvoOuPosterior(string $etapaAtual, string $etapaAlvo): bool
    {
        $indiceAtual = array_search($etapaAtual, self::SEQUENCIA_POS_DIGITALIZACAO_RECEBIMENTO, true);
        $indiceAlvo = array_search($etapaAlvo, self::SEQUENCIA_POS_DIGITALIZACAO_RECEBIMENTO, true);

        if ($indiceAtual === false || $indiceAlvo === false) {
            return false;
        }

        return $indiceAtual >= $indiceAlvo;
    }

    private const SEQUENCIA_EXPEDICAO = [
        'dados_encontrados'        => ['proxima_etapa' => 'exp_cnh', 'proxima_tela' => 'exp_cnh', 'gate' => 'veiculo_escolhido'],
        'exp_cnh'                  => ['proxima_etapa' => 'exp_crlv', 'proxima_tela' => 'exp_crlv', 'gate' => 'upload_cnh'],
        'exp_crlv'                 => ['proxima_etapa' => 'exp_aguarde_documentos', 'proxima_tela' => 'exp_aguarde_documentos', 'gate' => 'upload_crlv'],
        'exp_crlv_reboque'         => ['proxima_etapa' => 'exp_aguarde_documentos', 'proxima_tela' => 'exp_aguarde_documentos', 'gate' => 'upload_crlv'],
        'exp_aguarde_documentos'   => ['proxima_etapa' => 'exp_confirmacao', 'proxima_tela' => 'exp_confirma', 'gate' => 'ambos_aprovados'],
        'exp_confirmacao'          => ['proxima_etapa' => 'exp_confirmacao', 'proxima_tela' => 'exp_confirma', 'gate' => 'ambos_aprovados'],
    ];

    private const SEQUENCIA_RECEBIMENTO_DOCUMENTOS = [
        'rec_cnh'                => ['proxima_etapa' => 'rec_crlv', 'proxima_tela' => 'rec_crlv', 'gate' => 'veiculo_escolhido'],
        'rec_crlv'               => ['proxima_etapa' => 'rec_aguarde_documentos', 'proxima_tela' => 'rec_aguarde_documentos', 'gate' => 'upload_crlv'],
        'rec_crlv_reboque'       => ['proxima_etapa' => 'rec_aguarde_documentos', 'proxima_tela' => 'rec_aguarde_documentos', 'gate' => 'upload_crlv'],
        'rec_aguarde_documentos' => ['proxima_etapa' => 'rec_confirmacao', 'proxima_tela' => 'rec_confirma', 'gate' => 'ambos_aprovados'],
        'rec_confirmacao'        => ['proxima_etapa' => 'rec_confirmacao', 'proxima_tela' => 'rec_confirma', 'gate' => 'ambos_aprovados'],
    ];

    public function avancarEtapaDocumentos(array $entrada, int $idTotem): void
    {
        $idAtendimento = (int) ($entrada['id_atendimento'] ?? 0);

        if (!$idAtendimento) {
            Resposta::erro('Dados incompletos');
        }

        $atendimento = $this->buscarAtendimentoDoTotem($idAtendimento, $idTotem);

        if (!in_array($atendimento['tipo'], ['expedicao', 'recebimento'], true)) {
            Resposta::erro('Atendimento nao encontrado', 404);
        }
        if ($atendimento['status'] !== 'em_andamento') {
            Resposta::erro('Atendimento nao esta em andamento');
        }
        if ($this->documentoRn === null) {
            Resposta::erro('Nao foi possivel avancar a etapa agora', 500);
        }

        $sequencia = $atendimento['tipo'] === 'expedicao'
            ? self::SEQUENCIA_EXPEDICAO
            : self::SEQUENCIA_RECEBIMENTO_DOCUMENTOS;

        $transicao = $sequencia[$atendimento['etapa_atual']] ?? null;
        if ($transicao === null) {
            Resposta::erro('Atendimento nao esta em uma etapa valida para avancar');
        }

        if ($this->exigeCrlvReboque($atendimento) && in_array($atendimento['etapa_atual'], ['exp_crlv', 'rec_crlv'], true)) {
            $etapaReboque = $atendimento['tipo'] === 'expedicao' ? 'exp_crlv_reboque' : 'rec_crlv_reboque';
            $transicao = ['proxima_etapa' => $etapaReboque, 'proxima_tela' => $etapaReboque, 'gate' => 'upload_crlv'];
        }

        if (!$this->gateDeTransicaoLiberado($atendimento, $transicao['gate'])) {
            if ($transicao['gate'] === 'veiculo_escolhido') {
                Resposta::erro('Informe se o veiculo possui carreta antes de avancar');
            }
            if ($transicao['gate'] === 'ambos_aprovados' && !$this->tipoTalentSelecionado($atendimento)) {
                Resposta::erro('Selecione o tipo do veiculo' . ((int) ($atendimento['exige_carreta'] ?? 0) === 1 ? ' e da carreta' : '') . ' antes de avancar');
            }
            Resposta::erro('Nao foi possivel avancar a etapa agora — documentos pendentes');
        }

        if ($transicao['proxima_etapa'] !== $atendimento['etapa_atual']) {
            $this->atendimentoRn->atualizarEtapa($idAtendimento, $transicao['proxima_etapa']);
        }
        $resposta = ['proxima_tela' => $transicao['proxima_tela'], 'etapa' => $transicao['proxima_etapa']];
        if (in_array($transicao['proxima_etapa'], ['exp_confirmacao', 'rec_confirmacao'], true)) {
            $resposta['dados_confirmacao'] = $this->dadosParaConfirmacao($atendimento);
        }
        Resposta::sucesso($resposta);
    }

    private function dadosParaConfirmacao(array $a): array
    {
        $validade = (string) ($a['cnh_validade'] ?? '');
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $validade, $m)) {
            $validade = $m[3] . '/' . $m[2] . '/' . $m[1];
        }
        $texto = static fn ($v): string => $v === null ? '' : (string) $v;

        $dados = [
            'placa' => $texto($a['placa'] ?? null),
            'motorista_nome' => $texto($a['motorista_nome'] ?? null),
            'motorista_cpf' => $texto($a['motorista_cpf'] ?? null),
            'cnh_validade' => $validade,
            'cnh_numero' => $texto($a['cnh_numero'] ?? null),
            'crlv_ano' => $texto($a['crlv_ano'] ?? null),
            'crlv_uf' => $texto($a['crlv_uf'] ?? null),
            'crlv_rntc' => $texto($a['crlv_rntc'] ?? null),
            'crlv_tipo_veiculo' => $texto($a['crlv_tipo_veiculo'] ?? null),
            'cliente_nome' => $texto($a['cliente_nome'] ?? null),
            'cliente_cnpj' => $texto($a['cliente_cnpj'] ?? null),
        ];

        $diasCnh = $this->documentoRn !== null ? $this->documentoRn->cnhDiasVencidaTolerada((string) ($a['cnh_validade'] ?? '')) : null;
        $dados['cnh_dias_vencida'] = (string) ($diasCnh ?? 0);
        $dados['cnh_tolerancia_dias'] = (string) ($this->documentoRn !== null ? $this->documentoRn->cnhToleranciaDias() : 30);

        if ($this->carretaAtiva()) {
            $dados['exige_carreta'] = (int) ($a['exige_carreta'] ?? 0) === 1 ? '1' : '0';
            $dados['placa_reboque'] = $texto($a['placa_reboque'] ?? null);
            $dados['veiculo_tipo_talent'] = $texto($a['veiculo_tipo_talent'] ?? null);
            $dados['reboque_tipo_talent'] = $texto($a['reboque_tipo_talent'] ?? null);
        }

        if ($this->exigeCrlvReboque($a)) {
            $dados['tipo_veiculo_nome'] = $texto($a['tipo_veiculo_nome'] ?? null);
            $dados['reboque_placa'] = $texto($a['placa_reboque'] ?? null);
            $dados['reboque_uf'] = $texto($a['crlv_reboque_uf'] ?? null);
            $dados['reboque_ano'] = $texto($a['crlv_reboque_ano'] ?? null);
            $dados['reboque_rntc'] = $texto($a['crlv_reboque_rntc'] ?? null);
            $dados['reboque_tipo_veiculo'] = $texto($a['crlv_reboque_tipo_veiculo'] ?? null);
        }

        return $dados;
    }

    public function avancarEtapaExpedicao(array $entrada, int $idTotem): void
    {
        $this->avancarEtapaDocumentos($entrada, $idTotem);
    }

    private function tipoTalentSelecionado(array $atendimento): bool
    {
        if (!$this->carretaAtiva()) {
            return true;
        }
        if (trim((string) ($atendimento['veiculo_tipo_talent'] ?? '')) === '') {
            return false;
        }

        return (int) ($atendimento['exige_carreta'] ?? 0) !== 1
            || trim((string) ($atendimento['reboque_tipo_talent'] ?? '')) !== '';
    }

    private function gateDeTransicaoLiberado(array $atendimento, ?string $gate): bool
    {
        return match ($gate) {
            null => true,
            'upload_cnh', 'upload_crlv' => true,
            'veiculo_escolhido' => !$this->carretaAtiva()
                || ($atendimento['exige_carreta'] ?? null) !== null
                || ($atendimento['id_tipo_veiculo'] ?? null) !== null,
            'ambos_aprovados' => $this->tipoTalentSelecionado($atendimento)
                && $this->documentoRn->cnhAprovada($atendimento) && $this->documentoRn->crlvAprovado($atendimento)
                && (!$this->exigeCrlvReboque($atendimento) || $this->documentoRn->crlvAprovado($atendimento, 'crlv_reboque')),
            default => false,
        };
    }

    private function recusaPreRequisitosCheckin(array $atendimento): ?array
    {
        if ($atendimento['status'] !== 'em_andamento') {
            return ['mensagem' => 'Atendimento nao esta em andamento', 'http' => 400];
        }
        $etapaEsperadaFinalizar = $atendimento['tipo'] === 'expedicao' ? 'exp_confirmacao' : 'rec_confirmacao';
        if ($atendimento['etapa_atual'] !== $etapaEsperadaFinalizar) {
            return ['mensagem' => 'Atendimento nao esta na etapa esperada para finalizar', 'http' => 400];
        }
        if ($this->documentoRn === null || !$this->documentoRn->cnhAprovada($atendimento) || !$this->documentoRn->crlvAprovado($atendimento)
            || ($this->exigeCrlvReboque($atendimento) && !$this->documentoRn->crlvAprovado($atendimento, 'crlv_reboque'))) {
            return ['mensagem' => 'Documentos obrigatorios pendentes/invalidos', 'http' => 400];
        }
        $ausentesFinal = [];
        if (trim((string) ($atendimento['crlv_tipo_veiculo'] ?? '')) === '') {
            $ausentesFinal['crlv_tipo_veiculo'] = 'tipo de veiculo';
        }
        if ($ausentesFinal !== []) {
            return [
                'mensagem' => 'Nao e possivel continuar: preencha ' . implode(', ', array_values($ausentesFinal)),
                'http' => 422,
                'codigo' => 'CONFIRMACAO_INCOMPLETA',
                'dados' => ['campos' => array_keys($ausentesFinal), 'rotulos' => array_values($ausentesFinal)],
            ];
        }

        if (!$this->tipoTalentSelecionado($atendimento)) {
            $faltaVeiculo = trim((string) ($atendimento['veiculo_tipo_talent'] ?? '')) === '';
            $faltaReboque = (int) ($atendimento['exige_carreta'] ?? 0) === 1
                && trim((string) ($atendimento['reboque_tipo_talent'] ?? '')) === '';
            $alvo = match (true) {
                $faltaVeiculo && $faltaReboque => 'o tipo do veiculo e da carreta',
                $faltaReboque => 'o tipo da carreta',
                default => 'o tipo do veiculo',
            };
            return ['mensagem' => 'Selecione ' . $alvo . ' antes de concluir', 'http' => 422];
        }

        if ($this->exigeCrlvReboque($atendimento)
            && \App\Rn\DocumentoRn::placaReboqueIgualCavalo($atendimento['placa_reboque'] ?? null, $atendimento['placa'] ?? null)) {
            return ['mensagem' => \App\Rn\DocumentoRn::MENSAGEM_PLACA_REBOQUE_IGUAL_CAVALO, 'http' => 422];
        }

        return null;
    }

    private function emitirRecusaCheckin(array $recusa): void
    {
        if (isset($recusa['codigo'])) {
            Resposta::erroComDados($recusa['mensagem'], $recusa['codigo'], $recusa['dados'] ?? [], $recusa['http']);
            return;
        }
        Resposta::erro($recusa['mensagem'], $recusa['http']);
    }

    public function finalizar(array $entrada, int $idTotem): void
    {
        $idAtendimento = (int) ($entrada['id_atendimento'] ?? 0);
        $atendimento = $this->buscarAtendimentoDoTotem($idAtendimento, $idTotem);

        if (!in_array($atendimento['tipo'], ['expedicao', 'recebimento'], true)) {
            Resposta::erro('Atendimento nao encontrado', 404);
        }
        $recusaInicial = $this->recusaPreRequisitosCheckin($atendimento);
        if ($recusaInicial !== null) {
            $this->emitirRecusaCheckin($recusaInicial);
            return;
        }

        if ($this->totemDao === null || $this->empresaDao === null) {
            Resposta::erro('Nao foi possivel processar o check-in agora', 500);
        }

        $totemAtual = $this->totemDao->buscarPorId($idTotem);
        $idEmpresa = $totemAtual['id_empresa'] ?? null;
        $empresa = $idEmpresa !== null ? $this->empresaDao->buscarPorId((int) $idEmpresa) : null;

        if ($empresa === null) {
            Resposta::erro('Totem sem empresa/armazem configurado para envio ao Talent', 500);
        }

        $notas = $this->notaDao->listarPorAtendimento($idAtendimento);

        if ($atendimento['tipo'] === 'recebimento') {
            foreach ($notas as $nota) {
                if (trim((string) ($nota['numero_nota'] ?? '')) === '') {
                    Resposta::erro('Existem notas fiscais sem numero definido (NOTAS_SEM_NUMERO)', 422);
                    return;
                }
            }
        } else {
            if (trim((string) ($atendimento['ordem_coleta'] ?? '')) === '') {
                Resposta::erro('Atendimento sem ordem de coleta selecionada', 422);
                return;
            }
        }

        $talentCheckinAtivo = ($_ENV['TALENT_CHECKIN_ATIVO'] ?? '') === 'true';
        if (!$talentCheckinAtivo) {
            Resposta::erro('Envio ao Talent temporariamente desativado (TALENT_CHECKIN_DESATIVADO)', 503);
            return;
        }

        $resultado = $this->talentRn->processarCheckin(
            $atendimento,
            $empresa,
            $notas,
            fn (array $linhaTravada): ?array => $this->recusaPreRequisitosCheckin($linhaTravada)
        );

        switch ($resultado['status']) {
            case 'PRE_REQUISITO_INVALIDO':
                $this->emitirRecusaCheckin($resultado['recusa']);
                return;
            case 'ENVIADO':
            case 'JA_ENVIADO':
                if ($atendimento['tipo'] === 'expedicao') {
                    $this->tentarMarcarOrdemConcluida(
                        $idAtendimento,
                        (string) $atendimento['ordem_coleta'],
                        (string) ($atendimento['cliente_cnpj'] ?? '')
                    );
                }
                $this->tentarEnviarSic($atendimento, $empresa, $notas, $idTotem);
                Resposta::sucesso(['senha' => $resultado['senha'], 'protocolo' => $resultado['protocolo']]);
                return;
            case 'EM_ANDAMENTO':
                Resposta::erro('Seu check-in ja esta sendo processado, aguarde', 409);
                return;
            case 'INDETERMINADO_PENDENTE_MANUAL':
                Resposta::erro('Nao foi possivel confirmar seu check-in — procure um atendente', 500);
                return;
            case 'ERRO_REPROCESSAVEL':
                $categoria = self::categoriaFalhaCheckinParaLog($resultado['erro_categoria'] ?? null);
                error_log('[AtendimentoController] checkin_talent_erro_reprocessavel id_atendimento=' . $idAtendimento . ' categoria=' . $categoria);
                self::registrarFalhaCheckinNoLog('talent_erro_reprocessavel', $idAtendimento, $idTotem, $atendimento['tipo'], $categoria);
                $textoFalha = self::textoFalhaCheckin($categoria);
                $mensagemApi = $resultado['mensagem_api'] ?? null;
                if (is_string($mensagemApi) && $mensagemApi !== '') {
                    Resposta::erroComDadosSemCodigo($textoFalha, ['mensagem_api' => $mensagemApi], 202);
                    return;
                }
                Resposta::erro($textoFalha, 202);
                return;
            case 'SEM_REGISTRO_CANCELADO':
                error_log('[AtendimentoController] checkin_talent_sem_registro_cancelado id_atendimento=' . $idAtendimento . ' categoria=resposta_ilegivel');
                self::registrarFalhaCheckinNoLog('talent_indeterminado', $idAtendimento, $idTotem, $atendimento['tipo'], 'resposta_ilegivel');
                LogMotivo::atendimentoEncerrado($atendimento, 'talent_sem_registro');
                $this->quarentenarFotosDasNotas($idAtendimento, $atendimento);
                Resposta::erroComDados(
                    'Nao foi possivel concluir seu check-in. Dirija-se ao guiche da portaria.',
                    'TALENT_SEM_REGISTRO',
                    ['acao' => 'guiche_portaria', 'tentar_novamente' => false],
                    422
                );
                return;
            case 'SEM_REGISTRO_NAO_APLICADO':
                self::registrarFalhaCheckinNoLog('talent_indeterminado', $idAtendimento, $idTotem, $atendimento['tipo'], 'resposta_ilegivel');
                Resposta::erroComDados(
                    'Nao foi possivel concluir seu check-in. Dirija-se ao guiche da portaria.',
                    'TALENT_SEM_REGISTRO',
                    ['acao' => 'guiche_portaria', 'tentar_novamente' => false],
                    422
                );
                return;
            case 'ENVIO_INDETERMINADO':
                self::registrarFalhaCheckinNoLog('talent_indeterminado', $idAtendimento, $idTotem, $atendimento['tipo'], self::categoriaFalhaCheckinParaLog($resultado['erro_categoria'] ?? null));
                Resposta::erro('Nao foi possivel confirmar seu check-in — procure um atendente', 500);
                return;
            default:
                Resposta::erro('Nao foi possivel processar o check-in agora', 500);
        }
    }

    private function tentarEnviarSic(array $atendimento, array $empresa, array $notas, int $idTotem): void
    {
        if ($this->sicRn === null) {
            return;
        }

        try {
            $this->sicRn->enviarAposTalent($atendimento, $empresa, $notas, $idTotem);
        } catch (\Throwable $e) {
            error_log('[AtendimentoController] sic_envio_excecao id_atendimento=' . (int) ($atendimento['id_atendimento'] ?? 0) . ' classe=' . preg_replace('/[^A-Za-z0-9_\\\\]/', '', get_class($e)));
        }
    }

    private static function registrarFalhaCheckinNoLog(string $categoriaLog, int $idAtendimento, int $idTotem, string $tipo, string $categoriaErro): void
    {
        $ctx = ['id_atendimento' => $idAtendimento, 'id_totem' => $idTotem, 'tipo' => $tipo];
        if (in_array($categoriaErro, LogCatalogo::CATEGORIAS_ERRO_TALENT, true)) {
            $ctx['categoria_erro'] = $categoriaErro;
        }
        LogSistema::registrar($categoriaLog, $ctx);
    }

    private static function categoriaFalhaCheckinParaLog(mixed $categoria): string
    {
        if (is_string($categoria)
            && ($categoria === 'erro_montagem_payload' || in_array($categoria, \App\Rn\TalentClientException::CATEGORIAS_VALIDAS, true))) {
            return $categoria;
        }
        return 'erro_desconhecido';
    }

    private static function textoFalhaCheckin(string $categoria): string
    {
        switch ($categoria) {
            case 'timeout':
            case 'erro_indeterminado':
            case 'erro_conexao':
                return 'O sistema Talent esta fora do ar ou nao respondeu, e o check-in nao foi concluido. Chame o atendimento.';
            case 'erro_servidor':
                return 'O sistema Talent informou um erro interno e o check-in nao foi concluido. Chame o atendimento.';
            default:
                return 'Nao foi possivel concluir o check-in. Chame o atendimento.';
        }
    }

    public function cancelar(array $entrada, int $idTotem): void
    {
        $idAtendimento = (int) ($entrada['id_atendimento'] ?? 0);
        $atendimento = $this->buscarAtendimentoDoTotem($idAtendimento, $idTotem);

        if (LogMotivo::origemCancelamento($entrada['origem'] ?? null) === 'voltar_inicio') {
            $resultado = $this->atendimentoRn->cancelarVoltarInicio($idAtendimento);

            if ($resultado === 'concluido') {
                Resposta::erro('Atendimento ja concluido, nao pode mais ser cancelado', 409);
                return;
            }
            if ($resultado === 'protegido') {
                Resposta::sucesso(['ok' => true, 'cancelado' => false]);
                return;
            }
            if ($resultado === 'cancelado' && ($atendimento['status'] ?? null) === 'em_andamento') {
                LogMotivo::atendimentoEncerrado($atendimento, 'voltar_inicio');
            }

            $this->quarentenarFotosDasNotas($idAtendimento, $atendimento);

            Resposta::sucesso(['ok' => true]);
            return;
        }

        if (!$this->atendimentoRn->cancelar($idAtendimento)) {
            Resposta::erro('Atendimento ja concluido, nao pode mais ser cancelado', 409);
            return;
        }

        if (($atendimento['status'] ?? null) === 'em_andamento') {
            LogMotivo::atendimentoEncerrado($atendimento, LogMotivo::origemCancelamento($entrada['origem'] ?? null));
        }

        $this->quarentenarFotosDasNotas($idAtendimento, $atendimento);

        Resposta::sucesso(['ok' => true]);
    }

    private static function finalDigitoParaLog(mixed $placa): array
    {
        $final = Placa::digitoFinal($placa);

        return $final === null ? [] : ['final_digito' => (int) $final];
    }

    private function quarentenarFotosDasNotas(int $idAtendimento, array $atendimento): void
    {
        try {
            $notas = $this->notaDao->listarPorAtendimento($idAtendimento);
            $storage = $this->notaArquivoStorage();
            $falhas = 0;

            foreach ($notas as $nota) {
                $caminho = $storage->caminhoDoArquivo($atendimento['pasta_documentos'] ?? null, $nota['arquivo'] ?? null);
                if ($caminho === null) {
                    $falhas++;
                    continue;
                }

                try {
                    $storage->quarentenar($caminho, (int) $nota['id_nota']);
                } catch (\Throwable $e) {
                    $falhas++;
                }
            }

            if ($falhas > 0) {
                error_log("cancelar: falha ao mover foto(s) de nota para a quarentena (id_atendimento={$idAtendimento} falhas={$falhas})");
            }
        } catch (\Throwable $e) {
            error_log('cancelar: falha ao quarentenar as fotos das notas [' . get_class($e) . '] id_atendimento=' . $idAtendimento);
        }
    }

    private function tentarMarcarOrdemConcluida(int $idAtendimento, string $numeroOrdemColeta, string $cnpjCliente = ''): void
    {
        $cnpjCliente = \App\Dao\OrdemColetaDao::normalizarCnpj($cnpjCliente);

        if ($this->ordemColetaClient === null || $this->ordemColetaPendenteBaixaDao === null) {
            error_log("finalizar: OrdemColetaClient/OrdemColetaPendenteBaixaDao nao injetados — pendencia de baixa nao registrada para id_atendimento={$idAtendimento}");
            LogSistema::registrar('oc_baixa_falhou', ['id_atendimento' => $idAtendimento, 'motivo' => 'config_ausente']);
            return;
        }

        $statusAtual = null;
        if ($cnpjCliente === '') {
            error_log("finalizar: atendimento sem CNPJ do cliente, baixa da ordem de coleta NAO tentada (id_atendimento={$idAtendimento})");
        } else {
            try {
                $ok = $this->ordemColetaClient->marcarConcluida($cnpjCliente, $numeroOrdemColeta);
            } catch (\Throwable $e) {
                $ok = false;
            }

            if ($ok === true) {
                return;
            }

            try {
                $statusAtual = $this->ordemColetaClient->statusAtual($cnpjCliente, $numeroOrdemColeta);
            } catch (\Throwable $e) {
                $statusAtual = null;
            }
        }

        if ($statusAtual === 'INATIVA') {
            error_log("finalizar: ordem de coleta ja estava INATIVA (idempotente, nada a fazer) para id_atendimento={$idAtendimento}");
            return;
        }

        try {
            $this->ordemColetaPendenteBaixaDao->registrar($idAtendimento, $numeroOrdemColeta);
            error_log("finalizar: baixa da ordem de coleta pendente, registrada para reconciliacao manual (id_atendimento={$idAtendimento})");
            LogSistema::registrar('oc_baixa_falhou', ['id_atendimento' => $idAtendimento, 'motivo' => 'baixa_pendente']);
        } catch (\Throwable $e) {
            error_log("finalizar: falha ao registrar pendencia de baixa de ordem de coleta (id_atendimento={$idAtendimento})");
            LogSistema::registrar('oc_baixa_falhou', ['id_atendimento' => $idAtendimento, 'excecao' => $e, 'motivo' => 'pendencia_nao_registrada']);
        }
    }

    private function buscarAtendimentoDoTotem(int $idAtendimento, int $idTotem): array
    {
        $atendimento = $this->atendimentoRn->buscar($idAtendimento);
        if (!$atendimento || (int) $atendimento['id_totem'] !== $idTotem) {
            Resposta::erro('Atendimento nao encontrado', 404);
        }

        return $atendimento;
    }
}
