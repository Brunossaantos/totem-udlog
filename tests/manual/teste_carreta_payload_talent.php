<?php

/**
 * Suite QA do payload do Talent do pacote tipo-veiculo/carreta (2026-12):
 *   - reboque SO com VEICULO_CARRETA_ATIVO=true E exige_carreta=1 (placa, uf, rntc,
 *     anoLicenciamento inteiro); falha FECHADA (reboque_invalido) sem uf/placa validos;
 *   - exigePesagem/temPernoite (tb_cliente.exige_pesagem; fallback true para cliente
 *     inexistente/ambiguo/consulta indisponivel; TALENT_ENVIAR_PESAGEM_PERNOITE=false omite);
 *   - a consulta de pesagem le tb_cliente (nao o banco externo de coletas);
 *   - veiculo.tipo/reboque.tipo vem dos catalogos Talent escolhidos no modal; veiculo.anoLicenciamento =
 *     crlv_ano; rntc do reboque opcional; flag desligada = legado (veiculo.tipo = crlv_tipo_veiculo);
 *   - envio real (TalentClient -> mock local) leva o reboque; reboque invalido nao chama o Talent.
 *
 * SEGURANCA: banco qa_ descartavel + storage temporario; Talent = php -S local (127.0.0.1)
 * capturando o corpo; TalentClient('', '') nas montagens puras. Nunca toca em udlog_totem.
 *
 * Uso: php tests/manual/teste_carreta_payload_talent.php
 */

require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;
use App\Dao\ClienteGestaoDao;
use App\Dao\EmpresaDao;
use App\Rn\TalentClient;
use App\Rn\TalentRn;

$amb = null;
$mock = null;
try {
    $amb = carAmbiente('carreta_payload');
    $pdo = $amb['pdo'];
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $dao = new AtendimentoDao($pdo);
    $empresa = (new EmpresaDao($pdo))->buscarPorId(1);

    $consulta = static fn (string $cnpj): ?bool => (new ClienteGestaoDao($pdo))->exigePesagemPorCnpj($cnpj);
    $consultaPernoite = static fn (string $cnpj): ?bool => (new ClienteGestaoDao($pdo))->temPernoitePorCnpj($cnpj);
    $rn = new TalentRn(new TalentClient('', ''), $dao, $amb['storage'], null, $consulta, $consultaPernoite);
    $montar = static function (TalentRn $r, array $at) use ($empresa): array {
        $m = new ReflectionMethod(TalentRn::class, 'montarPayload');
        $m->setAccessible(true);

        return $m->invoke($r, $at, [], $empresa);
    };
    $definirEnv = static function (array $kv): void {
        foreach ($kv as $k => $v) {
            if ($v === null) {
                unset($_ENV[$k]);
            } else {
                $_ENV[$k] = $v;
            }
        }
    };

    $cnpjCli = '11222333000181';
    $pdo->prepare("INSERT INTO tb_cliente (nome, razao_social_normalizada, cnpj, ativo, exige_pesagem, tem_pernoite) VALUES ('CLI PESAGEM', 'CLI PESAGEM', :c, 1, 0, 0)")->execute(['c' => $cnpjCli]);

    $idTotem = $amb['totem'];
    $fix = talentCriarAtendimentoPronto($pdo, $dao, $idTotem, 'expedicao', 'CAV1A23', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-CAR-1');
    $id = $fix['id_atendimento'];
    $reb = ['exige_carreta' => 1, 'placa_reboque' => 'REB1A23', 'crlv_reboque_uf' => 'MG', 'crlv_reboque_rntc' => '87654321', 'crlv_reboque_ano' => 2026, 'crlv_reboque_tipo_veiculo' => 'SEMIRREBOQUE', 'reboque_tipo_talent' => 'Fechada/Baú', 'veiculo_tipo_talent' => 'Cavalo Mecânico'];
    $atualizar = static function (array $campos) use ($pdo, $id): array {
        $sets = [];
        foreach (array_keys($campos) as $c) {
            $sets[] = "`{$c}` = :{$c}";
        }
        $pdo->prepare('UPDATE tb_atendimento SET ' . implode(',', $sets) . ' WHERE id_atendimento = :id')->execute($campos + ['id' => $id]);

        return (new AtendimentoDao($pdo))->buscarPorId($id);
    };
    $tentar = static function (callable $f): ?string {
        try {
            $f();

            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    };

    // ============================================================
    hdSecao('1. reboque: so com VEICULO_CARRETA_ATIVO=true E exige_carreta=1');
    // ============================================================
    $at = $atualizar($reb);
    $definirEnv(['VEICULO_CARRETA_ATIVO' => 'true', 'TALENT_ENVIAR_PESAGEM_PERNOITE' => 'true']);
    $p = $montar($rn, $at);
    carAfirmar('flag true + exige_carreta=1: reboque presente', isset($p['reboque']) && is_array($p['reboque']));
    carAfirmar('reboque.placa = REB1A23', ($p['reboque']['placa'] ?? null) === 'REB1A23');
    carAfirmar('reboque.uf = MG', ($p['reboque']['uf'] ?? null) === 'MG');
    carAfirmar('reboque.rntc = 87654321', ($p['reboque']['rntc'] ?? null) === '87654321');
    carAfirmar('reboque.anoLicenciamento e INTEIRO 2026 (nao string)', ($p['reboque']['anoLicenciamento'] ?? null) === 2026);
    carAfirmar('reboque.tipo = reboque_tipo_talent escolhido no modal (Fechada/Baú)', ($p['reboque']['tipo'] ?? null) === 'Fechada/Baú');
    carAfirmar('reboque so tem as chaves placa/uf/rntc/tipo/anoLicenciamento (nada de campo extra/null)', array_keys($p['reboque']) === ['placa', 'uf', 'rntc', 'tipo', 'anoLicenciamento']);
    carAfirmar('veiculo.tipo = veiculo_tipo_talent escolhido no modal (Cavalo Mecânico), nao crlv_tipo_veiculo (CAMINHAO)', $p['veiculo']['tipo'] === 'Cavalo Mecânico');
    carAfirmar('veiculo.anoLicenciamento = crlv_ano do CRLV principal como INTEIRO (2025), nao crlv_reboque_ano', ($p['veiculo']['anoLicenciamento'] ?? null) === 2025);
    carAfirmar('veiculo continua com placa/uf/rntc do cavalo (nao e sobrescrito pelo reboque)', $p['veiculo']['placa'] === 'CAV1A23' && $p['veiculo']['uf'] === 'SP' && $p['veiculo']['rntc'] === '12345678');
    carAfirmar('JSON do payload nao contem null', !str_contains((string) json_encode($p), ':null'));

    foreach (['false', 'TRUE', '1', '', 'sim', null] as $valor) {
        $definirEnv(['VEICULO_CARRETA_ATIVO' => $valor]);
        $r = $montar($rn, $at);
        carAfirmar('VEICULO_CARRETA_ATIVO=' . var_export($valor, true) . ' (so o literal "true" liga): reboque AUSENTE', !array_key_exists('reboque', $r));
    }
    $definirEnv(['VEICULO_CARRETA_ATIVO' => 'true']);
    $at0 = $atualizar(['exige_carreta' => 0]);
    carAfirmar('flag true + exige_carreta=0 (mesmo com placa_reboque preenchida): reboque AUSENTE', !array_key_exists('reboque', $montar($rn, $at0)));

    // ============================================================
    hdSecao('2. reboque: falha FECHADA e normalizacao');
    // ============================================================
    $at = $atualizar($reb);
    foreach ([
        'sem UF (vazia)' => ['crlv_reboque_uf' => ''],
        'UF nula' => ['crlv_reboque_uf' => null],
        'UF invalida (XX)' => ['crlv_reboque_uf' => 'XX'],
        'sem placa (vazia)' => ['placa_reboque' => ''],
        'placa nula' => ['placa_reboque' => null],
        'placa so simbolos' => ['placa_reboque' => '---'],
    ] as $nome => $mud) {
        $atx = array_replace($at, $mud);
        $msg = $tentar(fn () => $montar($rn, $atx));
        carAfirmar("{$nome}: montarPayload lanca reboque_invalido (nao envia payload parcial)", $msg === 'reboque_invalido');
    }
    $atx = array_replace($at, ['placa_reboque' => 'reb-1a23', 'crlv_reboque_uf' => ' mg ']);
    $r = $montar($rn, $atx);
    carAfirmar('placa minuscula/com hifen e UF minuscula com espacos normalizadas (REB1A23/MG)', $r['reboque']['placa'] === 'REB1A23' && $r['reboque']['uf'] === 'MG');
    $atx = array_replace($at, ['crlv_reboque_rntc' => '  ']);
    carAfirmar('rntc em branco: reboque.rntc === 0 (inteiro, sem string vazia, nao omitido)', ($montar($rn, $atx)['reboque']['rntc'] ?? null) === 0);
    $atx = array_replace($at, ['crlv_reboque_ano' => 0]);
    carAfirmar('ano 0: anoLicenciamento OMITIDO', !array_key_exists('anoLicenciamento', $montar($rn, $atx)['reboque']));
    $atx = array_replace($at, ['crlv_reboque_ano' => null]);
    carAfirmar('ano nulo: anoLicenciamento OMITIDO', !array_key_exists('anoLicenciamento', $montar($rn, $atx)['reboque']));

    // ============================================================
    hdSecao('3. exigePesagem / temPernoite');
    // ============================================================
    $definirEnv(['VEICULO_CARRETA_ATIVO' => 'true', 'TALENT_ENVIAR_PESAGEM_PERNOITE' => 'true']);
    $at = $atualizar(['exige_carreta' => 0]);

    $pdo->prepare('UPDATE tb_cliente SET exige_pesagem = 0, tem_pernoite = 0 WHERE cnpj = :c')->execute(['c' => $cnpjCli]);
    $p = $montar($rn, $at);
    carAfirmar('cliente exige_pesagem=0 -> exigePesagem === false (booleano)', array_key_exists('exigePesagem', $p) && $p['exigePesagem'] === false);
    carAfirmar('cliente tem_pernoite=0 -> temPernoite === false (booleano)', array_key_exists('temPernoite', $p) && $p['temPernoite'] === false);
    $pdo->prepare('UPDATE tb_cliente SET exige_pesagem = 1 WHERE cnpj = :c')->execute(['c' => $cnpjCli]);
    $p = $montar($rn, $at);
    carAfirmar('cliente exige_pesagem=1 -> exigePesagem === true', $p['exigePesagem'] === true);
    $pdo->prepare('UPDATE tb_cliente SET exige_pesagem = 0, tem_pernoite = 1 WHERE cnpj = :c')->execute(['c' => $cnpjCli]);
    $p = $montar($rn, $at);
    carAfirmar('cliente tem_pernoite=1 -> temPernoite === true (booleano), independente de exigePesagem=0', $p['temPernoite'] === true && $p['exigePesagem'] === false);
    $pdo->prepare('UPDATE tb_cliente SET tem_pernoite = 0 WHERE cnpj = :c')->execute(['c' => $cnpjCli]);

    $atInexistente = $atualizar(['cliente_cnpj' => '45723174000110']);
    carAfirmar('cliente INEXISTENTE em tb_cliente -> fallback exigePesagem=true', $montar($rn, $atInexistente)['exigePesagem'] === true);
    $atualizar(['cliente_cnpj' => $cnpjCli]);

    $rnLanca = new TalentRn(new TalentClient('', ''), $dao, $amb['storage'], null, static function (string $c): ?bool {
        throw new \RuntimeException('consulta indisponivel');
    });
    carAfirmar('consulta LANCA excecao -> fallback true (nao derruba o check-in)', $montar($rnLanca, $at)['exigePesagem'] === true);
    $rnNull = new TalentRn(new TalentClient('', ''), $dao, $amb['storage'], null, static fn (string $c): ?bool => null);
    carAfirmar('consulta devolve null -> true', $montar($rnNull, $at)['exigePesagem'] === true);
    $rnSem = new TalentRn(new TalentClient('', ''), $dao, $amb['storage']);
    carAfirmar('TalentRn sem closure de pesagem (construtor antigo) -> true', $montar($rnSem, $at)['exigePesagem'] === true);
    carAfirmar('TalentRn sem closure de pernoite (construtor antigo) -> temPernoite false', $montar($rnSem, $at)['temPernoite'] === false);
    $atInexPern = $atualizar(['cliente_cnpj' => '45723174000110']);
    carAfirmar('cliente INEXISTENTE -> temPernoite false', $montar($rn, $atInexPern)['temPernoite'] === false);
    $atualizar(['cliente_cnpj' => $cnpjCli]);

    // ambiguo (2 linhas com o mesmo CNPJ: so possivel sem a UNIQUE; simula dado sujo)
    $pdo->exec('ALTER TABLE tb_cliente DROP INDEX cnpj');
    $pdo->prepare("INSERT INTO tb_cliente (nome, razao_social_normalizada, cnpj, ativo, exige_pesagem) VALUES ('CLI DUP', 'CLI DUP', :c, 1, 1)")->execute(['c' => $cnpjCli]);
    $pdo->prepare('UPDATE tb_cliente SET exige_pesagem = 0 WHERE nome = :n')->execute(['n' => 'CLI PESAGEM']);
    carAfirmar('cliente AMBIGUO (2 linhas, uma exige=0 e outra exige=1) -> fallback true', $montar($rn, $at)['exigePesagem'] === true);
    $pdo->prepare('DELETE FROM tb_cliente WHERE nome = :n')->execute(['n' => 'CLI DUP']);
    $pdo->exec('ALTER TABLE tb_cliente ADD UNIQUE KEY cnpj (cnpj)');

    // DAO direto
    $cd = new ClienteGestaoDao($pdo);
    carAfirmar('DAO: CNPJ com pontuacao e normalizado (exige=0 -> false)', $cd->exigePesagemPorCnpj('11.222.333/0001-81') === false);
    carAfirmar('DAO: CNPJ com menos de 14 digitos -> null', $cd->exigePesagemPorCnpj('1122233300018') === null);
    carAfirmar('DAO: CNPJ vazio -> null', $cd->exigePesagemPorCnpj('') === null);
    $pdo->prepare('UPDATE tb_cliente SET exige_pesagem = 1 WHERE cnpj = :c')->execute(['c' => $cnpjCli]);
    carAfirmar('DAO: exige=1 -> true', $cd->exigePesagemPorCnpj($cnpjCli) === true);

    // consulta indisponivel de verdade: coluna removida
    $pdo->exec('ALTER TABLE tb_cliente DROP COLUMN exige_pesagem');
    $logAntes = ini_get('error_log');
    $tmpLog = $amb['tmp'] . DIRECTORY_SEPARATOR . 'dao_erro.log';
    ini_set('error_log', $tmpLog);
    $resIndisp = $cd->exigePesagemPorCnpj($cnpjCli);
    ini_set('error_log', (string) $logAntes);
    carAfirmar('DAO: tabela/coluna indisponivel -> null (sem excecao)', $resIndisp === null);
    carAfirmar('payload com consulta realmente indisponivel -> exigePesagem=true', $montar($rn, $at)['exigePesagem'] === true);
    $logTxt = (string) @file_get_contents($tmpLog);
    carAfirmar('log da falha e sanitizado (so classe da excecao; sem SQL/CNPJ)', str_contains($logTxt, 'consulta da pesagem do cliente indisponivel') && !str_contains($logTxt, $cnpjCli) && !str_contains($logTxt, 'SELECT'));
    $pdo->exec('ALTER TABLE tb_cliente ADD COLUMN exige_pesagem TINYINT(1) NOT NULL DEFAULT 0 AFTER ativo');
    $pdo->prepare('UPDATE tb_cliente SET exige_pesagem = 1 WHERE cnpj = :c')->execute(['c' => $cnpjCli]);

    // a consulta le tb_cliente, nao o banco externo
    $codigoDao = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Dao/ClienteGestaoDao.php');
    $iniFn = strpos($codigoDao, 'function exigePesagemPorCnpj');
    $fimFn = strpos($codigoDao, 'function obterLock');
    $corpoFn = substr($codigoDao, (int) $iniFn, (int) $fimFn - (int) $iniFn);
    carAfirmar('exigePesagemPorCnpj consulta "FROM tb_cliente" (tabela do totem)', str_contains($corpoFn, 'FROM tb_cliente'));
    carAfirmar('exigePesagemPorCnpj NAO usa ConexaoGestaoColetas/banco externo', !str_contains($corpoFn, 'ConexaoGestaoColetas') && !str_contains($corpoFn, 'GESTAO_COLETAS'));
    $_ENV['GESTAO_COLETAS_DB_NAME'] = 'qa_banco_externo_inexistente_xyz';
    carAfirmar('com GESTAO_COLETAS_DB_NAME inexistente a pesagem continua vindo de tb_cliente (true)', $cd->exigePesagemPorCnpj($cnpjCli) === true);
    $_ENV['GESTAO_COLETAS_DB_NAME'] = $amb['banco'];
    $atualizar(['cliente_cnpj' => $cnpjCli]);

    // TALENT_ENVIAR_PESAGEM_PERNOITE
    $at = $atualizar(['exige_carreta' => 0]);
    $definirEnv(['TALENT_ENVIAR_PESAGEM_PERNOITE' => 'false']);
    $p = $montar($rn, $at);
    carAfirmar('TALENT_ENVIAR_PESAGEM_PERNOITE=false -> exigePesagem e temPernoite AUSENTES', !array_key_exists('exigePesagem', $p) && !array_key_exists('temPernoite', $p));
    foreach (['true', 'FALSE', '0', '', null] as $v) {
        $definirEnv(['TALENT_ENVIAR_PESAGEM_PERNOITE' => $v]);
        $p = $montar($rn, $at);
        carAfirmar('TALENT_ENVIAR_PESAGEM_PERNOITE=' . var_export($v, true) . ' (so o literal "false" omite) -> campos PRESENTES', array_key_exists('exigePesagem', $p) && array_key_exists('temPernoite', $p));
    }

    // ============================================================
    hdSecao('4. (g) flag de carreta ausente/false: payload do fluxo antigo (+ campos de pesagem)');
    // ============================================================
    $at = $atualizar($reb);
    $definirEnv(['VEICULO_CARRETA_ATIVO' => null, 'TALENT_ENVIAR_PESAGEM_PERNOITE' => 'false']);
    $p = $montar($rn, $at);
    carAfirmar('flag ausente + pesagem desligada: chaves = fluxo antigo (cnpjArmazem, cnpjDepositante, tipoEmbDesemb, veiculo, motorista, doctos, anexosGZip)', array_keys($p) === ['cnpjArmazem', 'cnpjDepositante', 'tipoEmbDesemb', 'veiculo', 'motorista', 'doctos', 'anexosGZip']);
    $definirEnv(['TALENT_ENVIAR_PESAGEM_PERNOITE' => 'true']);
    $p = $montar($rn, $at);
    carAfirmar('flag ausente + pesagem ligada: so exigePesagem/temPernoite sao acrescidos (sem reboque)', !array_key_exists('reboque', $p) && array_key_exists('exigePesagem', $p));

    hdSecao('6. tipos Talent (modal): veiculo.tipo, reboque.tipo, anoLicenciamento, rntc opcional, flag desligada');
    $definirEnv(['VEICULO_CARRETA_ATIVO' => 'true', 'TALENT_ENVIAR_PESAGEM_PERNOITE' => 'true']);
    $at = $atualizar($reb);
    $p = $montar($rn, $at);
    carAfirmar('veiculo = {placa,uf,rntc,tipo,anoLicenciamento} nessa ordem', array_keys($p['veiculo']) === ['placa', 'uf', 'rntc', 'tipo', 'anoLicenciamento']);
    carAfirmar('veiculo.anoLicenciamento e int (JSON sem aspas)', str_contains((string) json_encode($p['veiculo']), '"anoLicenciamento":2025'));
    $atx = array_replace($at, ['crlv_ano' => null]);
    carAfirmar('crlv_ano nulo: veiculo.anoLicenciamento OMITIDO (opcional)', !array_key_exists('anoLicenciamento', $montar($rn, $atx)['veiculo']));
    $atx = array_replace($at, ['crlv_ano' => 0]);
    carAfirmar('crlv_ano 0: veiculo.anoLicenciamento OMITIDO', !array_key_exists('anoLicenciamento', $montar($rn, $atx)['veiculo']));
    $atx = array_replace($at, ['crlv_ano' => 2026, 'crlv_reboque_ano' => 2019]);
    $pp = $montar($rn, $atx);
    carAfirmar('anos independentes: veiculo=2026 (crlv_ano) e reboque=2019 (crlv_reboque_ano)', $pp['veiculo']['anoLicenciamento'] === 2026 && $pp['reboque']['anoLicenciamento'] === 2019);

    foreach (['vazio' => '', 'nulo' => null, 'so espacos' => '   '] as $nome => $v) {
        $atx = array_replace($at, ['veiculo_tipo_talent' => $v]);
        carAfirmar("flag ativa + veiculo_tipo_talent {$nome}: RuntimeException veiculo_invalido (nao cai no crlv_tipo_veiculo)", $tentar(fn () => $montar($rn, $atx)) === 'veiculo_invalido');
    }
    $atx = array_replace($at, ['veiculo_tipo_talent' => str_repeat('X', 31)]);
    carAfirmar('flag ativa + veiculo_tipo_talent com 31 caracteres: veiculo_invalido (limite 30)', $tentar(fn () => $montar($rn, $atx)) === 'veiculo_invalido');
    $atx = array_replace($at, ['veiculo_tipo_talent' => str_repeat('X', 30)]);
    carAfirmar('flag ativa + veiculo_tipo_talent com 30 caracteres: aceito', ($montar($rn, $atx)['veiculo']['tipo'] ?? null) === str_repeat('X', 30));
    $atx = array_replace($at, ['veiculo_tipo_talent' => ' Cavalo Mecânico ']);
    $atx = array_replace($at, ['veiculo_tipo_talent' => str_repeat('Ú', 31)]);
    carAfirmar('flag ativa + veiculo_tipo_talent com 31 caracteres acentuados (multibyte): veiculo_invalido (limite em caracteres, nao bytes)', $tentar(fn () => $montar($rn, $atx)) === 'veiculo_invalido');
    $atx = array_replace($at, ['veiculo_tipo_talent' => str_repeat('Ú', 30)]);
    carAfirmar('flag ativa + veiculo_tipo_talent com 30 caracteres acentuados (60 bytes): aceito', ($montar($rn, $atx)['veiculo']['tipo'] ?? null) === str_repeat('Ú', 30));
    foreach (['Moto (coleta)', '3/4', 'Veículo passeio', 'Pick-up', 'Furgão', 'Utilitário'] as $vTexto) {
        $atx = array_replace($at, ['veiculo_tipo_talent' => $vTexto, 'exige_carreta' => 0, 'reboque_tipo_talent' => null]);
        carAfirmar("veiculo_tipo_talent '{$vTexto}' (acento/barra/parenteses): enviado sem alteracao", ($montar($rn, $atx)['veiculo']['tipo'] ?? null) === $vTexto);
    }
    foreach (['Rodotrem Porta Container 20', 'Rodotrem Porta Container 40', 'Fechada/Baú', 'Rodotrem Graneleiro'] as $rTexto) {
        $atx = array_replace($at, ['reboque_tipo_talent' => $rTexto]);
        carAfirmar("reboque_tipo_talent '{$rTexto}': aceito e enviado sem alteracao", ($montar($rn, $atx)['reboque']['tipo'] ?? null) === $rTexto);
    }
    carAfirmar('veiculo_tipo_talent com espacos nas pontas: enviado aparado', $montar($rn, $atx)['veiculo']['tipo'] === 'Cavalo Mecânico');
    foreach (['vazio' => '', 'nulo' => null] as $nome => $v) {
        $atx = array_replace($at, ['reboque_tipo_talent' => $v]);
        carAfirmar("flag ativa + exige_carreta=1 + reboque_tipo_talent {$nome}: reboque_invalido", $tentar(fn () => $montar($rn, $atx)) === 'reboque_invalido');
    }
    $atx = array_replace($at, ['reboque_tipo_talent' => str_repeat('R', 31)]);
    carAfirmar('reboque_tipo_talent com 31 caracteres: reboque_invalido (limite 30)', $tentar(fn () => $montar($rn, $atx)) === 'reboque_invalido');
    $atx = array_replace($at, ['reboque_tipo_talent' => str_repeat('Ú', 31)]);
    carAfirmar('reboque_tipo_talent com 31 caracteres acentuados: reboque_invalido', $tentar(fn () => $montar($rn, $atx)) === 'reboque_invalido');
    $atx = array_replace($at, ['reboque_tipo_talent' => str_repeat('Ú', 30)]);
    carAfirmar('reboque_tipo_talent com 30 caracteres acentuados (60 bytes): aceito', ($montar($rn, $atx)['reboque']['tipo'] ?? null) === str_repeat('Ú', 30));

    $atx = array_replace($at, ['crlv_reboque_rntc' => null]);
    $pp = $montar($rn, $atx);
    carAfirmar('rntc do reboque AUSENTE nao bloqueia: payload montado, reboque.rntc === 0 e com tipo/ano', ($pp['reboque']['rntc'] ?? null) === 0 && $pp['reboque']['tipo'] === 'Fechada/Baú' && array_keys($pp['reboque']) === ['placa', 'uf', 'rntc', 'tipo', 'anoLicenciamento']);
    $atx = array_replace($at, ['crlv_reboque_rntc' => '']);
    carAfirmar('rntc do reboque vazio: enviado como 0 inteiro e nao bloqueia', ($montar($rn, $atx)['reboque']['rntc'] ?? null) === 0);
    carAfirmar('rntc do reboque presente: enviado', $montar($rn, $at)['reboque']['rntc'] === '87654321');

    $at0 = $atualizar(['exige_carreta' => 0, 'reboque_tipo_talent' => null, 'veiculo_tipo_talent' => 'Truck']);
    $pp = $montar($rn, $at0);
    carAfirmar('sem carreta: veiculo.tipo=Truck (modal), sem reboque', $pp['veiculo']['tipo'] === 'Truck' && !array_key_exists('reboque', $pp));

    $at = $atualizar($reb);
    foreach (['false', null] as $valor) {
        $definirEnv(['VEICULO_CARRETA_ATIVO' => $valor]);
        $pp = $montar($rn, $at);
        carAfirmar('LEGADO (flag ' . var_export($valor, true) . '): veiculo.tipo = crlv_tipo_veiculo (CAMINHAO), sem reboque', $pp['veiculo']['tipo'] === 'CAMINHAO' && !array_key_exists('reboque', $pp));
        $atx = array_replace($at, ['veiculo_tipo_talent' => null]);
        carAfirmar('LEGADO: veiculo_tipo_talent vazio NAO bloqueia', ($montar($rn, $atx)['veiculo']['tipo'] ?? null) === 'CAMINHAO');
        $atx = array_replace($at, ['crlv_tipo_veiculo' => '']);
        carAfirmar('LEGADO: crlv_tipo_veiculo vazio continua bloqueando (veiculo_invalido)', $tentar(fn () => $montar($rn, $atx)) === 'veiculo_invalido');
        carAfirmar('LEGADO: veiculo.anoLicenciamento = crlv_ano tambem enviado (decisao 3, independe da flag)', ($pp['veiculo']['anoLicenciamento'] ?? null) === 2025);
    }
    $definirEnv(['VEICULO_CARRETA_ATIVO' => 'true']);

    // ============================================================
    hdSecao('5. envio real ao MOCK LOCAL: reboque viaja; reboque invalido nao chama o Talent');
    // ============================================================
    $mock = carIniciarTalentCaptura($amb);
    carAfirmar('mock local do Talent no ar (127.0.0.1)', $mock !== null);
    if ($mock !== null) {
        $definirEnv(['VEICULO_CARRETA_ATIVO' => 'true', 'TALENT_ENVIAR_PESAGEM_PERNOITE' => 'true']);
        $rnMock = new TalentRn(new TalentClient($mock['url'], 'chave-falsa'), $dao, $amb['storage'], null, $consulta, $consultaPernoite);
        $at = $atualizar($reb);
        $res = $rnMock->processarCheckin($at, $empresa, []);
        $cap = carTalentCapturas($mock);
        carAfirmar('processarCheckin -> ENVIADO e exatamente 1 requisicao ao mock', ($res['status'] ?? null) === 'ENVIADO' && count($cap) === 1);
        $corpo = $cap[0] ?? [];
        carAfirmar('corpo recebido: caminho /Portaria/Checkin', ($corpo['_caminho'] ?? null) === '/Portaria/Checkin');
        carAfirmar('corpo recebido: reboque {placa,uf,rntc,tipo,anoLicenciamento=2026 (inteiro no JSON)}', ($corpo['reboque'] ?? null) === ['placa' => 'REB1A23', 'uf' => 'MG', 'rntc' => '87654321', 'tipo' => 'Fechada/Baú', 'anoLicenciamento' => 2026]);
        carAfirmar('corpo recebido: veiculo {placa,uf,rntc,tipo=Cavalo Mecânico,anoLicenciamento=2025 (inteiro no JSON)}', ($corpo['veiculo'] ?? null) === ['placa' => 'CAV1A23', 'uf' => 'SP', 'rntc' => '12345678', 'tipo' => 'Cavalo Mecânico', 'anoLicenciamento' => 2025]);
        carAfirmar('corpo recebido: exigePesagem=true (cliente exige=1) e temPernoite=false', ($corpo['exigePesagem'] ?? null) === true && ($corpo['temPernoite'] ?? null) === false);

        // segundo atendimento: reboque invalido -> falha fechada, nenhuma requisicao nova
        $fix2 = talentCriarAtendimentoPronto($pdo, $dao, $idTotem, 'expedicao', 'CAV2B34', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-CAR-2');
        $pdo->prepare('UPDATE tb_atendimento SET exige_carreta = 1, placa_reboque = :p, crlv_reboque_uf = NULL WHERE id_atendimento = :id')->execute(['p' => 'REB2B34', 'id' => $fix2['id_atendimento']]);
        $at2 = $dao->buscarPorId($fix2['id_atendimento']);
        $res2 = $rnMock->processarCheckin($at2, $empresa, []);
        carAfirmar('reboque sem UF: status ERRO_REPROCESSAVEL com erro_categoria erro_montagem_payload', ($res2['status'] ?? null) === 'ERRO_REPROCESSAVEL' && ($res2['erro_categoria'] ?? null) === 'erro_montagem_payload');
        carAfirmar('reboque sem UF: ZERO requisicao nova ao Talent (falha fechada antes do envio)', count(carTalentCapturas($mock)) === 1);
        $st2 = $dao->buscarPorId($fix2['id_atendimento']);
        carAfirmar('reboque sem UF: talent_checkin_status = ERRO_REPROCESSAVEL (reenviavel apos corrigir)', ($st2['talent_checkin_status'] ?? null) === 'ERRO_REPROCESSAVEL');
    }
} finally {
    carPararTalent($mock);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_carreta_payload_talent');
