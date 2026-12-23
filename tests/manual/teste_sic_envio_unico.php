<?php

/**
 * Suite QA da integracao SIC (segundo POST, UMA unica vez, so apos o Talent confirmar) e dos
 * campos nomeTransportadora/temPernoite:
 *   1. unidades: SicClient (config fail-closed), SicRn::montarPayload, TextoExterno, validade ISO;
 *   2. payload exato recebido pelo MOCK do SIC (chaves, tipos, token so no header X-Api-Token);
 *   3. campos opcionais ausentes, Recebimento, sem nrCNH (nao chama o SIC), truncamentos;
 *   4. flag desligada/config ausente/Talent sem sucesso = ZERO requisicoes ao SIC;
 *   5. falhas do SIC (4xx/5xx/timeout/ilegivel/sucesso:false/conexao): estado registrado, sem retry;
 *   6. reprocessamento/concorrencia: no maximo 1 chamada; rota finalizar REAL (CGI) contra mocks;
 *   7. Talent: temPernoite (0/1/cliente inexistente) e nomeTransportadora (Exp so);
 *   8. selecao de ordem grava a transportadora da OC escolhida e a resposta nao a expoe;
 *   9. LGPD/segredo: token/nome/CPF/CNH fora de log, colunas sic_* e codigo; token real do .env fora de arquivos.
 *
 * SEGURANCA: banco qa_ descartavel; Talent e SIC = php -S local (127.0.0.1); token FALSO; o prepend
 * qa_carreta_prepend.php forca SIC local nos subprocessos. Nunca chama Talent/SIC reais nem toca
 * em udlog_totem. Uso: php tests/manual/teste_sic_envio_unico.php  (leva ~1 min: 2 timeouts reais do SIC, ~4 s cada; o Talent usa resposta truncada, sem esperar o limite de 100 s)
 */

require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;
use App\Dao\AtendimentoNotaDao;
use App\Dao\ClienteGestaoDao;
use App\Dao\EmpresaDao;
use App\Rn\SicClient;
use App\Rn\SicRn;
use App\Rn\TalentClient;
use App\Rn\TalentRn;
use Util\LogSistema;
use Util\TextoExterno;

const SIC_TOKEN_FALSO = 'tok-falso-qa-sic-0123456789abcdef';

function sicIniciarMock(array $amb, string $router, string $prefixo, array $envs): ?array
{
    $capturas = $amb['tmp'] . DIRECTORY_SEPARATOR . $prefixo . '_capturas.jsonl';
    $modo = $amb['tmp'] . DIRECTORY_SEPARATOR . $prefixo . '_modo.txt';
    file_put_contents($capturas, '');
    file_put_contents($modo, 'ok');
    $porta = random_int(40000, 49000);
    $proc = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$porta}", __DIR__ . '/' . $router],
        [1 => ['file', $amb['tmp'] . DIRECTORY_SEPARATOR . $prefixo . '_out.txt', 'w'], 2 => ['file', $amb['tmp'] . DIRECTORY_SEPARATOR . $prefixo . '_err.txt', 'w']],
        $pipes,
        null,
        array_merge(getenv(), [$envs[0] => $capturas, $envs[1] => $modo])
    );
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $porta, $errno, $errstr, 0.2);
        if ($s) {
            fclose($s);

            return ['proc' => $proc, 'url' => "http://127.0.0.1:{$porta}", 'capturas' => $capturas, 'modo' => $modo];
        }
        usleep(100000);
    }
    proc_terminate($proc);

    return null;
}

function sicLer(array $mock): array
{
    $r = [];
    foreach (file($mock['capturas'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
        $d = json_decode($l, true);
        if (is_array($d)) {
            $r[] = $d;
        }
    }

    return $r;
}

function sicModo(array $mock, string $modo): void
{
    file_put_contents($mock['modo'], $modo);
}

function sicPararMock(?array $mock): void
{
    if ($mock !== null) {
        proc_terminate($mock['proc']);
        proc_close($mock['proc']);
    }
}

function sicSemVazios(mixed $v): bool
{
    if ($v === null || $v === '') {
        return false;
    }
    if (is_array($v)) {
        foreach ($v as $x) {
            if (!sicSemVazios($x)) {
                return false;
            }
        }
    }

    return true;
}

$amb = null;
$sic = null;
$tal = null;
try {
    $amb = carAmbiente('sic');
    $pdo = $amb['pdo'];
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $dao = new AtendimentoDao($pdo);
    $notaDao = new AtendimentoNotaDao($pdo);
    $empresa = (new EmpresaDao($pdo))->buscarPorId(1);
    $clienteDao = new ClienteGestaoDao($pdo);
    $totem = $amb['totem'];

    $sic = sicIniciarMock($amb, 'qa_sic_router_sic.php', 'sic', ['QA_SIC_CAPTURAS', 'QA_SIC_MODO']);
    $tal = sicIniciarMock($amb, 'qa_sic_router_talent.php', 'talent', ['QA_TALENT_CAPTURAS', 'QA_TALENT_MODO']);
    carAfirmar('mocks locais do SIC e do Talent no ar (127.0.0.1)', $sic !== null && $tal !== null);
    if ($sic === null || $tal === null) {
        throw new RuntimeException('mocks indisponiveis');
    }
    $urlSic = $sic['url'] . '/api_sic.php';
    $amb['talent_url'] = $tal['url'];

    $_ENV['VEICULO_CARRETA_ATIVO'] = 'false';
    $_ENV['TALENT_ENVIAR_PESAGEM_PERNOITE'] = 'true';
    $_ENV['SIC_ENVIO_ATIVO'] = 'true';

    $talentRn = new TalentRn(
        new TalentClient('', ''),
        $dao,
        $amb['storage'],
        null,
        static fn (string $c): ?bool => $clienteDao->exigePesagemPorCnpj($c),
        static fn (string $c): ?bool => $clienteDao->temPernoitePorCnpj($c)
    );
    $novoRn = static fn (string $url = '', string $token = SIC_TOKEN_FALSO): SicRn => new SicRn(new SicClient($url !== '' ? $url : $urlSic, $token), $dao, $talentRn);
    $rn = $novoRn();

    $seq = 0;
    $set = static function (int $id, array $campos) use ($pdo): void {
        if ($campos === []) {
            return;
        }
        $sets = [];
        foreach (array_keys($campos) as $c) {
            if (preg_match('/\A[a-z_]+\z/', $c) !== 1) {
                throw new InvalidArgumentException('coluna invalida');
            }
            $sets[] = "`{$c}` = :{$c}";
        }
        $pdo->prepare('UPDATE tb_atendimento SET ' . implode(', ', $sets) . ' WHERE id_atendimento = :id')->execute($campos + ['id' => $id]);
    };
    $criar = static function (string $tipo = 'expedicao', array $extra = [], string $talent = 'ENVIADO', string $cnpj = '11222333000181') use (&$seq, $pdo, $dao, $totem, $set, $notaDao): int {
        $seq++;
        $fix = talentCriarAtendimentoPronto($pdo, $dao, $totem, $tipo, sprintf('SIC%04d', $seq), $cnpj, 'SP', true, '12345678', 'CAMINHAO', $tipo === 'expedicao' ? 'OC-FIC-' . $seq : null);
        $id = $fix['id_atendimento'];
        if ($tipo === 'recebimento') {
            talentInserirNotaComNumero($notaDao, $id, 1, '789');
            talentInserirNotaComNumero($notaDao, $id, 2, '790');
        }
        $base = ['cnh_numero' => '12345678901', 'talent_checkin_status' => $talent];
        if ($tipo === 'expedicao') {
            $base['transportadora_nome'] = 'TRANSPORTES FICTICIOS LTDA';
        }
        if ($talent === 'ENVIADO') {
            $base += ['talent_senha' => 'SENHA-QA-1', 'status' => 'concluido', 'etapa_atual' => 'impressao'];
        }
        $set($id, array_merge($base, $extra));

        return $id;
    };
    $enviar = static function (SicRn $r, int $id) use ($dao, $empresa, $notaDao, $totem): string {
        return $r->enviarAposTalent($dao->buscarPorId($id), $empresa, $notaDao->listarPorAtendimento($id), $totem);
    };
    $row = static fn (int $id): array => carRow($amb, $id);
    $n = static fn (): int => count(sicLer($GLOBALS['sic']));

    $pdo->prepare("INSERT INTO tb_cliente (nome, cnpj, razao_social_normalizada, ativo, exige_pesagem, tem_pernoite) VALUES ('CLIENTE PERNOITE QA', '11222333000181', 'CLIENTE PERNOITE QA', 1, 1, 1)")->execute();

    // ============================================================
    hdSecao('1. unidades');
    // ============================================================
    foreach (['true' => true, 'TRUE' => false, '1' => false, '' => false, 'false' => false, 'sim' => false] as $v => $esperado) {
        $_ENV['SIC_ENVIO_ATIVO'] = $v;
        carAfirmar('SIC_ENVIO_ATIVO=' . var_export($v, true) . ' -> envioAtivo ' . var_export($esperado, true), SicClient::envioAtivo() === $esperado);
    }
    unset($_ENV['SIC_ENVIO_ATIVO']);
    carAfirmar('SIC_ENVIO_ATIVO ausente -> nao envia (fail-closed)', SicClient::envioAtivo() === false);
    $_ENV['SIC_ENVIO_ATIVO'] = 'true';

    carAfirmar('config: https + token -> ok', (new SicClient('https://sic.exemplo.invalid/api_sic.php', 't'))->configurado());
    carAfirmar('config: http remoto recusado (token nao trafega em claro)', !(new SicClient('http://sic.exemplo.invalid/api_sic.php', 't'))->configurado());
    carAfirmar('config: http em 127.0.0.1 aceito (so teste)', (new SicClient('http://127.0.0.1:1/x', 't'))->configurado());
    carAfirmar('config: token vazio recusado', !(new SicClient('https://sic.exemplo.invalid/x', ''))->configurado() && !(new SicClient('https://sic.exemplo.invalid/x', '   '))->configurado());
    carAfirmar('config: token com quebra de linha recusado (injecao de header)', !(new SicClient('https://sic.exemplo.invalid/x', "a\r\nX-Evil: 1"))->configurado());
    carAfirmar('config: URL vazia/invalida/com credenciais recusada', !(new SicClient('', 't'))->configurado() && !(new SicClient('ftp://x/y', 't'))->configurado() && !(new SicClient('https://u:p@sic.exemplo.invalid/x', 't'))->configurado());
    carAfirmar('timeouts curtos: connect 2 s, total 4 s', SicClient::CONNECT_TIMEOUT_SEGUNDOS === 2 && SicClient::TIMEOUT_SEGUNDOS === 4);
    $limiteTalent = (new \ReflectionClassConstant(\App\Rn\TalentClient::class, 'TIMEOUT_SEGUNDOS'))->getValue();
    $limiteReconcilia = (new \ReflectionClassConstant(\App\Rn\TalentRn::class, 'TIMEOUT_INDETERMINADO_SEGUNDOS'))->getValue();
    carAfirmar('Talent: timeout total do check-in = 100 s', $limiteTalent === 100);
    carAfirmar('Talent: reconciliacao de ENVIANDO preso (150 s) maior que o curl (100 s) com folga para montar o payload', $limiteReconcilia === 150 && $limiteReconcilia >= $limiteTalent + 30);

    carAfirmar('validade dd/mm/aaaa -> ISO', SicRn::validadeBrParaIso('05/01/2030') === '2030-01-05');
    foreach ([null, '', '31/02/2030', '2030-01-05', '5/1/2030', 20300105] as $ruim) {
        carAfirmar('validade invalida ' . var_export($ruim, true) . ' -> null', SicRn::validadeBrParaIso($ruim) === null);
    }
    carAfirmar('TextoExterno: controle/espacos normalizados', TextoExterno::limpar("  TRANSP\t\r\nA   LTDA\x00\x07 ", 150) === 'TRANSP A LTDA');
    carAfirmar('TextoExterno: vazio/nao-string -> null', TextoExterno::limpar('  ', 10) === null && TextoExterno::limpar(null, 10) === null && TextoExterno::limpar(['x'], 10) === null && TextoExterno::limpar(12, 10) === null);
    carAfirmar('TextoExterno: trunca em caracteres (UTF-8) sem quebrar', TextoExterno::limpar('AÇÃO' . str_repeat('Ü', 60), 10) === 'AÇÃO' . str_repeat('Ü', 6) && mb_check_encoding(TextoExterno::limpar(str_repeat('é', 80), 7), 'UTF-8'));
    carAfirmar('TextoExterno: UTF-8 invalido nao quebra', is_string(TextoExterno::limpar("ABC\xC3\x28DEF", 20)));

    // ============================================================
    hdSecao('2. payload exato recebido pelo SIC (Expedicao completa com carreta)');
    // ============================================================
    $_ENV['VEICULO_CARRETA_ATIVO'] = 'true';
    $id = $criar('expedicao', [
        'veiculo_tipo_talent' => 'Cavalo Mecânico', 'exige_carreta' => 1, 'placa_reboque' => 'REB1A23', 'crlv_reboque_uf' => 'MG',
        'crlv_reboque_rntc' => '98765432', 'reboque_tipo_talent' => 'Sider', 'crlv_reboque_ano' => 2026,
        'possui_ajudante' => 1, 'ajudante_nome' => 'AJUDANTE FICTICIO', 'ajudante_cpf' => '52998224725',
    ]);
    $res = $enviar($rn, $id);
    $cap = sicLer($sic);
    carAfirmar('Talent ENVIADO + flag ligada -> ENVIADO e exatamente 1 requisicao ao SIC', $res === 'ENVIADO' && count($cap) === 1);
    $esperado = [
        'tipoEmbDesemb' => 'Embarque',
        'cnpjDepositante' => '11222333000181',
        'veiculo' => ['placa' => 'SIC0001', 'tipo' => 'Cavalo Mecânico'],
        'motorista' => ['nome' => 'MOTORISTA TESTE', 'nrCNH' => '12345678901', 'validadeCNH' => '2030-01-01'],
        'nomeTransportadora' => 'TRANSPORTES FICTICIOS LTDA',
        'reboque' => ['placa' => 'REB1A23', 'tipo' => 'Sider'],
        'ajudantes' => [['nome' => 'AJUDANTE FICTICIO', 'cpf' => '52998224725']],
        'temPernoite' => true,
        'doctos' => [['nrDocto' => 'OC-FIC-1']],
    ];
    carAfirmar('corpo = payload esperado EXATO (chaves, ordem, valores e tipos)', ($cap[0]['corpo'] ?? null) === $esperado);
    carAfirmar('validadeCNH em ISO AAAA-MM-DD (nao dd/mm/aaaa)', ($cap[0]['corpo']['motorista']['validadeCNH'] ?? '') === '2030-01-01');
    carAfirmar('temPernoite e boolean true (cliente com tem_pernoite=1)', ($cap[0]['corpo']['temPernoite'] ?? null) === true);
    $cru = (string) ($cap[0]['corpo_cru'] ?? '');
    foreach (['anexos', 'cnpjArmazem', '"uf"', 'rntc', 'anoLicenciamento', 'exigePesagem', '11144477735', '98765432', '14706199000182', ':null', '""'] as $proibido) {
        carAfirmar('corpo NAO contem ' . $proibido, !str_contains($cru, $proibido));
    }
    carAfirmar('doctos sem "tipo"; ajudantes lista; sem null/vazio em nenhum nivel', !isset($cap[0]['corpo']['doctos'][0]['tipo']) && array_keys($cap[0]['corpo']['ajudantes']) === [0] && sicSemVazios($cap[0]['corpo']));
    carAfirmar('motorista sem cpf (SIC ignora)', !array_key_exists('cpf', $cap[0]['corpo']['motorista']));
    carAfirmar('POST em /api_sic.php, sem query, JSON', $cap[0]['metodo'] === 'POST' && $cap[0]['caminho'] === '/api_sic.php' && $cap[0]['query'] === null && str_starts_with((string) $cap[0]['content_type'], 'application/json'));
    carAfirmar('token no header X-Api-Token (e so la)', $cap[0]['token_header'] === SIC_TOKEN_FALSO && $cap[0]['token_no_corpo'] === false && $cap[0]['authorization'] === null);
    $r = $row($id);
    carAfirmar('registro: sic_status ENVIADO, http 200, id_fac 720999, ja_existia 0, tentativa gravada, codigo NULL', $r['sic_status'] === 'ENVIADO' && (int) $r['sic_http_status'] === 200 && $r['sic_id_fac'] === '720999' && (string) $r['sic_ja_existia'] === '0' && $r['sic_tentativa_em'] !== null && $r['sic_codigo'] === null);
    carAfirmar('Talent permanece ENVIADO e concluido (SIC nao mexe)', $r['talent_checkin_status'] === 'ENVIADO' && $r['status'] === 'concluido' && $r['talent_senha'] === 'SENHA-QA-1');
    $_ENV['VEICULO_CARRETA_ATIVO'] = 'false';

    // ja_existia=true
    sicModo($sic, 'ok_ja_existia');
    $id = $criar();
    $enviar($rn, $id);
    $r = $row($id);
    carAfirmar('ja_existia=true do SIC e registrado (sic_ja_existia=1) e conta como ENVIADO', $r['sic_status'] === 'ENVIADO' && (string) $r['sic_ja_existia'] === '1');
    sicModo($sic, 'ok');

    // ============================================================
    hdSecao('3. opcionais ausentes, Recebimento, sem nrCNH, truncamentos');
    // ============================================================
    $antes = $n();
    $id = $criar('expedicao', ['transportadora_nome' => null, 'cnh_validade' => null]);
    $enviar($rn, $id);
    $c = sicLer($sic)[$antes]['corpo'] ?? [];
    carAfirmar('sem reboque, ajudante, transportadora e validade: omitidos (nao null/"")', array_keys($c) === ['tipoEmbDesemb', 'cnpjDepositante', 'veiculo', 'motorista', 'temPernoite', 'doctos'] && array_keys($c['motorista']) === ['nome', 'nrCNH'] && sicSemVazios($c));

    $antes = $n();
    $id = $criar('expedicao', ['transportadora_nome' => "   \t "]);
    $enviar($rn, $id);
    $c = sicLer($sic)[$antes]['corpo'] ?? [];
    carAfirmar('transportadora so de espacos: omitida', !array_key_exists('nomeTransportadora', $c));

    $antes = $n();
    $id = $criar('recebimento', ['transportadora_nome' => 'NAO DEVE IR']);
    $enviar($rn, $id);
    $c = sicLer($sic)[$antes]['corpo'] ?? [];
    carAfirmar('Recebimento: Desembarque, sem nomeTransportadora, doctos = notas (so nrDocto)', ($c['tipoEmbDesemb'] ?? '') === 'Desembarque' && !array_key_exists('nomeTransportadora', $c) && ($c['doctos'] ?? null) === [['nrDocto' => '789'], ['nrDocto' => '790']]);

    $antes = $n();
    $id = $criar('expedicao', [
        'transportadora_nome' => 'TRANSPORTADORA ' . str_repeat('X', 70), 'motorista_nome' => 'MOTORISTA ' . str_repeat('M', 70),
        'possui_ajudante' => 1, 'ajudante_nome' => 'AJUDANTE ' . str_repeat('A', 60), 'ajudante_cpf' => '52998224725',
    ]);
    $enviar($rn, $id);
    $c = sicLer($sic)[$antes]['corpo'] ?? [];
    carAfirmar('limites do SIC: transportadora <= 50, motorista <= 60, ajudante <= 50', mb_strlen($c['nomeTransportadora'] ?? '') === 50 && mb_strlen($c['motorista']['nome'] ?? '') === 60 && mb_strlen($c['ajudantes'][0]['nome'] ?? '') === 50);

    foreach ([null, '', '12 34', 'ABC'] as $ruim) {
        $antes = $n();
        $id = $criar('expedicao', ['cnh_numero' => $ruim]);
        $res = $enviar($rn, $id);
        $r = $row($id);
        carAfirmar('nrCNH ' . var_export($ruim === null ? null : strlen($ruim), true) . ': NAO chama o SIC; pre-requisito registrado (sem_nrcnh)', $res === 'NAO_ENVIADO_PRE_REQUISITO' && $n() === $antes && $r['sic_status'] === 'NAO_ENVIADO_PRE_REQUISITO' && $r['sic_codigo'] === 'sem_nrcnh' && $r['sic_http_status'] === null && $r['talent_checkin_status'] === 'ENVIADO');
        $res2 = $enviar($rn, $id);
        carAfirmar('  ...e nao tenta de novo', $res2 === 'JA_TRATADO' && $n() === $antes);
    }
    $antes = $n();
    $id = $criar('expedicao', ['placa' => 'AB12']);
    $res = $enviar($rn, $id);
    carAfirmar('placa fora de 7 caracteres: NAO chama o SIC (placa_invalida)', $res === 'NAO_ENVIADO_PRE_REQUISITO' && $n() === $antes && $row($id)['sic_codigo'] === 'placa_invalida');

    // ============================================================
    hdSecao('4. flag desligada, config ausente e Talent sem sucesso = zero requisicoes');
    // ============================================================
    foreach (['false', '', 'TRUE', '1'] as $v) {
        $_ENV['SIC_ENVIO_ATIVO'] = $v;
        $antes = $n();
        $id = $criar();
        $res = $enviar($rn, $id);
        carAfirmar('SIC_ENVIO_ATIVO=' . var_export($v, true) . ' -> DESATIVADO, 0 chamadas, sic_status segue NAO_ENVIADO', $res === 'DESATIVADO' && $n() === $antes && $row($id)['sic_status'] === 'NAO_ENVIADO' && $row($id)['sic_tentativa_em'] === null);
    }
    unset($_ENV['SIC_ENVIO_ATIVO']);
    $antes = $n();
    $id = $criar();
    carAfirmar('flag AUSENTE -> 0 chamadas', $enviar($rn, $id) === 'DESATIVADO' && $n() === $antes);
    $_ENV['SIC_ENVIO_ATIVO'] = 'true';

    $antes = $n();
    $id = $criar();
    $res = $enviar($novoRn($urlSic, ''), $id);
    carAfirmar('flag ligada mas token ausente -> NAO_CONFIGURADO, 0 chamadas, estado NAO consumido (segue NAO_ENVIADO)', $res === 'NAO_CONFIGURADO' && $n() === $antes && $row($id)['sic_status'] === 'NAO_ENVIADO');
    $res = $enviar($novoRn('http://sic.exemplo.invalid/x'), $id);
    carAfirmar('URL http remota -> NAO_CONFIGURADO, 0 chamadas', $res === 'NAO_CONFIGURADO' && $n() === $antes);

    foreach (['NAO_ENVIADO', 'ENVIANDO', 'ERRO_REPROCESSAVEL', 'ENVIO_INDETERMINADO'] as $st) {
        $antes = $n();
        $id = $criar('expedicao', [], $st);
        $res = $enviar($rn, $id);
        carAfirmar("Talent {$st}: enviarAposTalent nao reserva nem envia (guarda no UPDATE atomico)", $res === 'JA_TRATADO' && $n() === $antes && $row($id)['sic_status'] === 'NAO_ENVIADO');
    }

    // ============================================================
    hdSecao('5. falhas do SIC: estado registrado, Talent intacto, sem retry');
    // ============================================================
    $casos = [
        ['400', 400, 'MOTORISTA_INVALIDO', 'MOTORISTA_INVALIDO'],
        ['401', 401, 'NAO_AUTORIZADO', 'NAO_AUTORIZADO'],
        ['404', 404, 'PRE_ENTRADA_NAO_ENCONTRADA', 'PRE_ENTRADA_NAO_ENCONTRADA'],
        ['409', 409, 'PRE_ENTRADA_AMBIGUA', 'PRE_ENTRADA_AMBIGUA'],
        ['422', 422, 'CLIENTE_NAO_CADASTRADO', 'CLIENTE_NAO_CADASTRADO'],
        ['500', 500, 'ERRO_INTERNO', 'ERRO_INTERNO'],
        ['503', 503, 'BANCO_INDISPONIVEL', 'BANCO_INDISPONIVEL'],
        ['codigo_desconhecido', 400, 'erro_validacao', null],
        ['ilegivel', 200, 'resposta_ilegivel', null],
        ['html_502', 502, 'erro_servidor', null],
        ['sucesso_false', 200, 'ERRO_INTERNO', 'ERRO_INTERNO'],
        ['vazio_200', 200, 'resposta_ilegivel', null],
    ];
    foreach ($casos as [$modo, $http, $codigoEsperado, $codigoLog]) {
        sicModo($sic, $modo);
        $antes = $n();
        $id = $criar();
        $res = $enviar($rn, $id);
        $r = $row($id);
        carAfirmar("modo {$modo}: ERRO, http {$http}, sic_codigo {$codigoEsperado}, 1 chamada, id_fac NULL", $res === 'ERRO' && $r['sic_status'] === 'ERRO' && (int) $r['sic_http_status'] === $http && $r['sic_codigo'] === $codigoEsperado && $r['sic_id_fac'] === null && $n() === $antes + 1);
        carAfirmar("modo {$modo}: Talent ENVIADO/concluido e senha preservada", $r['talent_checkin_status'] === 'ENVIADO' && $r['status'] === 'concluido' && $r['talent_senha'] === 'SENHA-QA-1');
        $enviar($rn, $id);
        $enviar($rn, $id);
        carAfirmar("modo {$modo}: reprocessar 2x nao reenvia (continua 1 chamada)", $n() === $antes + 1);
    }
    sicModo($sic, 'ok');

    sicModo($sic, 'lento');
    $antes = $n();
    $id = $criar();
    $t0 = microtime(true);
    $res = $enviar($rn, $id);
    $dur = microtime(true) - $t0;
    $r = $row($id);
    carAfirmar('timeout: ERRO/timeout, http NULL, abandona em ~4 s (3,5 a 6 s), 1 chamada, sem retry', $res === 'ERRO' && $r['sic_codigo'] === 'timeout' && $r['sic_http_status'] === null && $dur >= 3.5 && $dur < 6.0 && $n() === $antes + 1);
    carAfirmar('timeout: Talent intacto', $r['talent_checkin_status'] === 'ENVIADO' && $r['status'] === 'concluido');
    $enviar($rn, $id);
    carAfirmar('timeout: resultado indeterminado NAO e reenviado', $n() === $antes + 1);
    sicModo($sic, 'ok');
    sleep(8);

    $id = $criar();
    $res = $enviar(new SicRn(new SicClient('https://sic-inexistente.invalid/api_sic.php', SIC_TOKEN_FALSO), $dao, $talentRn), $id);
    $r = $row($id);
    carAfirmar('host inexistente (DNS): ERRO/erro_conexao, http NULL, Talent intacto', $res === 'ERRO' && $r['sic_codigo'] === 'erro_conexao' && $r['sic_http_status'] === null && $r['talent_checkin_status'] === 'ENVIADO');

    // No Windows a recusa de conexao local leva ~2 s (RST retentado) e o connect de 2 s a classifica como timeout; no Linux e imediata (erro_conexao).
    $codigosRecusa = PHP_OS_FAMILY === 'Windows' ? ['erro_conexao', 'timeout'] : ['erro_conexao'];
    $id = $criar();
    $res = $enviar(new SicRn(new SicClient('http://127.0.0.1:9/api_sic.php', SIC_TOKEN_FALSO), $dao, $talentRn), $id);
    $r = $row($id);
    carAfirmar('conexao recusada (porta fechada): ERRO, ' . implode('|', $codigosRecusa) . ', http NULL, Talent intacto', $res === 'ERRO' && in_array($r['sic_codigo'], $codigosRecusa, true) && $r['sic_http_status'] === null && $r['talent_checkin_status'] === 'ENVIADO');

    $cliente = new class($urlSic, SIC_TOKEN_FALSO) extends SicClient {
        public function enviar(array $payload): array
        {
            throw new RuntimeException('falha simulada com dado Fulano 12345678901');
        }
    };
    $id = $criar();
    $res = (new SicRn($cliente, $dao, $talentRn))->enviarAposTalent($dao->buscarPorId($id), $empresa, [], $totem);
    $r = $row($id);
    carAfirmar('excecao inesperada no cliente: ERRO/excecao registrado, sem propagar, Talent intacto', $res === 'ERRO' && $r['sic_codigo'] === 'excecao' && $r['talent_checkin_status'] === 'ENVIADO');

    // ============================================================
    hdSecao('6. rota finalizar REAL (CGI) contra Talent e SIC mock');
    // ============================================================
    $envBase = [
        'TALENT_CHECKIN_ATIVO' => 'true', 'VEICULO_CARRETA_ATIVO' => 'false', 'TALENT_ENVIAR_PESAGEM_PERNOITE' => 'true',
        'SIC_ENVIO_ATIVO' => 'true', 'SIC_API_URL' => $urlSic, 'SIC_API_TOKEN' => SIC_TOKEN_FALSO,
    ];
    $finalizar = static fn (int $id, array $env = []): array => carAt($amb, 'finalizar', ['id_atendimento' => $id], $env + $envBase);
    $nTal = static fn (): int => count(carTalentCapturas($GLOBALS['tal']));

    $antes = $n();
    $antesTal = $nTal();
    $id = $criar('expedicao', [], 'NAO_ENVIADO', '11222333000181');
    $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'exp_confirmacao']);
    $rf = $finalizar($id);
    $r = $row($id);
    $dadosResp = $rf['json']['dados'] ?? [];
    carAfirmar('Talent sucesso -> finalizar 200 com senha; Talent 1 chamada; SIC 1 chamada', $rf['status'] === 200 && ($dadosResp['senha'] ?? null) === 'SENHA-QA-1' && $nTal() === $antesTal + 1 && $n() === $antes + 1);
    $c = sicLer($sic)[$antes] ?? [];
    carAfirmar('SIC recebeu o payload do atendimento real (nrCNH, validade ISO, doctos, pernoite true)', ($c['corpo']['motorista'] ?? null) === ['nome' => 'MOTORISTA TESTE', 'nrCNH' => '12345678901', 'validadeCNH' => '2030-01-01'] && ($c['corpo']['doctos'] ?? null) === [['nrDocto' => 'OC-FIC-' . $seq]] && ($c['corpo']['temPernoite'] ?? null) === true && $c['token_header'] === SIC_TOKEN_FALSO);
    carAfirmar('sic ENVIADO e atendimento concluido; resposta ao totem nao carrega dado do SIC (id_fac/FAC)', $r['sic_status'] === 'ENVIADO' && $r['status'] === 'concluido' && !str_contains($rf['corpo'], '720999') && !str_contains($rf['corpo'], 'sic'));
    $rf2 = $finalizar($id);
    carAfirmar('finalizar repetido: SIC continua com 1 chamada (e Talent nao reenviado)', $n() === $antes + 1 && $nTal() === $antesTal + 1);

    // JA_ENVIADO real: Talent ja ENVIADO, atendimento ainda em andamento, SIC nunca tentado
    $antes = $n();
    $antesTal = $nTal();
    $id = $criar('expedicao', [], 'ENVIADO');
    $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'exp_confirmacao']);
    $rf = $finalizar($id);
    carAfirmar('JA_ENVIADO: finalizar 200, Talent NAO reenviado, SIC enviado 1 vez (transicao real NAO_ENVIADO->ENVIANDO)', $rf['status'] === 200 && $nTal() === $antesTal && $n() === $antes + 1 && $row($id)['sic_status'] === 'ENVIADO');
    $finalizar($id);
    $finalizar($id);
    carAfirmar('JA_ENVIADO repetido 2x: continua 1 chamada ao SIC', $n() === $antes + 1);

    // SIC com erro nao afeta a resposta nem a impressao
    sicModo($sic, '500');
    $antes = $n();
    $id = $criar('expedicao', [], 'NAO_ENVIADO');
    $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'exp_confirmacao']);
    $rf = $finalizar($id);
    $r = $row($id);
    carAfirmar('SIC 500: finalizar responde SUCESSO com a senha (impressao liberada); concluido; Talent ENVIADO', $rf['status'] === 200 && ($rf['json']['sucesso'] ?? null) === true && ($rf['json']['dados']['senha'] ?? null) === 'SENHA-QA-1' && $r['status'] === 'concluido' && $r['talent_checkin_status'] === 'ENVIADO');
    carAfirmar('SIC 500: falha registrada (ERRO/500/ERRO_INTERNO) e 1 chamada sem retry', $r['sic_status'] === 'ERRO' && (int) $r['sic_http_status'] === 500 && $r['sic_codigo'] === 'ERRO_INTERNO' && $n() === $antes + 1);
    $finalizar($id);
    carAfirmar('SIC 500: finalizar repetido nao reenvia', $n() === $antes + 1);
    sicModo($sic, 'ok');

    // SIC fora do ar (conexao recusada)
    $id = $criar('expedicao', [], 'NAO_ENVIADO');
    $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'exp_confirmacao']);
    $rf = $finalizar($id, ['SIC_API_URL' => 'http://127.0.0.1:9/api_sic.php']);
    $r = $row($id);
    carAfirmar('SIC fora do ar: finalizar 200 com senha, erro_conexao (ou timeout no Windows) registrado', $rf['status'] === 200 && ($rf['json']['dados']['senha'] ?? null) === 'SENHA-QA-1' && in_array($r['sic_codigo'], $codigosRecusa, true) && $r['status'] === 'concluido');

    // flag desligada na rota
    $antes = $n();
    $id = $criar('expedicao', [], 'NAO_ENVIADO');
    $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'exp_confirmacao']);
    $rf = $finalizar($id, ['SIC_ENVIO_ATIVO' => 'false']);
    carAfirmar('flag desligada na rota: finalizar 200 e ZERO chamadas ao SIC', $rf['status'] === 200 && $n() === $antes && $row($id)['sic_status'] === 'NAO_ENVIADO');
    $rf = $finalizar($id, ['SIC_ENVIO_ATIVO' => '__VAZIO__']);
    carAfirmar('flag vazia na rota: ZERO chamadas', $n() === $antes);

    // Recebimento real
    $antes = $n();
    $id = $criar('recebimento', [], 'NAO_ENVIADO');
    $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'rec_confirmacao']);
    $rf = $finalizar($id);
    $c = sicLer($sic)[$antes] ?? [];
    carAfirmar('Recebimento: finalizar 200; SIC Desembarque sem transportadora', $rf['status'] === 200 && $n() === $antes + 1 && ($c['corpo']['tipoEmbDesemb'] ?? '') === 'Desembarque' && !array_key_exists('nomeTransportadora', $c['corpo'] ?? []));

    // Talent SEM sucesso -> ZERO SIC
    foreach ([['erro_500', 202, 'ERRO_REPROCESSAVEL'], ['erro_400', 202, 'ERRO_REPROCESSAVEL'], ['sem_registro', 422, 'ENVIO_INDETERMINADO']] as [$modoTal, $httpEsp, $stTal]) {
        sicModo($tal, $modoTal);
        $antes = $n();
        $id = $criar('expedicao', [], 'NAO_ENVIADO');
        $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'exp_confirmacao']);
        $rf = $finalizar($id);
        $r = $row($id);
        carAfirmar("Talent {$modoTal}: finalizar {$httpEsp}, talent {$stTal}, ZERO chamadas ao SIC e sic_status NAO_ENVIADO", $rf['status'] === $httpEsp && $r['talent_checkin_status'] === $stTal && $n() === $antes && $r['sic_status'] === 'NAO_ENVIADO');
        $finalizar($id);
        carAfirmar("Talent {$modoTal}: nova tentativa de finalizar tambem sem SIC enquanto o Talent nao der sucesso", $n() === $antes || $row($id)['talent_checkin_status'] === 'ENVIADO');
    }
    sicModo($tal, 'ok');

    $antes = $n();
    $id = $criar('expedicao', [], 'NAO_ENVIADO');
    $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'exp_confirmacao']);
    $rf = $finalizar($id, ['TALENT_CHECKIN_ATIVO' => 'false']);
    carAfirmar('Talent desligado (503): ZERO chamadas ao SIC', $rf['status'] === 503 && $n() === $antes);

    sicModo($tal, 'lento');
    $antes = $n();
    $id = $criar('expedicao', [], 'NAO_ENVIADO');
    $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'exp_confirmacao']);
    $rf = $finalizar($id);
    $r = $row($id);
    carAfirmar('Talent indeterminado (resposta truncada; o timeout de 100 s nao e esperado em teste): finalizar 500, ENVIO_INDETERMINADO, ZERO chamadas ao SIC',$rf['status'] === 500 && $r['talent_checkin_status'] === 'ENVIO_INDETERMINADO' && $n() === $antes && $r['sic_status'] === 'NAO_ENVIADO');
    $finalizar($id);
    carAfirmar('Talent indeterminado: repetir finalizar continua sem SIC', $n() === $antes);
    sicModo($tal, 'ok');
    sleep(4);

    // concorrencia: dois finalizar simultaneos
    $antes = $n();
    $antesTal = $nTal();
    $id = $criar('expedicao', [], 'NAO_ENVIADO');
    $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'exp_confirmacao']);
    $h1 = carApiIniciar($amb, 'atendimento', 'finalizar', $amb['token'], ['id_atendimento' => $id], $envBase);
    $h2 = carApiIniciar($amb, 'atendimento', 'finalizar', $amb['token'], ['id_atendimento' => $id], $envBase);
    $a1 = carApiAguardar($h1);
    $a2 = carApiAguardar($h2);
    carAfirmar('2 finalizar simultaneos: Talent 1 chamada e SIC no maximo 1 (CAS atomico)', $nTal() === $antesTal + 1 && $n() === $antes + 1 && $row($id)['sic_status'] === 'ENVIADO');
    carAfirmar('2 finalizar simultaneos: pelo menos um respondeu sucesso com senha', ($a1['status'] === 200 && ($a1['json']['dados']['senha'] ?? null) !== null) || ($a2['status'] === 200 && ($a2['json']['dados']['senha'] ?? null) !== null));

    // concorrencia direta sobre o CAS: varias reservas, so uma vence
    $id = $criar();
    $vencedores = 0;
    for ($i = 0; $i < 5; $i++) {
        $vencedores += $dao->iniciarEnvioSic($id) ? 1 : 0;
    }
    carAfirmar('CAS iniciarEnvioSic: 5 reservas -> 1 vencedora', $vencedores === 1 && $row($id)['sic_status'] === 'ENVIANDO');
    carAfirmar('gravarResultadoEnvioSic so grava a partir de ENVIANDO (e rejeita status invalido)', $dao->gravarResultadoEnvioSic($id, 'NAO_ENVIADO', null, null, null, null) === false && $dao->gravarResultadoEnvioSic($id, 'ERRO', 500, 'ERRO_INTERNO', null, null) === true && $dao->gravarResultadoEnvioSic($id, 'ENVIADO', 200, null, '1', false) === false && $row($id)['sic_status'] === 'ERRO');

    // ============================================================
    hdSecao('7. Talent: temPernoite e nomeTransportadora');
    // ============================================================
    $capsTal = carTalentCapturas($tal);
    $ult = $capsTal[$antesTal] ?? [];
    carAfirmar('Talent (rota real, cliente tem_pernoite=1): temPernoite true (boolean) e nomeTransportadora do atendimento', ($ult['temPernoite'] ?? null) === true && ($ult['nomeTransportadora'] ?? null) === 'TRANSPORTES FICTICIOS LTDA');
    $montar = static fn (array $at, array $notas = []): array => $talentRn->montarPayloadSemAnexos($at, $notas, $empresa);
    $id = $criar('expedicao', [], 'NAO_ENVIADO', '33444555000166');
    $p = $montar($dao->buscarPorId($id));
    carAfirmar('cliente inexistente em tb_cliente: temPernoite false (boolean) e exigePesagem true (fallback inalterado)', ($p['temPernoite'] ?? null) === false && ($p['exigePesagem'] ?? null) === true);
    $pdo->prepare("INSERT INTO tb_cliente (nome, cnpj, razao_social_normalizada, ativo, exige_pesagem, tem_pernoite) VALUES ('CLIENTE SEM PERNOITE QA', '33444555000166', 'CLIENTE SEM PERNOITE QA', 1, 0, 0)")->execute();
    $p = $montar($dao->buscarPorId($id));
    carAfirmar('cliente com tem_pernoite=0: temPernoite false; exigePesagem=0 respeitado', ($p['temPernoite'] ?? null) === false && ($p['exigePesagem'] ?? null) === false);
    $p = $montar($dao->buscarPorId($criar('expedicao', [], 'NAO_ENVIADO', '11222333000181')));
    carAfirmar('cliente com tem_pernoite=1: temPernoite true', ($p['temPernoite'] ?? null) === true);
    $_ENV['TALENT_ENVIAR_PESAGEM_PERNOITE'] = 'false';
    $p = $montar($dao->buscarPorId($criar('expedicao', [], 'NAO_ENVIADO')));
    carAfirmar('TALENT_ENVIAR_PESAGEM_PERNOITE=false: exigePesagem e temPernoite AMBOS omitidos', !array_key_exists('temPernoite', $p) && !array_key_exists('exigePesagem', $p));
    $_ENV['TALENT_ENVIAR_PESAGEM_PERNOITE'] = 'true';
    $rnSemConsulta = new TalentRn(new TalentClient('', ''), $dao, $amb['storage'], null, null, null);
    $p = $rnSemConsulta->montarPayloadSemAnexos($dao->buscarPorId($criar('expedicao', [], 'NAO_ENVIADO')), [], $empresa);
    carAfirmar('sem consulta injetada: temPernoite false', ($p['temPernoite'] ?? null) === false);
    $rnFalha = new TalentRn(new TalentClient('', ''), $dao, $amb['storage'], null, null, static function (string $c): ?bool {
        throw new RuntimeException('banco indisponivel');
    });
    $p = $rnFalha->montarPayloadSemAnexos($dao->buscarPorId($criar('expedicao', [], 'NAO_ENVIADO')), [], $empresa);
    carAfirmar('consulta falhando: temPernoite false (nao quebra o check-in)', ($p['temPernoite'] ?? null) === false);

    $p = $montar($dao->buscarPorId($criar('expedicao', ['transportadora_nome' => 'T' . str_repeat('R', 90)], 'NAO_ENVIADO')));
    carAfirmar('Talent: nomeTransportadora truncado em 50 (limite nao documentado no manual; adotado o do SIC)', mb_strlen($p['nomeTransportadora'] ?? '') === 50);
    $p = $montar($dao->buscarPorId($criar('expedicao', ['transportadora_nome' => null], 'NAO_ENVIADO')));
    carAfirmar('Talent: sem transportadora -> chave omitida (nem null nem "")', !array_key_exists('nomeTransportadora', $p));
    $idR = $criar('recebimento', ['transportadora_nome' => 'NAO DEVE IR'], 'NAO_ENVIADO');
    $p = $montar($dao->buscarPorId($idR), $notaDao->listarPorAtendimento($idR));
    carAfirmar('Talent Recebimento: nomeTransportadora omitido mesmo com valor gravado', !array_key_exists('nomeTransportadora', $p));
    $p = $montar($dao->buscarPorId($criar('expedicao', [], 'NAO_ENVIADO')));
    carAfirmar('Talent: ordem das chaves preservada (nomeTransportadora apos veiculo/motorista, antes de exigePesagem/doctos)', array_keys($p) === ['cnpjArmazem', 'cnpjDepositante', 'tipoEmbDesemb', 'veiculo', 'motorista', 'nomeTransportadora', 'exigePesagem', 'temPernoite', 'doctos']);

    // ============================================================
    hdSecao('8. selecao de ordem: transportadora da OC escolhida');
    // ============================================================
    $pdo->exec('CREATE TABLE tb_clientes (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, razao_social VARCHAR(200) NOT NULL, cnpj VARCHAR(14) NOT NULL, status ENUM(\'ATIVO\',\'INATIVO\') NOT NULL DEFAULT \'ATIVO\') ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE tb_ordens_coleta (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, numero_ordem_coleta VARCHAR(50) NOT NULL, cliente_id BIGINT UNSIGNED NOT NULL, transportadora_nome VARCHAR(150) DEFAULT NULL, placa_prevista VARCHAR(10) DEFAULT NULL, status ENUM(\'ATIVA\',\'INATIVA\') NOT NULL DEFAULT \'ATIVA\', criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    $pdo->exec("INSERT INTO tb_clientes (razao_social, cnpj) VALUES ('CLIENTE OC QA', '11222333000181')");
    $oc = $pdo->prepare('INSERT INTO tb_ordens_coleta (numero_ordem_coleta, cliente_id, transportadora_nome, placa_prevista, criado_em) VALUES (:n, 1, :t, :p, :c)');
    $oc->execute(['n' => 'OC-A', 't' => "TRANSP  ALFA\tLTDA\x07", 'p' => 'OCS0001', 'c' => '2026-12-01 10:00:00']);
    $oc->execute(['n' => 'OC-B', 't' => 'TRANSP BETA SA', 'p' => 'OCS0001', 'c' => '2026-12-02 10:00:00']);
    $oc->execute(['n' => 'OC-C', 't' => null, 'p' => 'OCS0002', 'c' => '2026-12-02 10:00:00']);
    $oc->execute(['n' => 'OC-D', 't' => str_repeat('Z', 400), 'p' => 'OCS0003', 'c' => '2026-12-02 10:00:00']);
    $atendimentoRn = new App\Rn\AtendimentoRn($dao, new App\Rn\OrdemColetaClient(new App\Dao\OrdemColetaDao()));
    $ordens = $atendimentoRn->consultarOrdensAbertas('OCS0001');
    carAfirmar('consulta por placa traz 2 OCs, cada uma com a sua transportadora_nome', count($ordens) === 2 && array_column($ordens, 'transportadora_nome', 'numero') === ['OC-B' => 'TRANSP BETA SA', 'OC-A' => "TRANSP  ALFA\tLTDA\x07"]);
    foreach (['OC-A' => 'TRANSP ALFA LTDA', 'OC-B' => 'TRANSP BETA SA'] as $escolhida => $nome) {
        $idSel = $dao->criar($totem, 'expedicao', 'OCS0001');
        $rf = carAt($amb, 'selecionar-ordem', ['id_atendimento' => $idSel, 'ordem' => ['numero' => $escolhida]]);
        $r = $row($idSel);
        carAfirmar("selecionar-ordem {$escolhida}: grava a transportadora da OC escolhida ('{$nome}', normalizada) e a OC/cliente", $rf['status'] === 200 && $r['transportadora_nome'] === $nome && $r['ordem_coleta'] === $escolhida && $r['cliente_cnpj'] === '11222333000181');
        carAfirmar("selecionar-ordem {$escolhida}: resposta nao expoe transportadora_nome", !str_contains($rf['corpo'], 'transportadora') && !str_contains($rf['corpo'], 'TRANSP'));
    }
    $idSel = $dao->criar($totem, 'expedicao', 'OCS0001');
    $rf = carAt($amb, 'selecionar-ordem', ['id_atendimento' => $idSel, 'ordem' => ['numero' => 'OC-B', 'transportadora_nome' => 'FORJADA PELO CLIENTE']]);
    carAfirmar('transportadora forjada no corpo e ignorada (vem do banco externo)', $row($idSel)['transportadora_nome'] === 'TRANSP BETA SA');
    $idSel = $dao->criar($totem, 'expedicao', 'OCS0002');
    carAt($amb, 'selecionar-ordem', ['id_atendimento' => $idSel, 'ordem' => ['numero' => 'OC-C']]);
    carAfirmar('OC sem transportadora: coluna NULL', $row($idSel)['transportadora_nome'] === null);
    $idSel = $dao->criar($totem, 'expedicao', 'OCS0003');
    carAt($amb, 'selecionar-ordem', ['id_atendimento' => $idSel, 'ordem' => ['numero' => 'OC-D']]);
    carAfirmar('valor longo do banco externo: truncado na coluna (150)', mb_strlen((string) $row($idSel)['transportadora_nome']) === 150);
    $idSel = $dao->criar($totem, 'expedicao', 'OCS0001');
    $atendimentoRn->selecionarOrdem($idSel, ['numero' => 'OC-X\'; DROP TABLE tb_atendimento;--', 'cliente_nome' => 'C', 'cliente_cnpj' => '11222333000181', 'transportadora_nome' => "T'); DROP TABLE tb_atendimento;--"]);
    carAfirmar('prepared statement: texto hostil e gravado literalmente, tabela intacta', str_contains((string) $row($idSel)['transportadora_nome'], 'DROP TABLE') && (int) $pdo->query('SELECT COUNT(*) FROM tb_atendimento')->fetchColumn() > 5);

    // ============================================================
    hdSecao('9. LGPD e segredo: nada sensivel em log, colunas, erro_log ou codigo');
    // ============================================================
    LogSistema::descarregar();
    $logs = (string) json_encode($pdo->query('SELECT * FROM tb_log_sistema')->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
    $colunas = (string) json_encode($pdo->query('SELECT sic_status, sic_tentativa_em, sic_http_status, sic_codigo, sic_id_fac, sic_ja_existia FROM tb_atendimento')->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
    $sensiveis = [SIC_TOKEN_FALSO, 'MOTORISTA TESTE', 'AJUDANTE FICTICIO', '12345678901', '52998224725', '11144477735', 'TRANSPORTES FICTICIOS', 'Fulano', 'SENHA-QA-1'];
    foreach ($sensiveis as $s) {
        carAfirmar('tb_log_sistema nao contem ' . (strlen($s) > 8 ? substr($s, 0, 4) . '...' : $s), !str_contains($logs, $s));
        carAfirmar('colunas sic_* nao contem ' . (strlen($s) > 8 ? substr($s, 0, 4) . '...' : $s), !str_contains($colunas, $s));
    }
    $nFalhas = (int) $pdo->query("SELECT COUNT(*) FROM tb_log_sistema WHERE categoria = 'sic_falha'")->fetchColumn();
    carAfirmar('falhas do SIC geraram log sic_falha (so enums/inteiros)', $nFalhas >= 5);
    $det = $pdo->query("SELECT detalhe FROM tb_log_sistema WHERE categoria = 'sic_falha'")->fetchAll(PDO::FETCH_COLUMN);
    $todosOk = true;
    foreach ($det as $d) {
        $todosOk = $todosOk && preg_match('/\A(?:http=\d{3};)?categoria_erro_sic=[a-z_]+(?:;codigo_sic=[a-z_]+)?\z/D', (string) $d) === 1;
    }
    carAfirmar('detalhe do log sic_falha so tem http/categoria_erro_sic/codigo_sic', $todosOk && $det !== []);
    $cgi = $amb['tmp'] . DIRECTORY_SEPARATOR . 'cgi_erros.log';
    $textoCgi = is_file($cgi) ? (string) file_get_contents($cgi) : '';
    foreach ([SIC_TOKEN_FALSO, 'MOTORISTA TESTE', '12345678901', 'AJUDANTE', '52998224725'] as $s) {
        carAfirmar('erro_log do CGI nao contem ' . substr($s, 0, 4) . '...', !str_contains($textoCgi, $s));
    }
    $respostas = (string) json_encode([$rf ?? null]);
    carAfirmar('respostas da rota nao contem token', !str_contains($respostas, SIC_TOKEN_FALSO));

    $raiz = dirname(__DIR__, 2);
    $viol = [];
    foreach (['app/Rn/SicRn.php', 'app/Rn/SicClient.php', 'app/Controller/AtendimentoController.php', 'app/Dao/AtendimentoDao.php'] as $arq) {
        foreach (file($raiz . '/' . $arq) as $i => $linha) {
            if (preg_match('/(LogSistema::|error_log\()/', $linha) === 1 && preg_match('/token|payload|nrCNH|cnh_numero|motorista_nome|ajudante|\$e->getMessage|getMessage\(/i', $linha) === 1) {
                $viol[] = basename($arq) . ':' . ($i + 1);
            }
        }
    }
    carAfirmar('codigo: nenhuma chamada de log/error_log referencia token/payload/CNH/nome/getMessage' . ($viol ? ' (' . implode(',', $viol) . ')' : ''), $viol === []);
    $fonteSic = (string) file_get_contents($raiz . '/app/Rn/SicClient.php') . (string) file_get_contents($raiz . '/app/Rn/SicRn.php');
    carAfirmar('codigo: sem CURLOPT_FOLLOWLOCATION true, sem retry/loop de reenvio', !str_contains($fonteSic, 'FOLLOWLOCATION => true') && !preg_match('/\b(while|for|foreach)\b[^{]*\{[^}]*->enviar\(/s', $fonteSic) && !str_contains($fonteSic, 'sleep('));

    $env = (string) file_get_contents($raiz . '/.env');
    $tokenReal = preg_match('/^SIC_API_TOKEN=(.+)$/m', $env, $m) === 1 ? trim($m[1], " \t\"'\r") : '';
    if (strlen($tokenReal) >= 20) {
        $achou = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $arq) {
            $caminho = str_replace('\\', '/', $arq->getPathname());
            if (!$arq->isFile() || preg_match('#/(vendor|\.git|node_modules|atualizacao|\.token-saver|storage)/#', $caminho) === 1 || basename($caminho) === '.env' || $arq->getSize() > 3_000_000) {
                continue;
            }
            if (str_contains((string) file_get_contents($caminho), $tokenReal)) {
                $achou[] = substr($caminho, strlen($raiz) + 1);
            }
        }
        carAfirmar('token real de homologacao do .env nao aparece em NENHUM arquivo do projeto (codigo/testes/docs)' . ($achou ? ' (' . implode(',', $achou) . ')' : ''), $achou === []);
    } else {
        carAfirmar('token do .env nao configurado nesta maquina (varredura pulada)', true);
    }
    carAfirmar('.env esta no .gitignore', preg_match('/^\.env\s*$/m', (string) file_get_contents($raiz . '/.gitignore')) === 1);
} finally {
    sicPararMock($sic);
    sicPararMock($tal);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_sic_envio_unico');
