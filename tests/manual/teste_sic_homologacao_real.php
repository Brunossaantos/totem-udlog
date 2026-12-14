<?php

/**
 * Chamadas REAIS (no maximo 2) a API SIC de HOMOLOGACAO, para evidenciar o contrato com o
 * SicClient real. Opt-in: exige o argumento --confirmo-chamadas-reais.
 *
 * Cuidados: dados 100% FICTICIOS (placas/nomes/CNH/CPF inventados; so CNPJs de exemplo da doc do
 * SIC); o token vem do .env e NUNCA e impresso; so imprime HTTP, categoria, codigo do SIC e a
 * mensagem curta ja sanitizada pelo cliente. Erros do SIC disparam e-mail ao suporte da UDLOG
 * (efeito colateral real): por isso o limite de 2 chamadas (por padrao so 1: Embarque completo com o token do .env). Esperado sem PRE-FAC do dia para a
 * placa: 404 PRE_ENTRADA_NAO_ENCONTRADA. A maquina pode ser bloqueada por IP (401/403).
 *
 * Uso: php tests/manual/teste_sic_homologacao_real.php --confirmo-chamadas-reais [--com-token-invalido] [--com-desembarque]
 * (cada opcao soma 1 chamada; o teto absoluto e 2, mesmo combinando as opcoes: --com-token-invalido tem prioridade)
 * O cURL do XAMPP local tem CA antigo (erro_conexao por certificado): aponte o bundle atual em
 * SIC_TESTE_CA_BUNDLE=<arquivo .crt/.pem>. Nunca desligue a verificacao TLS.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Rn\SicClient;
use Dotenv\Dotenv;

if (!in_array('--confirmo-chamadas-reais', $argv ?? [], true)) {
    fwrite(STDERR, "Recusado: passe --confirmo-chamadas-reais (faz 1 a 2 chamadas reais a homologacao do SIC).\n");
    exit(2);
}

Dotenv::createImmutable(__DIR__ . '/../../')->load();
$url = (string) ($_ENV['SIC_API_URL'] ?? '');
$token = (string) ($_ENV['SIC_API_TOKEN'] ?? '');
$host = (string) parse_url($url, PHP_URL_HOST);
if ($token === '' || $host !== 'www.f4fsic.com.br' || !str_starts_with($url, 'https://')) {
    fwrite(STDERR, "Recusado: SIC_API_URL deve ser a homologacao https://www.f4fsic.com.br/... e SIC_API_TOKEN deve estar no .env.\n");
    exit(2);
}

$chamadas = 0;
$mostrar = static function (string $titulo, array $payload, array $r) use (&$chamadas): void {
    $chamadas++;
    echo "--- chamada {$chamadas}: {$titulo}\n";
    echo '  payload (ficticio): ' . json_encode($payload, JSON_UNESCAPED_UNICODE) . "\n";
    echo '  HTTP: ' . ($r['http'] ?? 'sem resposta') . "\n";
    echo '  sucesso: ' . ($r['sucesso'] ? 'true' : 'false') . "\n";
    echo '  categoria: ' . ($r['categoria'] ?? '-') . "\n";
    echo '  codigo SIC: ' . ($r['codigo'] ?? '-') . "\n";
    echo '  id_fac: ' . ($r['id_fac'] ?? '-') . ' | ja_existia: ' . (isset($r['ja_existia']) ? ($r['ja_existia'] ? 'true' : 'false') : '-') . "\n";
    echo '  mensagem (sanitizada): ' . ($r['mensagem'] ?? '-') . "\n";
};

$embarque = [
    'tipoEmbDesemb' => 'Embarque',
    'cnpjDepositante' => '22518066000100',
    'veiculo' => ['placa' => 'FIC1A23', 'tipo' => 'Cavalo Mecânico'],
    'motorista' => ['nome' => 'MOTORISTA FICTICIO DE TESTE', 'nrCNH' => '00000000001', 'validadeCNH' => '2030-12-20'],
    'nomeTransportadora' => 'TRANSPORTADORA FICTICIA LTDA',
    'reboque' => ['placa' => 'FIC9Z99', 'tipo' => 'Sider'],
    'ajudantes' => [['nome' => 'AJUDANTE FICTICIO', 'cpf' => '00000000002']],
    'temPernoite' => false,
    'doctos' => [['nrDocto' => 'OC-FICTICIA-0001']],
];
$desembarque = [
    'tipoEmbDesemb' => 'Desembarque',
    'cnpjDepositante' => '17658250000116',
    'veiculo' => ['placa' => 'FIC2B34', 'tipo' => 'Truck'],
    'motorista' => ['nome' => 'MOTORISTA FICTICIO DOIS', 'nrCNH' => '00000000003'],
    'temPernoite' => false,
    'doctos' => [['nrDocto' => '123']],
];

$ca = (string) (getenv('SIC_TESTE_CA_BUNDLE') ?: '');
$novoCliente = static fn (string $t): SicClient => new class($url, $t, $ca) extends SicClient {
    public function __construct(string $u, string $t, private string $ca)
    {
        parent::__construct($u, $t);
    }

    protected function opcoesCurlExtras(): array
    {
        return $this->ca !== '' && is_file($this->ca) ? [CURLOPT_CAINFO => $this->ca] : [];
    }
};

$limite = 2;
$comInvalido = in_array('--com-token-invalido', $argv ?? [], true);
$comDesembarque = in_array('--com-desembarque', $argv ?? [], true);

if ($comInvalido) {
    $r1 = $novoCliente('token-invalido-deliberado-qa')->enviar($embarque);
    $mostrar('token INVALIDO deliberado (esperado 401 NAO_AUTORIZADO; nao envia e-mail)', $embarque, $r1);
}

$r2 = $novoCliente($token)->enviar($embarque);
$mostrar('token do .env + Embarque completo (sem PRE-FAC do dia: 404 PRE_ENTRADA_NAO_ENCONTRADA; com PRE-FAC: 200 e id_fac)', $embarque, $r2);

if ($comDesembarque) {
    if ($chamadas >= $limite) {
        echo "--- Desembarque dispensado: teto de {$limite} chamadas atingido.\n";
    } elseif (in_array($r2['http'] ?? 0, [401, 403], true) || ($r2['http'] ?? null) === null) {
        echo "--- parado: sem acesso autenticado (possivel bloqueio por IP ou rede).\n";
    } else {
        $r3 = $novoCliente($token)->enviar($desembarque);
        $mostrar('token do .env + Desembarque minimo, sem reboque/ajudante/transportadora', $desembarque, $r3);
    }
}
echo "\nTotal de chamadas reais: {$chamadas}\n";
