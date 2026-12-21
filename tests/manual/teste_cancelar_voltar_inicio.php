<?php

require_once __DIR__ . '/qa_carreta_infra.php';

use Util\LogMotivo;

$amb = null;
$mock = null;
try {
    $amb = carAmbiente('cancelar_voltar_inicio');
    $pdo = $amb['pdo'];
    $mock = carIniciarTalentCaptura($amb);
    carAfirmar('mock local do Talent no ar (nunca o Talent real)', $mock !== null);
    $amb['talent_url'] = $mock['url'];

    $cancelar = static fn (int $id, array $extra = [], ?string $token = null) => carAt($amb, 'cancelar', ['id_atendimento' => $id] + $extra, [], $token);
    $linhas = static function (int $id) use ($pdo): array {
        $s = $pdo->prepare("SELECT * FROM tb_log_sistema WHERE id_atendimento = :i AND categoria = 'atendimento_cancelado' ORDER BY id_log");
        $s->execute(['i' => $id]);

        return $s->fetchAll(PDO::FETCH_ASSOC);
    };
    $detalhes = static fn (int $id): array => array_column($linhas($id), 'detalhe');
    $criar = static function (string $placa, string $talent, string $status = 'em_andamento', string $etapa = 'digitalizacao_notas') use ($amb, $pdo): array {
        $at = carAtendimento($amb, 'recebimento', $etapa, $placa, ['talent_checkin_status' => $talent]);
        if ($status !== 'em_andamento') {
            $pdo->prepare('UPDATE tb_atendimento SET status = :s WHERE id_atendimento = :i')->execute(['s' => $status, 'i' => $at['id']]);
        }
        $idNota = hdCriarNota($pdo, $at, 1, '1234');

        return $at + ['nota' => $idNota];
    };
    $colunas = static fn (int $id): array => $pdo->query('SELECT status, etapa_atual, talent_checkin_status, cnh_status_processamento, crlv_status_processamento FROM tb_atendimento WHERE id_atendimento = ' . $id)->fetch(PDO::FETCH_ASSOC);
    $fotoIntacta = static fn (array $at): bool => file_exists($at['dir'] . '/nota_01.jpg') && count(array_filter(hdArquivosDaPasta($at), static fn ($a) => str_ends_with($a, '.del'))) === 0;
    $fotoQuarentena = static fn (array $at): bool => !file_exists($at['dir'] . '/nota_01.jpg') && in_array("nota_01.jpg.{$at['nota']}.del", hdArquivosDaPasta($at), true);

    hdSecao('1. allowlist da origem');
    carAfirmar('voltar_inicio aceita; motorista/inatividade/guiche_crlv mantidas', LogMotivo::origemCancelamento('voltar_inicio') === 'voltar_inicio' && LogMotivo::origemCancelamento('motorista') === 'motorista' && LogMotivo::origemCancelamento('inatividade') === 'inatividade' && LogMotivo::origemCancelamento('guiche_crlv') === 'guiche_crlv');
    carAfirmar('invalida/vazia/array/null -> nao_informado', LogMotivo::origemCancelamento('voltar-inicio') === 'nao_informado' && LogMotivo::origemCancelamento('') === 'nao_informado' && LogMotivo::origemCancelamento(['voltar_inicio']) === 'nao_informado' && LogMotivo::origemCancelamento(null) === 'nao_informado' && LogMotivo::origemCancelamento('abandono_24h') === 'nao_informado');

    hdSecao('2. NAO_ENVIADO e ERRO_REPROCESSAVEL: cancela, quarentena, 1 log');
    foreach (['NAO_ENVIADO' => 'SQV1A01', 'ERRO_REPROCESSAVEL' => 'SQV1A02'] as $ts => $placa) {
        $a = $criar($placa, $ts);
        $r = $cancelar($a['id'], ['origem' => 'voltar_inicio']);
        $c = $colunas($a['id']);
        carAfirmar("{$ts}: 200 ok=true sem campo cancelado=false", $r['status'] === 200 && ($r['json']['dados']['ok'] ?? ($r['json']['ok'] ?? null)) === true && !str_contains($r['corpo'], '"cancelado":false'));
        carAfirmar("{$ts}: status cancelado e talent_checkin_status inalterado", $c['status'] === 'cancelado' && $c['talent_checkin_status'] === $ts);
        carAfirmar("{$ts}: foto em quarentena", $fotoQuarentena($a));
        carAfirmar("{$ts}: 1 log encerrado_por=voltar_inicio com a etapa", $detalhes($a['id']) === ['etapa=digitalizacao_notas;encerrado_por=voltar_inicio']);
        $r2 = $cancelar($a['id'], ['origem' => 'voltar_inicio']);
        carAfirmar("{$ts}: segunda chamada idempotente 200, sem novo log, status mantido", $r2['status'] === 200 && count($linhas($a['id'])) === 1 && $colunas($a['id'])['status'] === 'cancelado');
    }

    hdSecao('3. ENVIANDO e ENVIO_INDETERMINADO: protegido (200, nada muda)');
    foreach (['ENVIANDO' => 'SQV2A01', 'ENVIO_INDETERMINADO' => 'SQV2A02'] as $ts => $placa) {
        $a = $criar($placa, $ts);
        $antes = $colunas($a['id']);
        $r = $cancelar($a['id'], ['origem' => 'voltar_inicio']);
        carAfirmar("{$ts}: 200 ok=true cancelado=false", $r['status'] === 200 && str_contains($r['corpo'], '"ok":true') && str_contains($r['corpo'], '"cancelado":false'));
        carAfirmar("{$ts}: status/etapa/talent inalterados, sem log", $colunas($a['id']) === $antes && $antes['status'] === 'em_andamento' && $linhas($a['id']) === []);
        carAfirmar("{$ts}: fotos intactas (sem quarentena)", $fotoIntacta($a));
        $r2 = $cancelar($a['id'], ['origem' => 'voltar_inicio']);
        carAfirmar("{$ts}: repetir continua protegido", $r2['status'] === 200 && $colunas($a['id']) === $antes && $fotoIntacta($a));
    }
    $ind = $criar('SQV2A03', 'ENVIO_INDETERMINADO', 'cancelado');
    $r = $cancelar($ind['id'], ['origem' => 'voltar_inicio']);
    carAfirmar('ja cancelado (talent sem registro) + ENVIO_INDETERMINADO: 200 e continua cancelado', $r['status'] === 200 && $colunas($ind['id'])['status'] === 'cancelado');

    hdSecao('4. ENVIADO, concluido, bloqueado, posse');
    $e = $criar('SQV3A01', 'ENVIADO');
    $r = $cancelar($e['id'], ['origem' => 'voltar_inicio']);
    carAfirmar('ENVIADO em_andamento: cancela como hoje (200, cancelado, log)', $r['status'] === 200 && $colunas($e['id'])['status'] === 'cancelado' && count($linhas($e['id'])) === 1);
    foreach (['NAO_ENVIADO', 'ENVIANDO', 'ENVIO_INDETERMINADO'] as $i => $ts) {
        $c = $criar('SQV4A0' . $i, $ts, 'concluido');
        $r = $cancelar($c['id'], ['origem' => 'voltar_inicio']);
        carAfirmar("concluido ({$ts}): 409, status mantido, foto intacta, sem log", $r['status'] === 409 && $colunas($c['id'])['status'] === 'concluido' && $fotoIntacta($c) && $linhas($c['id']) === []);
    }
    $b = $criar('SQV5A01', 'NAO_ENVIADO', 'bloqueado');
    $r = $cancelar($b['id'], ['origem' => 'voltar_inicio']);
    carAfirmar('bloqueado NAO_ENVIADO: vira cancelado (200), foto em quarentena, sem log (status anterior nao era em_andamento)', $r['status'] === 200 && $colunas($b['id'])['status'] === 'cancelado' && $fotoQuarentena($b) && $linhas($b['id']) === []);
    $x = $criar('SQV6A01', 'NAO_ENVIADO');
    $r = $cancelar($x['id'], ['origem' => 'voltar_inicio'], $amb['outro_token']);
    carAfirmar('totem alheio: 404, atendimento intacto', $r['status'] === 404 && $colunas($x['id'])['status'] === 'em_andamento' && $fotoIntacta($x));
    $r = carApi($amb, 'atendimento', 'cancelar', null, ['id_atendimento' => $x['id'], 'origem' => 'voltar_inicio']);
    carAfirmar('sem token: 401', $r['status'] === 401);
    $r = $cancelar(99999999, ['origem' => 'voltar_inicio']);
    carAfirmar('id inexistente: 404', $r['status'] === 404);

    hdSecao('5. nao toca nas colunas de VIO nem baixa OC');
    $v = $criar('SQV7A01', 'NAO_ENVIADO');
    $pdo->prepare("UPDATE tb_atendimento SET cnh_status_processamento = 'CONCLUIDO', crlv_status_processamento = 'PENDENTE' WHERE id_atendimento = :i")->execute(['i' => $v['id']]);
    $antes = $colunas($v['id']);
    $cancelar($v['id'], ['origem' => 'voltar_inicio']);
    $depois = $colunas($v['id']);
    unset($antes['status'], $depois['status']);
    carAfirmar('colunas de VIO, etapa e talent inalteradas pelo cancelamento', $antes === $depois);

    hdSecao('6. outras origens: comportamento atual (cancelam mesmo com Talent ENVIANDO)');
    foreach (['motorista', 'inatividade', 'guiche_crlv', 'invalida'] as $i => $o) {
        $a = $criar('SQV8A0' . $i, 'ENVIANDO');
        $r = $cancelar($a['id'], ['origem' => $o]);
        $esperado = $o === 'invalida' ? 'nao_informado' : $o;
        carAfirmar("origem {$o} com ENVIANDO: cancela como hoje (P69), encerrado_por={$esperado}", $r['status'] === 200 && $colunas($a['id'])['status'] === 'cancelado' && $detalhes($a['id']) === ["etapa=digitalizacao_notas;encerrado_por={$esperado}"] && $fotoQuarentena($a));
    }
    $a = $criar('SQV9A01', 'ENVIO_INDETERMINADO');
    $r = $cancelar($a['id']);
    carAfirmar('sem origem com ENVIO_INDETERMINADO: cancela como hoje', $r['status'] === 200 && $colunas($a['id'])['status'] === 'cancelado');
    $a = $criar('SQV9A02', 'NAO_ENVIADO');
    $cancelar($a['id'], ['origem' => 'voltar_inicio ']);
    carAfirmar('origem com espaco extra nao e voltar_inicio (cancela via caminho antigo, nao_informado)', $detalhes($a['id']) === ['etapa=digitalizacao_notas;encerrado_por=nao_informado']);

    hdSecao('7. nenhuma requisicao ao Talent');
    carAfirmar('mock do Talent nao recebeu nada', carTalentCapturas($mock) === []);
} finally {
    carPararTalent($mock);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_cancelar_voltar_inicio');
