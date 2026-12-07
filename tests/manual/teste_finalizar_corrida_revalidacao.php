<?php

/**
 * Suite QA: finalizar x reabertura/edicao concorrente (revalidacao dos pre-requisitos do check-in SOB LOCK) e
 * indicacao do ano gravado valido no 422 da confirmacao (cavalo).
 * Corrida deterministica: o teste segura SELECT ... FOR UPDATE na linha, dispara a chamada real (php-cgi) que ja
 * passou pela leitura inicial, espera o LOCK WAIT, altera a linha e libera. Talent = php -S local que captura o corpo.
 *
 * SEGURANCA: banco qa_ descartavel + storage temporario; VIO FALSO/inalcancavel; Talent mock local. Nunca toca em udlog_totem.
 * Uso: php tests/manual/teste_finalizar_corrida_revalidacao.php
 */

require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;
use App\Dao\AtendimentoNotaDao;

$amb = null;
$mock = null;
try {
    $amb = carAmbiente('fin_corrida');
    $pdo = $amb['pdo'];
    $mock = carIniciarTalentCaptura($amb);
    carAfirmar('mock Talent no ar', $mock !== null);
    if ($mock === null) {
        throw new \RuntimeException('mock Talent indisponivel');
    }
    $amb['talent_url'] = $mock['url'];
    $dao = new AtendimentoDao($pdo);
    $_ENV['STORAGE_PATH'] = $amb['storage'];

    $dia = ['QA_HOJE' => '2026-12-20', 'TALENT_CHECKIN_ATIVO' => 'true'];
    $reb = ['exige_carreta' => 1, 'crlv_reboque_uf' => 'MG', 'crlv_reboque_origem_validacao' => 'VIO_API_BR', 'veiculo_tipo_talent' => 'Cavalo Mecânico', 'reboque_tipo_talent' => 'Sider'];
    $criar = static function (string $tipo, string $placa, string $sufixo, array $extra) use ($pdo, $dao, $amb): int {
        $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], $tipo, $placa, '11222333000181', 'SP', true, '12345678', 'CAMINHAO', $tipo === 'expedicao' ? 'OC-' . $sufixo : null);
        $id = (int) $f['id_atendimento'];
        $extra += ['veiculo_tipo_talent' => 'Cavalo Mecânico', 'crlv_ano' => 2026, 'crlv_origem_validacao' => 'VIO_API_BR'];
        $sets = [];
        $bind = ['i' => $id];
        foreach ($extra as $col => $val) {
            $sets[] = "`{$col}` = :{$col}";
            $bind[$col] = $val;
        }
        $pdo->prepare('UPDATE tb_atendimento SET ' . implode(', ', $sets) . ' WHERE id_atendimento = :i')->execute($bind);
        if ($tipo === 'recebimento') {
            talentInserirNotaComNumero(new AtendimentoNotaDao($pdo), $id, 1, '12345');
        }

        return $id;
    };
    $capturas = static fn (): int => count(carTalentCapturas($mock));
    $erro = static fn (array $r): string => (string) ($r['json']['erro'] ?? '');
    $dados = static fn (array $r): array => is_array($r['json']['dados'] ?? null) ? $r['json']['dados'] : [];

    $esperarLock = static function () use ($pdo): bool {
        for ($i = 0; $i < 50; $i++) {
            usleep(100000);
            if ((int) $pdo->query("SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'")->fetchColumn() > 0) {
                return true;
            }
        }

        return false;
    };
    $corrida = static function (int $idAt, array $chamadas, callable $alterar) use ($pdo, $amb, $esperarLock): array {
        $pdo->beginTransaction();
        $pdo->query("SELECT 1 FROM tb_atendimento WHERE id_atendimento = {$idAt} FOR UPDATE")->fetchAll();
        $hs = [];
        foreach ($chamadas as $c) {
            $hs[] = carApiIniciar($amb, $c['script'], $c['acao'], $amb['token'], $c['corpo'], $c['env']);
        }
        $esperou = $esperarLock();
        $alterar();
        $pdo->commit();
        $rs = [];
        foreach ($hs as $h) {
            $rs[] = carApiAguardar($h);
        }

        return ['esperou' => $esperou, 'r' => $rs];
    };
    $finalizarCh = static fn (int $id): array => ['script' => 'atendimento', 'acao' => 'finalizar', 'corpo' => ['id_atendimento' => $id], 'env' => $dia];

    $jpeg = $amb['tmp'] . DIRECTORY_SEPARATOR . 'qr.jpg';
    talentCriarJpegValido($jpeg);
    $jpegB64 = 'data:image/jpeg;base64,' . base64_encode((string) file_get_contents($jpeg));
    $iniciarCh = static fn (int $id, string $doc) => ['script' => 'documento', 'acao' => 'iniciar-processamento', 'corpo' => ['id_atendimento' => $id, 'tipo' => $doc, 'imagem_qr_base64' => $jpegB64], 'env' => $dia];

    foreach (['expedicao' => 'exp', 'recebimento' => 'rec'] as $tipo => $pref) {
        $etapa = $pref . '_confirmacao';

        hdSecao("1. {$tipo}: reabrir ANTES da marcacao ENVIANDO -> finalizar recusa (400), sem chamada ao Talent");
        foreach (['crlv' => ['crlv_ano' => 2025], 'crlv_reboque' => $reb + ['crlv_reboque_ano' => 2025, 'placa_reboque' => 'CRB1A29']] as $doc => $ex) {
            $id = $criar($tipo, 'CRA1A39', "{$pref}1{$doc}", $ex);
            $antesCap = $capturas();
            $res = $corrida($id, [$finalizarCh($id)], static function () use ($dao, $id, $doc, $etapa): void {
                $dao->reabrirCrlvVencidoParaReescaneio($id, $doc, 2025, $etapa);
            });
            $r = $res['r'][0];
            $row = carRow($amb, $id);
            carAfirmar("{$tipo}/{$doc}: finalizar ficou bloqueado no lock da linha antes do commit da reabertura", $res['esperou'] === true);
            carAfirmar("{$tipo}/{$doc}: finalizar recusa com 400 documentos pendentes/invalidos", $r['status'] === 400 && str_contains($erro($r), 'Documentos obrigatorios'));
            carAfirmar("{$tipo}/{$doc}: nenhuma chamada ao Talent", $capturas() === $antesCap);
            carAfirmar("{$tipo}/{$doc}: talent_checkin_status segue NAO_ENVIADO, sem tentativa, atendimento em_andamento", $row['talent_checkin_status'] === 'NAO_ENVIADO' && $row['talent_tentativa_id'] === null && $row['status'] === 'em_andamento' && $row['etapa_atual'] === $etapa);
            carAfirmar("{$tipo}/{$doc}: documento reaberto preservado (origem NAO_VALIDADO, ano/uf NULL)", $row[$doc . '_origem_validacao'] === 'NAO_VALIDADO' && $row[$doc . '_ano'] === null && $row[$doc . '_uf'] === null);
            $r2 = carAt($amb, 'finalizar', ['id_atendimento' => $id], $dia);
            carAfirmar("{$tipo}/{$doc}: novo finalizar (sem corrida) tambem recusa 400 e nao chama o Talent", $r2['status'] === 400 && $capturas() === $antesCap);
        }

        hdSecao("2. {$tipo}: reabrir/iniciar-processamento DEPOIS da marcacao ENVIANDO -> 409 e linha intacta");
        foreach (['crlv' => ['crlv_ano' => 2025], 'crlv_reboque' => $reb + ['crlv_reboque_ano' => 2025, 'placa_reboque' => 'CRB2A29']] as $doc => $ex) {
            $id = $criar($tipo, 'CRA2A39', "{$pref}2{$doc}", $ex);
            $res = $corrida($id, [$iniciarCh($id, $doc)], static function () use ($dao, $id): void {
                $dao->iniciarEnvioTalent($id, bin2hex(random_bytes(16)));
            });
            $r = $res['r'][0];
            $row = carRow($amb, $id);
            carAfirmar("{$tipo}/{$doc}: iniciar-processamento ficou bloqueado no lock da linha", $res['esperou'] === true);
            carAfirmar("{$tipo}/{$doc}: recebe 409 (envio ao Talent ja iniciado), nao 200", $r['status'] === 409);
            carAfirmar("{$tipo}/{$doc}: documento NAO foi zerado (ano 2025, origem VIO_API_BR, UF preservada) e status ENVIANDO mantido", (int) $row[$doc . '_ano'] === 2025 && $row[$doc . '_origem_validacao'] === 'VIO_API_BR' && $row[$doc . '_uf'] !== null && $row['talent_checkin_status'] === 'ENVIANDO');
        }

        hdSecao("3. {$tipo}: payload do Talent nunca sai com ano/UF nulos (finalizar normal, cavalo e carreta)");
        $antesCap = $capturas();
        $id = $criar($tipo, 'CRA3A39', "{$pref}3", []);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $id], $dia);
        carAfirmar("{$tipo}/cavalo: finalizar 200 " . substr((string) $r['corpo'], 0, 120), $r['status'] === 200);
        $cap = carTalentCapturas($mock);
        $p = $cap[count($cap) - 1] ?? [];
        carAfirmar("{$tipo}/cavalo: payload com UF e anoLicenciamento (2026)", ($p['veiculo']['uf'] ?? '') === 'SP' && ($p['veiculo']['anoLicenciamento'] ?? null) === 2026 && !isset($p['reboque']));
        $antesCap2 = $capturas();
        $id = $criar($tipo, 'CRA3B39', "{$pref}3b", $reb + ['crlv_reboque_ano' => 2026, 'placa_reboque' => 'CRB3B29']);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $id], $dia);
        carAfirmar("{$tipo}/carreta: finalizar 200", $r['status'] === 200);
        $cap = carTalentCapturas($mock);
        $p = $cap[count($cap) - 1] ?? [];
        carAfirmar("{$tipo}/carreta: payload com UF/ano do cavalo e da carreta", ($p['veiculo']['uf'] ?? '') === 'SP' && ($p['veiculo']['anoLicenciamento'] ?? null) === 2026 && ($p['reboque']['uf'] ?? '') === 'MG' && ($p['reboque']['anoLicenciamento'] ?? null) === 2026);
        carAfirmar("{$tipo}: exatamente 1 chamada ao Talent por finalizar", $capturas() === $antesCap + 2 && $antesCap2 === $antesCap + 1);

        hdSecao("4. {$tipo}: revalidacao sob lock dos tipos Talent, placa igual e status (422/400 antes de qualquer chamada)");
        $id = $criar($tipo, 'CRA4A39', "{$pref}4a", []);
        $antesCap = $capturas();
        $res = $corrida($id, [$finalizarCh($id)], static function () use ($pdo, $id): void {
            $pdo->prepare('UPDATE tb_atendimento SET veiculo_tipo_talent = NULL WHERE id_atendimento = :i')->execute(['i' => $id]);
        });
        $r = $res['r'][0];
        carAfirmar("{$tipo}/cavalo: tipo Talent removido durante a espera -> 422 'Selecione o tipo do veiculo', sem Talent, NAO_ENVIADO", $res['esperou'] === true && $r['status'] === 422 && str_contains($erro($r), 'o tipo do veiculo') && $capturas() === $antesCap && carRow($amb, $id)['talent_checkin_status'] === 'NAO_ENVIADO');
        $id = $criar($tipo, 'CRA4B39', "{$pref}4b", $reb + ['crlv_reboque_ano' => 2026, 'placa_reboque' => 'CRB4B29']);
        $res = $corrida($id, [$finalizarCh($id)], static function () use ($pdo, $id): void {
            $pdo->prepare('UPDATE tb_atendimento SET reboque_tipo_talent = NULL WHERE id_atendimento = :i')->execute(['i' => $id]);
        });
        $r = $res['r'][0];
        carAfirmar("{$tipo}/carreta: tipo da carreta removido durante a espera -> 422, sem Talent", $r['status'] === 422 && str_contains($erro($r), 'tipo da carreta') && $capturas() === $antesCap && carRow($amb, $id)['talent_checkin_status'] === 'NAO_ENVIADO');
        $id = $criar($tipo, 'CRA4C39', "{$pref}4c", $reb + ['crlv_reboque_ano' => 2026, 'placa_reboque' => 'CRB4C29']);
        $res = $corrida($id, [$finalizarCh($id)], static function () use ($pdo, $id): void {
            $pdo->prepare("UPDATE tb_atendimento SET placa_reboque = 'CRA4C39' WHERE id_atendimento = :i")->execute(['i' => $id]);
        });
        $r = $res['r'][0];
        carAfirmar("{$tipo}/carreta: placa da carreta igual a do cavalo durante a espera -> 422, sem Talent", $r['status'] === 422 && str_contains($erro($r), 'carreta') && $capturas() === $antesCap && carRow($amb, $id)['talent_checkin_status'] === 'NAO_ENVIADO');
        $id = $criar($tipo, 'CRA4D39', "{$pref}4d", []);
        $res = $corrida($id, [$finalizarCh($id)], static function () use ($pdo, $id): void {
            $pdo->prepare("UPDATE tb_atendimento SET status = 'cancelado' WHERE id_atendimento = :i")->execute(['i' => $id]);
        });
        $r = $res['r'][0];
        carAfirmar("{$tipo}: atendimento cancelado durante a espera -> 400 e sem Talent", $r['status'] === 400 && str_contains($erro($r), 'nao esta em andamento') && $capturas() === $antesCap && carRow($amb, $id)['talent_checkin_status'] === 'NAO_ENVIADO');

        hdSecao("5. {$tipo}: dois finalizar simultaneos -> uma unica chamada ao Talent");
        $id = $criar($tipo, 'CRA5A39', "{$pref}5", []);
        $antesCap = $capturas();
        $res = $corrida($id, [$finalizarCh($id), $finalizarCh($id)], static function (): void {
        });
        $st = [$res['r'][0]['status'], $res['r'][1]['status']];
        carAfirmar("{$tipo}: ambos respondem 200 ou 409 (nunca 5xx) " . json_encode($st), count(array_filter($st, static fn ($s) => in_array($s, [200, 409], true))) === 2 && in_array(200, $st, true));
        carAfirmar("{$tipo}: exatamente 1 chamada ao Talent e atendimento concluido", $capturas() === $antesCap + 1 && carRow($amb, $id)['status'] === 'concluido');
    }

    hdSecao('6. DAO iniciarEnvioTalentRevalidando');
    $mk = static fn (array $ex = []): int => $criar('expedicao', 'DAO' . random_int(1, 9) . 'A' . random_int(10, 99), 'D' . bin2hex(random_bytes(3)), $ex);
    $id = $mk();
    $visto = null;
    $res = $dao->iniciarEnvioTalentRevalidando($id, 'tent-ok', static function (array $linha) use (&$visto): ?array {
        $visto = $linha;
        return null;
    });
    $row = carRow($amb, $id);
    carAfirmar('MARCADO: callback recebeu a linha lida sob lock e a linha devolvida ja esta ENVIANDO com a tentativa', $res['resultado'] === 'MARCADO' && ($visto['talent_checkin_status'] ?? null) === 'NAO_ENVIADO' && $res['atendimento']['talent_checkin_status'] === 'ENVIANDO' && $res['atendimento']['talent_tentativa_id'] === 'tent-ok' && $row['talent_checkin_status'] === 'ENVIANDO');
    carAfirmar('transacao encerrada apos MARCADO', !$pdo->inTransaction());
    $res = $dao->iniciarEnvioTalentRevalidando($id, 'tent-2', static fn (array $l): ?array => null);
    carAfirmar('segunda chamada (ENVIANDO) -> CONFLITO e tentativa original mantida', $res['resultado'] === 'CONFLITO' && carRow($amb, $id)['talent_tentativa_id'] === 'tent-ok');
    foreach (['ENVIADO', 'ENVIO_INDETERMINADO'] as $st) {
        $g = $mk(['talent_checkin_status' => $st]);
        $chamou = false;
        $res = $dao->iniciarEnvioTalentRevalidando($g, 'tent-x', static function (array $l) use (&$chamou): ?array {
            $chamou = true;
            return null;
        });
        carAfirmar("{$st}: CONFLITO sem executar a revalidacao e status intacto", $res['resultado'] === 'CONFLITO' && $chamou === false && carRow($amb, $g)['talent_checkin_status'] === $st);
    }
    $g = $mk(['talent_checkin_status' => 'ERRO_REPROCESSAVEL']);
    $res = $dao->iniciarEnvioTalentRevalidando($g, 'tent-rep', static fn (array $l): ?array => null);
    carAfirmar('ERRO_REPROCESSAVEL: reprocesso permitido -> MARCADO', $res['resultado'] === 'MARCADO' && carRow($amb, $g)['talent_checkin_status'] === 'ENVIANDO');
    $g = $mk();
    $res = $dao->iniciarEnvioTalentRevalidando($g, 'tent-rec', static fn (array $l): ?array => ['mensagem' => 'x', 'http' => 400]);
    $row = carRow($amb, $g);
    carAfirmar('RECUSADO: devolve a recusa, NAO marca (NAO_ENVIADO, sem tentativa) e encerra a transacao', $res['resultado'] === 'RECUSADO' && $res['recusa']['http'] === 400 && $row['talent_checkin_status'] === 'NAO_ENVIADO' && $row['talent_tentativa_id'] === null && !$pdo->inTransaction());
    $g = $mk();
    try {
        $dao->iniciarEnvioTalentRevalidando($g, 'tent-boom', static function (array $l): ?array {
            throw new \RuntimeException('boom');
        });
        carAfirmar('excecao no callback propaga', false);
    } catch (\RuntimeException $e) {
        carAfirmar('excecao no callback propaga, faz rollback e nao marca', carRow($amb, $g)['talent_checkin_status'] === 'NAO_ENVIADO' && !$pdo->inTransaction());
    }
    $res = $dao->iniciarEnvioTalentRevalidando(999999999, 'tent-nx', static fn (array $l): ?array => null);
    carAfirmar('atendimento inexistente -> CONFLITO', $res['resultado'] === 'CONFLITO');

    hdSecao('7. 422 da confirmacao: ano gravado valido (cavalo) indicado pelo backend');
    $conf = static fn (int $ano): array => ['motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'cnh_validade' => '31/12/2035', 'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO'];
    foreach (['expedicao' => 'exp', 'recebimento' => 'rec'] as $tipo => $pref) {
        $id = $criar($tipo, 'CRA7A39', "{$pref}7a", ['crlv_ano' => 2026]);
        $antes = carRow($amb, $id);
        $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $id, 'etapa' => 'confirmacao', 'dados' => $conf(2025)], $dia);
        $d = $dados($r);
        carAfirmar("{$tipo}: ano digitado vencido com gravado 2026 valido -> 422 CRLV_VENCIDO com ano_gravado_valido=true e ano_gravado=2026", $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CRLV_VENCIDO' && ($d['ano_gravado_valido'] ?? null) === true && ($d['ano_gravado'] ?? null) === 2026 && ($d['exercicio_informado'] ?? null) === 2025);
        carAfirmar("{$tipo}: nada foi gravado", carRow($amb, $id) === $antes);
        $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $id, 'etapa' => 'confirmacao', 'dados' => $conf(2030)], $dia);
        $d = $dados($r);
        carAfirmar("{$tipo}: ano digitado futuro com gravado valido -> 422 CRLV_EXERCICIO_FUTURO com a indicacao", $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CRLV_EXERCICIO_FUTURO' && ($d['ano_gravado_valido'] ?? null) === true && ($d['ano_gravado'] ?? null) === 2026);
        $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $id, 'etapa' => 'confirmacao', 'dados' => $conf(2026)], $dia);
        carAfirmar("{$tipo}: reenvio com o ano gravado restaurado -> 200", $r['status'] === 200);

        $id = $criar($tipo, 'CRA7B39', "{$pref}7b", ['crlv_ano' => 2025]);
        $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $id, 'etapa' => 'confirmacao', 'dados' => $conf(2025) + ['ano_gravado_valido' => true, 'ano_gravado' => 2026]], $dia);
        $d = $dados($r);
        carAfirmar("{$tipo}: gravado tambem vencido -> 422 SEM a indicacao (cliente nao forja o campo)", $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CRLV_VENCIDO' && !array_key_exists('ano_gravado_valido', $d) && !array_key_exists('ano_gravado', $d));
        $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $id, 'etapa' => 'confirmacao', 'dados' => $conf(2024)], $dia);
        carAfirmar("{$tipo}: gravado vencido e outro ano vencido digitado -> sem indicacao", $r['status'] === 422 && !array_key_exists('ano_gravado_valido', $dados($r)));

        $id = $criar($tipo, 'CRA7C39', "{$pref}7c", ['crlv_ano' => 2026, 'crlv_origem_validacao' => 'NAO_VALIDADO']);
        $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $id, 'etapa' => 'confirmacao', 'dados' => $conf(2025)], $dia);
        carAfirmar("{$tipo}: gravado nao aprovado (NAO_VALIDADO) -> sem indicacao", !array_key_exists('ano_gravado_valido', $dados($r)));

        $id = $criar($tipo, 'CRA7D39', "{$pref}7d", $reb + ['crlv_ano' => 2026, 'crlv_reboque_ano' => 2025, 'placa_reboque' => 'CRB7D29']);
        $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $id, 'etapa' => 'confirmacao', 'dados' => $conf(2026)], $dia);
        $d = $dados($r);
        carAfirmar("{$tipo}: 422 da carreta (ano do banco) segue sem ano_gravado_valido", $r['status'] === 422 && ($d['documento'] ?? null) === 'crlv_reboque' && !array_key_exists('ano_gravado_valido', $d));
    }

    hdSecao('8. reescaneio na confirmacao tambem para exercicio gravado FUTURO (sob as mesmas guardas)');
    foreach (['expedicao' => 'exp', 'recebimento' => 'rec'] as $tipo => $pref) {
        $etapa = $pref . '_confirmacao';
        foreach (['crlv' => ['crlv_ano' => 2027], 'crlv_reboque' => $reb + ['crlv_reboque_ano' => 2027, 'placa_reboque' => 'CRB8A29']] as $doc => $ex) {
            $id = $criar($tipo, 'CRA8A39', "{$pref}8{$doc}", $ex);
            $r = carDoc($amb, 'iniciar-processamento', ['id_atendimento' => $id, 'tipo' => $doc, 'imagem_qr_base64' => $jpegB64], $dia);
            $row = carRow($amb, $id);
            carAfirmar("{$tipo}/{$doc}: gravado futuro -> iniciar-processamento reabre o documento (origem NAO_VALIDADO, ano NULL) e etapa intacta", $row[$doc . '_origem_validacao'] === 'NAO_VALIDADO' && $row[$doc . '_ano'] === null && $row['etapa_atual'] === $etapa && $row['status'] === 'em_andamento');
            $g = $criar($tipo, 'CRA8B39', "{$pref}8g{$doc}", $ex + ['talent_checkin_status' => 'ENVIANDO']);
            $antes = carRow($amb, $g);
            $r = carDoc($amb, 'iniciar-processamento', ['id_atendimento' => $g, 'tipo' => $doc, 'imagem_qr_base64' => $jpegB64], $dia);
            carAfirmar("{$tipo}/{$doc}: gravado futuro com Talent ENVIANDO -> 409 e nada alterado", $r['status'] === 409 && carRow($amb, $g) === $antes);
        }
    }
} finally {
    carPararTalent($mock);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_finalizar_corrida_revalidacao');
