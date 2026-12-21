<?php

/**
 * Recebimento SEM limite de 5 notas e SEM a pergunta "quantas notas" (demanda 2026-12).
 *
 * Cobre, pelas ROTAS REAIS (php-cgi + Auth do totem, banco `qa_` descartavel, storage temporario,
 * Talent = mock local 127.0.0.1 que captura o corpo; nunca Talent/SIC/VIO reais):
 *   - iniciar (Recebimento) devolve proxima_tela 'digitalizacao_notas' (nao mais 'quantidade_notas');
 *   - 1, 5, 6, 8 e 12 notas: ordens 1..N, mesmo atendimento, fotos nota_NN.jpg com o conteudo enviado,
 *     numeracao, concluir-digitalizacao 200;
 *   - validacoes legitimas mantidas com mais de 5 notas (409 OCR_EM_ANDAMENTO, 422 NOTAS_SEM_NUMERO,
 *     409 NUMERO_NOTA_DUPLICADO, idempotencia por uid, minimo de 1 nota);
 *   - excluir nota de ordem >= 6 (quarentena nota_NN.jpg.<id>.del, nao 500), reuso da menor posicao livre;
 *   - cancelar e abandono (cron CLI real) quarentenando as fotos de ordem >= 6;
 *   - cron de quarentena apagando nota_06+ .del e mantendo nomes fora do padrao;
 *   - limite fisico da coluna (TINYINT UNSIGNED): ordem 255 ok, 256 e nota 256 = 400 sem erro SQL, nada gravado;
 *   - finalizar com 1, 5, 6 e 12 notas: N doctos e N anexos no payload enviado ao Talent (mock).
 *
 * Uso: php tests/manual/teste_recebimento_sem_limite_notas.php
 */
require_once __DIR__ . '/qa_carreta_infra.php';

use App\Dao\AtendimentoDao;
use Util\NotaArquivoStorage;

function rslUpload(array $amb, int $idAt, int $semente, array $extra = []): array
{
    return carApi($amb, 'nota', 'processar', $amb['token'], ['id_atendimento' => $idAt, 'imagem' => hdJpegDataUrl($semente)] + $extra);
}

function rslNumerar(array $amb, int $idAt, int $idNota, string $numero): array
{
    return carApi($amb, 'nota', 'definir-numero', $amb['token'], ['id_atendimento' => $idAt, 'id_nota' => $idNota, 'numero' => $numero, 'origem' => 'MANUAL']);
}

function rslTerminalizar(PDO $pdo, int $idAt): void
{
    $pdo->prepare("UPDATE tb_atendimento_nota SET status_ocr = 'NAO_IDENTIFICADA', processado_em = NOW() WHERE id_atendimento = :i AND status_ocr IN ('PENDENTE','PROCESSANDO')")->execute(['i' => $idAt]);
}

/** Envia N notas pela rota real. @return array{ids: list<int>, ordens: list<int>, http_ok: bool} */
function rslEnviarNotas(array $amb, int $idAt, int $n, int $semente0): array
{
    $ids = [];
    $ordens = [];
    $ok = true;
    for ($i = 1; $i <= $n; $i++) {
        $r = rslUpload($amb, $idAt, $semente0 + $i);
        if ($r['status'] !== 200 || !is_int($r['json']['dados']['id_nota'] ?? null)) {
            $ok = false;
            continue;
        }
        $ids[] = $r['json']['dados']['id_nota'];
        $ordens[] = $r['json']['dados']['ordem'];
    }

    return ['ids' => $ids, 'ordens' => $ordens, 'http_ok' => $ok];
}

function rslArquivos(array $at): array
{
    $itens = hdArquivosDaPasta($at);
    sort($itens);

    return $itens;
}

function rslCronCli(array $amb, string $script, array $env = []): array
{
    $log = $amb['dir_tmp'] . DIRECTORY_SEPARATOR . 'cron_' . bin2hex(random_bytes(4)) . '.log';
    file_put_contents($log, '');
    $ambiente = array_merge(getenv(), ['DB_NAME' => $amb['banco'], 'STORAGE_PATH' => $amb['storage']], $env);
    $proc = proc_open(
        [PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'error_log="' . $log . '"', hdRaizProjeto() . '/cron/' . $script],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        hdRaizProjeto(),
        $ambiente
    );
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $codigo = proc_close($proc);
    $txt = (string) file_get_contents($log);
    @unlink($log);

    return ['exit' => $codigo, 'log' => $txt, 'stdout' => $out];
}

$amb = null;
$mock = null;
try {
    $amb = carAmbiente('rec_sem_limite');
    $pdo = $amb['pdo'];
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('DELETE FROM tb_cliente');
    $dao = new AtendimentoDao($pdo);
    $mock = carIniciarTalentCaptura($amb);
    carAfirmar('mock local do Talent no ar (127.0.0.1)', $mock !== null);
    if ($mock === null) {
        throw new RuntimeException('mock indisponivel');
    }
    $amb['talent_url'] = $mock['url'];
    $_ENV['STORAGE_PATH'] = $amb['storage'];
    $envLegado = ['VEICULO_CARRETA_ATIVO' => 'false', 'CONCLUIR_EXIGE_NUMERO_NOTA' => 'true'];
    $cnpjCli = '11222333000181';
    $pdo->prepare("INSERT INTO tb_cliente (nome, razao_social_normalizada, cnpj, ativo, exige_pesagem) VALUES ('CLI SEM LIMITE', 'CLI SEM LIMITE', :c, 1, 0)")->execute(['c' => $cnpjCli]);

    // ===============================================================
    hdSecao('1. iniciar (Recebimento): sem etapa de quantidade; direto para a digitalizacao');
    $ac = carApi($amb, 'lgpd', 'aceitar', $amb['token'], []);
    $tokenAceite = (string) ($ac['json']['dados']['token_aceite'] ?? '');
    carAfirmar('aceite LGPD emitido (pre-requisito do iniciar)', $ac['status'] === 200 && strlen($tokenAceite) === 64);
    $r = carAt($amb, 'iniciar', ['tipo' => 'recebimento', 'placa' => 'SEM1A23', 'token_aceite' => $tokenAceite]);
    $idIni = (int) ($r['json']['dados']['id_atendimento'] ?? 0);
    carAfirmar("iniciar recebimento: 200 e proxima_tela = 'digitalizacao_notas' (sem quantidade_notas)", $r['status'] === 200 && ($r['json']['dados']['proxima_tela'] ?? null) === 'digitalizacao_notas' && $idIni > 0 && !str_contains($r['corpo'], 'quantidade_notas'));
    carAfirmar('iniciar nao grava quantidade prevista: etapa segue em placa ate o front avancar', carRow($amb, $idIni)['etapa_atual'] === 'placa');
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $idIni, 'etapa' => 'digitalizacao_notas']);
    carAfirmar('Avancar (salvar-etapa digitalizacao_notas) = 200 e etapa_atual digitalizacao_notas', $r['status'] === 200 && carRow($amb, $idIni)['etapa_atual'] === 'digitalizacao_notas');
    $r1 = rslUpload($amb, $idIni, 11);
    carAfirmar('primeira nota apos o Avancar: 200 ordem 1', $r1['status'] === 200 && ($r1['json']['dados']['ordem'] ?? null) === 1);

    // ===============================================================
    hdSecao('2. N notas pela rota real: ordens 1..N, mesmo atendimento, fotos, numero, concluir 200');
    $semente = 1000;
    foreach ([1, 5, 6, 8, 12] as $n) {
        $at = hdCriarAtendimento($amb, $amb['totem'], sprintf('RS%02dA23', $n));
        $env = rslEnviarNotas($amb, $at['id'], $n, $semente);
        $semente += 100;
        $linhas = hdNotas($pdo, $at['id']);
        carAfirmar("{$n} nota(s): todos os uploads 200 com ordens 1.." . $n, $env['http_ok'] && $env['ordens'] === range(1, $n));
        carAfirmar("{$n} nota(s): {$n} linhas no MESMO atendimento, ordens 1..{$n}, arquivos nota_NN.jpg", count($linhas) === $n && array_map('intval', array_column($linhas, 'ordem')) === range(1, $n) && array_unique(array_map('intval', array_column($linhas, 'id_atendimento'))) === [$at['id']] && array_column($linhas, 'arquivo') === array_map(static fn ($o) => sprintf('nota_%02d.jpg', $o), range(1, $n)));
        $fotosOk = true;
        foreach ($linhas as $i => $l) {
            $fotosOk = $fotosOk && file_get_contents($at['dir'] . DIRECTORY_SEPARATOR . $l['arquivo']) === hdJpegBytes($semente - 100 + $i + 1);
        }
        carAfirmar("{$n} nota(s): cada foto gravada com o conteudo enviado e nenhum arquivo extra", $fotosOk && count(hdArquivosDaPasta($at)) === $n);
        $numOk = true;
        foreach ($env['ids'] as $i => $idNota) {
            $rn = rslNumerar($amb, $at['id'], $idNota, (string) (2000 + $i + 1));
            $numOk = $numOk && $rn['status'] === 200;
        }
        carAfirmar("{$n} nota(s): definir-numero 200 para todas", $numOk);
        rslTerminalizar($pdo, $at['id']);
        $rc = carAt($amb, 'concluir-digitalizacao', ['id_atendimento' => $at['id']], $envLegado);
        carAfirmar("{$n} nota(s): concluir-digitalizacao = 200 (sem 'Limite de 5 notas'), etapa avancou para cliente", $rc['status'] === 200 && carRow($amb, $at['id'])['etapa_atual'] === 'cliente' && !str_contains($rc['corpo'], 'Limite'));
        $logs = (string) $pdo->query('SELECT GROUP_CONCAT(categoria) FROM tb_log_sistema WHERE id_atendimento = ' . (int) $at['id'])->fetchColumn();
        carAfirmar("{$n} nota(s): nenhum log de erro tecnico", !str_contains($logs, 'erro_tecnico'));
    }

    // ===============================================================
    hdSecao('3. validacoes legitimas mantidas com mais de 5 notas');
    $at = hdCriarAtendimento($amb, $amb['totem'], 'VAL1A23');
    $env = rslEnviarNotas($amb, $at['id'], 7, 3000);
    $rc = carAt($amb, 'concluir-digitalizacao', ['id_atendimento' => $at['id']], $envLegado);
    carAfirmar('7 notas PENDENTE recentes: 409 OCR_EM_ANDAMENTO com ordens_em_processamento 1..7', $rc['status'] === 409 && ($rc['json']['codigo'] ?? null) === 'OCR_EM_ANDAMENTO' && ($rc['json']['dados']['ordens_em_processamento'] ?? null) === range(1, 7));
    rslTerminalizar($pdo, $at['id']);
    $rc = carAt($amb, 'concluir-digitalizacao', ['id_atendimento' => $at['id']], $envLegado);
    carAfirmar('7 notas sem numero e flag ligada: 422 NOTAS_SEM_NUMERO total_notas 7, ordens_pendentes 1..7', $rc['status'] === 422 && ($rc['json']['codigo'] ?? null) === 'NOTAS_SEM_NUMERO' && ($rc['json']['dados']['total_notas'] ?? null) === 7 && ($rc['json']['dados']['ordens_pendentes'] ?? null) === range(1, 7));
    foreach (array_slice($env['ids'], 0, 6) as $i => $idNota) {
        rslNumerar($amb, $at['id'], $idNota, (string) (4000 + $i));
    }
    $rd = rslNumerar($amb, $at['id'], $env['ids'][6], '4000');
    carAfirmar('numero repetido na 7a nota = 409 NUMERO_NOTA_DUPLICADO', $rd['status'] === 409 && str_contains($rd['corpo'], 'NUMERO_NOTA_DUPLICADO'));
    $rd = rslNumerar($amb, $at['id'], $env['ids'][6], '4006');
    carAfirmar('numero distinto na 7a nota = 200', $rd['status'] === 200);
    $uid = 'uid_sem_limite_' . bin2hex(random_bytes(4));
    $ru1 = rslUpload($amb, $at['id'], 3500, ['uid' => $uid]);
    $ru2 = rslUpload($amb, $at['id'], 3501, ['uid' => $uid]);
    carAfirmar('8a nota com uid: 200 ordem 8; reenvio do mesmo uid = 200 reaproveitada, sem duplicar', $ru1['status'] === 200 && ($ru1['json']['dados']['ordem'] ?? null) === 8 && $ru2['status'] === 200 && ($ru2['json']['dados']['reaproveitada'] ?? null) === true && count(hdNotas($pdo, $at['id'])) === 8);
    $atVazio = hdCriarAtendimento($amb, $amb['totem'], 'VAZ1A23');
    $rc = carAt($amb, 'concluir-digitalizacao', ['id_atendimento' => $atVazio['id']], $envLegado);
    carAfirmar('minimo de 1 nota mantido: concluir com 0 notas = 400', $rc['status'] === 400);
    $rBad = carApi($amb, 'nota', 'processar', $amb['token'], ['id_atendimento' => $at['id'], 'imagem' => 'data:image/jpeg;base64,@@@@']);
    carAfirmar('limite/validacao de imagem mantido: base64 invalido = 400, sem nota nova', $rBad['status'] === 400 && count(hdNotas($pdo, $at['id'])) === 8);

    // ===============================================================
    hdSecao('4. excluir nota de ordem >= 6 e reuso da menor posicao livre');
    $at = hdCriarAtendimento($amb, $amb['totem'], 'EXC1A23');
    $env = rslEnviarNotas($amb, $at['id'], 8, 5000);
    $rEx = carApi($amb, 'nota', 'excluir', $amb['token'], ['id_atendimento' => $at['id'], 'id_nota' => $env['ids'][6]]);
    carAfirmar('excluir a nota de ordem 7: 200 excluida=true, total 7, nota_07.jpg removida, sem .del residual', $rEx['status'] === 200 && ($rEx['json']['dados']['excluida'] ?? null) === true && ($rEx['json']['dados']['total_notas'] ?? null) === 7 && !file_exists($at['dir'] . '/nota_07.jpg') && count(array_filter(hdArquivosDaPasta($at), static fn ($a) => str_ends_with($a, '.del'))) === 0);
    $rEx = carApi($amb, 'nota', 'excluir', $amb['token'], ['id_atendimento' => $at['id'], 'id_nota' => $env['ids'][2]]);
    carAfirmar('excluir a nota de ordem 3: 200, total 6', $rEx['status'] === 200 && ($rEx['json']['dados']['total_notas'] ?? null) === 6);
    $r = rslUpload($amb, $at['id'], 5100);
    carAfirmar('proxima nota reusa a MENOR posicao livre (ordem 3)', $r['status'] === 200 && ($r['json']['dados']['ordem'] ?? null) === 3 && file_get_contents($at['dir'] . '/nota_03.jpg') === hdJpegBytes(5100));
    $r = rslUpload($amb, $at['id'], 5101);
    carAfirmar('depois a proxima posicao livre (ordem 7, que foi liberada) e depois a 9', $r['status'] === 200 && ($r['json']['dados']['ordem'] ?? null) === 7);
    $r = rslUpload($amb, $at['id'], 5102);
    carAfirmar('sem lacunas: a seguinte e a ordem 9', $r['status'] === 200 && ($r['json']['dados']['ordem'] ?? null) === 9 && count(hdNotas($pdo, $at['id'])) === 9);
    $idSeis = (int) $pdo->query('SELECT id_nota FROM tb_atendimento_nota WHERE id_atendimento = ' . (int) $at['id'] . ' AND ordem = 6')->fetchColumn();
    $res = hdRodar($amb, 'nota.excluir', $amb['totem'], ['id_atendimento' => $at['id'], 'id_nota' => $idSeis], ['injecao' => 'storage_remover_falha']);
    carAfirmar('quarentena de ordem 6 (remocao do .del falha de proposito): 200 e fica nota_06.jpg.<id>.del reconhecivel', $res['http'] === 200 && in_array("nota_06.jpg.{$idSeis}.del", hdArquivosDaPasta($at), true) && !file_exists($at['dir'] . '/nota_06.jpg'));
    $storageObj = new NotaArquivoStorage($amb['storage']);
    $ant = $storageObj->limparQuarentenaExpirada(time());
    carAfirmar('cron logo apos NAO apaga o .del recem-criado (retencao de 24 h)', file_exists($at['dir'] . "/nota_06.jpg.{$idSeis}.del") && $ant['removidos'] === 0);

    // ===============================================================
    hdSecao('5. cancelar e abandono quarentenando fotos de ordem >= 6');
    $atC = hdCriarAtendimento($amb, $amb['totem'], 'CAN1A23');
    $envC = rslEnviarNotas($amb, $atC['id'], 8, 6000);
    $rCan = carAt($amb, 'cancelar', ['id_atendimento' => $atC['id']]);
    $arqs = rslArquivos($atC);
    $esperado = [];
    foreach ($envC['ids'] as $i => $idNota) {
        $esperado[] = sprintf('nota_%02d.jpg.%d.del', $i + 1, $idNota);
    }
    sort($esperado);
    carAfirmar('cancelar com 8 notas: 200, status cancelado, as 8 fotos viram nota_NN.jpg.<id>.del (inclui 06, 07, 08) e nenhuma nota_NN.jpg sobra', $rCan['status'] === 200 && carRow($amb, $atC['id'])['status'] === 'cancelado' && $arqs === $esperado);

    $atA = hdCriarAtendimento($amb, $amb['totem'], 'ABA1A23');
    $envA = rslEnviarNotas($amb, $atA['id'], 8, 6500);
    $pdo->prepare('UPDATE tb_atendimento SET atualizado_em = NOW() - INTERVAL 25 HOUR WHERE id_atendimento = :i')->execute(['i' => $atA['id']]);
    $pdo->prepare('UPDATE tb_atendimento_nota SET criado_em = NOW() - INTERVAL 25 HOUR, processado_em = NULL WHERE id_atendimento = :i')->execute(['i' => $atA['id']]);
    $cron = rslCronCli($amb, 'abandonar-atendimentos.php');
    $esperadoA = [];
    foreach ($envA['ids'] as $i => $idNota) {
        $esperadoA[] = sprintf('nota_%02d.jpg.%d.del', $i + 1, $idNota);
    }
    sort($esperadoA);
    carAfirmar('abandono (cron CLI real) com 8 notas: exit 0, atendimento cancelado, 8 fotos em quarentena (inclui ordem >= 6)', $cron['exit'] === 0 && carRow($amb, $atA['id'])['status'] === 'cancelado' && rslArquivos($atA) === $esperadoA && str_contains($cron['log'], '8 foto(s) em quarentena') && str_contains($cron['log'], '0 foto(s) sem caminho valido'));

    // ===============================================================
    hdSecao('6. cron de quarentena: apaga nota_06+ .del e mantem nomes fora do padrao');
    $pastaCron = $atC['dir'];
    foreach (['nota_1.jpg.1.del', 'nota_0.jpg.1.del', 'nota_1000.jpg.1.del', 'nota_256.jpg.1.del', 'nota_007.jpg.1.del', 'nota_000.jpg.1.del', 'cnh_frente.jpg.5.del'] as $nomeForaPadrao) {
        file_put_contents($pastaCron . DIRECTORY_SEPARATOR . $nomeForaPadrao, 'x');
    }
    foreach ([$atC['dir'], $atA['dir'], $at['dir']] as $dir) {
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.del') ?: [] as $f) {
            touch($f, time() - 10 * 86400);
        }
    }
    $antesDel = array_values(array_filter(array_merge(hdArquivosDaPasta($atC), hdArquivosDaPasta($atA), hdArquivosDaPasta($at)), static fn ($a) => preg_match('/^nota_(0[6-9]|1\d)\.jpg\.\d+\.del$/', $a) === 1));
    $cron = rslCronCli($amb, 'limpar-notas-quarentena.php');
    $restoC = hdArquivosDaPasta($atC);
    sort($restoC);
    carAfirmar('antes do cron havia .del de ordem >= 6 (cancelar, abandono e exclusao)', count($antesDel) >= 7);
    carAfirmar('cron CLI real: exit 0 e apagou TODOS os nota_NN.jpg.<id>.del (01..08), inclusive de ordem >= 6', $cron['exit'] === 0 && count(array_filter(array_merge(hdArquivosDaPasta($atC), hdArquivosDaPasta($atA), hdArquivosDaPasta($at)), static fn ($a) => preg_match('/^nota_\d{2}\.jpg\.\d+\.del$/', $a) === 1)) === 0);
    carAfirmar('cron mantem nomes fora do padrao (nota_1, nota_0, nota_1000, nota_256, nota_007, nota_000, cnh_frente .del)', $restoC === ['cnh_frente.jpg.5.del', 'nota_0.jpg.1.del', 'nota_000.jpg.1.del', 'nota_007.jpg.1.del', 'nota_1.jpg.1.del', 'nota_1000.jpg.1.del', 'nota_256.jpg.1.del']);

    // ===============================================================
    hdSecao('7. limite fisico da coluna (TINYINT UNSIGNED = 255): 400 claro, sem SQL error, sem gravar');
    $atL = hdCriarAtendimento($amb, $amb['totem'], 'LIM1A23');
    $ins = $pdo->prepare("INSERT INTO tb_atendimento_nota (id_atendimento, ordem, arquivo, status_ocr) VALUES (:i, :o, :a, 'NAO_IDENTIFICADA')");
    $pdo->beginTransaction();
    for ($o = 1; $o <= 254; $o++) {
        $ins->execute(['i' => $atL['id'], 'o' => $o, 'a' => sprintf('nota_%02d.jpg', $o)]);
    }
    $pdo->commit();
    $r = rslUpload($amb, $atL['id'], 7000);
    carAfirmar('com 254 notas, a proxima recebe a ordem 255 (200) e grava nota_255.jpg', $r['status'] === 200 && ($r['json']['dados']['ordem'] ?? null) === 255 && file_get_contents($atL['dir'] . '/nota_255.jpg') === hdJpegBytes(7000));
    $r = rslUpload($amb, $atL['id'], 7001);
    carAfirmar('a 256a nota = 400 com mensagem clara (sem SQLSTATE), nada gravado', $r['status'] === 400 && str_contains($r['corpo'], 'Quantidade maxima') && !str_contains($r['corpo'], 'SQLSTATE') && count(hdNotas($pdo, $atL['id'])) === 255 && hdArquivosDaPasta($atL) === ['nota_255.jpg']);
    foreach ([256, 300, 1000, 999999999999, 0, -1] as $ordemRuim) {
        $r = rslUpload($amb, $atL['id'], 7002, ['ordem' => $ordemRuim]);
        carAfirmar("ordem informada {$ordemRuim} = 400 Ordem da nota invalida, sem SQL error e sem gravar", $r['status'] === 400 && str_contains($r['corpo'], 'Ordem da nota invalida') && !str_contains($r['corpo'], 'SQLSTATE') && count(hdNotas($pdo, $atL['id'])) === 255 && hdArquivosDaPasta($atL) === ['nota_255.jpg']);
    }
    $r = rslUpload($amb, $atL['id'], 7003, ['ordem' => 255]);
    carAfirmar('ordem 255 ja ocupada = 400 (regra legitima mantida)', $r['status'] === 400 && count(hdNotas($pdo, $atL['id'])) === 255);
    $idMeio = (int) $pdo->query('SELECT id_nota FROM tb_atendimento_nota WHERE id_atendimento = ' . (int) $atL['id'] . ' AND ordem = 100')->fetchColumn();
    $rEx = carApi($amb, 'nota', 'excluir', $amb['token'], ['id_atendimento' => $atL['id'], 'id_nota' => $idMeio]);
    $r = rslUpload($amb, $atL['id'], 7004);
    carAfirmar('excluir a ordem 100 (sem arquivo) e enviar: reusa a posicao 100', $rEx['status'] === 200 && $r['status'] === 200 && ($r['json']['dados']['ordem'] ?? null) === 100);
    $idUlt = (int) $pdo->query('SELECT id_nota FROM tb_atendimento_nota WHERE id_atendimento = ' . (int) $atL['id'] . ' AND ordem = 255')->fetchColumn();
    $rEx = carApi($amb, 'nota', 'excluir', $amb['token'], ['id_atendimento' => $atL['id'], 'id_nota' => $idUlt]);
    carAfirmar('excluir a nota de ordem 255: 200 (quarentena aceita nota_255.jpg), foto removida', $rEx['status'] === 200 && !file_exists($atL['dir'] . '/nota_255.jpg'));
    $atO = hdCriarAtendimento($amb, $amb['totem'], 'LIM2A23');
    $r = rslUpload($amb, $atO['id'], 7010, ['ordem' => 255]);
    carAfirmar('ordem 255 informada em atendimento novo = 200 (nota_255.jpg)', $r['status'] === 200 && ($r['json']['dados']['ordem'] ?? null) === 255 && is_file($atO['dir'] . '/nota_255.jpg'));
    $r2 = carApi($amb, 'nota', 'definir-numero', $amb['token'], ['id_atendimento' => $atO['id'], 'ordem' => 256, 'numero' => '123', 'origem' => 'MANUAL']);
    $r3 = carApi($amb, 'nota', 'identificar-cliente', $amb['token'], ['id_atendimento' => $atO['id'], 'ordem' => 256, 'cnpjs_candidatos' => []]);
    carAfirmar('definir-numero e identificar-cliente com ordem 256 = 400 (sem SQL error)', $r2['status'] === 400 && $r3['status'] === 400 && !str_contains($r2['corpo'] . $r3['corpo'], 'SQLSTATE'));
    $logCgi = (string) @file_get_contents($amb['tmp'] . DIRECTORY_SEPARATOR . 'cgi_erros.log');
    carAfirmar('log de erros do PHP das chamadas sem SQLSTATE/Out of range', !str_contains($logCgi, 'SQLSTATE') && !str_contains($logCgi, 'Out of range'));
    $dao5 = new App\Dao\AtendimentoNotaDao($pdo);
    $livre255 = $dao5->primeiraOrdemLivre($atL['id']);
    $pdo->prepare("INSERT INTO tb_atendimento_nota (id_atendimento, ordem, arquivo, status_ocr) VALUES (:i, 255, 'nota_255.jpg', 'NAO_IDENTIFICADA')")->execute(['i' => $atL['id']]);
    carAfirmar('primeiraOrdemLivre: antes devolvia 255 (unica livre) e com as 255 ocupadas devolve null', $livre255 === 255 && $dao5->primeiraOrdemLivre($atL['id']) === null);

    // ===============================================================
    hdSecao('8. finalizar (Talent MOCK) com 1, 5, 6 e 12 notas: N doctos e N anexos');
    $envFin = ['TALENT_CHECKIN_ATIVO' => 'true', 'VEICULO_CARRETA_ATIVO' => 'false', 'CONCLUIR_EXIGE_NUMERO_NOTA' => 'true'];
    $semente = 8000;
    foreach ([1, 5, 6, 12] as $n) {
        $at = hdCriarAtendimento($amb, $amb['totem'], sprintf('FN%02dA23', $n));
        $env = rslEnviarNotas($amb, $at['id'], $n, $semente);
        $semente += 100;
        foreach ($env['ids'] as $i => $idNota) {
            rslNumerar($amb, $at['id'], $idNota, (string) (9000 + $i + 1));
        }
        rslTerminalizar($pdo, $at['id']);
        $rc = carAt($amb, 'concluir-digitalizacao', ['id_atendimento' => $at['id']], $envFin);
        $id = $at['id'];
        $dao->salvarCliente($id, 'CLIENTE TESTE LTDA', $cnpjCli);
        $dao->atualizarValidacaoCnh($id, 'MOTORISTA TESTE', '11144477735', '2030-01-01', 'MANUAL', 'PENDENTE_REVISAO');
        $dao->atualizarValidacaoCrlv($id, sprintf('FN%02dA23', $n), 2025, 'SP', '12345678', 'CAMINHAO', 'MANUAL', 'PENDENTE_REVISAO');
        $dao->atualizarEtapa($id, 'rec_confirmacao');
        $antesCap = count(carTalentCapturas($mock));
        $rf = carAt($amb, 'finalizar', ['id_atendimento' => $id], $envFin);
        $caps = carTalentCapturas($mock);
        $payload = $caps[count($caps) - 1] ?? [];
        $doctos = $payload['doctos'] ?? [];
        $anexos = $payload['anexosGZip'] ?? [];
        $row = carRow($amb, $id);
        echo "    [evidencia] n={$n} concluir={$rc['status']} finalizar={$rf['status']} doctos=" . count($doctos) . ' anexos=' . count($anexos) . " talent={$row['talent_checkin_status']}\n";
        carAfirmar("{$n} nota(s): concluir-digitalizacao 200", $rc['status'] === 200);
        carAfirmar("{$n} nota(s): finalizar = 200, exatamente 1 chamada ao Talent (mock), status ENVIADO/concluido", $rf['status'] === 200 && count($caps) === $antesCap + 1 && $row['talent_checkin_status'] === 'ENVIADO' && $row['status'] === 'concluido');
        $esperadosDoctos = [];
        $esperadosAnexos = [];
        for ($i = 1; $i <= $n; $i++) {
            $esperadosDoctos[] = ['tipo' => 'NOTA_FISCAL', 'nrDocto' => (string) (9000 + $i)];
            $esperadosAnexos[] = sprintf('Nota Fiscal %02d.pdf', $i);
        }
        carAfirmar("{$n} nota(s): doctos[] = {$n} NOTA_FISCAL com os numeros na ordem 1..{$n}", $doctos === $esperadosDoctos);
        carAfirmar("{$n} nota(s): anexosGZip = {$n} PDFs com nome 'Nota Fiscal NN.pdf' (sem teto; sem a chave 'anexos')", array_column($anexos, 'nome') === $esperadosAnexos && !array_key_exists('anexos', $payload));
    }

    // ===============================================================
    hdSecao('9. log de erros do PHP de toda a suite');
    $logCgi = (string) @file_get_contents($amb['tmp'] . DIRECTORY_SEPARATOR . 'cgi_erros.log');
    carAfirmar('log de erros do PHP sem SQLSTATE ao final da suite inteira', !str_contains($logCgi, 'SQLSTATE'));
} finally {
    carPararTalent($mock);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_recebimento_sem_limite_notas');
