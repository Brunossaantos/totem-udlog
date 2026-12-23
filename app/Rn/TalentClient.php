<?php

namespace App\Rn;

class TalentClient
{
    private const TIMEOUT_SEGUNDOS = 100;

    public const ENDPOINT_CHECKIN = '/Portaria/Checkin';

    /** Ultima chamada HTTP deste objeto (so para o log da Gestao); null se nao houve resposta. */
    private ?array $ultimaChamada = null;

    public function __construct(
        private string $baseUrl = '',
        private string $apiKey = ''
    ) {}

    /**
     * Captura somente-leitura da ultima chamada de checkin() (nao altera o retorno nem as excecoes de
     * checkin()): ['http' => ?int, 'corpo' => ?string cortado em 64 KB + 1]. Existe para o log de Web Service
     * da Gestao (tb_integracao_log). null = nenhuma resposta HTTP completa (timeout, conexao, corpo truncado).
     *
     * @return array{http:?int,corpo:?string}|null
     */
    public function ultimaChamada(): ?array
    {
        return $this->ultimaChamada;
    }

    public function checkin(array $payload): array
    {
        $this->ultimaChamada = null;
        $ch = curl_init(rtrim($this->baseUrl, '/') . self::ENDPOINT_CHECKIN);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=utf-8',
                "Authorization: Bearer {$this->apiKey}",
            ],
            CURLOPT_TIMEOUT => self::TIMEOUT_SEGUNDOS,
        ]);

        $resposta = curl_exec($ch);
        $erroCurl = curl_errno($ch);
        $codigoHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($erroCurl !== 0) {
            $ehTimeoutCurl = $erroCurl === CURLE_OPERATION_TIMEDOUT;
            $ehOutroIndeterminadoCurl = in_array($erroCurl, [
                CURLE_RECV_ERROR,
                CURLE_GOT_NOTHING,
                CURLE_PARTIAL_FILE,
                CURLE_SSL_CONNECT_ERROR,
                CURLE_SEND_ERROR,
            ], true);

            $categoria = match (true) {
                $ehTimeoutCurl => 'timeout',
                $ehOutroIndeterminadoCurl => 'erro_indeterminado',
                default => 'erro_conexao',
            };
            throw new TalentClientException($categoria);
        }

        if ($resposta === false) {
            throw new TalentClientException('erro_conexao');
        }

        $this->ultimaChamada = [
            'http' => $codigoHttp >= 100 && $codigoHttp <= 599 ? (int) $codigoHttp : null,
            'corpo' => \Util\IntegracaoLogMensagem::limitarCaptura((string) $resposta),
        ];

        if ($codigoHttp >= 200 && $codigoHttp < 300) {
            $dados = json_decode($resposta, true);
            unset($resposta);

            $senha = is_array($dados) && is_string($dados['nrRegAcesso'] ?? null) ? $dados['nrRegAcesso'] : null;
            unset($dados);

            if ($senha === null || trim($senha) === '') {
                throw new TalentClientException('resposta_ilegivel');
            }

            return ['senha' => $senha, 'protocolo' => null];
        }

        $mensagemApi = is_string($resposta) ? \Util\MensagemApi::extrairDoCorpo($resposta) : null;
        unset($resposta);

        throw (new TalentClientException(match ($codigoHttp) {
            400 => 'erro_validacao',
            401 => 'erro_autenticacao',
            404 => 'nao_encontrado',
            409 => 'conflito',
            500 => 'erro_servidor',
            default => 'erro_http',
        }))->comMensagemApi($mensagemApi);
    }
}
