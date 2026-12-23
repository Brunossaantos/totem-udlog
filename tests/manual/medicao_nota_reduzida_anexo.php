<?php

/**
 * MEDICAO (informativa; nao e teste de aprovacao) da reducao da foto da nota no anexo do Talent.
 * Sem banco e sem rede. JPEGs SINTETICOS 3264x2448 (~2 MB): sintetico != foto real (foto real tem outra
 * distribuicao de detalhe/ruido; tempos e tamanhos reais devem ser conferidos com notas reais).
 *
 *   Pai : php tests/manual/medicao_nota_reduzida_anexo.php [RAIZ_REFERENCIA] [N1,N2,...]
 *         RAIZ_REFERENCIA = copia do HEAD (git archive) para comparar com o codigo atual (sem reducao);
 *         omitido = so o codigo atual.
 *   Filho (interno): php -d memory_limit=X medicao_nota_reduzida_anexo.php --filho RAIZ N PASTA
 *
 * Mede, por numero de notas e memory_limit: tamanho do anexo (gzip+base64), do payload JSON, pico de
 * memoria (memory_get_peak_usage) e tempo do TalentRn::montarPayload + json_encode (o que o TalentClient
 * faz antes do POST), e o tempo/encodes da reducao por nota.
 */

function jpeg2mb(string $destino): int
{
    $w = 3264;
    $h = 2448;
    $melhor = null;
    foreach ([30, 45, 60, 80, 110] as $amp) {
        $tile = imagecreatetruecolor(128, 128);
        for ($y = 0; $y < 128; $y++) {
            for ($x = 0; $x < 128; $x++) {
                imagesetpixel($tile, $x, $y, imagecolorallocate($tile, max(0, min(255, 128 + random_int(-$amp, $amp))), max(0, min(255, 128 + random_int(-$amp, $amp))), max(0, min(255, 128 + random_int(-$amp, $amp)))));
            }
        }
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 245, 245, 240));
        for ($y = 60; $y < $h - 60; $y += 34) {
            imagestring($img, 5, 80, $y, str_repeat('NOTA FISCAL 12345678901234567890123456789012345678901234 ', 3), imagecolorallocate($img, 20, 20, 20));
        }
        for ($y = 0; $y < $h; $y += 128) {
            for ($x = 0; $x < $w; $x += 128) {
                imagecopymerge($img, $tile, $x, $y, 0, 0, min(128, $w - $x), min(128, $h - $y), 55);
            }
        }
        imagedestroy($tile);
        ob_start();
        imagejpeg($img, null, 90);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);
        $dist = abs(strlen($bytes) - 2 * 1048576);
        if ($melhor === null || $dist < $melhor[0]) {
            $melhor = [$dist, $bytes];
        }
        if ($dist < 2 * 1048576 * 0.15) {
            break;
        }
    }
    file_put_contents($destino, $melhor[1]);

    return strlen($melhor[1]);
}

if (($argv[1] ?? '') === '--filho') {
    $raiz = $argv[2];
    $n = (int) $argv[3];
    $pasta = $argv[4];
    require_once $raiz . '/vendor/autoload.php';
    $_ENV['STORAGE_PATH'] = $pasta;
    $_ENV['VEICULO_CARRETA_ATIVO'] = 'false';
    $_ENV['TALENT_ENVIAR_PESAGEM_PERNOITE'] = 'false';
    ini_set('log_errors', '1');
    ini_set('error_log', $pasta . '/php_error.log');
    $dao = (new ReflectionClass(\App\Dao\AtendimentoDao::class))->newInstanceWithoutConstructor();
    $rn = new \App\Rn\TalentRn(new \App\Rn\TalentClient('', ''), $dao, $pasta);
    $notas = [];
    for ($i = 1; $i <= $n; $i++) {
        $notas[] = ['ordem' => $i, 'arquivo' => 'base.jpg', 'numero_nota' => (string) (7000 + $i)];
    }
    $atendimento = ['id_atendimento' => 9100, 'tipo' => 'recebimento', 'pasta_documentos' => 'p', 'cliente_cnpj' => '14706199000182', 'placa' => 'QAT1A23', 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO', 'motorista_cpf' => '11144477735', 'motorista_nome' => 'MOTORISTA FICTICIO'];
    $m = new ReflectionMethod(\App\Rn\TalentRn::class, 'montarPayload');
    $m->setAccessible(true);
    $t0 = microtime(true);
    try {
        $payload = $m->invoke($rn, $atendimento, $notas, ['cnpj' => '11222333000181']);
        $json = json_encode($payload);
        $dt = microtime(true) - $t0;
        $anexo = 0;
        foreach ($payload['anexosGZip'] as $a) {
            $anexo += strlen($a['valueBase64']);
        }
        echo json_encode(['ok' => true, 's' => round($dt, 2), 'pico_mb' => round(memory_get_peak_usage(true) / 1048576, 1), 'anexos_bytes' => $anexo, 'payload_bytes' => strlen($json)]);
    } catch (\Throwable $e) {
        echo json_encode(['ok' => false, 'erro' => get_class($e)]);
    }
    exit(0);
}

$ref = (isset($argv[1]) && is_dir($argv[1])) ? rtrim(str_replace('\\', '/', $argv[1]), '/') : null;
$lista = isset($argv[2]) ? array_map('intval', explode(',', $argv[2])) : (isset($argv[1]) && !is_dir($argv[1]) && preg_match('/^[\d,]+$/', $argv[1]) ? array_map('intval', explode(',', $argv[1])) : [1, 3, 10, 20, 32]);
$atual = str_replace('\\', '/', realpath(__DIR__ . '/../..'));
$tmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/qa_med_red_' . bin2hex(random_bytes(4));
mkdir($tmp . '/p', 0750, true);
mkdir($tmp . '/tmp', 0750, true);
$tam = jpeg2mb($tmp . '/p/base.jpg');
printf("JPEG sintetico 3264x2448: %.2f MB (sintetico != foto real)\n", $tam / 1048576);

if (function_exists('imagecreatefromjpeg')) {
    require_once $atual . '/vendor/autoload.php';
    $enc = [];
    $tt = [];
    for ($i = 0; $i < 5; $i++) {
        $op = [];
        $t0 = microtime(true);
        \Util\ImagemReduzida::reduzir($tmp . '/p/base.jpg', $op);
        $tt[] = microtime(true) - $t0;
        $enc[] = $op['info']['encodes'];
    }
    printf("Reducao por nota (5 repeticoes, memory_limit %s): %.2f s em media (min %.2f, max %.2f), encodes %s, resultado %dx%d q%s %d B\n", ini_get('memory_limit'), array_sum($tt) / 5, min($tt), max($tt), implode('/', $enc), $op['info']['largura'], $op['info']['altura'], $op['info']['qualidade'], $op['info']['bytes']);
}

$limites = ['128M', '256M', '-1'];
$raizes = ['ATUAL (reduzido)' => $atual];
if ($ref !== null) {
    $raizes = ['HEAD (original)' => $ref] + $raizes;
}
printf("\n%-18s %5s %7s | %-8s %8s %12s %12s\n", 'codigo', 'notas', 'mem_lim', 'resultado', 'tempo_s', 'pico_MB', 'anexos_MB/payload_MB');
foreach ($limites as $lim) {
    foreach ($lista as $n) {
        foreach ($raizes as $rot => $raiz) {
            $cmd = sprintf('php -d memory_limit=%s %s --filho %s %d %s 2>&1', $lim, escapeshellarg(__FILE__), escapeshellarg($raiz), $n, escapeshellarg($tmp));
            $out = trim((string) shell_exec($cmd));
            $r = json_decode($out, true);
            if (is_array($r) && ($r['ok'] ?? false)) {
                printf("%-18s %5d %7s | %-8s %8.2f %12.1f %6.2f / %.2f\n", $rot, $n, $lim, 'ok', $r['s'], $r['pico_mb'], $r['anexos_bytes'] / 1048576, $r['payload_bytes'] / 1048576);
            } else {
                printf("%-18s %5d %7s | %-8s (%s)\n", $rot, $n, $lim, 'ESTOURO', is_array($r) ? ($r['erro'] ?? '?') : (str_contains($out, 'Allowed memory') ? 'memory limit' : substr($out, 0, 80)));
            }
        }
    }
}

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($tmp);
