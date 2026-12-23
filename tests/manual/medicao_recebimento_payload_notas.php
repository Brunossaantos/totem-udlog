<?php

/**
 * MEDICAO (informativa, nao e teste de aprovacao): custo de memoria e tempo da montagem do payload do
 * Talent no `finalizar` do Recebimento com muitas notas (demanda recebimento-sem-limite-de-notas, 2026-12).
 * Nao propoe nem impoe limite; so mede.
 *
 *   (a) por N notas (1, 5, 6, 10, 20) com JPEGs reais ~1-4 MB (3264x2448, como o scanner), um processo PHP
 *       CLI por medida roda TalentRn::montarPayload (todos os PDFs em base64) + json_encode, exatamente o que
 *       o TalentClient::checkin faz antes do POST; reporta memory_get_peak_usage e tempo, com
 *       memory_limit ilimitado e, a seguir, com 128M e 256M (OK ou estouro de memoria);
 *   (b) o `finalizar` REAL (php-cgi + rota, ini padrao do XAMPP) contra um Talent MOCK local que so le o corpo
 *       (nunca o Talent real), com tempo total e resultado.
 *
 * Banco `qa_` descartavel e storage temporario; nenhuma chamada externa.
 * Uso: php tests/manual/medicao_recebimento_payload_notas.php [N1,N2,...]
 */
require_once __DIR__ . '/qa_carreta_infra.php';

use App\Dao\AtendimentoDao;

function medJpeg(string $destino, int $alvoBytes): int
{
    $w = 3264;
    $h = 2448;
    $melhor = null;
    foreach ([40, 80, 130, 200, 255] as $amp) {
        $tile = imagecreatetruecolor(128, 128);
        for ($y = 0; $y < 128; $y++) {
            for ($x = 0; $x < 128; $x++) {
                $base = 128;
                $c = imagecolorallocate($tile, max(0, min(255, $base + random_int(-$amp, $amp))), max(0, min(255, $base + random_int(-$amp, $amp))), max(0, min(255, $base + random_int(-$amp, $amp))));
                imagesetpixel($tile, $x, $y, $c);
            }
        }
        $img = imagecreatetruecolor($w, $h);
        for ($y = 0; $y < $h; $y += 128) {
            for ($x = 0; $x < $w; $x += 128) {
                imagecopy($img, $tile, $x, $y, 0, 0, min(128, $w - $x), min(128, $h - $y));
            }
        }
        imagedestroy($tile);
        foreach ([95, 85, 70, 55] as $q) {
            ob_start();
            imagejpeg($img, null, $q);
            $bytes = (string) ob_get_clean();
            $dist = abs(strlen($bytes) - $alvoBytes);
            if ($melhor === null || $dist < $melhor[0]) {
                $melhor = [$dist, $bytes];
            }
        }
        imagedestroy($img);
        if ($melhor !== null && $melhor[0] < $alvoBytes * 0.12) {
            break;
        }
    }
    file_put_contents($destino, $melhor[1]);

    return strlen($melhor[1]);
}

$lista = isset($argv[1]) ? array_map('intval', explode(',', $argv[1])) : [1, 5, 6, 10, 20];
$amb = null;
$mockProc = null;
try {
    $amb = carAmbiente('rec_medicao');
    $pdo = $amb['pdo'];
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $dao = new AtendimentoDao($pdo);
    $_ENV['STORAGE_PATH'] = $amb['storage'];
    $cnpjCli = '11222333000181';
    $pdo->prepare("INSERT INTO tb_cliente (nome, razao_social_normalizada, cnpj, ativo, exige_pesagem) VALUES ('CLI MEDICAO', 'CLI MEDICAO', :c, 1, 0)")->execute(['c' => $cnpjCli]);

    hdSecao('JPEGs de teste (3264x2448)');
    $bases = [];
    foreach ([1 * 1048576, (int) (2.5 * 1048576), 4 * 1048576] as $i => $alvo) {
        $arq = $amb['tmp'] . DIRECTORY_SEPARATOR . "base_{$i}.jpg";
        $tam = medJpeg($arq, $alvo);
        $bases[] = $arq;
        echo sprintf("    base %d: alvo %.1f MB, gerado %.2f MB\n", $i, $alvo / 1048576, $tam / 1048576);
    }

    // Mock do Talent que so le o corpo (sem json_decode) e responde sucesso.
    $router = $amb['tmp'] . DIRECTORY_SEPARATOR . 'router_medicao.php';
    file_put_contents($router, "<?php\n\$n = strlen((string) file_get_contents('php://input'));\nfile_put_contents(" . var_export($amb['tmp'] . DIRECTORY_SEPARATOR . 'mock_bytes.txt', true) . ", \$n . \"\\n\", FILE_APPEND);\nheader('Content-Type: application/json');\necho json_encode(['nrRegAcesso' => 'SENHA-QA-1']);\n");
    $porta = random_int(40000, 49000);
    $mockProc = proc_open([PHP_BINARY, '-d', 'memory_limit=-1', '-S', "127.0.0.1:{$porta}", $router], [1 => ['file', $amb['tmp'] . DIRECTORY_SEPARATOR . 'm_out.txt', 'w'], 2 => ['file', $amb['tmp'] . DIRECTORY_SEPARATOR . 'm_err.txt', 'w']], $pipes);
    $no = false;
    for ($i = 0; $i < 50 && !$no; $i++) {
        $s = @fsockopen('127.0.0.1', $porta, $e1, $e2, 0.2);
        if ($s) {
            fclose($s);
            $no = true;
        } else {
            usleep(100000);
        }
    }
    carAfirmar('mock local do Talent (so le o corpo) no ar', $no);
    $amb['talent_url'] = "http://127.0.0.1:{$porta}";

    $filho = $amb['tmp'] . DIRECTORY_SEPARATOR . 'filho_medicao.php';
    file_put_contents($filho, <<<'FILHO'
<?php
use App\Rn\TalentRn;
use App\Rn\TalentClient;
use App\Dao\AtendimentoDao;
require getenv('QA_MED_RAIZ') . '/vendor/autoload.php';
$banco = (string) getenv('QA_MED_DB');
if (preg_match('/\Aqa_[a-z0-9_]{3,60}\z/', $banco) !== 1) { fwrite(STDERR, "banco invalido\n"); exit(3); }
$_ENV['DB_NAME'] = $banco;
$_ENV['STORAGE_PATH'] = (string) getenv('QA_MED_STORAGE');
$_ENV['VEICULO_CARRETA_ATIVO'] = 'false';
Dotenv\Dotenv::createImmutable(getenv('QA_MED_RAIZ'))->load();
$pdo = new PDO('mysql:host=' . $_ENV['DB_HOST'] . ';port=' . ($_ENV['DB_PORT'] ?? '3306') . ';dbname=' . $banco . ';charset=utf8mb4', $_ENV['DB_USER'], $_ENV['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$id = (int) getenv('QA_MED_ID');
$st = $pdo->prepare('SELECT * FROM tb_atendimento WHERE id_atendimento = :i'); $st->execute(['i' => $id]); $atendimento = $st->fetch();
$st = $pdo->prepare('SELECT * FROM tb_atendimento_nota WHERE id_atendimento = :i ORDER BY ordem'); $st->execute(['i' => $id]); $notas = $st->fetchAll();
$empresa = ['cnpj' => '14706199000182'];
$tr = new TalentRn(new TalentClient('http://127.0.0.1:9', 'x'), new AtendimentoDao($pdo), $_ENV['STORAGE_PATH']);
$m = new ReflectionMethod($tr, 'montarPayload'); $m->setAccessible(true);
unset($st);
$pico0 = memory_get_peak_usage();
$t0 = hrtime(true);
$payload = $m->invoke($tr, $atendimento, $notas, $empresa);
$t1 = hrtime(true);
$json = json_encode($payload, JSON_UNESCAPED_UNICODE);
$t2 = hrtime(true);
echo json_encode(['peak' => memory_get_peak_usage(), 'peak_antes' => $pico0, 'peak_real' => memory_get_peak_usage(true), 'montar_s' => ($t1 - $t0) / 1e9, 'json_s' => ($t2 - $t1) / 1e9, 'json_bytes' => strlen($json), 'anexos' => count($payload['anexosGZip']), 'doctos' => count($payload['doctos'])]);
FILHO);

    $resumo = [];
    $envFin = ['TALENT_CHECKIN_ATIVO' => 'true', 'VEICULO_CARRETA_ATIVO' => 'false'];
    foreach ($lista as $n) {
        hdSecao("N = {$n} notas");
        $at = hdCriarAtendimento($amb, $amb['totem'], sprintf('MD%02dA23', $n));
        $total = 0;
        $ins = $pdo->prepare("INSERT INTO tb_atendimento_nota (id_atendimento, ordem, arquivo, numero_nota, numero_nota_origem, status_ocr) VALUES (:i, :o, :a, :n, 'MANUAL', 'NAO_IDENTIFICADA')");
        for ($o = 1; $o <= $n; $o++) {
            $nome = sprintf('nota_%02d.jpg', $o);
            copy($bases[($o - 1) % 3], $at['dir'] . DIRECTORY_SEPARATOR . $nome);
            $total += filesize($at['dir'] . DIRECTORY_SEPARATOR . $nome);
            $ins->execute(['i' => $at['id'], 'o' => $o, 'a' => $nome, 'n' => (string) (7000 + $o)]);
        }
        $id = $at['id'];
        $dao->salvarCliente($id, 'CLIENTE TESTE LTDA', $cnpjCli);
        $dao->atualizarValidacaoCnh($id, 'MOTORISTA TESTE', '11144477735', '2030-01-01', 'MANUAL', 'PENDENTE_REVISAO');
        $dao->atualizarValidacaoCrlv($id, sprintf('MD%02dA23', $n), 2025, 'SP', '12345678', 'CAMINHAO', 'MANUAL', 'PENDENTE_REVISAO');
        $dao->atualizarEtapa($id, 'rec_confirmacao');
        printf("    fotos: %d arquivos, %.1f MB no total\n", $n, $total / 1048576);

        $linha = ['n' => $n, 'fotos_mb' => $total / 1048576];
        foreach (['-1' => 'ilimitado', '256M' => '256M', '128M' => '128M'] as $lim => $rotulo) {
            $env = array_merge(getenv(), ['QA_MED_RAIZ' => hdRaizProjeto(), 'QA_MED_DB' => $amb['banco'], 'QA_MED_STORAGE' => $amb['storage'], 'QA_MED_ID' => (string) $id]);
            $proc = proc_open([PHP_BINARY, '-d', 'memory_limit=' . $lim, '-d', 'display_errors=1', '-d', 'html_errors=0', '-d', 'log_errors=0', $filho], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p, null, $env);
            $saida = stream_get_contents($p[1]);
            stream_get_contents($p[2]);
            $codigo = proc_close($proc);
            $d = json_decode($saida, true);
            if (is_array($d)) {
                $linha[$rotulo] = $d;
                printf("    memory_limit=%-9s OK   pico=%.1f MB (real %.1f MB) montar=%.2fs json_encode=%.2fs payload=%.1f MB anexos=%d doctos=%d\n", $rotulo, $d['peak'] / 1048576, $d['peak_real'] / 1048576, $d['montar_s'], $d['json_s'], $d['json_bytes'] / 1048576, $d['anexos'], $d['doctos']);
            } else {
                $oom = str_contains($saida, 'Allowed memory size');
                $linha[$rotulo] = ['oom' => $oom, 'falha' => !$oom, 'exit' => $codigo];
                printf("    memory_limit=%-9s %s (exit %d)%s\n", $rotulo, $oom ? 'ESTOURO DE MEMORIA' : 'FALHA DO FILHO', $codigo, $oom ? '' : ' saida: ' . substr(trim($saida), 0, 300));
            }
        }

        @unlink($amb['tmp'] . DIRECTORY_SEPARATOR . 'mock_bytes.txt');
        $t = microtime(true);
        $rf = carAt($amb, 'finalizar', ['id_atendimento' => $id], $envFin);
        $dt = microtime(true) - $t;
        $row = carRow($amb, $id);
        $bytesMock = (int) trim((string) @file_get_contents($amb['tmp'] . DIRECTORY_SEPARATOR . 'mock_bytes.txt'));
        printf("    finalizar real (php-cgi, ini XAMPP, mock): HTTP %d em %.2fs, talent=%s, corpo recebido pelo mock=%.1f MB\n", $rf['status'], $dt, $row['talent_checkin_status'], $bytesMock / 1048576);
        $linha['finalizar'] = ['http' => $rf['status'], 's' => $dt, 'talent' => $row['talent_checkin_status']];
        echo "    [info] o tempo do finalizar inclui o envio ao mock php -S (CLI, mono-thread, lento no Windows com corpo grande); nao e a latencia do Talent real. TalentClient tem timeout total de 100 s: corpo que nao termina de ser enviado em 100 s vira ENVIO_INDETERMINADO.\n";
        $resumo[] = $linha;
    }

    hdSecao('RESUMO (pico de memoria em MB; tempo = montarPayload + json_encode)');
    printf("    %-4s %-8s %-10s %-10s %-10s %-9s %s\n", 'N', 'fotosMB', 'pico(-1)', '256M', '128M', 'tempo(s)', 'finalizar cgi(s)');
    foreach ($resumo as $l) {
        $u = isset($l['ilimitado']['peak']) ? $l['ilimitado'] : null;
        printf(
            "    %-4d %-8.1f %-10s %-10s %-10s %-9s %s\n",
            $l['n'],
            $l['fotos_mb'],
            $u ? sprintf('%.0f', $u['peak'] / 1048576) : '-',
            !empty($l['256M']['oom']) ? 'ESTOURA' : (isset($l['256M']['peak']) ? 'ok' : 'ERRO'),
            !empty($l['128M']['oom']) ? 'ESTOURA' : (isset($l['128M']['peak']) ? 'ok' : 'ERRO'),
            $u ? sprintf('%.2f', $u['montar_s'] + $u['json_s']) : '-',
            sprintf('%.1f (HTTP %d)', $l['finalizar']['s'], $l['finalizar']['http'])
        );
    }
} finally {
    if ($mockProc !== null) {
        proc_terminate($mockProc);
        proc_close($mockProc);
    }
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

echo "\nmedicao_recebimento_payload_notas: concluida (medicao informativa, sem criterio de aprovacao)\n";
