<?php

namespace App\Rn;

use Util\LogCatalogo;
use Util\TextoExterno;

class SicClient
{
    public const CONNECT_TIMEOUT_SEGUNDOS = 2;
    public const TIMEOUT_SEGUNDOS = 4;

    /** Ultima chamada HTTP deste objeto (so para o log da Gestao); null se nao houve resposta completa. */
    private ?array $ultimaChamada = null;

    public function __construct(
        private string $url = '',
        private string $token = ''
    ) {}

    /**
     * Captura somente-leitura da ultima chamada de enviar() (nao altera o retorno de enviar()):
     * ['http' => ?int, 'corpo' => ?string cortado em 64 KB + 1]. Existe para o log de Web Service da Gestao
     * (tb_integracao_log). O token NUNCA faz parte dela. null = nenhuma resposta HTTP completa.
     *
     * @return array{http:?int,corpo:?string}|null
     */
    public function ultimaChamada(): ?array
    {
        return $this->ultimaChamada;
    }

    /** Caminho (sem host, sem query) da URL configurada; e o "endpoint" mostrado no log. */
    public function endpoint(): string
    {
        $caminho = parse_url($this->url, PHP_URL_PATH);

        return is_string($caminho) && $caminho !== '' ? $caminho : '/';
    }

    public static function doAmbiente(): self
    {
        return new self((string) ($_ENV['SIC_API_URL'] ?? ''), (string) ($_ENV['SIC_API_TOKEN'] ?? ''));
    }

    public static function envioAtivo(): bool
    {
        return ($_ENV['SIC_ENVIO_ATIVO'] ?? '') === 'true';
    }

    public function configurado(): bool
    {
        if (trim($this->token) === '' || preg_match('/[\r\n\0]/', $this->token) === 1) {
            return false;
        }
        $partes = parse_url($this->url);
        if (!is_array($partes) || isset($partes['user']) || isset($partes['pass']) || !isset($partes['host'])) {
            return false;
        }
        $esquema = strtolower((string) ($partes['scheme'] ?? ''));
        if ($esquema === 'https') {
            return true;
        }

        return $esquema === 'http' && in_array(strtolower($partes['host']), ['127.0.0.1', 'localhost', '[::1]'], true);
    }

    /**
     * Um unico POST, sem retry. Nunca lanca por falha de rede/HTTP e nunca devolve corpo bruto.
     *
     * @return array{sucesso:bool, http:?int, categoria:?string, codigo:?string, id_fac:?string, ja_existia:?bool, mensagem:?string}
     *         mensagem = texto curto e sanitizado do SIC, so para diagnostico (nunca persistir nem logar)
     */
    public function enviar(array $payload): array
    {
        $this->ultimaChamada = null;
        if (!$this->configurado()) {
            return self::falha(null, 'config_ausente', null);
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) {
            return self::falha(null, 'payload_invalido', null);
        }

        $ch = curl_init($this->url);
        if ($ch === false) {
            return self::falha(null, 'erro_conexao', null);
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=utf-8',
                'Accept: application/json',
                'X-Api-Token: ' . $this->token,
            ],
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SEGUNDOS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SEGUNDOS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ] + $this->opcoesCurlExtras());

        $resposta = curl_exec($ch);
        $erroCurl = curl_errno($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        unset($json);

        if ($erroCurl !== 0 || !is_string($resposta)) {
            $categoria = match (true) {
                $erroCurl === CURLE_OPERATION_TIMEDOUT => 'timeout',
                in_array($erroCurl, [CURLE_RECV_ERROR, CURLE_GOT_NOTHING, CURLE_PARTIAL_FILE, CURLE_SSL_CONNECT_ERROR, CURLE_SEND_ERROR], true) => 'erro_indeterminado',
                default => 'erro_conexao',
            };

            return self::falha(null, $categoria, null);
        }

        $this->ultimaChamada = [
            'http' => $http >= 100 && $http <= 599 ? $http : null,
            'corpo' => \Util\IntegracaoLogMensagem::limitarCaptura($resposta),
        ];

        $dados = json_decode($resposta, true);
        unset($resposta);
        $httpValido = $http >= 100 && $http <= 599 ? $http : null;

        if ($http === 200 && is_array($dados) && ($dados['sucesso'] ?? null) === true && is_array($dados['dados'] ?? null)) {
            $idFac = $dados['dados']['id_fac'] ?? null;
            if (is_int($idFac)) {
                $idFac = (string) $idFac;
            }
            $idFac = is_string($idFac) && preg_match('/\A[A-Za-z0-9._-]{1,30}\z/D', $idFac) === 1 ? $idFac : null;
            $jaExistia = is_bool($dados['dados']['ja_existia'] ?? null) ? $dados['dados']['ja_existia'] : null;

            return ['sucesso' => true, 'http' => 200, 'categoria' => null, 'codigo' => null, 'id_fac' => $idFac, 'ja_existia' => $jaExistia, 'mensagem' => null];
        }

        $codigo = is_array($dados) && is_string($dados['codigo'] ?? null) && in_array($dados['codigo'], LogCatalogo::CODIGOS_SIC, true)
            ? $dados['codigo']
            : null;

        $categoria = match (true) {
            $http === 200 || ($http >= 200 && $http < 300) => 'resposta_ilegivel',
            $http === 400 => 'erro_validacao',
            $http === 401, $http === 403 => 'erro_autenticacao',
            $http === 404 => 'nao_encontrado',
            $http === 409 => 'conflito',
            $http === 422 => 'regra_negocio',
            $http >= 500 && $http <= 599 => 'erro_servidor',
            default => 'erro_http',
        };

        return self::falha($httpValido, $categoria, $codigo, is_array($dados) ? self::sanitizarMensagem($dados['erro'] ?? null) : null);
    }

    protected function opcoesCurlExtras(): array
    {
        return [];
    }

    private static function falha(?int $http, string $categoria, ?string $codigo, ?string $mensagem = null): array
    {
        return ['sucesso' => false, 'http' => $http, 'categoria' => $categoria, 'codigo' => $codigo, 'id_fac' => null, 'ja_existia' => null, 'mensagem' => $mensagem];
    }

    private static function sanitizarMensagem(mixed $bruta): ?string
    {
        $texto = TextoExterno::limpar($bruta, 120);
        if ($texto === null) {
            return null;
        }

        return preg_replace('/\d{6,}/', '#', $texto);
    }
}
