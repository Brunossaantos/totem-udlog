<?php

/**
 * Teste manual (sem rede, sem banco) da reducao da foto da nota SO no anexo do Talent (`finalizar`):
 * Util\ImagemReduzida + TalentRn::montarPayload (via Reflection). JPEGs sinteticos por GD (sintetico != foto real).
 * O Talent real NUNCA e chamado. Storage temporario descartavel.
 *
 * Uso: php tests/manual/teste_imagem_reduzida_anexo.php
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Dao\AtendimentoDao;
use App\Rn\TalentClient;
use App\Rn\TalentRn;
use Util\ImagemReduzida;

$raiz = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/qa_img_red_' . bin2hex(random_bytes(4));
mkdir($raiz . '/tmp', 0750, true);
mkdir($raiz . '/pasta', 0750, true);
$_ENV['STORAGE_PATH'] = $raiz;
$_ENV['VEICULO_CARRETA_ATIVO'] = 'false';
$_ENV['TALENT_ENVIAR_PESAGEM_PERNOITE'] = 'false';
$log = $raiz . '/php_error.log';
ini_set('log_errors', '1');
ini_set('error_log', $log);

$verificacoes = 0;
$falhas = 0;
function afirmar(string $d, bool $c): void
{
    global $verificacoes, $falhas;
    $verificacoes++;
    echo ($c ? 'OK   - ' : 'FALHA - ') . $d . "\n";
    if (!$c) {
        $falhas++;
    }
}

function jpegSintetico(string $destino, int $w, int $h, bool $ruido, int $qualidade = 92): int
{
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 245, 245, 240));
    $preto = imagecolorallocate($img, 20, 20, 20);
    $u = max($w, $h) / 3264;
    for ($y = (int) (60 * $u); $y < $h - 60 * $u; $y += (int) max(8, 34 * $u)) {
        imagestring($img, 5, (int) (80 * $u), $y, str_repeat('NOTA FISCAL 12345678901234567890123456789012345678901234 ', 3), $preto);
    }
    imagerectangle($img, (int) (40 * $u), (int) (40 * $u), $w - (int) (40 * $u), $h - (int) (40 * $u), $preto);
    if ($ruido) {
        $tile = imagecreatetruecolor(128, 128);
        for ($y = 0; $y < 128; $y++) {
            for ($x = 0; $x < 128; $x++) {
                imagesetpixel($tile, $x, $y, imagecolorallocate($tile, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }
        for ($y = 0; $y < $h; $y += 128) {
            for ($x = 0; $x < $w; $x += 128) {
                imagecopymerge($img, $tile, $x, $y, 0, 0, min(128, $w - $x), min(128, $h - $y), 60);
            }
        }
        imagedestroy($tile);
    }
    imagejpeg($img, $destino, $qualidade);
    imagedestroy($img);
    clearstatcache(true, $destino);

    return (int) filesize($destino);
}

function dimensoes(string $bytes): array
{
    $i = getimagesizefromstring($bytes);

    return [$i[0], $i[1]];
}

$ALVO = ImagemReduzida::ALVO_BYTES;
echo "Constantes: alvo={$ALVO} bytes, max=" . ImagemReduzida::LADO_MAX_PX . ', piso=' . ImagemReduzida::LADO_PISO_PX . ', qualidades=' . implode(',', ImagemReduzida::QUALIDADES) . "\n";

// ---- Casos de tamanho
$casos = [
    'paisagem 3264x2448 limpa' => [3264, 2448, false],
    'retrato 2448x3264 limpa' => [2448, 3264, false],
    'paisagem 3264x2448 ruido camera' => [3264, 2448, true],
    'retrato 2448x3264 ruido camera' => [2448, 3264, true],
];
foreach ($casos as $nome => [$w, $h, $ruido]) {
    $arq = "{$raiz}/pasta/c.jpg";
    $tam = jpegSintetico($arq, $w, $h, $ruido, $ruido ? 95 : 92);
    $antes = file_get_contents($arq);
    $op = [];
    $t0 = microtime(true);
    $r = ImagemReduzida::reduzir($arq, $op);
    $dt = microtime(true) - $t0;
    afirmar("{$nome}: original {$tam} B, devolveu bytes", is_string($r));
    if (!is_string($r)) {
        continue;
    }
    [$rw, $rh] = dimensoes($r);
    $maior = max($rw, $rh);
    $info = $op['info'];
    printf("       -> %dx%d, %d B, q=%s, encodes=%d, %.2fs, motivo=%s\n", $rw, $rh, strlen($r), $info['qualidade'], $info['encodes'], $dt, $info['motivo']);
    if (!$ruido) {
        afirmar("{$nome}: <= alvo", strlen($r) <= $ALVO);
    } else {
        afirmar("{$nome}: <= alvo OU e o menor no piso (maior lado ~1600, q=50)", strlen($r) <= $ALVO || ($maior <= 1601 && $maior >= 1599 && $info['qualidade'] === 50));
    }
    afirmar("{$nome}: maior lado entre piso e max (1600..2000)", $maior >= 1599 && $maior <= 2000);
    afirmar("{$nome}: proporcao preservada e orientacao mantida", abs(($rw / $rh) - ($w / $h)) < 0.01 && (($rw > $rh) === ($w > $h)));
    afirmar("{$nome}: JPEG valido (FFD8FF, FFD9) e menor que o original", str_starts_with($r, "\xFF\xD8\xFF") && str_ends_with($r, "\xFF\xD9") && strlen($r) < $tam);
    afirmar("{$nome}: arquivo original intacto", file_get_contents($arq) === $antes);
}

// ---- Nunca amplia / ja reduzida (idempotente)
$arq = "{$raiz}/pasta/p.jpg";
$tam = jpegSintetico($arq, 800, 600, false, 80);
$op = [];
afirmar("Imagem pequena ({$tam} B, 800x600) ja <= alvo: null = usar original sem recodificar", ImagemReduzida::reduzir($arq, $op) === null && $op['info']['motivo'] === 'ja_reduzida');
foreach ([30, 20, 10, 5] as $qb) {
    $tam = jpegSintetico($arq, 2000, 1500, false, $qb);
    if ($tam <= $ALVO) {
        break;
    }
}
$op = [];
afirmar("2000x1500 q{$qb} ({$tam} B <= alvo, maior lado = max): usar original", $tam <= $ALVO && ImagemReduzida::reduzir($arq, $op) === null);

// reenvio: reduzida uma vez, a saida reduzida e reaproveitada como esta
$arq = "{$raiz}/pasta/c.jpg";
jpegSintetico($arq, 3264, 2448, false);
$op = [];
$r1 = ImagemReduzida::reduzir($arq, $op);
file_put_contents("{$raiz}/pasta/r1.jpg", $r1);
$op = [];
afirmar('Idempotencia: arquivo ja reduzido (<= alvo, <= 2000 px) NAO e recodificado', ImagemReduzida::reduzir("{$raiz}/pasta/r1.jpg", $op) === null && $op['info']['motivo'] === 'ja_reduzida');

// imagem de 1500x1100 com bytes acima do alvo: nao amplia (maior lado <= 1500)
$tam = jpegSintetico($arq, 1500, 1100, true, 95);
$op = [];
$r = ImagemReduzida::reduzir($arq, $op);
if (is_string($r)) {
    [$rw, $rh] = dimensoes($r);
    afirmar("Nunca amplia: 1500x1100 ruidoso ({$tam} B) sai com maior lado <= 1500 (" . max($rw, $rh) . ')', max($rw, $rh) <= 1500);
} else {
    afirmar('Nunca amplia: resultado nulo so se o original ja for o menor', $op['info']['motivo'] === 'original_menor_ou_igual');
}

// ---- Fallbacks
$pLog = (string) @file_get_contents($log);
$op = [];
afirmar('Arquivo ausente: null sem excecao', ImagemReduzida::reduzir("{$raiz}/pasta/nao_existe.jpg", $op) === null);
file_put_contents("{$raiz}/pasta/lixo.jpg", "\xFF\xD8\xFF\xE0" . str_repeat('x', 5000));
$op = [];
afirmar('JPEG corrompido (cabecalho sem imagem): null sem excecao', ImagemReduzida::reduzir("{$raiz}/pasta/lixo.jpg", $op) === null);
file_put_contents("{$raiz}/pasta/texto.jpg", str_repeat('texto', 5000));
$op = [];
afirmar('Arquivo nao-imagem: null sem excecao', ImagemReduzida::reduzir("{$raiz}/pasta/texto.jpg", $op) === null);
// JPEG truncado no meio dos dados
jpegSintetico("{$raiz}/pasta/trunc.jpg", 3264, 2448, true, 95);
$bin = file_get_contents("{$raiz}/pasta/trunc.jpg");
file_put_contents("{$raiz}/pasta/trunc.jpg", substr($bin, 0, (int) (strlen($bin) * 0.4)));
$op = [];
$r = ImagemReduzida::reduzir("{$raiz}/pasta/trunc.jpg", $op);
afirmar('JPEG truncado: sem excecao (null ou bytes validos)', $r === null || str_starts_with($r, "\xFF\xD8\xFF"));

// memoria: estimativa pura + cenario real com limite baixo
afirmar('Estimativa: 3264x2448 com 20 MB de limite e 5 MB em uso NAO cabe', ImagemReduzida::memoriaSuficiente(3264, 2448, 2000000, 20 * 1048576, 5 * 1048576) === false);
afirmar('Estimativa: 3264x2448 com 256 MB de limite e 20 MB em uso cabe', ImagemReduzida::memoriaSuficiente(3264, 2448, 2000000, 256 * 1048576, 20 * 1048576) === true);
afirmar('Estimativa: limite -1 (ilimitado) cabe sempre', ImagemReduzida::memoriaSuficiente(5000, 2600, 5000000, -1, 900 * 1048576) === true);
jpegSintetico($arq, 3264, 2448, false);
$limiteAntigo = ini_get('memory_limit');
$uso = memory_get_usage();
ini_set('memory_limit', (string) ($uso + 20 * 1048576));
$op = ['id_atendimento' => 4242];
$r = ImagemReduzida::reduzir($arq, $op);
ini_set('memory_limit', $limiteAntigo);
afirmar('memory_limit baixo (uso+20 MB): NAO decodifica e usa o original (null, motivo memoria_insuficiente)', $r === null && $op['info']['motivo'] === 'memoria_insuficiente');
$novoLog = substr((string) @file_get_contents($log), strlen($pLog));
afirmar('Log do fallback: so id_atendimento e categoria, sem caminho/PII', str_contains($novoLog, 'id_atendimento=4242 categoria=memoria_insuficiente') && !str_contains($novoLog, '.jpg') && !str_contains($novoLog, $raiz));
afirmar('limiteMemoriaBytes le sufixos (128M = 134217728)', (function () {
    $a = ini_get('memory_limit');
    ini_set('memory_limit', '128M');
    $v = ImagemReduzida::limiteMemoriaBytes();
    ini_set('memory_limit', $a);

    return $v === 134217728;
})());

// pico transitorio: memoria liberada ao fim (sem vazamento entre notas)
$uso0 = memory_get_usage();
for ($i = 0; $i < 3; $i++) {
    $op = [];
    ImagemReduzida::reduzir($arq, $op);
}
afirmar('Sem vazamento: uso de memoria apos 3 reducoes <= uso antes + 2 MB (' . round((memory_get_usage() - $uso0) / 1024) . ' KB)', memory_get_usage() - $uso0 <= 2 * 1048576);

// ---- Parametros alternativos (amostras A/B/C usam estes)
$op = ['lado_max' => 1600, 'lado_piso' => 1200, 'alvo_bytes' => 150 * 1024];
jpegSintetico($arq, 3264, 2448, false);
$r = ImagemReduzida::reduzir($arq, $op);
afirmar('Parametros (1600/1200/150 KB) respeitados', is_string($r) && max(...dimensoes($r)) <= 1600 && max(...dimensoes($r)) >= 1199);

// ---- TalentRn: anexo com a imagem reduzida
function montar(TalentRn $rn, array $atendimento, array $notas): array
{
    $m = new ReflectionMethod(TalentRn::class, 'montarPayload');
    $m->setAccessible(true);

    return $m->invoke($rn, $atendimento, $notas, ['cnpj' => '11222333000181']);
}
function atendimentoRec(string $pasta): array
{
    return ['id_atendimento' => 9002, 'tipo' => 'recebimento', 'pasta_documentos' => $pasta, 'cliente_cnpj' => '14706199000182', 'placa' => 'QAT1A23', 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO', 'motorista_cpf' => '11144477735', 'motorista_nome' => 'MOTORISTA FICTICIO'];
}
function jpegDoPdf(string $pdf): ?string
{
    if (!preg_match('/\/Filter \/DCTDecode\s*\/Length (\d+)>>\s*stream\r?\n/', $pdf, $m, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    $ini = $m[0][1] + strlen($m[0][0]);

    return substr($pdf, $ini, (int) $m[1][0]);
}
$dao = (new ReflectionClass(AtendimentoDao::class))->newInstanceWithoutConstructor();
$rn = new TalentRn(new TalentClient('', ''), $dao, $raiz);
mkdir("{$raiz}/rec", 0750, true);
$tamA = jpegSintetico("{$raiz}/rec/nota_01.jpg", 3264, 2448, true, 95);
$tamB = jpegSintetico("{$raiz}/rec/nota_02.jpg", 2448, 3264, false);
jpegSintetico("{$raiz}/rec/nota_03.jpg", 640, 480, false, 80);
$orig01 = file_get_contents("{$raiz}/rec/nota_01.jpg");
$orig03 = file_get_contents("{$raiz}/rec/nota_03.jpg");
$notas = [['ordem' => 1, 'arquivo' => 'nota_01.jpg', 'numero_nota' => '7001'], ['ordem' => 2, 'arquivo' => 'nota_02.jpg', 'numero_nota' => '7002'], ['ordem' => 3, 'arquivo' => 'nota_03.jpg', 'numero_nota' => '7003']];
$ficheirosAntes = glob("{$raiz}/tmp/*") ?: [];
$p = montar($rn, atendimentoRec('rec'), $notas);
afirmar('anexosGZip presente, "anexos" ausente, 3 itens com nome/valueBase64', isset($p['anexosGZip']) && count($p['anexosGZip']) === 3 && !array_key_exists('anexos', $p) && array_keys($p['anexosGZip'][0]) === ['nome', 'valueBase64']);
afirmar('Nomes inalterados "Nota Fiscal 0N.pdf"', array_column($p['anexosGZip'], 'nome') === ['Nota Fiscal 01.pdf', 'Nota Fiscal 02.pdf', 'Nota Fiscal 03.pdf']);
$pdfs = [];
foreach ($p['anexosGZip'] as $i => $item) {
    $pdfs[$i] = gzdecode((string) base64_decode($item['valueBase64'], true));
    afirmar('Item ' . ($i + 1) . ': base64 -> gunzip = PDF', is_string($pdfs[$i]) && str_starts_with($pdfs[$i], '%PDF-'));
}
$j1 = jpegDoPdf($pdfs[0]);
$j2 = jpegDoPdf($pdfs[1]);
$j3 = jpegDoPdf($pdfs[2]);
afirmar('PDF 1 (ruido 3264x2448): JPEG embutido (DCTDecode) e o REDUZIDO (menor que o original, maior lado <= 2000)', $j1 !== null && strlen($j1) < $tamA && max(...dimensoes($j1)) <= 2000);
afirmar('PDF 2 (retrato limpa): JPEG embutido <= alvo, retrato, <= 2000', $j2 !== null && strlen($j2) <= $ALVO && dimensoes($j2)[1] > dimensoes($j2)[0] && max(...dimensoes($j2)) <= 2000);
afirmar('PDF 3 (640x480 pequena): JPEG embutido == original byte a byte (sem recodificar)', $j3 === $orig03);
afirmar('PDF 1 pesa bem menos que o original (' . strlen($pdfs[0]) . ' vs ' . $tamA . ' B)', strlen($pdfs[0]) < $tamA * 0.9);
afirmar('Arquivos originais em storage nao foram alterados', file_get_contents("{$raiz}/rec/nota_01.jpg") === $orig01 && file_get_contents("{$raiz}/rec/nota_03.jpg") === $orig03 && is_file("{$raiz}/rec/nota_02.jpg"));
$ficheirosDepois = glob("{$raiz}/tmp/*") ?: [];
afirmar('Nenhum arquivo temporario sobrou em storage/tmp', $ficheirosDepois === $ficheirosAntes);

// reenvio: segundo montarPayload gera o mesmo conteudo de imagem
$p2 = montar($rn, atendimentoRec('rec'), $notas);
$jj1 = jpegDoPdf((string) gzdecode((string) base64_decode($p2['anexosGZip'][0]['valueBase64'], true)));
afirmar('Reenvio: mesma imagem reduzida (deterministico, original intacto)', $jj1 === $j1);

// fallback no TalentRn: memoria insuficiente => PDF com o ORIGINAL
$ini = ini_get('memory_limit');
ini_set('memory_limit', (string) (memory_get_usage() + 60 * 1048576));
$p3 = montar($rn, atendimentoRec('rec'), [$notas[0]]);
ini_set('memory_limit', $ini);
$jf = jpegDoPdf((string) gzdecode((string) base64_decode($p3['anexosGZip'][0]['valueBase64'], true)));
afirmar('Fallback por memoria: o PDF embute o JPEG ORIGINAL e o payload e montado normalmente', $jf === $orig01 && array_column($p3['anexosGZip'], 'nome') === ['Nota Fiscal 01.pdf']);

// JPEG corrompido no TalentRn: comportamento anterior preservado (erro_montagem_payload ocorre como antes: excecao do helper)
file_put_contents("{$raiz}/rec/nota_09.jpg", 'isto nao e jpeg');
$lancou = false;
try {
    montar($rn, atendimentoRec('rec'), [['ordem' => 9, 'arquivo' => 'nota_09.jpg', 'numero_nota' => '7009']]);
} catch (\Throwable $e) {
    $lancou = true;
}
afirmar('Arquivo nao-JPEG: mesmo tratamento de antes (excecao do AnexoPdfHelper, sem mudanca de contrato)', $lancou === true);
afirmar('Sem temporarios apos o erro', (glob("{$raiz}/tmp/*") ?: []) === $ficheirosAntes);

// Expedicao: nao usa a reducao (so notas do Recebimento) - OC fora de escopo; chave inalterada
$p4 = montar($rn, ['id_atendimento' => 9003, 'tipo' => 'expedicao', 'pasta_documentos' => 'rec', 'cliente_cnpj' => '14706199000182', 'placa' => 'QAT1A23', 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO', 'motorista_cpf' => '11144477735', 'motorista_nome' => 'MOTORISTA FICTICIO', 'ordem_coleta' => 'OC-1'], []);
afirmar('Expedicao sem notas: anexosGZip = []', $p4['anexosGZip'] === []);

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($raiz);

echo "\nVerificacoes: {$verificacoes}; Falhas: {$falhas}\n";
exit($falhas === 0 ? 0 : 1);
