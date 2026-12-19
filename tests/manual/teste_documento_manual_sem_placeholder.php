<?php

/**
 * Preenchimento MANUAL de CNH e CRLV (Exp e Rec; cavalo e carreta): dado valido e aceito,
 * salvo no atendimento correto e permite prosseguir; dado invalido e recusado com mensagem
 * clara de validacao e NUNCA com texto de 'placeholder' / 'demonstracao'.
 * Causa raiz coberta: DocumentoRn::ehValorPlaceholder (heuristica de resposta do VIO) era
 * aplicada tambem ao preenchimento manual (nome, RNTRC, tipo, placa, exercicio).
 * Regra atual (decisao do usuario): o MANUAL e LIVRE quanto a letras/numeros repetidos e 'string'
 * (nome 'AAAA', RNTRC '1111'/'xxxxx'/'0' etc. sao aceitos); as demais validacoes seguem.
 * A leitura automatica VIO continua com o filtro: ver teste_vio_api_br_regras_crlv_e_rebaixamento.php.
 * Tipo do veiculo/carreta no CRLV manual com VEICULO_CARRETA_ATIVO=true: deve pertencer ao catalogo ativo
 * (tb_tipo_veiculos: veiculo_tipo_talent para o cavalo, reboque_tipo_talent para a carreta); com a flag
 * desligada (sem catalogo em uso) o texto livre legado e mantido.
 * Seguranca: banco qa_ descartavel + storage temporario; Talent = php -S local (127.0.0.1);
 * nunca toca udlog_totem nem Talent/SIC/VIO reais; sem dado pessoal real (CPF de teste sintetico).
 * Uso: php tests/manual/teste_documento_manual_sem_placeholder.php
 */
require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;
use App\Dao\AtendimentoNotaDao;

$amb = null;
$mock = null;
try {
    $amb = carAmbiente('doc_manual');
    $pdo = $amb['pdo'];
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $dao = new AtendimentoDao($pdo);
    $ano = (int) date('Y');
    $cnpjCli = '11222333000181';
    $pdo->prepare("INSERT INTO tb_cliente (nome, razao_social_normalizada, cnpj, ativo, exige_pesagem) VALUES ('CLI MANUAL', 'CLI MANUAL', :c, 1, 0)")->execute(['c' => $cnpjCli]);
    $_ENV['STORAGE_PATH'] = $amb['storage'];
    $semCarreta = ['VEICULO_CARRETA_ATIVO' => 'false'];
    $comCarreta = ['VEICULO_CARRETA_ATIVO' => 'true'];
    $futura = (new DateTimeImmutable('today'))->modify('+3 years')->format('d/m/Y');
    $dados = static fn (array $r): array => is_array($r['json']['dados'] ?? null) ? $r['json']['dados'] : [];
    $limpo = static fn (array $r): bool => !str_contains(strtolower($r['corpo']), 'placeholder') && !str_contains(strtolower($r['corpo']), 'demonstra');
    $seq = 0;
    $placas = ['MAN1A23', 'MAN2B34', 'MAN3C45', 'MAN4D56', 'MAN5E67', 'MAN6F78', 'MAN7G89', 'MAN8H90'];
    $novo = static function (string $tipo, string $etapa, array $extra = []) use ($amb, &$seq): array {
        $seq++;
        $placa = 'M' . chr(65 + intdiv($seq, 26) % 26) . chr(65 + $seq % 26) . ($seq % 10) . chr(65 + ($seq * 3) % 26) . str_pad((string) ($seq % 100), 2, '0', STR_PAD_LEFT);

        return carAtendimento($amb, $tipo, $etapa, $placa, $extra) + ['placa' => $placa];
    };
    $cnh = static fn (array $at, array $c, array $env = []) => carDoc($amb, 'preencher-manual', ['id_atendimento' => $at['id'], 'tipo' => 'cnh'] + $c, $env);
    $crlv = static fn (array $at, array $c, string $tipo = 'crlv', array $env = []) => carDoc($amb, 'preencher-manual', ['id_atendimento' => $at['id'], 'tipo' => $tipo] + $c, $env);
    $cnhOk = ['nome' => 'JOAO DA SILVA', 'cpf' => '11144477735', 'validade' => $futura];
    $crlvOk = static fn (array $at, array $extra = []): array => $extra + ['placa' => $at['placa'], 'exercicio' => $ano, 'uf' => 'SP', 'rntc' => '12345678', 'tipo_veiculo' => 'CAMINHAO'];

    // ------------------------------------------------------------------
    hdSecao('1. CNH manual VALIDA aceita e gravada (Exp e Rec)');
    // ------------------------------------------------------------------
    foreach (['expedicao' => 'exp_cnh', 'recebimento' => 'rec_cnh'] as $tipo => $etapa) {
        foreach (['JOAO DA SILVA', 'MARIA DE SOUSA PEREIRA DOS SANTOS', 'Li Wu', 'JOSE ANTONIO', 'AAAA', 'string', 'A', 'XXXXXXXX', 'a a a'] as $nome) {
            $at = $novo($tipo, $etapa);
            $r = $cnh($at, ['nome' => $nome] + $cnhOk);
            $row = carRow($amb, $at['id']);
            carAfirmar("{$tipo} / '{$nome}': 200, pode_avancar, origem MANUAL, sem texto de placeholder", $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true && $row['cnh_origem_validacao'] === 'MANUAL' && $limpo($r));
            carAfirmar("{$tipo} / '{$nome}': gravado no atendimento correto (nome, CPF, validade)", $row['motorista_nome'] === $nome && $row['motorista_cpf'] === '11144477735' && $row['cnh_validade'] === (new DateTimeImmutable('today'))->modify('+3 years')->format('Y-m-d'));
        }
        $at = $novo($tipo, $etapa);
        $r = $cnh($at, $cnhOk + ['numero_cnh' => '01234567890']);
        carAfirmar("{$tipo} / com numero da CNH opcional: aceita e grava", ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $at['id'])['cnh_numero'] === '01234567890');
        $outro = carAtendimento($amb, $tipo, $etapa, 'OUT9Z99');
        carAfirmar("{$tipo}: outro atendimento permanece sem dados (gravou so no correto)", carRow($amb, $outro['id'])['motorista_nome'] === null);
    }

    // ------------------------------------------------------------------
    hdSecao('2. CNH manual INVALIDA recusa com mensagem clara (nada gravado)');
    // ------------------------------------------------------------------
    foreach (['expedicao' => 'exp_cnh', 'recebimento' => 'rec_cnh'] as $tipo => $etapa) {
        $invalidos = [
            'nome vazio' => [['nome' => ''] + $cnhOk, 400, null],
            'nome 61 caracteres' => [['nome' => str_repeat('A', 30) . ' ' . str_repeat('B', 30)] + $cnhOk, 200, '60'],
            'CPF com DV errado' => [['cpf' => '11144477736'] + $cnhOk, 200, 'cpf'],
            'CPF repetido' => [['cpf' => '11111111111'] + $cnhOk, 200, 'cpf'],
            'CPF curto' => [['cpf' => '123'] + $cnhOk, 200, 'cpf'],
            'validade vencida (>30 dias)' => [['validade' => '01/01/2020'] + $cnhOk, 200, 'vencida'],
            'validade inexistente 31/02' => [['validade' => '31/02/2030'] + $cnhOk, 200, 'validade'],
            'validade ilegivel' => [['validade' => 'amanha'] + $cnhOk, 200, 'validade'],
            'numero da CNH com letras' => [$cnhOk + ['numero_cnh' => '12ab'], 200, 'numeros'],
        ];
        foreach ($invalidos as $rotulo => [$corpo, $http, $trecho]) {
            $at = $novo($tipo, $etapa);
            $r = $cnh($at, $corpo);
            $d = $dados($r);
            $row = carRow($amb, $at['id']);
            if ($http === 400) {
                carAfirmar("{$tipo} / {$rotulo}: 400 'Dados incompletos' e nada gravado", $r['status'] === 400 && $row['motorista_nome'] === null && $limpo($r));
                continue;
            }
            $motivo = strtolower((string) ($d['motivo'] ?? ''));
            carAfirmar("{$tipo} / {$rotulo}: recusada (pode_avancar=false), nada gravado", $r['status'] === 200 && ($d['pode_avancar'] ?? null) === false && $row['cnh_origem_validacao'] === 'NAO_VALIDADO' && $row['motorista_nome'] === null);
            carAfirmar("{$tipo} / {$rotulo}: mensagem clara ('{$d['motivo']}') citando o campo e sem placeholder/demonstracao", $motivo !== '' && str_contains($motivo, $trecho) && $limpo($r));
        }
    }

    // ------------------------------------------------------------------
    hdSecao('3. CRLV manual VALIDO aceito e gravado (Exp e Rec; RNTRC vazio, informado e zeros)');
    // ------------------------------------------------------------------
    foreach (['expedicao' => 'exp_crlv', 'recebimento' => 'rec_crlv'] as $tipo => $etapa) {
        foreach (['informado' => '12345678', 'vazio' => '', 'zero' => '0', 'zeros 000' => '000', 'zeros 00000000' => '00000000', 'repetido 1111' => '1111', 'repetido 11111111' => '11111111', 'letras xxxxx' => 'xxxxx'] as $rot => $rntc) {
            $at = $novo($tipo, $etapa);
            $r = $crlv($at, $crlvOk($at, ['rntc' => $rntc]), 'crlv', $semCarreta);
            $row = carRow($amb, $at['id']);
            carAfirmar("{$tipo} / RNTRC {$rot}: 200, pode_avancar, origem MANUAL, sem placeholder", $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true && $row['crlv_origem_validacao'] === 'MANUAL' && $limpo($r));
            carAfirmar("{$tipo} / RNTRC {$rot}: gravado no atendimento correto (placa/ano/UF/RNTRC/tipo)", (int) $row['crlv_ano'] === $ano && $row['crlv_uf'] === 'SP' && $row['crlv_tipo_veiculo'] === 'CAMINHAO' && ($rntc === '' ? $row['crlv_rntc'] === null : $row['crlv_rntc'] === $rntc));
        }
        $at = $novo($tipo, $etapa);
        $r = $crlv($at, ['rntc' => '', 'tipo_veiculo' => 'TRUCK', 'uf' => 'mg'] + $crlvOk($at), 'crlv', $semCarreta);
        carAfirmar("{$tipo} / UF minuscula e tipo livre (flag desligada): aceito e UF normalizada", ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $at['id'])['crlv_uf'] === 'MG');
        foreach (['X', '1111', 'string', 'AAAA'] as $tipoLivre) {
            $at = $novo($tipo, $etapa);
            $r = $crlv($at, ['tipo_veiculo' => $tipoLivre] + $crlvOk($at), 'crlv', $semCarreta);
            carAfirmar("{$tipo} / tipo '{$tipoLivre}' (repetido/'string', flag desligada): aceito e gravado", ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $at['id'])['crlv_tipo_veiculo'] === $tipoLivre && $limpo($r));
        }
    }
    foreach (['expedicao' => 'exp_crlv_reboque', 'recebimento' => 'rec_crlv_reboque'] as $tipo => $etapa) {
        foreach (['vazio' => '', 'zero' => '0', 'informado' => '87654321'] as $rot => $rntc) {
            $at = $novo($tipo, $etapa, ['exige_carreta' => 1]);
            $r = $crlv($at, ['placa' => 'REB4B56', 'exercicio' => $ano, 'uf' => 'MG', 'rntc' => $rntc, 'tipo_veiculo' => 'Aberta'], 'crlv_reboque', $comCarreta);
            $row = carRow($amb, $at['id']);
            carAfirmar("{$tipo} carreta / RNTRC {$rot}: aceita, gravada (placa_reboque, origem MANUAL), sem placeholder", $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true && $row['placa_reboque'] === 'REB4B56' && $row['crlv_reboque_origem_validacao'] === 'MANUAL' && $limpo($r));
        }
    }

    // ------------------------------------------------------------------
    hdSecao('4. CRLV manual INVALIDO recusa com mensagem clara (nada gravado)');
    // ------------------------------------------------------------------
    foreach (['expedicao' => 'exp_crlv', 'recebimento' => 'rec_crlv'] as $tipo => $etapa) {
        $invalidos = [
            'placa diferente da do atendimento' => [['placa' => 'ZZZ9Z99'], 'placa'],
            'exercicio vencido (2020)' => [['exercicio' => 2020], 'vencido'],
            'exercicio futuro' => [['exercicio' => $ano + 3], 'exercicio'],
            'exercicio nao numerico' => [['exercicio' => 'abcd'], 'exercicio'],
            'exercicio zero' => [['exercicio' => 0], 'exercicio'],
            'UF inexistente' => [['uf' => 'XX'], 'uf'],
        ];
        foreach ($invalidos as $rotulo => [$extra, $trecho]) {
            $at = $novo($tipo, $etapa);
            $r = $crlv($at, $extra + $crlvOk($at), 'crlv', $semCarreta);
            $d = $dados($r);
            $row = carRow($amb, $at['id']);
            $motivo = strtolower((string) ($d['motivo'] ?? '') . ' ' . (string) ($d['motivo_usuario'] ?? ''));
            carAfirmar("{$tipo} / {$rotulo}: recusada (pode_avancar=false), nada gravado", $r['status'] === 200 && ($d['pode_avancar'] ?? null) === false && $row['crlv_origem_validacao'] === 'NAO_VALIDADO' && $row['crlv_ano'] === null);
            carAfirmar("{$tipo} / {$rotulo}: mensagem clara ('" . ($d['motivo'] ?? '') . "') e sem placeholder/demonstracao", str_contains($motivo, $trecho) && $limpo($r));
        }
        foreach (['placa' => ['placa' => ''], 'UF' => ['uf' => ''], 'exercicio' => ['exercicio' => '']] as $rot => $extra) {
            $at = $novo($tipo, $etapa);
            $r = $crlv($at, $extra + $crlvOk($at), 'crlv', $semCarreta);
            carAfirmar("{$tipo} / {$rot} vazio: 400 'Dados incompletos' (obrigatorio mantido)", $r['status'] === 400 && $limpo($r));
        }
    }
    $at = $novo('expedicao', 'exp_crlv_reboque', ['exige_carreta' => 1]);
    $r = $crlv($at, ['placa' => 'AB', 'exercicio' => $ano, 'uf' => 'MG', 'rntc' => '', 'tipo_veiculo' => 'Aberta'], 'crlv_reboque', $comCarreta);
    carAfirmar('carreta / placa invalida: recusada com mensagem de placa, sem placeholder', ($dados($r)['pode_avancar'] ?? null) === false && str_contains(strtolower((string) ($dados($r)['motivo'] ?? '')), 'placa') && $limpo($r));

    // ------------------------------------------------------------------
    hdSecao('4b. tipo do veiculo/carreta no CRLV manual = selecao do catalogo (VEICULO_CARRETA_ATIVO=true)');
    // ------------------------------------------------------------------
    $catVeiculo = $pdo->query("SELECT DISTINCT veiculo_tipo_talent FROM tb_tipo_veiculos WHERE status = 1 AND qtd_placas BETWEEN 1 AND 2")->fetchAll(PDO::FETCH_COLUMN);
    $catReboque = $pdo->query("SELECT DISTINCT reboque_tipo_talent FROM tb_tipo_veiculos WHERE status = 1 AND qtd_placas = 2 AND reboque_tipo_talent IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    carAfirmar('catalogo do banco qa_ tem tipos de veiculo e de carreta', count($catVeiculo) >= 10 && count($catReboque) >= 10);
    foreach (['expedicao' => 'exp_crlv', 'recebimento' => 'rec_crlv'] as $tipo => $etapa) {
        foreach (['Truck', 'Cavalo Mecânico', '3/4', 'Moto (coleta)'] as $tipoCat) {
            $at = $novo($tipo, $etapa);
            $r = $crlv($at, $crlvOk($at, ['tipo_veiculo' => $tipoCat]), 'crlv', $comCarreta);
            carAfirmar("{$tipo} cavalo / tipo do catalogo '{$tipoCat}': aceito e gravado", ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $at['id'])['crlv_tipo_veiculo'] === $tipoCat && $limpo($r));
        }
        $foraDoCatalogo = ['texto livre (CAMINHAO)' => 'CAMINHAO', 'repetido (AAAA)' => 'AAAA', 'vazio' => '', 'caixa diferente (truck)' => 'truck', 'tipo so de carreta (Aberta)' => 'Aberta', 'com espaco extra no meio' => 'Cavalo  Mecânico'];
        foreach ($foraDoCatalogo as $rot => $valor) {
            $at = $novo($tipo, $etapa);
            $r = $crlv($at, $crlvOk($at, ['tipo_veiculo' => $valor]), 'crlv', $comCarreta);
            $d = $dados($r);
            $row = carRow($amb, $at['id']);
            carAfirmar("{$tipo} cavalo / tipo {$rot}: recusado, nada gravado", $r['status'] === 200 && ($d['pode_avancar'] ?? null) === false && $row['crlv_origem_validacao'] === 'NAO_VALIDADO' && $row['crlv_tipo_veiculo'] === null);
            carAfirmar("{$tipo} cavalo / tipo {$rot}: mensagem clara ('" . ($d['motivo'] ?? '') . "') e sem placeholder", str_contains(strtolower((string) ($d['motivo'] ?? '')), 'selecione o tipo do veiculo') && $limpo($r));
        }
        $at = $novo($tipo, $etapa);
        $r = $crlv($at, ['tipo_veiculo' => ['Truck']] + $crlvOk($at), 'crlv', $comCarreta);
        carAfirmar("{$tipo} cavalo / tipo enviado como array: recusado sem erro 500", $r['status'] < 500 && ($dados($r)['pode_avancar'] ?? null) !== true);
        $pdo->exec("UPDATE tb_tipo_veiculos SET status = 0 WHERE tipo_veiculo = 'Furgão'");
        $at = $novo($tipo, $etapa);
        $r = $crlv($at, $crlvOk($at, ['tipo_veiculo' => 'Furgão']), 'crlv', $comCarreta);
        carAfirmar("{$tipo} cavalo / tipo de catalogo INATIVO (Furgao): recusado", ($dados($r)['pode_avancar'] ?? null) === false);
        $pdo->exec("UPDATE tb_tipo_veiculos SET status = 1 WHERE tipo_veiculo = 'Furgão'");
        $at = $novo($tipo, $etapa);
        $r = $crlv($at, $crlvOk($at, ['tipo_veiculo' => 'Furgão']), 'crlv', $comCarreta);
        carAfirmar("{$tipo} cavalo / mesmo tipo reativado: aceito", ($dados($r)['pode_avancar'] ?? null) === true);
    }
    foreach (['expedicao' => 'exp_crlv_reboque', 'recebimento' => 'rec_crlv_reboque'] as $tipo => $etapa) {
        foreach (['Aberta', 'Sider', 'Rodotrem Porta Container 40', 'Fechada/Baú'] as $tipoCat) {
            $at = $novo($tipo, $etapa, ['exige_carreta' => 1]);
            $r = $crlv($at, ['placa' => 'REB4B56', 'exercicio' => $ano, 'uf' => 'MG', 'rntc' => '', 'tipo_veiculo' => $tipoCat], 'crlv_reboque', $comCarreta);
            carAfirmar("{$tipo} carreta / tipo do catalogo '{$tipoCat}': aceito e gravado", ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $at['id'])['crlv_reboque_tipo_veiculo'] === $tipoCat && $limpo($r));
        }
        foreach (['texto livre (CARRETA)' => 'CARRETA', 'repetido (1111)' => '1111', 'vazio' => '', 'tipo so de veiculo (Truck)' => 'Truck'] as $rot => $valor) {
            $at = $novo($tipo, $etapa, ['exige_carreta' => 1]);
            $r = $crlv($at, ['placa' => 'REB4B56', 'exercicio' => $ano, 'uf' => 'MG', 'rntc' => '', 'tipo_veiculo' => $valor], 'crlv_reboque', $comCarreta);
            $d = $dados($r);
            $row = carRow($amb, $at['id']);
            carAfirmar("{$tipo} carreta / tipo {$rot}: recusado, nada gravado", ($d['pode_avancar'] ?? null) === false && $row['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO' && $row['placa_reboque'] === null);
            carAfirmar("{$tipo} carreta / tipo {$rot}: mensagem clara ('" . ($d['motivo'] ?? '') . "')", str_contains(strtolower((string) ($d['motivo'] ?? '')), 'selecione o tipo da carreta') && $limpo($r));
        }
    }
    $at = $novo('expedicao', 'exp_crlv');
    $r = $crlv($at, $crlvOk($at, ['tipo_veiculo' => 'CAMINHAO']), 'crlv', $semCarreta);
    carAfirmar('flag desligada: texto livre legado continua aceito (catalogo nao esta em uso)', ($dados($r)['pode_avancar'] ?? null) === true);

    // ------------------------------------------------------------------
    hdSecao('5. continuidade: CNH + CRLV manuais avancam ate a confirmacao e a confirmacao e aceita (Exp e Rec)');
    // ------------------------------------------------------------------
    foreach (['expedicao' => ['exp_cnh', ['exp_crlv', 'exp_aguarde_documentos', 'exp_confirmacao'], 'exp_confirmacao', ['ordem_coleta' => 'OC-MAN']], 'recebimento' => ['rec_cnh', ['rec_crlv', 'rec_aguarde_documentos', 'rec_confirmacao'], 'rec_confirmacao', ['cliente_nome' => 'CLI MANUAL', 'cliente_cnpj' => $cnpjCli]]] as $tipo => [$etapaIni, $sequencia, $etapaConf, $extra]) {
        foreach (['0' => '0', 'vazio' => ''] as $rot => $rntc) {
            $at = $novo($tipo, $etapaIni, $extra);
            $r = $cnh($at, $cnhOk, $semCarreta);
            carAfirmar("{$tipo} / RNTRC {$rot}: CNH manual aceita", ($dados($r)['pode_avancar'] ?? null) === true);
            $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $at['id']], $semCarreta);
            carAfirmar("{$tipo} / RNTRC {$rot}: avanca da CNH para {$sequencia[0]}", $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === $sequencia[0]);
            $r = $crlv($at, $crlvOk($at, ['rntc' => $rntc]), 'crlv', $semCarreta);
            carAfirmar("{$tipo} / RNTRC {$rot}: CRLV manual aceito", ($dados($r)['pode_avancar'] ?? null) === true);
            $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $at['id']], $semCarreta);
            carAfirmar("{$tipo} / RNTRC {$rot}: avanca do CRLV para {$sequencia[1]}", $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === $sequencia[1]);
            $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $at['id']], $semCarreta);
            carAfirmar("{$tipo} / RNTRC {$rot}: avanca para a confirmacao ({$sequencia[2]}) com os dados manuais", $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === $sequencia[2] && ($r['json']['dados']['dados_confirmacao']['motorista_nome'] ?? null) === 'JOAO DA SILVA' && ($r['json']['dados']['dados_confirmacao']['crlv_rntc'] ?? null) === ($rntc === '' ? '' : $rntc));
            $conf = ['motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'cnh_validade' => $futura, 'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_rntc' => $rntc, 'crlv_tipo_veiculo' => 'CAMINHAO'];
            $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $at['id'], 'etapa' => 'confirmacao', 'dados' => $conf], $semCarreta);
            carAfirmar("{$tipo} / RNTRC {$rot}: salvar-etapa confirmacao aceita (200, sem 422)", $r['status'] === 200 && ($r['json']['codigo'] ?? null) !== 'CONFIRMACAO_INCOMPLETA' && $limpo($r));
        }
    }

    // ------------------------------------------------------------------
    hdSecao('6. finalizar (Talent local): RNTRC digitado "00000000" e aceito e enviado; vazio = 0 inteiro');
    // ------------------------------------------------------------------
    $mock = carIniciarTalentCaptura($amb);
    carAfirmar('mock local do Talent no ar (127.0.0.1)', $mock !== null);
    if ($mock === null) {
        throw new RuntimeException('mock indisponivel');
    }
    $amb['talent_url'] = $mock['url'];
    $envFin = ['TALENT_CHECKIN_ATIVO' => 'true', 'VEICULO_CARRETA_ATIVO' => 'false'];
    $n = 0;
    foreach (['expedicao', 'recebimento'] as $tipo) {
        foreach (['zeros' => '00000000', 'vazio' => ''] as $rot => $rntc) {
            $placa = $placas[$n++];
            $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], $tipo, $placa, $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', $tipo === 'expedicao' ? 'OC-MF' . $n : null);
            if ($tipo === 'recebimento') {
                talentInserirNotaComNumero(new AtendimentoNotaDao($pdo), $f['id_atendimento'], 1, '12345');
            }
            $at = ['id' => $f['id_atendimento'], 'placa' => $placa];
            $pdo->prepare('UPDATE tb_atendimento SET etapa_atual = :e, crlv_origem_validacao = \'NAO_VALIDADO\' WHERE id_atendimento = :i')->execute(['e' => $tipo === 'expedicao' ? 'exp_crlv' : 'rec_crlv', 'i' => $f['id_atendimento']]);
            $r = $crlv($at, $crlvOk($at, ['rntc' => $rntc]), 'crlv', $envFin);
            carAfirmar("{$tipo} / {$rot}: CRLV manual aceito antes do finalizar", ($dados($r)['pode_avancar'] ?? null) === true);
            $pdo->prepare('UPDATE tb_atendimento SET etapa_atual = :e WHERE id_atendimento = :i')->execute(['e' => $tipo === 'expedicao' ? 'exp_confirmacao' : 'rec_confirmacao', 'i' => $f['id_atendimento']]);
            $antes = count(carTalentCapturas($mock));
            $r = carAt($amb, 'finalizar', ['id_atendimento' => $f['id_atendimento']], $envFin);
            $cap = carTalentCapturas($mock);
            $ultimo = $cap[count($cap) - 1] ?? [];
            carAfirmar("{$tipo} / {$rot}: finalizar nao recusa (200, ENVIADO, 1 POST ao Talent local)", $r['status'] === 200 && count($cap) === $antes + 1 && carRow($amb, $f['id_atendimento'])['talent_checkin_status'] === 'ENVIADO' && $limpo($r));
            if ($rntc === '') {
                carAfirmar("{$tipo} / {$rot}: Talent recebe veiculo.rntc === 0 (int)", ($ultimo['veiculo']['rntc'] ?? null) === 0);
            } else {
                carAfirmar("{$tipo} / {$rot}: Talent recebe o RNTRC digitado (string), sem conversao", ($ultimo['veiculo']['rntc'] ?? null) === '00000000');
            }
        }
    }
} finally {
    carPararTalent($mock);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_documento_manual_sem_placeholder');
