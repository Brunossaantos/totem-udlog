<?php

/**
 * Teste manual SEM banco/Talent/HTTP/impressao: comprovante (etiqueta) do MOTORISTA
 * simplificado - 'UDLOG', PLACA (destaque, 60 pt negrito, reduzida se nao couber), NOME e
 * 'Gerado em'. Sem numero de retorno (talent_senha/nrRegAcesso).
 * Gera o PDF via reflection em ImpressaoAtendimentoController::montarPdf e confere o
 * texto/posicoes do stream (e pdftotext, se existir). Etiqueta do AJUDANTE inalterada.
 *
 * Uso: php tests/manual/teste_etiqueta_motorista_placa_nome.php
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Controller\ImpressaoAtendimentoController;

\Dotenv\Dotenv::createImmutable(__DIR__ . '/../../')->load();

$total = 0; $falhas = 0;
function afirmar(string $d, bool $c): void { global $total, $falhas; $total++; echo ($c ? 'OK   - ' : 'FALHA - ') . $d . "\n"; if (!$c) $falhas++; }

function lerPdf(string $pdf): array
{
    $k = 25.4 / 72;
    preg_match_all('/\/Type \/Page\b(?!s)/', $pdf, $mp);
    preg_match('/\/MediaBox \[0 0 ([\d.]+) ([\d.]+)\]/', $pdf, $mb);
    $stream = '';
    if (preg_match('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $ms)) {
        $dec = @gzuncompress($ms[1]);
        $stream = $dec !== false ? $dec : $ms[1];
    }
    $altura = (float) ($mb[2] ?? 0);
    $linhas = []; $pt = 0.0; $fonte = '';
    foreach (preg_split('/\r?\n/', $stream) as $op) {
        if (preg_match('/^BT \/F(\d+) ([\d.]+) Tf ET$/', $op, $m)) { $fonte = $m[1]; $pt = (float) $m[2]; }
        elseif (preg_match('/^BT ([\d.\-]+) ([\d.\-]+) Td \((.*)\) Tj ET$/', $op, $m)) {
            $linhas[] = ['x' => (float) $m[1] * $k, 'y' => ($altura - (float) $m[2]) * $k, 'pt' => $pt, 'fonte' => $fonte, 'txt' => stripcslashes(str_replace(['\(', '\)'], ['(', ')'], $m[3]))];
        }
    }
    $negrito = str_contains($pdf, '/BaseFont /Helvetica-Bold');
    return ['paginas' => count($mp[0]), 'mediabox' => [round((float) ($mb[1] ?? 0) * $k, 1), round($altura * $k, 1)], 'linhas' => $linhas, 'tem_bold' => $negrito];
}

function larguraLinha(array $l, bool $bold): float
{
    $f = new FPDF('P', 'mm', [80, 80]);
    $f->SetFont('Arial', $bold ? 'B' : '', $l['pt']);
    return $f->GetStringWidth($l['txt']);
}

$ref = new ReflectionClass(ImpressaoAtendimentoController::class);
$ctl = $ref->newInstanceWithoutConstructor();
$mPdf = $ref->getMethod('montarPdf'); $mPdf->setAccessible(true);
$cfg = ['largura_mm' => 80.0, 'comprimento_mm' => 80.0, 'orientacao' => 'portrait', 'corte_apos_impressao' => true];
$retorno = 'RET98765';
$nome60 = 'MARIA DE LOURDES FERNANDES DE OLIVEIRA CAVALCANTI DOS SANTOS'; // 60 caracteres

$cenarios = [
    'placa antiga + nome curto (Expedicao)' => ['ABC1234', 'JOAO DA SILVA'],
    'placa Mercosul + nome curto (Recebimento)' => ['BRA2E19', 'PEDRO ALVES'],
    'placa 7 chars (W) + nome de 60 caracteres' => ['WWW9WWW', $nome60],
    'placa minuscula vira maiuscula' => ['abc1d23', 'Jose Antonio Acucena'],
    'nome com acento/emoji (sanitizado)' => ['XYZ9K88', "Jos\u{E9} Ant\u{F4}nio \u{C7}\u{E3}o \u{1F600} M\u{FC}ller"],
];
afirmar('nome longo tem 60 caracteres', strlen($nome60) === 60);

foreach ($cenarios as $rotulo => [$placa, $nome]) {
    $pdf = $mPdf->invoke($ctl, $cfg, $nome, $retorno, '', 'motorista', $placa);
    $r = lerPdf($pdf);
    $txts = array_column($r['linhas'], 'txt');
    $todo = implode("\n", $txts);
    $placaEsp = strtoupper($placa);
    afirmar("$rotulo: 1 pagina 80x80 mm", $r['paginas'] === 1 && $r['mediabox'] === [80.0, 80.0]);
    afirmar("$rotulo: placa '$placaEsp' presente, em linha propria", in_array($placaEsp, $txts, true) && $txts[1] === $placaEsp);
    afirmar("$rotulo: placa so em maiuscula (nao existe a forma minuscula)", $placa === $placaEsp || !in_array($placa, $txts, true));
    $nomeEsp = \Util\TextoEtiqueta::paraAscii($nome);
    afirmar("$rotulo: nome presente por inteiro (sem corte)", str_contains(preg_replace('/\s+/', ' ', implode(' ', array_slice($txts, 2, -1))), $nomeEsp));
    afirmar("$rotulo: numero de retorno ausente", !str_contains($todo, $retorno) && !str_contains($todo, 'RET'));
    afirmar("$rotulo: 'UDLOG' (1a linha) e 'Gerado em: ' (ultima linha) presentes", $txts[0] === 'UDLOG' && str_starts_with(end($txts), 'Gerado em: '));
    afirmar("$rotulo: so UDLOG, placa, nome (1 a 3 linhas) e Gerado em (nenhum outro texto)", count($txts) >= 4 && count($txts) <= 6);
    afirmar("$rotulo: so ASCII", preg_match('/[^\x20-\x7E\n]/', $todo) !== 1);
    $placaL = $r['linhas'][1];
    $ptNome = array_column(array_slice($r['linhas'], 2, -1), 'pt');
    afirmar("$rotulo: placa e a maior fonte do corpo (maior que o nome; {$placaL['pt']} pt)", $placaL['pt'] > max($ptNome) && $placaL['pt'] >= 21);
    afirmar("$rotulo: placa em negrito (Helvetica-Bold no PDF)", $r['tem_bold']);
    $xMin = 99; $xMax = 0; $yMax = 0;
    foreach ($r['linhas'] as $i => $l) {
        $xMin = min($xMin, $l['x']); $xMax = max($xMax, $l['x'] + larguraLinha($l, $i <= 1)); $yMax = max($yMax, $l['y']);
    }
    afirmar("$rotulo: x entre 1 e 49 mm (" . round($xMin, 2) . ' a ' . round($xMax, 2) . ')', $xMin >= 0.99 && $xMax <= 49.01);
    afirmar("$rotulo: base <= 77 mm (" . round($yMax, 2) . ')', $yMax <= 77.0);
    echo '       fontes: ' . implode('/', array_column($r['linhas'], 'pt')) . ' | linhas: ' . implode(' | ', $txts) . "\n";
    if (PHP_OS_FAMILY !== 'Windows' || shell_exec('where pdftotext 2>NUL')) {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'etq_mot_' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($tmp, $pdf);
        $o = []; exec('pdftotext -enc UTF-8 ' . escapeshellarg($tmp) . ' - 2>&1', $o, $cod); @unlink($tmp);
        if ($cod === 0) {
            $tx = implode("\n", $o);
            afirmar("$rotulo: pdftotext confirma placa e nome, sem retorno, com UDLOG/Gerado", str_contains($tx, $placaEsp) && str_contains(preg_replace('/\s+/', ' ', $tx), $nomeEsp) && !str_contains($tx, $retorno) && str_contains($tx, 'UDLOG') && str_contains($tx, 'Gerado em'));
        }
    }
}

$a = lerPdf($mPdf->invoke($ctl, $cfg, 'XX', 'IGNORADO', 'Pedro Alves', 'motorista', 'ABC1234'));
$b = lerPdf($mPdf->invoke($ctl, $cfg, 'XX', 'OUTRO', '', 'motorista', 'ABC1234'));
afirmar('motorista com e sem ajudante: mesmo layout, sem texto do ajudante', array_column($a['linhas'], 'txt') === array_column($b['linhas'], 'txt') && !str_contains(implode(' ', array_column($a['linhas'], 'txt')), 'Pedro'));
afirmar('numero de retorno diferente nao muda o PDF do motorista', array_column($lA = lerPdf($mPdf->invoke($ctl, $cfg, 'JOAO', '111', '', 'motorista', 'ABC1234'))['linhas'], 'txt') === array_column(lerPdf($mPdf->invoke($ctl, $cfg, 'JOAO', '999', '', 'motorista', 'ABC1234'))['linhas'], 'txt'));

// Expedicao e Recebimento usam o mesmo caminho (montarPdf nao recebe o tipo)
afirmar('assinatura de montarPdf nao depende do tipo (Exp/Rec mesmo layout)', !in_array('tipo', array_map(fn($p) => $p->getName(), $mPdf->getParameters()), true));

// Etiqueta do AJUDANTE: AJUDANTE 22 / nome 15 / Gerado em 9 (sem numero de retorno)
$aj = lerPdf($mPdf->invoke($ctl, $cfg, 'JOAO', '123456', 'Pedro Alves', 'ajudante', 'ABC1234'));
$txA = array_column($aj['linhas'], 'txt');
afirmar('ajudante: AJUDANTE, nome e "Gerado em:" (3 linhas), sem numero de retorno', count($txA) === 3 && $txA[0] === 'AJUDANTE' && $txA[1] === 'Pedro Alves' && str_starts_with($txA[2], 'Gerado em: ') && !str_contains(implode("\n", $txA), '123456'));
afirmar('ajudante: sem placa e sem UDLOG', !in_array('ABC1234', $txA, true) && !in_array('UDLOG', $txA, true));
afirmar('ajudante: fontes 22/15/9', array_column($aj['linhas'], 'pt') === [22.0, 15.0, 9.0]);

echo "\n=== RESULTADO: {$total} testes, " . ($total - $falhas) . " passaram, {$falhas} falharam ===\n";
exit($falhas > 0 ? 1 : 0);
