<?php

/**
 * RNTRC deixou de ser obrigatorio (backend). Prova:
 *  (a) confirmacao e finalizar NAO recusam RNTRC vazio/ausente (nenhum 422 por RNTRC);
 *  (b) payload do Talent: veiculo.rntc = 0 (int; json_encode gera 0, nao "0" nem null) quando vazio
 *      e o valor informado (string, como antes) quando preenchido;
 *  (c) Expedicao e Recebimento, com e sem reboque.
 * Seguranca: banco qa_ descartavel (qa_carreta_infra) + storage temporario; Talent = php -S local
 * (127.0.0.1). Nunca toca udlog_totem nem o Talent/SIC/VIO reais.
 * Uso: php tests/manual/teste_rntrc_opcional.php
 */
require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;
use App\Dao\AtendimentoNotaDao;
use App\Dao\ClienteGestaoDao;
use App\Dao\EmpresaDao;
use App\Rn\TalentClient;
use App\Rn\TalentRn;

$amb = null;
$mock = null;
try {
    $amb = carAmbiente('rntrc_opcional');
    $pdo = $amb['pdo'];
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $dao = new AtendimentoDao($pdo);
    $ano = (int) date('Y');
    $empresa = (new EmpresaDao($pdo))->buscarPorId(1);
    $cnpjCli = '11222333000181';
    $pdo->prepare("INSERT INTO tb_cliente (nome, razao_social_normalizada, cnpj, ativo, exige_pesagem) VALUES ('CLI RNTRC', 'CLI RNTRC', :c, 1, 0)")->execute(['c' => $cnpjCli]);
    $_ENV['STORAGE_PATH'] = $amb['storage'];

    $consulta = static fn (string $cnpj): ?bool => (new ClienteGestaoDao($pdo))->exigePesagemPorCnpj($cnpj);
    $consultaPernoite = static fn (string $cnpj): ?bool => (new ClienteGestaoDao($pdo))->temPernoitePorCnpj($cnpj);
    $rn = new TalentRn(new TalentClient('', ''), $dao, $amb['storage'], null, $consulta, $consultaPernoite);
    $montar = static function (array $at) use ($rn, $empresa): array {
        return $rn->montarPayloadSemAnexos($at, [['numero_nota' => '12345']], $empresa);
    };

    // ------------------------------------------------------------------
    hdSecao('1. payload Talent (TalentRn::montarPayloadSemAnexos, mesma montagem do montarPayload): rntc vazio = 0 inteiro; preenchido = valor');
    // ------------------------------------------------------------------
    foreach (['expedicao' => 'RNA1A23', 'recebimento' => 'RNA2B34'] as $tipo => $placa) {
        foreach ([false, true] as $carreta) {
            $rot = $tipo . ($carreta ? ' com reboque' : ' sem reboque');
            $_ENV['VEICULO_CARRETA_ATIVO'] = $carreta ? 'true' : 'false';
            $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], $tipo, $placa . ($carreta ? 'X' : ''), $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', $tipo === 'expedicao' ? 'OC-RN1' : null);
            $at = $dao->buscarPorId($f['id_atendimento']);
            if ($carreta) {
                $at = array_replace($at, ['exige_carreta' => 1, 'placa_reboque' => 'REB1A23', 'crlv_reboque_uf' => 'MG', 'crlv_reboque_rntc' => '87654321', 'crlv_reboque_ano' => $ano, 'reboque_tipo_talent' => 'Fechada/Baú', 'veiculo_tipo_talent' => 'Cavalo Mecânico']);
            }
            foreach ([null, '', '   '] as $vazio) {
                $rotV = $rot . ' / crlv_rntc ' . var_export($vazio, true);
                $p = $montar(array_replace($at, ['crlv_rntc' => $vazio]));
                carAfirmar("{$rotV}: nao lanca veiculo_invalido, veiculo.rntc === 0 (int)", array_key_exists('rntc', $p['veiculo']) && $p['veiculo']['rntc'] === 0);
                $json = json_encode($p['veiculo']);
                carAfirmar("{$rotV}: json_encode gera \"rntc\":0 (nao \"0\", nao null)", str_contains($json, '"rntc":0,') && !str_contains($json, '"rntc":"') && !str_contains($json, '"rntc":null'));
                carAfirmar("{$rotV}: demais campos do veiculo intactos (placa/uf/tipo)", $p['veiculo']['uf'] === 'SP' && $p['veiculo']['tipo'] !== '' && $p['veiculo']['placa'] !== '');
                if ($carreta) {
                    carAfirmar("{$rotV}: reboque inalterado (rntc do reboque informado continua string)", ($p['reboque']['rntc'] ?? null) === '87654321');
                }
            }
            $p = $montar(array_replace($at, ['crlv_rntc' => ' 12345678 ']));
            carAfirmar("{$rot}: RNTRC informado enviado como antes (string trimada)", $p['veiculo']['rntc'] === '12345678');
            carAfirmar("{$rot}: json do informado = \"rntc\":\"12345678\"", str_contains(json_encode($p['veiculo']), '"rntc":"12345678"'));
            $p = $montar(array_replace($at, ['crlv_rntc' => '0']));
            carAfirmar("{$rot}: RNTRC digitado '0' segue como informado (string), sem conversao", $p['veiculo']['rntc'] === '0');
            if ($carreta) {
                foreach ([null, '', '   '] as $vazioR) {
                    $rotR = $rot . ' / crlv_reboque_rntc ' . var_export($vazioR, true);
                    $p = $montar(array_replace($at, ['crlv_rntc' => null, 'crlv_reboque_rntc' => $vazioR]));
                    carAfirmar("{$rotR}: reboque.rntc === 0 (int, nao omitido) e cavalo = 0", array_key_exists('rntc', $p['reboque']) && $p['reboque']['rntc'] === 0 && $p['veiculo']['rntc'] === 0);
                    $jr = json_encode($p['reboque']);
                    carAfirmar("{$rotR}: json do reboque tem \"rntc\":0 (nao string, nao null)", str_contains($jr, '"rntc":0,') && !str_contains($jr, '"rntc":"') && !str_contains($jr, '"rntc":null'));
                    carAfirmar("{$rotR}: placa/uf/tipo/anoLicenciamento do reboque intactos", $p['reboque']['placa'] === 'REB1A23' && $p['reboque']['uf'] === 'MG' && $p['reboque']['tipo'] === 'Fechada/Baú' && $p['reboque']['anoLicenciamento'] === $ano);
                }
                $p = $montar(array_replace($at, ['crlv_rntc' => '12345678', 'crlv_reboque_rntc' => ' 87654321 ']));
                carAfirmar("{$rot}: reboque.rntc informado = string trimada", $p['reboque']['rntc'] === '87654321' && $p['veiculo']['rntc'] === '12345678');
                foreach (['placa_reboque' => '', 'crlv_reboque_uf' => '', 'reboque_tipo_talent' => ''] as $col => $v) {
                    $msg = null;
                    try {
                        $montar(array_replace($at, [$col => $v, 'crlv_reboque_rntc' => null]));
                    } catch (Throwable $e) {
                        $msg = $e->getMessage();
                    }
                    carAfirmar("{$rot}: reboque sem {$col} e sem rntc continua lancando reboque_invalido", $msg === 'reboque_invalido');
                }
            } else {
                $p = $montar(array_replace($at, ['crlv_reboque_rntc' => null]));
                carAfirmar("{$rot}: sem carreta nao ha chave reboque", !array_key_exists('reboque', $p));
            }
        }
    }
    $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'RNV9Z99', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-RN9');
    $_ENV['VEICULO_CARRETA_ATIVO'] = 'false';
    $atV = $dao->buscarPorId($f['id_atendimento']);
    foreach (['placa' => 'veiculo_invalido', 'crlv_uf' => 'veiculo_invalido', 'crlv_tipo_veiculo' => 'veiculo_invalido'] as $col => $esperado) {
        $msg = null;
        try {
            $montar(array_replace($atV, [$col => '', 'crlv_rntc' => null]));
        } catch (Throwable $e) {
            $msg = $e->getMessage();
        }
        carAfirmar("placa/UF/tipo continuam obrigatorios ({$col} vazio -> {$esperado})", $msg === $esperado);
    }

    // ------------------------------------------------------------------
    hdSecao('2. confirmacao (salvar-etapa) sem RNTRC nao recusa (Exp e Rec)');
    // ------------------------------------------------------------------
    $conf = static fn (array $extra = []): array => array_replace(['motorista_nome' => 'MOTORISTA QA', 'motorista_cpf' => '11144477735', 'cnh_validade' => '31/12/2035', 'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_tipo_veiculo' => 'CAMINHAO'], $extra);
    foreach (['expedicao' => ['exp_confirmacao', ['ordem_coleta' => 'OC-RN']], 'recebimento' => ['rec_confirmacao', ['cliente_nome' => 'CLI RNTRC']]] as $tipo => [$etapa, $extra]) {
        $variantes = ['chave ausente' => $conf(), 'vazio' => $conf(['crlv_rntc' => '']), 'espacos' => $conf(['crlv_rntc' => '   '])];
        foreach ($variantes as $nome => $dados) {
            $c = carAtendimento($amb, $tipo, $etapa, 'RC' . random_int(10000, 99999), $extra);
            $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $c['id'], 'etapa' => 'confirmacao', 'dados' => $dados]);
            $row = carRow($amb, $c['id']);
            carAfirmar("{$tipo} / {$nome}: HTTP 200 sem CONFIRMACAO_INCOMPLETA e sem mencao a RNTRC", $r['status'] === 200 && ($r['json']['codigo'] ?? null) !== 'CONFIRMACAO_INCOMPLETA' && !str_contains($r['corpo'], 'RNTRC'));
            carAfirmar("{$tipo} / {$nome}: dados gravados, crlv_rntc nulo ou vazio (sem erro de banco)", $row['motorista_nome'] === 'MOTORISTA QA' && ($row['crlv_rntc'] === null || trim((string) $row['crlv_rntc']) === ''));
        }
        $c = carAtendimento($amb, $tipo, $etapa, 'RC' . random_int(10000, 99999), $extra);
        $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $c['id'], 'etapa' => 'confirmacao', 'dados' => $conf(['crlv_rntc' => '87654321'])]);
        carAfirmar("{$tipo} / informado: 200 e gravado", $r['status'] === 200 && carRow($amb, $c['id'])['crlv_rntc'] === '87654321');
        $c = carAtendimento($amb, $tipo, $etapa, 'RC' . random_int(10000, 99999), $extra);
        $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $c['id'], 'etapa' => 'confirmacao', 'dados' => $conf(['crlv_rntc' => str_repeat('9', 21)])]);
        carAfirmar("{$tipo} / 21 caracteres: limite de 20 mantido (422 CONFIRMACAO_INCOMPLETA em crlv_rntc)", $r['status'] === 422 && in_array('crlv_rntc', $r['json']['dados']['campos'] ?? [], true));
        $c = carAtendimento($amb, $tipo, $etapa, 'RC' . random_int(10000, 99999), $extra);
        $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $c['id'], 'etapa' => 'confirmacao', 'dados' => $conf(['crlv_tipo_veiculo' => ''])]);
        carAfirmar("{$tipo} / tipo de veiculo vazio continua obrigatorio e RNTRC nao e citado", $r['status'] === 422 && in_array('crlv_tipo_veiculo', $r['json']['dados']['campos'] ?? [], true) && !in_array('crlv_rntc', $r['json']['dados']['campos'] ?? [], true));
    }

    // ------------------------------------------------------------------
    hdSecao('3. finalizar sem RNTRC: 200, sem 422, e o Talent recebe rntc 0 (int)');
    // ------------------------------------------------------------------
    $mock = carIniciarTalentCaptura($amb);
    carAfirmar('mock local do Talent no ar (127.0.0.1)', $mock !== null);
    if ($mock === null) {
        throw new RuntimeException('mock indisponivel');
    }
    $amb['talent_url'] = $mock['url'];
    $envFin = ['TALENT_CHECKIN_ATIVO' => 'true'];
    $n = 0;
    $placaSeq = ['FNA1A23', 'FNB2B34', 'FNC3C45', 'FND4D56', 'FNE5E67', 'FNF6F78', 'FNG7G89', 'FNH8H90'];
    foreach (['expedicao', 'recebimento'] as $tipo) {
        foreach ([false, true] as $carreta) {
            foreach (['vazio' => null, 'informado' => '12345678'] as $quando => $valor) {
                $rot = $tipo . ($carreta ? ' com reboque' : ' sem reboque') . " / RNTRC {$quando}";
                $placa = $placaSeq[$n++];
                $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], $tipo, $placa, $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', $tipo === 'expedicao' ? 'OC-RNF' . $n : null);
                $id = $f['id_atendimento'];
                if ($tipo === 'recebimento') {
                    talentInserirNotaComNumero(new AtendimentoNotaDao($pdo), $id, 1, '12345');
                }
                $pdo->prepare('UPDATE tb_atendimento SET crlv_rntc = :r, crlv_snapshot_rntc = NULL WHERE id_atendimento = :i')->execute(['r' => $valor, 'i' => $id]);
                if ($carreta) {
                    $pdo->prepare("UPDATE tb_atendimento SET exige_carreta = 1, placa_reboque = 'REB1A23', crlv_reboque_uf = 'MG', crlv_reboque_rntc = :rr, crlv_reboque_ano = :a, crlv_reboque_origem_validacao = 'MANUAL', veiculo_tipo_talent = 'Cavalo Mecânico', reboque_tipo_talent = 'Fechada/Baú' WHERE id_atendimento = :i")->execute(['a' => $ano, 'i' => $id, 'rr' => $valor === null ? null : '87654321']);
                }
                $antes = count(carTalentCapturas($mock));
                $r = carAt($amb, 'finalizar', ['id_atendimento' => $id], $envFin + ['VEICULO_CARRETA_ATIVO' => $carreta ? 'true' : 'false']);
                $cap = carTalentCapturas($mock);
                $ultimo = $cap[count($cap) - 1] ?? [];
                $row = carRow($amb, $id);
                carAfirmar("{$rot}: HTTP 200 (sem 422 CONFIRMACAO_INCOMPLETA)", $r['status'] === 200 && ($r['json']['codigo'] ?? null) !== 'CONFIRMACAO_INCOMPLETA');
                carAfirmar("{$rot}: exatamente 1 POST ao Talent local e atendimento ENVIADO", count($cap) === $antes + 1 && $row['talent_checkin_status'] === 'ENVIADO');
                if ($valor === null) {
                    carAfirmar("{$rot}: corpo recebido veiculo.rntc === 0 (int, nao null/string)", array_key_exists('rntc', $ultimo['veiculo'] ?? []) && ($ultimo['veiculo']['rntc'] ?? null) === 0);
                } else {
                    carAfirmar("{$rot}: corpo recebido veiculo.rntc === '12345678'", ($ultimo['veiculo']['rntc'] ?? null) === '12345678');
                }
                if ($carreta) {
                    if ($valor === null) {
                        carAfirmar("{$rot}: corpo recebido reboque.rntc === 0 (int, nao omitido/null/string) e cavalo 0", array_key_exists('rntc', $ultimo['reboque'] ?? []) && ($ultimo['reboque']['rntc'] ?? null) === 0);
                    } else {
                        carAfirmar("{$rot}: reboque.rntc informado ('87654321') inalterado", ($ultimo['reboque']['rntc'] ?? null) === '87654321');
                    }
                } else {
                    carAfirmar("{$rot}: sem carreta, corpo sem chave reboque", !array_key_exists('reboque', $ultimo));
                }
            }
        }
    }

    hdSecao('4. finalizar: gate de pre-requisitos nao cita mais RNTRC, mas segue exigindo tipo');
    $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'FNI9I01', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-RNG');
    $pdo->prepare('UPDATE tb_atendimento SET crlv_rntc = NULL, crlv_tipo_veiculo = NULL WHERE id_atendimento = :i')->execute(['i' => $f['id_atendimento']]);
    $antes = count(carTalentCapturas($mock));
    $r = carAt($amb, 'finalizar', ['id_atendimento' => $f['id_atendimento']], $envFin + ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('sem RNTRC e sem tipo: 422 CONFIRMACAO_INCOMPLETA so com campos=[crlv_tipo_veiculo]', $r['status'] === 422 && ($r['json']['dados']['campos'] ?? null) === ['crlv_tipo_veiculo'] && !str_contains($r['corpo'], 'RNTRC'));
    carAfirmar('nenhuma chamada ao Talent nesse caso', count(carTalentCapturas($mock)) === $antes);
} finally {
    carPararTalent($mock);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_rntrc_opcional');
