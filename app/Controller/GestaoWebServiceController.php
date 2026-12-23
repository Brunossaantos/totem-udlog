<?php

namespace App\Controller;

use App\Dao\WebServiceLogDao;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use Util\GestaoHttp;

/**
 * Tela "Web Service / Log de acesso" da Gestao (so admin): chamadas feitas pelo totem ao Talent e ao SIC, com o
 * JSON enviado e o retornado. Lista: /gestao/webservice.php. Detalhe: /gestao/webservice-chamada.php?id=N
 * (HTML sem JavaScript; com Accept: application/json devolve o JSON usado pelo modal "Mensagens da chamada").
 *
 * DECISAO DO USUARIO: as mensagens aparecem COMPLETAS (CPF, CNH, nomes, sem mascara), nao ha retencao e so admin
 * ve. Anexos aparecem so com nome e tamanho em KB (o conteudo nunca e gravado).
 */
final class GestaoWebServiceController
{
    public const CAMINHO = '/gestao/webservice.php';

    public const CAMINHO_CHAMADA = '/gestao/webservice-chamada.php';

    public const DIAS_PADRAO = 30;

    private const ROTULOS_ORDEM = ['inicio' => 'Dt. início acesso', 'fim' => 'Dt. fim acesso', 'servico' => 'Web Service', 'docto' => 'Nr. docto integração', 'status' => 'Status'];

    private const ROTULOS_ERRO = [
        'timeout' => 'Tempo esgotado sem resposta',
        'erro_conexao' => 'Falha de conexão',
        'erro_indeterminado' => 'Resposta incompleta ou interrompida',
        'erro_validacao' => 'Recusado por validação (HTTP 400)',
        'erro_autenticacao' => 'Autenticação recusada',
        'nao_encontrado' => 'Não encontrado (HTTP 404)',
        'conflito' => 'Conflito (HTTP 409)',
        'regra_negocio' => 'Recusado por regra de negócio (HTTP 422)',
        'erro_servidor' => 'Erro no servidor do serviço',
        'erro_http' => 'Erro HTTP',
        'resposta_ilegivel' => 'Resposta sem número de registro ou ilegível',
        'excecao' => 'Exceção interna ao enviar',
    ];

    private WebServiceLogDao $dao;

    public function __construct(private GestaoContexto $ctx)
    {
        $this->dao = new WebServiceLogDao($ctx->pdo);
    }

    public function listar(): array
    {
        $hoje = $this->hoje();
        $f = $this->lerFiltros($_GET, $hoje);
        $filtrosDao = $this->filtrosDao($f);
        try {
            $resumo = $this->dao->contar($filtrosDao);
            $total = $resumo['total'];
            $paginas = max(1, min(WebServiceLogDao::MAX_PAGINA, (int) ceil($total / $f['por_pagina'])));
            if ($f['pagina'] > $paginas) {
                GestaoHttp::redirecionar(self::CAMINHO . '?' . $this->query($f, ['pagina' => $paginas]));
            }
            $linhas = $total === 0 ? [] : $this->dao->listar($filtrosDao, $f['pagina'], $f['por_pagina']);
        } catch (Throwable $e) {
            if (WebServiceLogDao::tabelaAusente($e)) {
                error_log('gestao: webservice_tabela_ausente');

                return ['view' => 'webservice', 'status' => 200, 'titulo' => 'Web Service', 'dados' => ['erroCarga' => false, 'tabelaAusente' => true]];
            }
            error_log('gestao: webservice_carga_falhou ' . get_class($e));

            return ['view' => 'webservice', 'status' => 500, 'titulo' => 'Web Service', 'dados' => ['erroCarga' => true, 'tabelaAusente' => false]];
        }

        $itens = [];
        foreach ($linhas as $l) {
            $servico = (string) $l['servico'];
            $status = (string) $l['status'];
            $itens[] = [
                'id' => (int) $l['id_integracao_log'],
                'inicio' => self::partesData((string) $l['iniciado_em']),
                'fim' => self::partesData((string) $l['finalizado_em']),
                'servico_slug' => $servico,
                'servico_rotulo' => WebServiceLogDao::SERVICOS[$servico] ?? $servico,
                'endpoint' => (string) $l['endpoint'],
                'docto' => trim((string) ($l['nr_docto_integracao'] ?? '')),
                'item' => (int) $l['item'],
                'cnpj' => (string) ($l['cnpj_acesso'] ?? ''),
                'status_slug' => $status,
                'status_rotulo' => WebServiceLogDao::STATUS[$status] ?? $status,
                'http' => $l['http_status'] === null ? null : (int) $l['http_status'],
                'duracao' => self::duracao((int) $l['duracao_ms']),
                'href' => self::CAMINHO_CHAMADA . '?id=' . (int) $l['id_integracao_log'],
            ];
        }

        $quantos = count($itens);
        $primeiro = $quantos === 0 ? 0 : ($f['pagina'] - 1) * $f['por_pagina'] + 1;
        $ultimo = $quantos === 0 ? 0 : $primeiro + $quantos - 1;
        if ($total === 0) {
            $contador = 'Nenhum registro.';
        } else {
            $contador = 'Mostrando de ' . $primeiro . ' até ' . $ultimo . ' de ' . ($resumo['truncado'] ? $resumo['rotulo'] : number_format($total, 0, ',', '.')) . ' ' . ($total === 1 && !$resumo['truncado'] ? 'registro' : 'registros') . '.';
        }

        $atalhos = [];
        foreach ($this->periodosAtalho($hoje) as $id => [$rotulo, $de, $ate]) {
            $atalhos[] = [
                'id' => $id,
                'rotulo' => $rotulo,
                'href' => self::CAMINHO . '?' . $this->query($f, ['de' => $de, 'ate' => $ate, 'pagina' => 1]),
                'ativo' => $f['de'] === $de && $f['ate'] === $ate,
            ];
        }

        $temFiltros = $f['servico'] !== '' || $f['status'] !== '' || $f['docto'] !== '' || $f['cnpj'] !== '' || $f['atendimento'] !== '' || (!$f['periodo_padrao'] && ($f['de'] !== '' || $f['ate'] !== ''));

        return [
            'view' => 'webservice',
            'status' => 200,
            'titulo' => 'Web Service',
            'dados' => [
                'erroCarga' => false,
                'tabelaAusente' => false,
                'filtros' => $f,
                'errosFiltro' => $f['erros'],
                'opcoesServico' => WebServiceLogDao::SERVICOS,
                'opcoesStatus' => WebServiceLogDao::STATUS,
                'opcoesPorPagina' => WebServiceLogDao::POR_PAGINA_OPCOES,
                'atalhos' => $atalhos,
                'itens' => $itens,
                'cabecalhos' => $this->cabecalhosOrdenacao($f),
                'contador' => $contador,
                'total' => $total,
                'truncado' => $resumo['truncado'],
                'temFiltros' => $temFiltros,
                'mensagemVazio' => $temFiltros
                    ? 'Nenhuma chamada encontrada com estes filtros.'
                    : 'Nenhuma chamada registrada nos últimos ' . self::DIAS_PADRAO . ' dias.',
                'pagina' => $f['pagina'],
                'paginas' => $paginas,
                'urlAnterior' => $f['pagina'] > 1 ? self::CAMINHO . '?' . $this->query($f, ['pagina' => $f['pagina'] - 1]) : null,
                'urlProxima' => $f['pagina'] < $paginas ? self::CAMINHO . '?' . $this->query($f, ['pagina' => $f['pagina'] + 1]) : null,
                'urlLimpar' => self::CAMINHO,
                'itemMax' => WebServiceLogDao::MAX_PAGINA,
            ],
        ];
    }

    /** Detalhe: HTML (sem JavaScript) ou JSON (modal), conforme o cabecalho Accept / X-Requested-With. */
    public function detalhe(): array
    {
        $json = $this->ctx->auth->pedidoJson();
        $id = GestaoContexto::inteiroPositivo(GestaoContexto::query('id'));
        $registro = null;
        $tabelaAusente = false;
        if ($id !== null) {
            try {
                $registro = $this->dao->detalhe($id);
            } catch (Throwable $e) {
                if (WebServiceLogDao::tabelaAusente($e)) {
                    $tabelaAusente = true;
                } else {
                    error_log('gestao: webservice_detalhe_falhou ' . get_class($e));
                    if ($json) {
                        GestaoHttp::json(500, ['sucesso' => false, 'erro' => 'Não foi possível carregar a chamada agora. Tente novamente em instantes.']);
                    }

                    return ['view' => 'webservice-chamada', 'status' => 500, 'titulo' => 'Mensagens da chamada', 'dados' => ['erroCarga' => true, 'registro' => null, 'tabelaAusente' => false, 'urlVoltar' => self::CAMINHO]];
                }
            }
        }

        if ($registro === null) {
            if ($json) {
                GestaoHttp::json(404, ['sucesso' => false, 'erro' => $tabelaAusente ? 'O log de Web Service ainda não está disponível neste ambiente.' : 'Chamada não encontrada.']);
            }

            return ['view' => 'webservice-chamada', 'status' => $tabelaAusente ? 200 : 404, 'titulo' => 'Mensagens da chamada', 'dados' => ['erroCarga' => false, 'registro' => null, 'tabelaAusente' => $tabelaAusente, 'urlVoltar' => self::CAMINHO]];
        }

        $dados = $this->montarDetalhe($registro);
        if ($json) {
            GestaoHttp::json(200, ['sucesso' => true, 'dados' => $dados]);
        }

        return ['view' => 'webservice-chamada', 'status' => 200, 'titulo' => 'Mensagens da chamada', 'dados' => ['erroCarga' => false, 'registro' => $dados, 'tabelaAusente' => false, 'urlVoltar' => self::CAMINHO]];
    }

    /** @return array<string,mixed> */
    private function montarDetalhe(array $l): array
    {
        $servico = (string) $l['servico'];
        $status = (string) $l['status'];
        $categoria = is_string($l['erro_categoria'] ?? null) ? $l['erro_categoria'] : null;

        return [
            'id' => (int) $l['id_integracao_log'],
            'servico' => WebServiceLogDao::SERVICOS[$servico] ?? $servico,
            'endpoint' => (string) $l['endpoint'],
            'inicio' => self::dataCompleta((string) $l['iniciado_em']),
            'fim' => self::dataCompleta((string) $l['finalizado_em']),
            'duracao' => self::duracao((int) $l['duracao_ms']),
            'situacao' => WebServiceLogDao::STATUS[$status] ?? $status,
            'situacao_slug' => $status,
            'http' => $l['http_status'] === null ? null : (int) $l['http_status'],
            'motivo' => $categoria === null ? null : (self::ROTULOS_ERRO[$categoria] ?? 'Falha (' . $categoria . ')'),
            'cnpj' => self::cnpjFormatado((string) ($l['cnpj_acesso'] ?? '')),
            'docto' => (string) ($l['nr_docto_integracao'] ?? ''),
            'item' => (int) $l['item'],
            'id_atendimento' => $l['id_atendimento'] === null ? null : (int) $l['id_atendimento'],
            'enviada' => self::formatarJson((string) ($l['mensagem_enviada'] ?? '')),
            'enviada_truncada' => (int) $l['enviada_truncada'] === 1,
            'retornada' => $l['mensagem_retornada'] === null ? null : self::formatarJson((string) $l['mensagem_retornada'], (int) $l['retornada_truncada'] === 1),
            'retornada_truncada' => (int) $l['retornada_truncada'] === 1,
        ];
    }

    /** JSON valido vira texto indentado; qualquer outra coisa (HTML, texto, JSON cortado) segue crua. */
    public static function formatarJson(string $texto, bool $truncado = false): string
    {
        if ($truncado || $texto === '') {
            return $texto;
        }
        $dec = json_decode($texto, true);
        if (!is_array($dec) && !is_string($dec) && !is_int($dec) && !is_float($dec) && !is_bool($dec)) {
            return $texto;
        }
        $bonito = json_encode($dec, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return is_string($bonito) ? $bonito : $texto;
    }

    /** @return array{data:string,hora:string,iso:string} */
    public static function partesData(string $valor): array
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})/', $valor, $m) !== 1) {
            return ['data' => $valor, 'hora' => '', 'iso' => ''];
        }

        return ['data' => $m[3] . '/' . $m[2] . '/' . $m[1], 'hora' => $m[4] . ':' . $m[5] . ':' . $m[6], 'iso' => $m[1] . '-' . $m[2] . '-' . $m[3] . 'T' . $m[4] . ':' . $m[5] . ':' . $m[6]];
    }

    public static function dataCompleta(string $valor): string
    {
        $p = self::partesData($valor);

        return $p['hora'] === '' ? $p['data'] : $p['data'] . ' ' . $p['hora'];
    }

    public static function duracao(int $ms): string
    {
        if ($ms < 1000) {
            return $ms . ' ms';
        }

        return number_format($ms / 1000, 1, ',', '.') . ' s';
    }

    public static function cnpjFormatado(string $valor): string
    {
        if (preg_match('/\A\d{14}\z/D', $valor) !== 1) {
            return $valor;
        }

        return substr($valor, 0, 2) . '.' . substr($valor, 2, 3) . '.' . substr($valor, 5, 3) . '/' . substr($valor, 8, 4) . '-' . substr($valor, 12, 2);
    }

    /**
     * Filtros do GET. Valor invalido vira mensagem no campo e o filtro e ignorado.
     * Periodo: sem de/ate na URL = ultimos 30 dias; de/ate presentes (mesmo vazios) = exatamente o pedido.
     */
    private function lerFiltros(array $fonte, DateTimeImmutable $hoje): array
    {
        $texto = static function (string $chave) use ($fonte): string {
            $v = $fonte[$chave] ?? '';

            return is_string($v) ? $v : '';
        };
        $erros = [];

        $periodoPedido = array_key_exists('de', $fonte) || array_key_exists('ate', $fonte);
        if ($periodoPedido) {
            $de = $this->lerData($texto('de'), 'de', 'A data inicial', $erros);
            $ate = $this->lerData($texto('ate'), 'ate', 'A data final', $erros);
            if ($de !== '' && $ate !== '' && $de > $ate) {
                $de = '';
                $ate = '';
                unset($erros['de']);
                $erros['ate'] = 'A data final não pode ser anterior à inicial. O período foi ignorado.';
            }
        } else {
            $de = $hoje->modify('-' . (self::DIAS_PADRAO - 1) . ' days')->format('Y-m-d');
            $ate = $hoje->format('Y-m-d');
        }

        $servico = $texto('servico');
        if ($servico !== '' && !isset(WebServiceLogDao::SERVICOS[$servico])) {
            $servico = '';
            $erros['servico'] = 'O Web Service é inválido e foi ignorado. Escolha Talent ou SIC.';
        }

        $status = $texto('status');
        if ($status !== '' && !isset(WebServiceLogDao::STATUS[$status])) {
            $status = '';
            $erros['status'] = 'O status é inválido e foi ignorado. Escolha Sucesso, Erro ou Indeterminado.';
        }

        $docto = '';
        $bruto = trim($texto('docto'));
        if ($bruto !== '') {
            if (WebServiceLogDao::doctoValido($bruto)) {
                $docto = $bruto;
            } else {
                $erros['docto'] = 'O número do documento é inválido e foi ignorado. Use até ' . WebServiceLogDao::DOCTO_MAX . ' caracteres, sem caracteres de controle.';
            }
        }

        $cnpj = '';
        $bruto = trim($texto('cnpj'));
        if ($bruto !== '') {
            $digitos = WebServiceLogDao::cnpjDigitos($bruto);
            if ($digitos !== null) {
                $cnpj = $digitos;
            } else {
                $erros['cnpj'] = 'O CNPJ é inválido e foi ignorado. Digite de 1 a 14 números, com ou sem pontuação.';
            }
        }

        $atendimento = '';
        $bruto = trim($texto('atendimento'));
        if ($bruto !== '') {
            if (GestaoContexto::inteiroPositivo($bruto) !== null) {
                $atendimento = $bruto;
            } else {
                $erros['atendimento'] = 'O número do atendimento é inválido e foi ignorado. Digite só números.';
            }
        }

        $ordem = $texto('ordem');
        $ordem = in_array($ordem, WebServiceLogDao::ordensValidas(), true) ? $ordem : 'inicio';
        $dir = strtolower($texto('dir'));
        if ($dir !== 'asc' && $dir !== 'desc') {
            $dir = self::dirPadrao($ordem);
        }

        $porPagina = GestaoContexto::inteiroPositivo($texto('por_pagina')) ?? WebServiceLogDao::POR_PAGINA_PADRAO;
        $porPagina = WebServiceLogDao::porPaginaEfetivo($porPagina);
        $pagina = GestaoContexto::inteiroPositivo($texto('pagina')) ?? 1;

        return [
            'de' => $de, 'ate' => $ate, 'servico' => $servico, 'status' => $status, 'docto' => $docto, 'cnpj' => $cnpj, 'atendimento' => $atendimento,
            'ordem' => $ordem, 'dir' => $dir, 'por_pagina' => $porPagina, 'pagina' => $pagina, 'erros' => $erros,
            'periodo_padrao' => !$periodoPedido,
        ];
    }

    private function lerData(string $texto, string $campo, string $rotulo, array &$erros): string
    {
        if ($texto === '') {
            return '';
        }
        if (WebServiceLogDao::dataValida($texto) !== null) {
            return $texto;
        }
        $erros[$campo] = $rotulo . ' é inválida e foi ignorada. Use o formato AAAA-MM-DD.';

        return '';
    }

    private static function dirPadrao(string $ordem): string
    {
        return $ordem === 'inicio' || $ordem === 'fim' ? 'desc' : 'asc';
    }

    private function filtrosDao(array $f): array
    {
        return [
            'de' => $f['de'], 'ate' => $f['ate'], 'servico' => $f['servico'], 'status' => $f['status'], 'docto' => $f['docto'], 'cnpj' => $f['cnpj'],
            'atendimento' => $f['atendimento'] === '' ? null : (int) $f['atendimento'],
            'ordem' => $f['ordem'], 'dir' => strtoupper($f['dir']),
        ];
    }

    /** Query string da tela. de e ate saem sempre (mesmo vazios) para manter "todo o periodo" entre as paginas. */
    private function query(array $f, array $extra = []): string
    {
        $v = array_merge($f, $extra);
        $q = ['de' => (string) $v['de'], 'ate' => (string) $v['ate']];
        foreach (['servico', 'status', 'docto', 'cnpj', 'atendimento'] as $k) {
            if (($v[$k] ?? '') !== '') {
                $q[$k] = (string) $v[$k];
            }
        }
        if ($v['ordem'] !== 'inicio' || $v['dir'] !== 'desc') {
            $q['ordem'] = (string) $v['ordem'];
            $q['dir'] = (string) $v['dir'];
        }
        if ((int) $v['por_pagina'] !== WebServiceLogDao::POR_PAGINA_PADRAO) {
            $q['por_pagina'] = (string) (int) $v['por_pagina'];
        }
        if ((int) ($v['pagina'] ?? 1) > 1) {
            $q['pagina'] = (string) (int) $v['pagina'];
        }

        return http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    private function cabecalhosOrdenacao(array $f): array
    {
        $saida = [];
        foreach (self::ROTULOS_ORDEM as $chave => $rotulo) {
            $ativo = $f['ordem'] === $chave;
            $novaDir = $ativo ? ($f['dir'] === 'asc' ? 'desc' : 'asc') : self::dirPadrao($chave);
            $saida[$chave] = [
                'href' => self::CAMINHO . '?' . $this->query(array_merge($f, ['ordem' => $chave, 'dir' => $novaDir, 'pagina' => 1])),
                'aria' => $ativo ? ($f['dir'] === 'asc' ? 'ascending' : 'descending') : 'none',
                'rotulo' => $rotulo,
                'ativo' => $ativo,
            ];
        }

        return $saida;
    }

    private function periodosAtalho(DateTimeImmutable $hoje): array
    {
        $fim = $hoje->format('Y-m-d');

        return [
            'periodo-hoje' => ['Hoje', $fim, $fim],
            'periodo-7d' => ['Últimos 7 dias', $hoje->modify('-6 days')->format('Y-m-d'), $fim],
            'periodo-30d' => ['Últimos 30 dias', $hoje->modify('-29 days')->format('Y-m-d'), $fim],
            'periodo-90d' => ['Últimos 90 dias', $hoje->modify('-89 days')->format('Y-m-d'), $fim],
        ];
    }

    private function hoje(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone('-03:00'));
    }
}
