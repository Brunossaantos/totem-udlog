<?php

require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;
use App\Dao\AtendimentoNotaDao;
use App\Rn\AbandonoAtendimentoRn;
use Util\LogCatalogo;
use Util\LogMotivo;
use Util\LogSistema;
use Util\NotaArquivoStorage;

$amb = null;
$semRegistro = null;
try {
    $amb = carAmbiente('log_motivo');
    $pdo = $amb['pdo'];
    $dao = new AtendimentoDao($pdo);
    $dia = ['QA_HOJE' => '2026-12-20', 'TALENT_CHECKIN_ATIVO' => 'true'];
    $reb = ['exige_carreta' => 1, 'crlv_reboque_uf' => 'MG', 'crlv_reboque_origem_validacao' => 'MANUAL', 'veiculo_tipo_talent' => 'Cavalo Mecânico', 'reboque_tipo_talent' => 'Sider'];
    $cav2025 = ['crlv_ano' => 2025, 'crlv_uf' => 'SP', 'crlv_origem_validacao' => 'VIO_API_BR', 'veiculo_tipo_talent' => 'Cavalo Mecânico'];
    $conf = static fn (int $ano): array => ['motorista_nome' => 'ZEFIRINO SENTINELA', 'motorista_cpf' => '11144477735', 'cnh_validade' => '31/12/2035', 'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO'];
    $vio = static fn (string $placa, int $ex): array => [
        'ok' => true, 'estado_leitura' => 'completed', 'qr_type' => 'vio',
        'dados_leitura' => ['Placa' => $placa, 'Exercício' => $ex, 'UF' => 'MG', 'RNTRC' => 'RNTRC-NOVO', 'Tipo' => 'SEMIRREBOQUE', 'Renavam' => 'RN123'],
        'comparacao' => ['status' => 'pending', 'summary' => ['reliable' => false, 'mismatched' => 99]],
    ];
    $dados = static fn (array $r): array => is_array($r['json']['dados'] ?? null) ? $r['json']['dados'] : [];
    $iniciar = static fn (int $id, string $doc, array $env = []) => carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $id, 'tipo' => $doc], null, $env);
    $status = static fn (int $id, string $doc, ?array $res, array $env = []) => carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $id, 'tipo' => $doc], $res, $env);
    $manual = static fn (int $id, array $corpo, array $env = []) => carDoc($amb, 'preencher-manual', ['id_atendimento' => $id] + $corpo, $env);
    $cancelar = static fn (int $id, array $extra = [], array $env = []) => carAt($amb, 'cancelar', ['id_atendimento' => $id] + $extra, $env);
    $enviar = static fn (int $id, array $d, array $env) => carAt($amb, 'salvar-etapa', ['id_atendimento' => $id, 'etapa' => 'confirmacao', 'dados' => $d], $env);
    $linhas = static function (int $id, string $cat) use ($pdo): array {
        $s = $pdo->prepare('SELECT * FROM tb_log_sistema WHERE id_atendimento = :i AND categoria = :c ORDER BY id_log');
        $s->execute(['i' => $id, 'c' => $cat]);

        return $s->fetchAll(PDO::FETCH_ASSOC);
    };
    $detalhes = static fn (int $id, string $cat): array => array_column($linhas($id, $cat), 'detalhe');
    $total = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM tb_log_sistema')->fetchColumn();
    $criar = static function (string $tipo, string $placa, string $sufixo, array $extra) use ($pdo, $dao, $amb): int {
        $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], $tipo, $placa, '11222333000181', 'SP', true, '12345678', 'CAMINHAO', $tipo === 'expedicao' ? 'OC-' . $sufixo : null);
        $id = (int) $f['id_atendimento'];
        $sets = [];
        $bind = ['i' => $id];
        foreach ($extra as $col => $val) {
            $sets[] = "`{$col}` = :{$col}";
            $bind[$col] = $val;
        }
        if ($sets !== []) {
            $pdo->prepare('UPDATE tb_atendimento SET ' . implode(', ', $sets) . ' WHERE id_atendimento = :i')->execute($bind);
        }
        if ($tipo === 'recebimento') {
            talentInserirNotaComNumero(new AtendimentoNotaDao($pdo), $id, 1, '12345');
        }

        return $id;
    };

    hdSecao('1. QR reprovado por CRLV vencido (carreta, Recebimento) e polling sem duplicata');
    $a = carAtendimento($amb, 'recebimento', 'rec_crlv_reboque', 'SQA1A30', ['exige_carreta' => 1])['id'];
    carAfirmar('primeiro envio nao gera documento_reescaneado', $iniciar($a, 'crlv_reboque', $dia)['status'] === 200 && $linhas($a, 'documento_reescaneado') === []);
    $r = $status($a, 'crlv_reboque', $vio('SQA1A39', 2025), $dia);
    carAfirmar('status-processamento: pode_avancar=false motivo_usuario crlv_vencido', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido');
    $rep = $linhas($a, 'documento_reprovado');
    carAfirmar('uma linha documento_reprovado, AVISO, origem RECEBIMENTO, id_totem preenchido, mensagem fixa', count($rep) === 1 && $rep[0]['nivel'] === 'AVISO' && $rep[0]['origem'] === 'RECEBIMENTO' && (int) $rep[0]['id_totem'] === $amb['totem'] && $rep[0]['mensagem'] === LogCatalogo::CATEGORIAS['documento_reprovado']['mensagem']);
    carAfirmar('detalhe estruturado: documento, fluxo qr, tentativa 1, motivo, exercicio informado/atual, final da placa', ($rep[0]['detalhe'] ?? null) === 'documento=crlv_reboque;fluxo=qr;tentativa=1;motivo_codigo=crlv_vencido;exercicio_informado=2025;exercicio_atual=2026;final_digito=9');
    for ($i = 0; $i < 3; $i++) {
        $status($a, 'crlv_reboque', $vio('SQA1A39', 2025), $dia);
    }
    $rep = $linhas($a, 'documento_reprovado');
    carAfirmar('polling repetido nao duplica (1 linha, contador 1)', count($rep) === 1 && (int) $rep[0]['contador'] === 1);
    $row = carRow($amb, $a);
    carAfirmar('documento permanece NAO_VALIDADO/CONCLUIDO (comportamento anterior intacto)', $row['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO' && $row['crlv_reboque_status_processamento'] === 'CONCLUIDO');

    hdSecao('2. reescaneio: sequencia de tentativas (placa igual e leitura ilegivel)');
    carAfirmar('reescaneio 2 -> 200', $iniciar($a, 'crlv_reboque', $dia)['status'] === 200);
    carAfirmar('documento_reescaneado tentativa=2 fluxo=qr', $detalhes($a, 'documento_reescaneado') === ['documento=crlv_reboque;fluxo=qr;tentativa=2']);
    $r = $status($a, 'crlv_reboque', $vio('SQA1A30', 2026), $dia);
    carAfirmar('placa da carreta igual a do cavalo -> placa_reboque_igual_cavalo', ($dados($r)['motivo_usuario'] ?? null) === 'placa_reboque_igual_cavalo');
    carAfirmar('reprovado tentativa=2 sem campos de exercicio', ($detalhes($a, 'documento_reprovado')[1] ?? null) === 'documento=crlv_reboque;fluxo=qr;tentativa=2;motivo_codigo=placa_reboque_igual_cavalo');
    carAfirmar('reescaneio 3 -> 200', $iniciar($a, 'crlv_reboque', $dia)['status'] === 200);
    $r = $status($a, 'crlv_reboque', ['ok' => true, 'estado_leitura' => 'failed'], $dia);
    carAfirmar('leitura failed -> documento_ilegivel ao motorista', ($dados($r)['motivo_usuario'] ?? null) === 'documento_ilegivel');
    carAfirmar('reescaneio 3 consolida na linha da tentativa=2 (contador 2, tentativa fora da chave) e reprovado leitura_failed tentativa=3', $detalhes($a, 'documento_reescaneado') === ['documento=crlv_reboque;fluxo=qr;tentativa=2'] && (int) $linhas($a, 'documento_reescaneado')[0]['contador'] === 2 && ($detalhes($a, 'documento_reprovado')[2] ?? null) === 'documento=crlv_reboque;fluxo=qr;tentativa=3;motivo_codigo=leitura_failed');
    $r = $status($a, 'crlv_reboque', ['ok' => true, 'estado_leitura' => 'failed'], $dia);
    carAfirmar('polling apos o terminal continua sem duplicar', count($linhas($a, 'documento_reprovado')) === 3 && count($linhas($a, 'documento_reescaneado')) === 1);

    hdSecao('3. preencher-manual reprovado (CRLV vencido/futuro/placa, CNH vencida)');
    $b = carAtendimento($amb, 'recebimento', 'rec_crlv_reboque', 'SQC1A30', ['exige_carreta' => 1])['id'];
    $r = $manual($b, ['tipo' => 'crlv_reboque', 'placa' => 'SQC1A39', 'exercicio' => 2025, 'uf' => 'SP'], $dia);
    carAfirmar('manual vencido -> 200 pode_avancar=false crlv_vencido (resposta inalterada)', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido' && !array_key_exists('final_digito_log', $dados($r)));
    carAfirmar('log manual: tentativa 1, exercicio 2025/2026, final 9', $detalhes($b, 'documento_reprovado') === ['documento=crlv_reboque;fluxo=manual;tentativa=1;motivo_codigo=crlv_vencido;exercicio_informado=2025;exercicio_atual=2026;final_digito=9']);
    $r = $manual($b, ['tipo' => 'crlv_reboque', 'placa' => 'SQC1A30', 'exercicio' => 2026, 'uf' => 'SP'], $dia);
    carAfirmar('manual placa igual -> tentativa=2 placa_reboque_igual_cavalo', ($dados($r)['motivo_usuario'] ?? null) === 'placa_reboque_igual_cavalo' && ($detalhes($b, 'documento_reprovado')[1] ?? null) === 'documento=crlv_reboque;fluxo=manual;tentativa=2;motivo_codigo=placa_reboque_igual_cavalo');
    $c = carAtendimento($amb, 'expedicao', 'exp_crlv', 'SQC2A39', ['ordem_coleta' => 'OC-LOG'])['id'];
    $manual($c, ['tipo' => 'crlv', 'placa' => 'SQC9A99', 'exercicio' => 2026, 'uf' => 'SP'], $dia);
    $manual($c, ['tipo' => 'crlv', 'placa' => 'SQC2A39', 'exercicio' => 2027, 'uf' => 'SP'], $dia);
    carAfirmar('manual placa divergente e exercicio futuro (Expedicao, origem EXPEDICAO)', $detalhes($c, 'documento_reprovado') === [
        'documento=crlv;fluxo=manual;tentativa=1;motivo_codigo=placa_divergente',
        'documento=crlv;fluxo=manual;tentativa=2;motivo_codigo=crlv_exercicio_futuro;exercicio_informado=2027;exercicio_atual=2026;final_digito=9',
    ] && $linhas($c, 'documento_reprovado')[0]['origem'] === 'EXPEDICAO');
    $d = carAtendimento($amb, 'recebimento', 'rec_cnh', 'SQC3A39')['id'];
    $r = $manual($d, ['tipo' => 'cnh', 'nome' => 'ZEFIRINO SENTINELA', 'cpf' => '11144477735', 'validade' => '2020-01-01'], $dia);
    carAfirmar('CNH manual vencida -> pode_avancar=false', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === false);
    carAfirmar('log CNH: documento=cnh motivo cnh_vencida sem dado pessoal', $detalhes($d, 'documento_reprovado') === ['documento=cnh;fluxo=manual;tentativa=1;motivo_codigo=cnh_vencida']);

    hdSecao('4. 422 da confirmacao (CRLV_VENCIDO, CRLV_EXERCICIO_FUTURO, placa igual)');
    $e1 = $criar('recebimento', 'SQD1A39', 'd1', $cav2025);
    $r = $enviar($e1, $conf(2025), $dia);
    carAfirmar('cavalo vencido -> 422 CRLV_VENCIDO', $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CRLV_VENCIDO');
    carAfirmar('log confirmacao sem tentativa: exercicio 2025/2026 final 9', $detalhes($e1, 'documento_reprovado') === ['documento=crlv;fluxo=confirmacao;motivo_codigo=crlv_vencido;exercicio_informado=2025;exercicio_atual=2026;final_digito=9']);
    $enviar($e1, $conf(2025), $dia);
    $l = $linhas($e1, 'documento_reprovado');
    carAfirmar('mesmo 422 repetido incrementa contador (1 linha, contador 2)', count($l) === 1 && (int) $l[0]['contador'] === 2);
    $e2 = $criar('recebimento', 'SQD2A39', 'd2', $cav2025);
    $r = $enviar($e2, $conf(2027), $dia);
    carAfirmar('exercicio futuro -> 422 CRLV_EXERCICIO_FUTURO e log com 2027', ($r['json']['codigo'] ?? null) === 'CRLV_EXERCICIO_FUTURO' && $detalhes($e2, 'documento_reprovado') === ['documento=crlv;fluxo=confirmacao;motivo_codigo=crlv_exercicio_futuro;exercicio_informado=2027;exercicio_atual=2026;final_digito=9']);
    $e3 = $criar('expedicao', 'SQD3A39', 'd3', $reb + ['placa_reboque' => 'SQD3A29', 'crlv_reboque_ano' => 2025, 'crlv_reboque_origem_validacao' => 'VIO_API_BR', 'crlv_ano' => 2026]);
    $r = $enviar($e3, $conf(2026), $dia);
    carAfirmar('carreta vencida na confirmacao -> 422 e log crlv_reboque (Expedicao)', ($r['json']['codigo'] ?? null) === 'CRLV_VENCIDO' && $detalhes($e3, 'documento_reprovado') === ['documento=crlv_reboque;fluxo=confirmacao;motivo_codigo=crlv_vencido;exercicio_informado=2025;exercicio_atual=2026;final_digito=9'] && $linhas($e3, 'documento_reprovado')[0]['origem'] === 'EXPEDICAO');
    $e4 = $criar('recebimento', 'SQD4A39', 'd4', $reb + ['placa_reboque' => 'SQD4A39', 'crlv_reboque_ano' => 2026, 'crlv_ano' => 2026]);
    $r = $enviar($e4, $conf(2026), $dia);
    carAfirmar('placa da carreta igual na confirmacao -> 422 e log placa_reboque_igual_cavalo', $r['status'] === 422 && $detalhes($e4, 'documento_reprovado') === ['documento=crlv_reboque;fluxo=confirmacao;motivo_codigo=placa_reboque_igual_cavalo']);
    $e5 = $criar('recebimento', 'SQD5A39', 'd5', ['crlv_ano' => 2026] + $cav2025);
    $r = $enviar($e5, $conf(2026), $dia);
    carAfirmar('confirmacao valida (200) nao registra reprovacao', $r['status'] === 200 && $linhas($e5, 'documento_reprovado') === []);

    hdSecao('5. reescaneio a partir da confirmacao');
    $r = $iniciar($e1, 'crlv', $dia);
    carAfirmar('iniciar-processamento na confirmacao reabre -> 200', $r['status'] === 200);
    carAfirmar('documento_reescaneado fluxo=confirmacao sem tentativa', $detalhes($e1, 'documento_reescaneado') === ['documento=crlv;fluxo=confirmacao']);
    $status($e1, 'crlv', $vio('SQD1A39', 2025), $dia);
    carAfirmar('nova leitura ainda vencida: reprovado fluxo=qr tentativa=1', ($detalhes($e1, 'documento_reprovado')[1] ?? null) === 'documento=crlv;fluxo=qr;tentativa=1;motivo_codigo=crlv_vencido;exercicio_informado=2025;exercicio_atual=2026;final_digito=9');

    hdSecao('6. cancelamento: etapa e ultimo motivo');
    $r = $cancelar($a, ['origem' => 'guiche_crlv']);
    $row = carRow($amb, $a);
    carAfirmar('cancelar -> 200 e status cancelado', $r['status'] === 200 && $row['status'] === 'cancelado');
    $can = $linhas($a, 'atendimento_cancelado');
    carAfirmar('uma linha atendimento_cancelado INFO RECEBIMENTO com etapa, origem e ultimo motivo', count($can) === 1 && $can[0]['nivel'] === 'INFO' && $can[0]['origem'] === 'RECEBIMENTO' && $can[0]['detalhe'] === 'etapa=rec_crlv_reboque;encerrado_por=guiche_crlv;ultimo_documento=crlv_reboque;ultimo_motivo=leitura_failed' && $can[0]['mensagem'] === LogCatalogo::CATEGORIAS['atendimento_cancelado']['mensagem']);
    $cancelar($a, ['origem' => 'guiche_crlv']);
    $can = $linhas($a, 'atendimento_cancelado');
    carAfirmar('segundo cancelar (ja cancelado) nao duplica nem incrementa', count($can) === 1 && (int) $can[0]['contador'] === 1);
    $cancelar($b);
    carAfirmar('cancelar sem origem -> nao_informado, com ultimo motivo da reprovacao manual', $detalhes($b, 'atendimento_cancelado') === ['etapa=rec_crlv_reboque;encerrado_por=nao_informado;ultimo_documento=crlv_reboque;ultimo_motivo=placa_reboque_igual_cavalo']);
    $cancelar($c, ['origem' => 'x;etapa=exp_cnh']);
    carAfirmar('origem invalida/injetada -> nao_informado (Expedicao, origem EXPEDICAO)', $detalhes($c, 'atendimento_cancelado') === ['etapa=exp_crlv;encerrado_por=nao_informado;ultimo_documento=crlv;ultimo_motivo=crlv_exercicio_futuro'] && $linhas($c, 'atendimento_cancelado')[0]['origem'] === 'EXPEDICAO');
    $cancelar($e2, ['origem' => 'motorista']);
    carAfirmar('cancelar apos 422 da confirmacao registra o motivo da confirmacao', $detalhes($e2, 'atendimento_cancelado') === ['etapa=rec_confirmacao;encerrado_por=motorista;ultimo_documento=crlv;ultimo_motivo=crlv_exercicio_futuro']);
    $f = carAtendimento($amb, 'recebimento', 'rec_cnh', 'SQE1A39')['id'];
    $cancelar($f, ['origem' => 'inatividade']);
    carAfirmar('cancelar sem reprovacao previa: so etapa e origem', $detalhes($f, 'atendimento_cancelado') === ['etapa=rec_cnh;encerrado_por=inatividade']);
    $g = carAtendimento($amb, 'recebimento', 'rec_crlv_reboque', 'SQE2A30', ['exige_carreta' => 1])['id'];
    $manual($g, ['tipo' => 'crlv_reboque', 'placa' => 'SQE2A39', 'exercicio' => 2025, 'uf' => 'SP'], $dia);
    $pdo->prepare("UPDATE tb_atendimento SET crlv_reboque_origem_validacao = 'MANUAL' WHERE id_atendimento = :i")->execute(['i' => $g]);
    $cancelar($g, ['origem' => 'motorista']);
    carAfirmar('reprovacao ja superada (documento aprovado depois) nao e apontada como ultimo motivo', $detalhes($g, 'atendimento_cancelado') === ['etapa=rec_crlv_reboque;encerrado_por=motorista']);
    $h = carAtendimento($amb, 'recebimento', 'digitalizacao_notas', 'SQE3A39')['id'];
    $r = carAt($amb, 'bloquear-excesso-notas', ['id_atendimento' => $h]);
    carAfirmar('bloquear-excesso-notas -> encerrado_por=excesso_notas', $r['status'] === 200 && $detalhes($h, 'atendimento_cancelado') === ['etapa=digitalizacao_notas;encerrado_por=excesso_notas'] && carRow($amb, $h)['status'] === 'bloqueado');
    $i = carAtendimento($amb, 'recebimento', 'rec_cnh', 'SQE4A39')['id'];
    $pdo->prepare("UPDATE tb_atendimento SET status = 'concluido' WHERE id_atendimento = :i")->execute(['i' => $i]);
    $r = $cancelar($i);
    carAfirmar('concluido nao pode ser cancelado (409) e nada e registrado', $r['status'] === 409 && $linhas($i, 'atendimento_cancelado') === []);

    hdSecao('7. abandono (cron) e Talent sem registro');
    $j = carAtendimento($amb, 'expedicao', 'exp_crlv', 'SQF1A39', ['ordem_coleta' => 'OC-AB'])['id'];
    $manual($j, ['tipo' => 'crlv', 'placa' => 'SQF1A39', 'exercicio' => 2027, 'uf' => 'SP'], $dia);
    $pdo->exec('UPDATE tb_atendimento SET atualizado_em = NOW() - INTERVAL 3 DAY WHERE id_atendimento = ' . (int) $j);
    $res = (new AbandonoAtendimentoRn($dao, new AtendimentoNotaDao($pdo), new NotaArquivoStorage($amb['storage'])))->executar();
    LogSistema::descarregar();
    carAfirmar('abandono 24 h cancela e registra encerrado_por=abandono_24h com o ultimo motivo', $res['abandonados'] >= 1 && carRow($amb, $j)['status'] === 'cancelado' && $detalhes($j, 'atendimento_cancelado') === ['etapa=exp_crlv;encerrado_por=abandono_24h;ultimo_documento=crlv;ultimo_motivo=crlv_exercicio_futuro'] && $linhas($j, 'atendimento_cancelado')[0]['origem'] === 'EXPEDICAO');

    $router = $amb['tmp'] . DIRECTORY_SEPARATOR . 'router_semreg.php';
    file_put_contents($router, "<?php\nheader('Content-Type: application/json');\nhttp_response_code(200);\necho '{\"msg\":null}';\n");
    $porta = random_int(40000, 45000);
    $semRegistro = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$porta}", $router], [1 => ['file', $amb['tmp'] . DIRECTORY_SEPARATOR . 'sr_out.txt', 'w'], 2 => ['file', $amb['tmp'] . DIRECTORY_SEPARATOR . 'sr_err.txt', 'w']], $pipes);
    for ($n = 0; $n < 50; $n++) {
        $s = @fsockopen('127.0.0.1', $porta, $errno, $errstr, 0.2);
        if ($s) {
            fclose($s);
            break;
        }
        usleep(100000);
    }
    $amb['talent_url'] = "http://127.0.0.1:{$porta}";
    $k = $criar('recebimento', 'SQF2A39', 'f2', ['crlv_ano' => 2026] + $cav2025);
    $r = carAt($amb, 'finalizar', ['id_atendimento' => $k], $dia);
    carAfirmar('Talent 2xx sem nrRegAcesso -> 422 TALENT_SEM_REGISTRO (comportamento anterior)', $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'TALENT_SEM_REGISTRO' && carRow($amb, $k)['status'] === 'cancelado');
    carAfirmar('registra encerrado_por=talent_sem_registro com a etapa', $detalhes($k, 'atendimento_cancelado') === ['etapa=rec_confirmacao;encerrado_por=talent_sem_registro']);

    hdSecao('8. sem dado pessoal, sem placa, sem token; tamanho e charset do detalhe');
    $dump = json_encode($pdo->query('SELECT * FROM tb_log_sistema')->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
    foreach (['ZEFIRINO', 'SENTINELA', '11144477735', '111.444.777', 'MOTORISTA TESTE', 'RNTRC-NOVO', 'RN123', $amb['token'], 'Bearer', 'data:image', 'base64'] as $proibido) {
        carAfirmar("nenhuma linha de log contem '" . (strlen($proibido) > 12 ? substr($proibido, 0, 6) . '...' : $proibido) . "'", stripos((string) $dump, $proibido) === false);
    }
    $novas = $pdo->query("SELECT categoria, mensagem, detalhe FROM tb_log_sistema WHERE categoria IN ('documento_reprovado','documento_reescaneado','atendimento_cancelado')")->fetchAll(PDO::FETCH_ASSOC);
    $ruins = 0;
    $placas = 0;
    foreach ($novas as $n) {
        if ($n['detalhe'] !== null && (preg_match('/\A[a-z0-9_=;]{1,255}\z/D', $n['detalhe']) !== 1)) {
            $ruins++;
        }
        if (preg_match('/[A-Z]{3}[0-9][A-Z0-9][0-9]{2}/i', (string) $n['detalhe'] . (string) $n['mensagem']) === 1) {
            $placas++;
        }
        if ($n['mensagem'] !== LogCatalogo::CATEGORIAS[$n['categoria']]['mensagem']) {
            $ruins++;
        }
    }
    carAfirmar('detalhes: so [a-z0-9_=;], <= 255, mensagens fixas do catalogo (' . count($novas) . ' linhas)', count($novas) >= 20 && $ruins === 0);
    carAfirmar('nenhuma placa completa em detalhe/mensagem (so o digito final)', $placas === 0);

    hdSecao('9. entradas invalidas nao enfileiram e nao lancam');
    $fila = new ReflectionProperty(LogSistema::class, 'fila');
    $fila->setAccessible(true);
    $fila->setValue(null, []);
    $lancou = false;
    try {
        LogMotivo::documentoReprovado([], 'cnh', 'qr', 'cnh_vencida');
        LogMotivo::documentoReprovado(['id_atendimento' => 5], 'passaporte', 'qr', 'cnh_vencida');
        LogMotivo::documentoReprovado(['id_atendimento' => 5], 'cnh', 'telepatia', 'cnh_vencida');
        LogMotivo::documentoReescaneado(['id_atendimento' => 0], 'crlv', 'qr');
        LogMotivo::documentoReescaneado(['id_atendimento' => 5], 'crlv', 'manual');
        LogMotivo::atendimentoEncerrado(['id_atendimento' => -3], 'motorista');
    } catch (Throwable $t) {
        $lancou = true;
    }
    carAfirmar('entradas invalidas: sem excecao e fila vazia', !$lancou && $fila->getValue() === []);
    LogMotivo::documentoReprovado(['id_atendimento' => 987654, 'tipo' => 'recebimento'], 'cnh', 'qr', 'codigo_inventado<script>');
    $enfileirado = array_values($fila->getValue());
    carAfirmar('motivo fora da lista vira motivo_indisponivel (nunca texto livre)', count($enfileirado) === 1 && $enfileirado[0]['detalhe'] === 'documento=cnh;fluxo=qr;tentativa=1;motivo_codigo=motivo_indisponivel');
    $fila->setValue(null, []);
    carAfirmar('origemCancelamento so aceita a lista fechada', LogMotivo::origemCancelamento('motorista') === 'motorista' && LogMotivo::origemCancelamento('guiche_crlv') === 'guiche_crlv' && LogMotivo::origemCancelamento('inatividade') === 'inatividade' && LogMotivo::origemCancelamento('outro') === 'nao_informado' && LogMotivo::origemCancelamento(['motorista']) === 'nao_informado' && LogMotivo::origemCancelamento(null) === 'nao_informado');

    hdSecao('10. falha do log nao quebra a resposta (tb_log_sistema indisponivel)');
    $pdo->exec('RENAME TABLE tb_log_sistema TO tb_log_sistema_fora');
    try {
        $m = carAtendimento($amb, 'recebimento', 'rec_crlv_reboque', 'SQG1A30', ['exige_carreta' => 1])['id'];
        $r = $manual($m, ['tipo' => 'crlv_reboque', 'placa' => 'SQG1A39', 'exercicio' => 2025, 'uf' => 'SP'], $dia);
        carAfirmar('manual reprovado com log fora do ar: mesma resposta (200 pode_avancar=false crlv_vencido)', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido');
        $iniciar($m, 'crlv_reboque', $dia);
        $r = $status($m, 'crlv_reboque', $vio('SQG1A39', 2025), $dia);
        carAfirmar('QR reprovado com log fora do ar: mesma resposta', $r['status'] === 200 && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido');
        $iniciar($m, 'crlv_reboque', $dia);
        $n2 = $criar('recebimento', 'SQG2A39', 'g2', $cav2025);
        $r = $enviar($n2, $conf(2025), $dia);
        carAfirmar('422 da confirmacao com log fora do ar: mesma resposta (422 CRLV_VENCIDO)', $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CRLV_VENCIDO');
        $r = $cancelar($m, ['origem' => 'guiche_crlv']);
        carAfirmar('cancelar com log fora do ar: 200 e atendimento cancelado', $r['status'] === 200 && carRow($amb, $m)['status'] === 'cancelado');
    } finally {
        $pdo->exec('RENAME TABLE tb_log_sistema_fora TO tb_log_sistema');
    }
    carAfirmar('nada foi gravado durante a indisponibilidade', $linhas($m, 'documento_reprovado') === [] && $linhas($m, 'atendimento_cancelado') === [] && $linhas($n2, 'documento_reprovado') === []);
    $apos = $total();
    $o = carAtendimento($amb, 'recebimento', 'rec_cnh', 'SQG3A39')['id'];
    $cancelar($o, ['origem' => 'motorista']);
    carAfirmar('logs voltam a gravar apos a recuperacao', $total() === $apos + 1 && $detalhes($o, 'atendimento_cancelado') === ['etapa=rec_cnh;encerrado_por=motorista']);

    hdSecao('11. exercicio fora da faixa nao perde o log; tentativa fora da chave de dedup');
    $q1 = carAtendimento($amb, 'recebimento', 'rec_crlv', 'SQH1A39')['id'];
    LogMotivo::documentoReprovado(['id_atendimento' => $q1, 'tipo' => 'recebimento'], 'crlv', 'confirmacao', 'crlv_vencido', ['exercicio_informado' => 40000, 'exercicio_atual' => 2026, 'final_digito' => 9]);
    LogSistema::descarregar();
    carAfirmar('exercicio_informado 40000 e omitido e o motivo e gravado (1 linha, demais campos mantidos)', $detalhes($q1, 'documento_reprovado') === ['documento=crlv;fluxo=confirmacao;motivo_codigo=crlv_vencido;exercicio_atual=2026;final_digito=9']);
    $q1b = carAtendimento($amb, 'recebimento', 'rec_crlv', 'SQH1A38')['id'];
    LogMotivo::documentoReprovado(['id_atendimento' => $q1b, 'tipo' => 'recebimento'], 'crlv', 'confirmacao', 'crlv_vencido', ['exercicio_informado' => -5, 'exercicio_atual' => 99999, 'final_digito' => 12]);
    LogSistema::descarregar();
    carAfirmar('exercicio negativo/atual e digito fora da faixa tambem sao omitidos, sem perder o log', $detalhes($q1b, 'documento_reprovado') === ['documento=crlv;fluxo=confirmacao;motivo_codigo=crlv_vencido']);
    $q1c = carAtendimento($amb, 'recebimento', 'rec_crlv', 'SQH1A37')['id'];
    LogMotivo::documentoReprovado(['id_atendimento' => $q1c, 'tipo' => 'recebimento'], 'crlv', 'confirmacao', 'crlv_vencido', ['exercicio_informado' => 32767]);
    LogSistema::descarregar();
    carAfirmar('limite superior valido (32767) e mantido', $detalhes($q1c, 'documento_reprovado') === ['documento=crlv;fluxo=confirmacao;motivo_codigo=crlv_vencido;exercicio_informado=32767']);

    $q2 = carAtendimento($amb, 'recebimento', 'rec_crlv', 'SQH2A39')['id'];
    for ($i = 0; $i < 6; $i++) {
        LogMotivo::documentoReprovado(['id_atendimento' => $q2, 'tipo' => 'recebimento'], 'crlv', 'qr', 'crlv_vencido', ['exercicio_informado' => 2025, 'exercicio_atual' => 2026, 'final_digito' => 9]);
        LogSistema::descarregar();
    }
    $f = $linhas($q2, 'documento_reprovado');
    carAfirmar('6 reprovacoes iguais na janela: 1 linha, contador 6, tentativa=1 preservada no detalhe', count($f) === 1 && (int) $f[0]['contador'] === 6 && ($f[0]['detalhe'] ?? null) === 'documento=crlv;fluxo=qr;tentativa=1;motivo_codigo=crlv_vencido;exercicio_informado=2025;exercicio_atual=2026;final_digito=9');
    LogMotivo::documentoReprovado(['id_atendimento' => $q2, 'tipo' => 'recebimento'], 'crlv', 'qr', 'placa_divergente');
    LogSistema::descarregar();
    $f = $detalhes($q2, 'documento_reprovado');
    carAfirmar('motivo diferente gera nova linha e a tentativa reflete as 6 ocorrencias anteriores (tentativa=7)', count($f) === 2 && $f[1] === 'documento=crlv;fluxo=qr;tentativa=7;motivo_codigo=placa_divergente');
    $fila->setValue(null, []);
    for ($i = 0; $i < 4; $i++) {
        LogMotivo::documentoReprovado(['id_atendimento' => $q2, 'tipo' => 'recebimento'], 'crlv', 'qr', 'crlv_vencido', ['exercicio_informado' => 2025, 'exercicio_atual' => 2026, 'final_digito' => 9]);
    }
    carAfirmar('mesma requisicao: reprovacoes repetidas colapsam em 1 item na fila', count($fila->getValue()) === 1 && array_values($fila->getValue())[0]['ocorrencias'] === 4);
    $fila->setValue(null, []);
} finally {
    if ($semRegistro !== null) {
        proc_terminate($semRegistro);
        proc_close($semRegistro);
    }
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_log_motivo_reprovacao_cancelamento');
