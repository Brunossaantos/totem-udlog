<?php

/**
 * Suite QA do numero da CNH (tb_atendimento.cnh_numero) e do envio ao Talent
 * (motorista.nrCNH e motorista.validadeCNH):
 *   1. Util\CnhNumero (so digitos, 1 a 20; vazio = sem valor; invalido descartado; ISO -> dd/mm/aaaa);
 *   2. preencher-manual (Expedicao e Recebimento) com e sem numero; invalido reprova sem gravar; guarda 409 do VIO;
 *   3. leitura VIO com e sem "No Registro" (ausente/invalido/tipo estranho nao reprova e fica NULL);
 *   4. confirmacao (salvar-etapa): editar, manter, limpar, invalido = 422 sem gravar, vazio nao bloqueia;
 *      dados_confirmacao expoe cnh_numero; editar so o numero nao rebaixa a origem VIO;
 *   5. payload (montarPayload e envio ao MOCK LOCAL do Talent): nrCNH string so com valor, validadeCNH
 *      dd/mm/aaaa so se valida, nunca null/'', ajudantes inalterados;
 *   6. LGPD: o numero nunca aparece em tb_log_sistema, log de erros do CGI, storage nem no codigo de log.
 *
 * SEGURANCA: banco qa_ descartavel + storage temporario; VIO FALSO por factory; Talent = php -S local
 * (127.0.0.1); prepend fail-closed. Nunca toca em udlog_totem nem chama o Talent/VIO reais.
 * Uso: php tests/manual/teste_cnh_numero_talent.php
 */

require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;
use App\Dao\AtendimentoNotaDao;
use App\Dao\EmpresaDao;
use App\Rn\TalentClient;
use App\Rn\TalentRn;
use Util\CnhNumero;

$amb = null;
$mock = null;
try {
    $amb = carAmbiente('cnh_numero');
    $pdo = $amb['pdo'];
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $dao = new AtendimentoDao($pdo);
    $dados = static fn (array $r): array => is_array($r['json']['dados'] ?? null) ? $r['json']['dados'] : [];
    $seq = 0;
    $SENTINELA = '98765432109';
    $INVALIDO = 'ABC' . $SENTINELA;
    $novo = static function (string $tipo = 'expedicao', string $etapa = '', array $extra = []) use ($amb, &$seq): array {
        $seq++;
        $etapa = $etapa !== '' ? $etapa : ($tipo === 'expedicao' ? 'exp_cnh' : 'rec_cnh');

        return carAtendimento($amb, $tipo, $etapa, 'CNH' . $seq . 'A' . str_pad((string) $seq, 2, '0', STR_PAD_LEFT), $extra);
    };

    // ============================================================
    hdSecao('1. Util\\CnhNumero');
    // ============================================================
    foreach (['1' => '1', '12345678901' => '12345678901', '00123456789' => '00123456789', str_repeat('9', 20) => str_repeat('9', 20), '  4455  ' => '4455'] as $in => $out) {
        carAfirmar('normalizar(' . var_export((string) $in, true) . ') = ' . var_export($out, true), CnhNumero::normalizar((string) $in) === $out);
    }
    carAfirmar('normalizar(int 12345) = "12345" (string)', CnhNumero::normalizar(12345) === '12345');
    foreach ([null, '', '   '] as $vazio) {
        $a = CnhNumero::analisar($vazio);
        carAfirmar('vazio ' . var_export($vazio, true) . ' = sem valor E valido (nao bloqueia)', $a['valor'] === null && $a['valido'] === true);
    }
    foreach (['ABC', '123 456', '12-34', '12.34', '1e5', '-1', str_repeat('9', 21), '１２３', "123\n456"] as $ruim) {
        $a = CnhNumero::analisar($ruim);
        carAfirmar('invalido ' . var_export($ruim, true) . ' = descartado (valor null, valido false)', $a['valor'] === null && $a['valido'] === false);
    }
    foreach ([['x'], 1.5, true, new stdClass()] as $tipoRuim) {
        carAfirmar('tipo ' . get_debug_type($tipoRuim) . ' = descartado', CnhNumero::analisar($tipoRuim) === ['valor' => null, 'valido' => false]);
    }
    carAfirmar('validadeParaBr: 2030-01-05 -> 05/01/2030', CnhNumero::validadeParaBr('2030-01-05') === '05/01/2030');
    carAfirmar('validadeParaBr aceita DATETIME', CnhNumero::validadeParaBr('2030-01-05 00:00:00') === '05/01/2030');
    foreach ([null, '', '0000-00-00', '2030-02-31', '2030-13-01', '05/01/2030', 'abc', 20300105] as $ruim) {
        carAfirmar('validadeParaBr(' . var_export($ruim, true) . ') = null (omitida)', CnhNumero::validadeParaBr($ruim) === null);
    }

    // ============================================================
    hdSecao('2. preencher-manual (Expedicao e Recebimento)');
    // ============================================================
    $manual = static fn (array $at, mixed $numero, bool $enviarChave = true): array => carDoc($amb, 'preencher-manual', ['id_atendimento' => $at['id'], 'tipo' => 'cnh', 'nome' => 'JOAO DA SILVA', 'cpf' => '11144477735', 'validade' => '31/12/2035'] + ($enviarChave ? ['numero_cnh' => $numero] : []));
    foreach (['expedicao', 'recebimento'] as $tipo) {
        $at = $novo($tipo);
        $r = $manual($at, $SENTINELA);
        $row = carRow($amb, $at['id']);
        carAfirmar("{$tipo}: com numero -> aprovada e cnh_numero gravado, origem MANUAL", ($dados($r)['pode_avancar'] ?? null) === true && $row['cnh_numero'] === $SENTINELA && $row['cnh_origem_validacao'] === 'MANUAL');
        carAfirmar("{$tipo}: a resposta nao devolve o numero", !str_contains($r['corpo'], $SENTINELA));

        $at = $novo($tipo);
        $r = $manual($at, '', false);
        $row = carRow($amb, $at['id']);
        carAfirmar("{$tipo}: sem a chave numero_cnh -> aprovada e cnh_numero NULL", ($dados($r)['pode_avancar'] ?? null) === true && $row['cnh_numero'] === null);

        foreach (['', '   ', null] as $vazio) {
            $at = $novo($tipo);
            $r = $manual($at, $vazio);
            carAfirmar("{$tipo}: numero " . var_export($vazio, true) . ' -> aceito e NULL', ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $at['id'])['cnh_numero'] === null);
        }

        $at = $novo($tipo);
        $manual($at, '00012345678');
        carAfirmar("{$tipo}: zeros a esquerda preservados (string)", carRow($amb, $at['id'])['cnh_numero'] === '00012345678');

        $at = $novo($tipo);
        $r = $manual($at, str_repeat('7', 20));
        carAfirmar("{$tipo}: 20 digitos aceito", ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $at['id'])['cnh_numero'] === str_repeat('7', 20));

        $at = $novo($tipo);
        $r = $manual($at, 12345);
        carAfirmar("{$tipo}: numero JSON inteiro 12345 aceito como '12345'", ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $at['id'])['cnh_numero'] === '12345');

        foreach ([str_repeat('7', 21), $INVALIDO, '123 456', '12-34', ['1'], 1.5, true] as $ruim) {
            $at = $novo($tipo);
            $r = $manual($at, $ruim);
            $row = carRow($amb, $at['id']);
            carAfirmar("{$tipo}: invalido " . (is_string($ruim) ? 'string(' . strlen($ruim) . ')' : get_debug_type($ruim)) . ' -> reprovado, nada gravado',
                $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === false && $row['cnh_numero'] === null && $row['cnh_origem_validacao'] === 'NAO_VALIDADO' && $row['motorista_cpf'] === null);
            carAfirmar("{$tipo}: invalido -> mensagem fixa, sem ecoar o valor", str_contains((string) ($dados($r)['motivo'] ?? ''), 'Numero da CNH') && !str_contains($r['corpo'], 'ABC'));
        }
    }

    $at = $novo('expedicao', 'exp_cnh', [
        'motorista_nome' => 'MOTORISTA VIO', 'motorista_cpf' => '52998224725', 'cnh_validade' => '2035-12-31', 'cnh_numero' => '11111111111',
        'cnh_origem_validacao' => 'VIO_API_BR', 'cnh_status_processamento' => 'CONCLUIDO',
    ]);
    $r = $manual($at, $SENTINELA);
    $row = carRow($amb, $at['id']);
    carAfirmar('guarda: CNH ja aprovada pelo VIO -> 409 e cnh_numero NAO e sobrescrito', $r['status'] === 409 && $row['cnh_numero'] === '11111111111' && $row['motorista_nome'] === 'MOTORISTA VIO');

    // ============================================================
    hdSecao('3. leitura VIO com e sem "No Registro"');
    // ============================================================
    $vio = static fn (array $extra): array => [
        'ok' => true, 'estado_leitura' => 'completed', 'qr_type' => 'vio',
        'dados_leitura' => ['Nome' => 'JOAO DA SILVA', 'CPF' => '52998224725', 'Validade' => '2035-12-31'] + $extra,
        'comparacao' => ['status' => 'pending', 'summary' => ['reliable' => false, 'mismatched' => 99]],
    ];
    $ler = static function (array $extra, array $atExtra = []) use ($amb, $novo, $vio): array {
        $at = $novo('expedicao', 'exp_cnh', $atExtra);
        carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $at['id'], 'tipo' => 'cnh'], null);
        $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $at['id'], 'tipo' => 'cnh'], $vio($extra));

        return ['r' => $r, 'row' => carRow($amb, $at['id']), 'id' => $at['id']];
    };
    $casos = [
        'com "No Registro" valido' => [['No Registro' => $SENTINELA], $SENTINELA],
        'zeros a esquerda preservados' => [['No Registro' => '04123456789'], '04123456789'],
        'com espacos nas pontas' => [['No Registro' => '  123456789  '], '123456789'],
        'numero JSON inteiro' => [['No Registro' => 12345678901], '12345678901'],
        'AUSENTE na resposta' => [[], null],
        'null' => [['No Registro' => null], null],
        'vazio' => [['No Registro' => ''], null],
        'com letras (descartado)' => [['No Registro' => $INVALIDO], null],
        'com pontuacao (descartado)' => [['No Registro' => '123.456.789-01'], null],
        'mais de 20 digitos (descartado)' => [['No Registro' => str_repeat('5', 21)], null],
        'tipo array (descartado)' => [['No Registro' => ['1']], null],
        'tipo objeto/booleano (descartado)' => [['No Registro' => true], null],
    ];
    foreach ($casos as $nome => [$extra, $esperado]) {
        $x = $ler($extra);
        $d = $dados($x['r']);
        carAfirmar("VIO {$nome}: aprovada (nunca reprova por causa do numero) e cnh_numero = " . var_export($esperado, true),
            ($d['pode_avancar'] ?? null) === true && $x['row']['cnh_origem_validacao'] === 'VIO_API_BR' && $x['row']['cnh_numero'] === $esperado && $x['row']['motorista_cpf'] === '52998224725');
    }
    $x = $ler(['No Registro' => $SENTINELA]);
    carAfirmar('VIO: a resposta da rota nao devolve o numero', !str_contains($x['r']['corpo'], $SENTINELA));
    $x = $ler([], ['cnh_numero' => '22222222222']);
    carAfirmar('VIO sem "No Registro" em NOVA leitura limpa o numero antigo (a leitura vigente manda)', $x['row']['cnh_numero'] === null);

    // ============================================================
    hdSecao('4. confirmacao (salvar-etapa) e dados_confirmacao');
    // ============================================================
    $envConf = ['VEICULO_CARRETA_ATIVO' => 'false', 'CRLV_VALIDA_EXERCICIO' => 'false'];
    $conf = static fn (array $extra = []): array => $extra + ['motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'cnh_validade' => '31/12/2035', 'crlv_ano' => 2026, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO'];
    $confirmar = static fn (array $at, array $d) => carAt($amb, 'salvar-etapa', ['id_atendimento' => $at['id'], 'etapa' => 'confirmacao', 'dados' => $d], $envConf);
    foreach (['expedicao', 'recebimento'] as $tipo) {
        $etapa = $tipo === 'expedicao' ? 'exp_confirmacao' : 'rec_confirmacao';
        $base = $tipo === 'expedicao' ? ['ordem_coleta' => 'OC-X'] : ['cliente_nome' => 'CLIENTE QA'];
        $mk = static fn (?string $numero) => $novo($tipo, $etapa, $base + ['cnh_numero' => $numero, 'cnh_origem_validacao' => 'MANUAL']);

        $at = $mk(null);
        $r = $confirmar($at, $conf(['cnh_numero' => $SENTINELA]));
        carAfirmar("{$tipo}: faltava -> digitado na confirmacao e gravado", $r['status'] === 200 && carRow($amb, $at['id'])['cnh_numero'] === $SENTINELA);

        $at = $mk('11111111111');
        $r = $confirmar($at, $conf(['cnh_numero' => '22222222222']));
        carAfirmar("{$tipo}: existente -> editado na confirmacao", $r['status'] === 200 && carRow($amb, $at['id'])['cnh_numero'] === '22222222222');

        $at = $mk('11111111111');
        $r = $confirmar($at, $conf());
        carAfirmar("{$tipo}: chave ausente no corpo -> numero existente PRESERVADO", $r['status'] === 200 && carRow($amb, $at['id'])['cnh_numero'] === '11111111111');

        $at = $mk('11111111111');
        $r = $confirmar($at, $conf(['cnh_numero' => '']));
        carAfirmar("{$tipo}: vazio -> NAO bloqueia a confirmacao e limpa para NULL", $r['status'] === 200 && carRow($amb, $at['id'])['cnh_numero'] === null);

        $at = $mk(null);
        $r = $confirmar($at, $conf(['cnh_numero' => '   ']));
        carAfirmar("{$tipo}: so espacos -> NAO bloqueia", $r['status'] === 200 && carRow($amb, $at['id'])['cnh_numero'] === null);

        foreach ([$INVALIDO, str_repeat('3', 21), '12 34', ['1']] as $ruim) {
            $at = $mk('11111111111');
            $antes = carRow($amb, $at['id']);
            $r = $confirmar($at, $conf(['cnh_numero' => $ruim]));
            $campos = $r['json']['dados']['campos'] ?? [];
            carAfirmar("{$tipo}: invalido " . (is_string($ruim) ? 'string(' . strlen($ruim) . ')' : 'array') . ' -> 422 CONFIRMACAO_INCOMPLETA (cnh_numero), nada gravado',
                $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CONFIRMACAO_INCOMPLETA' && in_array('cnh_numero', $campos, true) && carRow($amb, $at['id']) === $antes);
            carAfirmar("{$tipo}: invalido -> a mensagem nao ecoa o valor digitado", !str_contains($r['corpo'], 'ABC'));
        }
    }

    // editar so o numero nao rebaixa a origem VIO
    $at = $novo('expedicao', 'exp_confirmacao', [
        'ordem_coleta' => 'OC-X', 'motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'cnh_validade' => '2035-12-31',
        'cnh_origem_validacao' => 'VIO_API_BR', 'cnh_status_revisao' => 'OK', 'cnh_snapshot_nome' => 'JOAO DA SILVA', 'cnh_snapshot_cpf' => '11144477735', 'cnh_snapshot_validade' => '2035-12-31',
        'cnh_numero' => '11111111111',
    ]);
    $r = $confirmar($at, $conf(['cnh_numero' => '33333333333']));
    $row = carRow($amb, $at['id']);
    carAfirmar('editar so o numero: origem continua VIO_API_BR/OK (numero nao entra no snapshot nem rebaixa)', $r['status'] === 200 && $row['cnh_numero'] === '33333333333' && $row['cnh_origem_validacao'] === 'VIO_API_BR' && $row['cnh_status_revisao'] === 'OK');

    // dados_confirmacao expoe cnh_numero
    $at = $novo('expedicao', 'exp_confirmacao', [
        'ordem_coleta' => 'OC-X', 'motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'cnh_validade' => '2035-12-31',
        'cnh_origem_validacao' => 'MANUAL', 'cnh_numero' => '00555',
        'crlv_origem_validacao' => 'MANUAL', 'crlv_ano' => 2026, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO',
    ]);
    $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $at['id']], $envConf);
    $dc = $r['json']['dados']['dados_confirmacao'] ?? null;
    carAfirmar('dados_confirmacao devolve cnh_numero como string (zeros preservados)', $r['status'] === 200 && is_array($dc) && ($dc['cnh_numero'] ?? null) === '00555');
    $pdo->prepare('UPDATE tb_atendimento SET cnh_numero = NULL WHERE id_atendimento = :i')->execute(['i' => $at['id']]);
    $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $at['id']], $envConf);
    carAfirmar('dados_confirmacao sem numero devolve "" (nunca null)', ($r['json']['dados']['dados_confirmacao']['cnh_numero'] ?? null) === '');

    // ============================================================
    hdSecao('5. payload Talent: nrCNH e validadeCNH');
    // ============================================================
    $empresa = (new EmpresaDao($pdo))->buscarPorId(1);
    $rn = new TalentRn(new TalentClient('', ''), $dao, $amb['storage'], null, null);
    $montar = static function (TalentRn $r, array $at, array $notas = []) use ($empresa): array {
        $m = new ReflectionMethod(TalentRn::class, 'montarPayload');
        $m->setAccessible(true);

        return $m->invoke($r, $at, $notas, $empresa);
    };
    $_ENV['VEICULO_CARRETA_ATIVO'] = 'false';
    $_ENV['TALENT_ENVIAR_PESAGEM_PERNOITE'] = 'false';
    $fix = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'PAY9A99', '11222333000181', 'SP', true, '12345678', 'CAMINHAO', 'OC-CNH-1');
    $id = $fix['id_atendimento'];
    $set = static function (array $campos) use ($pdo, $dao, $id): array {
        $sets = [];
        foreach (array_keys($campos) as $c) {
            $sets[] = "`{$c}` = :{$c}";
        }
        $pdo->prepare('UPDATE tb_atendimento SET ' . implode(',', $sets) . ' WHERE id_atendimento = :id')->execute($campos + ['id' => $id]);

        return $dao->buscarPorId($id);
    };
    $semVazios = static function (array $m): bool {
        foreach ($m as $v) {
            if ($v === null || $v === '') {
                return false;
            }
        }

        return true;
    };

    $at = $set(['cnh_numero' => '04123456789', 'cnh_validade' => '2030-01-05']);
    $p = $montar($rn, $at);
    carAfirmar('motorista com numero e validade: chaves = cpf, nome, nrCNH, validadeCNH', array_keys($p['motorista']) === ['cpf', 'nome', 'nrCNH', 'validadeCNH']);
    carAfirmar('nrCNH e STRING e preserva zeros a esquerda', $p['motorista']['nrCNH'] === '04123456789');
    carAfirmar('validadeCNH = 05/01/2030 (dd/mm/aaaa)', $p['motorista']['validadeCNH'] === '05/01/2030' && preg_match('#\A\d{2}/\d{2}/\d{4}\z#', $p['motorista']['validadeCNH']) === 1);
    carAfirmar('cpf/nome do motorista inalterados', $p['motorista']['cpf'] === '11144477735' && $p['motorista']['nome'] === 'MOTORISTA TESTE');
    carAfirmar('JSON: "nrCNH":"04123456789" viaja como string', str_contains((string) json_encode($p), '"nrCNH":"04123456789"'));
    carAfirmar('motorista sem null/vazio e payload sem ":null"', $semVazios($p['motorista']) && !str_contains((string) json_encode($p), ':null'));

    $at = $set(['cnh_numero' => null]);
    $p = $montar($rn, $at);
    carAfirmar('sem numero: nrCNH AUSENTE (nem null nem ""), validadeCNH presente', !array_key_exists('nrCNH', $p['motorista']) && ($p['motorista']['validadeCNH'] ?? null) === '05/01/2030' && array_keys($p['motorista']) === ['cpf', 'nome', 'validadeCNH']);
    foreach ([$INVALIDO, str_repeat('4', 21), '12 34', '', ' '] as $ruim) {
        $at = array_replace($dao->buscarPorId($id), ['cnh_numero' => $ruim]);
        $p = $montar($rn, $at);
        carAfirmar('numero invalido no atendimento (' . strlen($ruim) . ' chars): nrCNH omitido, envio nao quebra', !array_key_exists('nrCNH', $p['motorista']) && $semVazios($p['motorista']));
    }
    $at = $set(['cnh_numero' => '123']);
    $at['cnh_validade'] = null;
    $p = $montar($rn, $at);
    carAfirmar('validade NULL: validadeCNH omitida, nrCNH mantido', !array_key_exists('validadeCNH', $p['motorista']) && ($p['motorista']['nrCNH'] ?? null) === '123');
    foreach (['0000-00-00', '2030-02-31', '', 'lixo', '31/12/2030'] as $ruimData) {
        $at2 = array_replace($at, ['cnh_validade' => $ruimData]);
        $p = $montar($rn, $at2);
        carAfirmar('validade invalida ' . var_export($ruimData, true) . ': validadeCNH omitida (sem null/"")', !array_key_exists('validadeCNH', $p['motorista']) && $semVazios($p['motorista']));
    }
    $at = $set(['cnh_validade' => '2031-12-09', 'cnh_numero' => null, 'possui_ajudante' => 1, 'ajudante_nome' => 'AJUDANTE TESTE', 'ajudante_cpf' => '52998224725']);
    $p = $montar($rn, $at);
    carAfirmar('ajudantes INALTERADO: so cpf e nome (sem nrCNH/validadeCNH)', ($p['ajudantes'] ?? null) === [['cpf' => '52998224725', 'nome' => 'AJUDANTE TESTE']]);
    carAfirmar('validade 2031-12-09 -> 09/12/2031', $p['motorista']['validadeCNH'] === '09/12/2031');
    $set(['possui_ajudante' => 0, 'ajudante_nome' => null, 'ajudante_cpf' => null]);

    // recebimento
    $fixR = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'recebimento', 'PAY8A88', '11222333000181', 'SP', true, '12345678', 'CAMINHAO');
    $pdo->prepare('UPDATE tb_atendimento SET cnh_numero = :n WHERE id_atendimento = :i')->execute(['n' => '777', 'i' => $fixR['id_atendimento']]);
    $notaDao = new AtendimentoNotaDao($pdo);
    talentInserirNotaComNumero($notaDao, $fixR['id_atendimento'], 1, '789');
    $pR = $montar($rn, $dao->buscarPorId($fixR['id_atendimento']), $notaDao->listarPorAtendimento($fixR['id_atendimento']));
    carAfirmar('recebimento: nrCNH e validadeCNH tambem no payload', ($pR['motorista']['nrCNH'] ?? null) === '777' && ($pR['motorista']['validadeCNH'] ?? null) === '01/01/2030');

    // envio ao MOCK LOCAL (TalentClient real -> php -S 127.0.0.1)
    $mock = carIniciarTalentCaptura($amb);
    carAfirmar('mock local do Talent no ar (127.0.0.1)', $mock !== null);
    if ($mock !== null) {
        $rnMock = new TalentRn(new TalentClient($mock['url'], 'chave-falsa'), $dao, $amb['storage'], null, null);
        $at = $set(['cnh_numero' => $SENTINELA, 'cnh_validade' => '2032-03-04']);
        $res = $rnMock->processarCheckin($at, $empresa, []);
        $cap = carTalentCapturas($mock);
        carAfirmar('processarCheckin com numero -> ENVIADO e 1 requisicao ao mock', ($res['status'] ?? null) === 'ENVIADO' && count($cap) === 1);
        carAfirmar('corpo recebido: motorista = {cpf, nome, nrCNH (string), validadeCNH 04/03/2032}', ($cap[0]['motorista'] ?? null) === ['cpf' => '11144477735', 'nome' => 'MOTORISTA TESTE', 'nrCNH' => $SENTINELA, 'validadeCNH' => '04/03/2032']);

        $fix3 = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'PAY7A77', '11222333000181', 'SP', true, '12345678', 'CAMINHAO', 'OC-CNH-3');
        $res3 = $rnMock->processarCheckin($dao->buscarPorId($fix3['id_atendimento']), $empresa, []);
        $cap = carTalentCapturas($mock);
        carAfirmar('processarCheckin SEM numero -> ENVIADO e corpo sem nrCNH (com validadeCNH)', ($res3['status'] ?? null) === 'ENVIADO' && count($cap) === 2 && array_keys($cap[1]['motorista'] ?? []) === ['cpf', 'nome', 'validadeCNH']);
        $linhaCrua = (string) file_get_contents($mock['capturas']);
        carAfirmar('corpo cru recebido nao contem nrCNH quando nao ha numero', substr_count($linhaCrua, 'nrCNH') === 1);

        // rota finalizar REAL (CGI) contra o mock, com o numero vindo do banco
        $amb['talent_url'] = $mock['url'];
        $fix4 = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'PAY6A66', '11222333000181', 'SP', true, '12345678', 'CAMINHAO', 'OC-CNH-4');
        $pdo->prepare('UPDATE tb_atendimento SET cnh_numero = :n WHERE id_atendimento = :i')->execute(['n' => '5550001112', 'i' => $fix4['id_atendimento']]);
        $antes = count(carTalentCapturas($mock));
        $rf = carAt($amb, 'finalizar', ['id_atendimento' => $fix4['id_atendimento']], ['TALENT_CHECKIN_ATIVO' => 'true', 'VEICULO_CARRETA_ATIVO' => 'false', 'TALENT_ENVIAR_PESAGEM_PERNOITE' => 'false']);
        $cap = carTalentCapturas($mock);
        carAfirmar('finalizar (rota real, TALENT_CHECKIN_ATIVO=true so contra o mock local) -> 1 requisicao nova com nrCNH do banco', count($cap) === $antes + 1 && (($cap[$antes]['motorista']['nrCNH'] ?? null) === '5550001112'));
        carAfirmar('finalizar: a resposta ao totem nao devolve o numero', !str_contains($rf['corpo'], '5550001112'));
    }

    // ============================================================
    hdSecao('6. LGPD: o numero nunca vai para log');
    // ============================================================
    $logs = (string) json_encode($pdo->query('SELECT * FROM tb_log_sistema')->fetchAll(PDO::FETCH_ASSOC));
    foreach ([$SENTINELA, '5550001112', '04123456789', '11111111111', '22222222222', '33333333333', $INVALIDO, '00012345678', '00555'] as $valor) {
        carAfirmar('tb_log_sistema nao contem ' . substr($valor, 0, 3) . '... (' . strlen($valor) . ' chars)', !str_contains($logs, $valor));
    }
    $qtdReprovadoLog = (int) $pdo->query("SELECT COUNT(*) FROM tb_log_sistema WHERE categoria = 'documento_reprovado'")->fetchColumn();
    carAfirmar('reprovacao por numero invalido GEROU log de motivo (sem o valor)', $qtdReprovadoLog >= 1);
    $cgi = $amb['tmp'] . DIRECTORY_SEPARATOR . 'cgi_erros.log';
    $textoCgi = is_file($cgi) ? (string) file_get_contents($cgi) : '';
    carAfirmar('log de erros do PHP/CGI nao contem o numero', !str_contains($textoCgi, $SENTINELA) && !str_contains($textoCgi, '5550001112'));
    $achou = false;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($amb['storage'], FilesystemIterator::SKIP_DOTS));
    foreach ($it as $arq) {
        if ($arq->isFile() && preg_match('/\.(log|txt|json)\z/i', $arq->getFilename()) === 1 && str_contains((string) file_get_contents($arq->getPathname()), $SENTINELA)) {
            $achou = true;
        }
    }
    carAfirmar('storage (logs/txt/json) nao contem o numero', !$achou);

    $raiz = dirname(__DIR__, 2);
    $violacoes = [];
    $arquivos = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz . '/app', FilesystemIterator::SKIP_DOTS));
    $arquivos = array_merge(iterator_to_array($arquivos, false), glob($raiz . '/util/*.php') ?: []);
    foreach ($arquivos as $arq) {
        $caminho = is_string($arq) ? $arq : $arq->getPathname();
        if (substr($caminho, -4) !== '.php') {
            continue;
        }
        foreach (file($caminho) as $n => $linha) {
            if (preg_match('/(LogSistema::|LogMotivo::|error_log\(|Log::|->registrar\()/', $linha) === 1 && preg_match('/cnh_numero|CnhNumero|numero_cnh|nrCNH|cnhNumero/', $linha) === 1) {
                $violacoes[] = basename($caminho) . ':' . ($n + 1);
            }
        }
    }
    carAfirmar('codigo: nenhuma chamada de log/error_log referencia o numero da CNH' . ($violacoes ? ' (' . implode(',', $violacoes) . ')' : ''), $violacoes === []);
    $rnFonte = (string) file_get_contents($raiz . '/app/Rn/TalentRn.php') . (string) file_get_contents($raiz . '/app/Rn/TalentClient.php');
    carAfirmar('codigo: TalentRn/TalentClient nao logam o payload', preg_match('/(error_log|LogSistema::registrar)\([^;]*\$payload/', $rnFonte) !== 1);
} finally {
    carPararTalent($mock);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_cnh_numero_talent');
