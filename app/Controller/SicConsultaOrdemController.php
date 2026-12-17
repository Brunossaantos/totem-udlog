<?php

namespace App\Controller;

use App\Rn\SicConsultaOrdemRn;
use Util\AuthServidor;
use Util\LogSistema;
use Util\Resposta;

class SicConsultaOrdemController
{
    private const FLAGS_JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    private const BLOCO_BASE64 = 196608;

    public function __construct(
        private AuthServidor $auth,
        private SicConsultaOrdemRn $rn
    ) {}

    public function processar(array $server, array $query, ?string $authorization): void
    {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        if (($server['REQUEST_METHOD'] ?? '') !== 'GET') {
            header('Allow: GET');
            self::responder(405, 'METODO_NAO_PERMITIDO', 'Metodo nao permitido.');
        }

        $falha = $this->auth->verificar($server, $authorization);
        if ($falha !== null) {
            $mensagens = [
                'HTTPS_OBRIGATORIO' => 'HTTPS obrigatorio.',
                'INDISPONIVEL' => 'Servico temporariamente indisponivel.',
                'MUITAS_TENTATIVAS' => 'Muitas tentativas. Tente novamente mais tarde.',
                'NAO_AUTORIZADO' => 'Nao autorizado.',
            ];
            if (isset($falha['retry_after'])) {
                header('Retry-After: ' . (int) $falha['retry_after']);
            }
            self::responder($falha['http'], $falha['codigo'], $mensagens[$falha['codigo']] ?? 'Nao autorizado.');
        }

        $placa = SicConsultaOrdemRn::validarPlaca($query['placa'] ?? null);
        if ($placa === null) {
            self::responder(422, 'PLACA_INVALIDA', 'Informe a placa com 7 letras ou numeros (ex.: ABC1D23).');
        }

        try {
            $resultado = $this->rn->consultar($placa);
        } catch (\Throwable $e) {
            error_log('SicConsultaOrdemController: falha_inesperada ' . get_class($e));
            self::responder(500, 'ERRO_INTERNO', 'Erro interno ao consultar as ordens.', $e);
        }

        $this->emitir($resultado);
    }

    private function emitir(array $r): void
    {
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');

        echo '{"sucesso":true,"dados":{"total":' . (int) $r['total']
            . ',"total_encontradas":' . (int) $r['total_encontradas']
            . ',"truncado":' . ($r['truncado'] ? 'true' : 'false')
            . ',"ordens":[';

        $primeiro = true;
        foreach ($this->rn->ordensParaResposta($r['linhas']) as $item) {
            if (!$primeiro) {
                echo ',';
            }
            $primeiro = false;
            $this->emitirOrdem($item);
            unset($item);
        }

        echo ']}}';
        exit;
    }

    private function emitirOrdem(array $item): void
    {
        $json = json_encode($item['ordem'], self::FLAGS_JSON);
        echo substr((string) $json, 0, -1) . ',"pdf":';
        unset($json);

        $pdf = json_encode($item['pdf'], self::FLAGS_JSON);
        $bytes = $item['bytes'];
        if ($bytes === null) {
            echo $pdf . '}';

            return;
        }

        echo substr((string) $pdf, 0, -1) . ',"base64":"';
        $total = strlen($bytes);
        for ($i = 0; $i < $total; $i += self::BLOCO_BASE64) {
            echo base64_encode(substr($bytes, $i, self::BLOCO_BASE64));
        }
        echo '"}}';
    }

    private static function registrarLog(int $http, string $codigo, ?\Throwable $excecao): void
    {
        if ($http >= 500) {
            $ctx = ['http' => $http, 'motivo' => $codigo === 'INDISPONIVEL' ? 'indisponivel' : 'falha_inesperada'];
            if ($excecao !== null) {
                $ctx['excecao'] = $excecao;
            }
            LogSistema::registrar('sic_consulta_erro', $ctx);

            return;
        }
        $motivos = [
            'METODO_NAO_PERMITIDO' => 'metodo_nao_permitido',
            'HTTPS_OBRIGATORIO' => 'https_obrigatorio',
            'MUITAS_TENTATIVAS' => 'muitas_tentativas',
            'NAO_AUTORIZADO' => 'nao_autorizado',
            'PLACA_INVALIDA' => 'dados_invalidos',
        ];
        LogSistema::registrar('sic_consulta_recusada', [
            'http' => $http,
            'motivo' => $motivos[$codigo] ?? 'dados_invalidos',
        ]);
    }

    private static function responder(int $http, string $codigo, string $mensagem, ?\Throwable $excecao = null): void
    {
        self::registrarLog($http, $codigo, $excecao);
        Resposta::erroComDados($mensagem, $codigo, [], $http);
    }
}
