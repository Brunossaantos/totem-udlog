<?php

/**
 * Teste manual (sem rede, sem banco) do formato dos anexos do check-in Talent: `anexosGZip`
 * [{nome ("Nota Fiscal 01.pdf"), valueBase64 (PDF em gzip + base64)}], formato ATIVO e UNICO
 * (a chave `anexos` com {anexoBase64, descricao} NAO e mais enviada).
 *
 * Usa App\Rn\TalentRn::montarPayload (via Reflection) com JPEGs sinteticos gerados por GD, um leitor de
 * OC simulado (subclasse anonima de AnexoOrdemColetaLeitor, sem banco) e storage temporario.
 * O Talent real NUNCA e chamado (nem ha cliente HTTP neste teste). Contrato NAO validado em homologacao
 * (inexistente): so o formato informado pelo Talent em 2026-12-21.
 *
 * Uso: php tests/manual/teste_talent_anexos_gzip.php
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Dao\AtendimentoDao;
use App\Rn\AnexoOrdemColetaLeitor;
use App\Rn\TalentClient;
use App\Rn\TalentRn;

$raizTmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/qa_talent_gzip_' . bin2hex(random_bytes(4));
mkdir($raizTmp . '/tmp', 0750, true);
$_ENV['STORAGE_PATH'] = $raizTmp;
$_ENV['VEICULO_CARRETA_ATIVO'] = 'false';
$_ENV['TALENT_ENVIAR_PESAGEM_PERNOITE'] = 'false';
$arquivoLog = $raizTmp . '/php_error.log';
ini_set('log_errors', '1');
ini_set('error_log', $arquivoLog);

$verificacoes = 0;
$falhas = 0;
function afirmar(string $descricao, bool $condicao): void
{
    global $verificacoes, $falhas;
    $verificacoes++;
    echo ($condicao ? 'OK   - ' : 'FALHA - ') . $descricao . "\n";
    if (!$condicao) {
        $falhas++;
    }
}

function criarJpeg(string $caminho, int $semente): void
{
    $img = imagecreatetruecolor(240, 160);
    imagefill($img, 0, 0, imagecolorallocate($img, 120 + $semente % 100, 180, 200));
    imagestring($img, 5, 10, 10, 'NOTA ' . $semente, imagecolorallocate($img, 0, 0, 0));
    imagejpeg($img, $caminho, 85);
    imagedestroy($img);
}

function leitorSimulado(array $resposta, bool $lancar = false): AnexoOrdemColetaLeitor
{
    return new class($resposta, $lancar) extends AnexoOrdemColetaLeitor {
        public function __construct(private array $resposta, private bool $lancar) {}

        public function buscar(string $cnpj, string $numero): array
        {
            if ($this->lancar) {
                throw new \RuntimeException('falha simulada');
            }

            return $this->resposta;
        }
    };
}

function montar(TalentRn $rn, array $atendimento, array $notas): array
{
    $m = new ReflectionMethod(TalentRn::class, 'montarPayload');
    $m->setAccessible(true);

    return $m->invoke($rn, $atendimento, $notas, ['cnpj' => '11222333000181']);
}

function atendimento(string $tipo, string $pasta): array
{
    return [
        'id_atendimento' => 9001, 'tipo' => $tipo, 'pasta_documentos' => $pasta, 'cliente_cnpj' => '14706199000182',
        'placa' => 'QAT1A23', 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO',
        'motorista_cpf' => '11144477735', 'motorista_nome' => 'MOTORISTA FICTICIO', 'ordem_coleta' => 'OC-QA-1',
    ];
}

function notas(string $pastaAbs, int ...$ordens): array
{
    $lista = [];
    foreach ($ordens as $o) {
        $arq = sprintf('nota_%02d.jpg', $o);
        criarJpeg($pastaAbs . '/' . $arq, $o);
        $lista[] = ['ordem' => $o, 'arquivo' => $arq, 'numero_nota' => (string) (7000 + $o)];
    }

    return $lista;
}

function gunzipDoItem(array $item): ?string
{
    $bin = base64_decode($item['valueBase64'], true);
    if ($bin === false) {
        return null;
    }
    $pdf = @gzdecode($bin);

    return $pdf === false ? null : $pdf;
}

function semData(string $pdf): string
{
    return (string) preg_replace('/\/CreationDate \(D:[^)]*\)/', '/CreationDate (X)', $pdf);
}

$dao = (new ReflectionClass(AtendimentoDao::class))->newInstanceWithoutConstructor();
$rnSemLeitor = new TalentRn(new TalentClient('', ''), $dao, $raizTmp);

// ---- Recebimento com 1, 5 e 12 notas
foreach ([1, 5, 12] as $n) {
    $pasta = "rec_{$n}";
    mkdir("{$raizTmp}/{$pasta}", 0750, true);
    $ns = notas("{$raizTmp}/{$pasta}", ...range(1, $n));
    $p = montar($rnSemLeitor, atendimento('recebimento', $pasta), $ns);
    $itens = $p['anexosGZip'] ?? null;
    afirmar("Rec {$n} nota(s): chave anexosGZip presente e chave 'anexos' AUSENTE", is_array($itens) && !array_key_exists('anexos', $p));
    $nomes = [];
    for ($i = 1; $i <= $n; $i++) {
        $nomes[] = sprintf('Nota Fiscal %02d.pdf', $i);
    }
    afirmar("Rec {$n} nota(s): nomes " . $nomes[0] . ' ... ' . $nomes[$n - 1] . ' na ordem', array_column($itens, 'nome') === $nomes);
    $soChaves = true;
    $prefixo = true;
    $pdfValido = true;
    foreach ($itens as $item) {
        $soChaves = $soChaves && array_keys($item) === ['nome', 'valueBase64'];
        $prefixo = $prefixo && str_starts_with($item['valueBase64'], 'H4sI');
        $pdf = gunzipDoItem($item);
        $pdfValido = $pdfValido && $pdf !== null && str_starts_with($pdf, '%PDF-') && str_ends_with(rtrim($pdf), '%%EOF');
    }
    afirmar("Rec {$n} nota(s): cada item so tem nome e valueBase64", $soChaves);
    afirmar("Rec {$n} nota(s): valueBase64 comeca com H4sI (gzip em base64)", $prefixo);
    afirmar("Rec {$n} nota(s): base64 -> gunzip = PDF (comeca com %PDF-, termina com %%EOF)", $pdfValido);
    $json = json_encode($p);
    afirmar("Rec {$n} nota(s): JSON sem as chaves antigas anexoBase64/descricao", !str_contains($json, 'anexoBase64') && !str_contains($json, '"descricao"') && !str_contains($json, '"anexos"'));
    afirmar("Rec {$n} nota(s): doctos[] com {$n} NOTA_FISCAL inalterado", count($p['doctos']) === $n && $p['doctos'][0]['tipo'] === 'NOTA_FISCAL');
    if ($n === 5) {
        $ref = \Util\AnexoPdfHelper::gerarPdfDeImagens(["{$raizTmp}/{$pasta}/nota_03.jpg"]);
        afirmar('Rec 5 notas: round-trip da nota 03 = PDF gerado da mesma foto (ignorada so a data de criacao)', semData((string) gunzipDoItem($itens[2])) === semData($ref));
    }
}

// ---- Nota ausente no disco e pulada; sem nenhum anexo = chave presente e vazia (comportamento anterior preservado)
$pasta = 'rec_falta';
mkdir("{$raizTmp}/{$pasta}", 0750, true);
$ns = notas("{$raizTmp}/{$pasta}", 1, 3);
unlink("{$raizTmp}/{$pasta}/nota_01.jpg");
$p = montar($rnSemLeitor, atendimento('recebimento', $pasta), $ns);
afirmar('Nota ausente no disco e pulada (so "Nota Fiscal 03.pdf")', array_column($p['anexosGZip'], 'nome') === ['Nota Fiscal 03.pdf']);
unlink("{$raizTmp}/{$pasta}/nota_03.jpg");
$p = montar($rnSemLeitor, atendimento('recebimento', $pasta), $ns);
afirmar('Sem nenhum anexo: anexosGZip = [] (mesma semantica do "anexos" = [] anterior) e sem a chave anexos', array_key_exists('anexosGZip', $p) && $p['anexosGZip'] === [] && !array_key_exists('anexos', $p));

// ---- Ordens 100 e 255
$pasta = 'rec_altas';
mkdir("{$raizTmp}/{$pasta}", 0750, true);
$ns = notas("{$raizTmp}/{$pasta}", 100, 255);
$p = montar($rnSemLeitor, atendimento('recebimento', $pasta), $ns);
afirmar('Ordem 100 e 255: nomes "Nota Fiscal 100.pdf" e "Nota Fiscal 255.pdf"', array_column($p['anexosGZip'], 'nome') === ['Nota Fiscal 100.pdf', 'Nota Fiscal 255.pdf']);

// ---- Expedicao com OC
$pdfOc = "%PDF-1.4\n" . str_repeat("conteudo ficticio da ordem de coleta \x00\xFF\n", 200) . "%%EOF\n";
mkdir("{$raizTmp}/exp", 0750, true);
$rnOc = new TalentRn(new TalentClient('', ''), $dao, $raizTmp, leitorSimulado(['base64' => base64_encode($pdfOc), 'motivo' => null]));
$p = montar($rnOc, atendimento('expedicao', 'exp'), []);
afirmar('Exp com OC: anexosGZip = ["Ordem de Coleta.pdf"] e sem a chave anexos', array_column($p['anexosGZip'], 'nome') === ['Ordem de Coleta.pdf'] && !array_key_exists('anexos', $p));
afirmar('Exp com OC: item so tem nome e valueBase64; comeca com H4sI', array_keys($p['anexosGZip'][0]) === ['nome', 'valueBase64'] && str_starts_with($p['anexosGZip'][0]['valueBase64'], 'H4sI'));
afirmar('Exp com OC: round-trip byte a byte identico ao PDF da ordem (%PDF- ... %%EOF)', gunzipDoItem($p['anexosGZip'][0]) === $pdfOc);
afirmar('Exp com OC: doctos[] ORDEM_COLETA inalterado', $p['doctos'] === [['tipo' => 'ORDEM_COLETA', 'nrDocto' => 'OC-QA-1']]);

// ---- Expedicao sem OC / leitor falhando: nenhum anexo, sem excecao (como hoje)
$pLog0 = (string) @file_get_contents($arquivoLog);
$casos = [
    'sem leitor' => new TalentRn(new TalentClient('', ''), $dao, $raizTmp),
    'leitor sem anexo (nao_encontrado)' => new TalentRn(new TalentClient('', ''), $dao, $raizTmp, leitorSimulado(['base64' => null, 'motivo' => 'nao_encontrado'])),
    'leitor lanca excecao' => new TalentRn(new TalentClient('', ''), $dao, $raizTmp, leitorSimulado([], true)),
    'leitor devolve base64 invalido' => new TalentRn(new TalentClient('', ''), $dao, $raizTmp, leitorSimulado(['base64' => '@@@nao-e-base64@@@', 'motivo' => null])),
];
foreach ($casos as $rotulo => $rn) {
    $p = montar($rn, atendimento('expedicao', 'exp'), []);
    afirmar("Exp {$rotulo}: anexosGZip = [] (sem excecao, sem anexo)", $p['anexosGZip'] === [] && !array_key_exists('anexos', $p));
}
$novoLog = substr((string) @file_get_contents($arquivoLog), strlen($pLog0));
afirmar('Log: 3 linhas de omissao (sem leitor nao loga), so id_atendimento e motivo curto, sem base64/nome de arquivo/PDF', substr_count($novoLog, 'anexo_ordem_coleta_omitido') === 3 && str_contains($novoLog, 'motivo=nao_encontrado') && str_contains($novoLog, 'motivo=leitor_excecao') && str_contains($novoLog, 'motivo=anexo_base64_invalido') && !str_contains($novoLog, 'nao-e-base64') && !str_contains($novoLog, '.pdf') && !str_contains($novoLog, 'H4sI'));

// ---- Recebimento nunca leva a OC, mesmo com leitor
$p = montar($rnOc, atendimento('recebimento', 'rec_1'), notas("{$raizTmp}/rec_1", 1));
afirmar('Rec com leitor injetado: so a nota, sem "Ordem de Coleta.pdf"', array_column($p['anexosGZip'], 'nome') === ['Nota Fiscal 01.pdf']);

// ---- Nome do anexo: sem controle/barras
$m = new ReflectionMethod(TalentRn::class, 'anexoGzip');
$m->setAccessible(true);
$r = $m->invoke($rnSemLeitor, "A/B\\C\r\nD\x00", '%PDF-x');
afirmar('Nome saneado: barras e caracteres de controle viram espaco ("A B C D.pdf")', $r['nome'] === 'A B C D.pdf');
$lancou = null;
try {
    $m->invoke($rnSemLeitor, "\n/\\", '%PDF-x');
} catch (\RuntimeException $e) {
    $lancou = $e->getMessage();
}
afirmar('Nome vazio apos saneamento: excecao curta anexo_nome_invalido', $lancou === 'anexo_nome_invalido');

// ---- Codigo morto removido
afirmar('montarAnexosGzip e a constante FORMATO_ANEXO_ATIVO nao existem mais (sem formato duplicado)', !method_exists(TalentRn::class, 'montarAnexosGzip') && !defined(TalentRn::class . '::FORMATO_ANEXO_ATIVO'));

// ---- Limpeza
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raizTmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($raizTmp);

echo "\nVerificacoes: {$verificacoes}; Falhas: {$falhas}\n";
exit($falhas === 0 ? 0 : 1);
