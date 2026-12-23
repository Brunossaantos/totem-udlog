<?php

namespace App\Controller;

use App\Dao\RelatorioAtendimentoDao;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use Util\GestaoHttp;

/**
 * Relatorio de atendimentos concluidos no totem (Recebimento e Expedicao). So admin.
 * Tela: /gestao/atendimentos.php. CSV: /gestao/atendimentos-exportar.php (mesmos filtros e ordem).
 * Nada de dado pessoal: so data/hora, placa, nome do cliente e tipo.
 */
final class GestaoRelatorioController
{
    public const CAMINHO = '/gestao/atendimentos.php';

    public const CAMINHO_CSV = '/gestao/atendimentos-exportar.php';

    public const DIAS_PADRAO = 30;

    public const CABECALHO_CSV = ['Data/hora', 'Placa', 'Cliente', 'Tipo'];

    private const ROTULOS_ORDEM = ['quando' => 'Data/hora', 'placa' => 'Placa', 'cliente' => 'Cliente', 'tipo' => 'Tipo'];

    private RelatorioAtendimentoDao $dao;

    public function __construct(private GestaoContexto $ctx)
    {
        $this->dao = new RelatorioAtendimentoDao($ctx->pdo);
    }

    public function listar(): array
    {
        $hoje = $this->hoje();
        $f = $this->lerFiltros($_GET, $hoje);
        try {
            $filtrosDao = $this->filtrosDao($f);
            $resumo = $this->dao->contar($filtrosDao);
            $total = $resumo['total'];
            $paginas = max(1, min(RelatorioAtendimentoDao::MAX_PAGINA, (int) ceil($total / $f['por_pagina'])));
            if ($f['pagina'] > $paginas) {
                GestaoHttp::redirecionar(self::CAMINHO . '?' . $this->query($f, ['pagina' => $paginas]));
            }
            $linhas = $total === 0 ? [] : $this->dao->listar($filtrosDao, $f['pagina'], $f['por_pagina']);
        } catch (Throwable $e) {
            error_log('gestao: relatorio_carga_falhou ' . get_class($e));

            return [
                'view' => 'relatorio',
                'status' => 500,
                'titulo' => 'Relatório',
                'dados' => ['erroCarga' => true],
            ];
        }

        $itens = [];
        foreach ($linhas as $l) {
            $tipo = (string) $l['tipo'];
            $placa = strtoupper(trim((string) ($l['placa'] ?? '')));
            $cliente = trim((string) ($l['cliente_nome'] ?? ''));
            $itens[] = [
                'quando' => (string) $l['concluido_em'],
                'placa' => $placa,
                'cliente' => $cliente,
                'tipo_slug' => $tipo,
                'tipo_rotulo' => RelatorioAtendimentoDao::TIPOS[$tipo] ?? $tipo,
            ];
        }

        $quantos = count($itens);
        $primeiro = $quantos === 0 ? 0 : ($f['pagina'] - 1) * $f['por_pagina'] + 1;
        $ultimo = $quantos === 0 ? 0 : $primeiro + $quantos - 1;
        if ($total === 0) {
            $contador = 'Nenhum registro.';
        } else {
            $contador = 'Exibindo ' . $primeiro . ' a ' . $ultimo . ' de ' . ($resumo['truncado'] ? $resumo['rotulo'] : (string) $total) . ' ' . ($total === 1 && !$resumo['truncado'] ? 'registro' : 'registros') . '.';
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

        // periodo padrao (30 dias, sem de/ate na URL) nao conta como filtro escolhido pelo usuario
        $temFiltros = $f['tipo'] !== '' || $f['placa'] !== '' || $f['cliente'] !== '' || (!$f['periodo_padrao'] && ($f['de'] !== '' || $f['ate'] !== ''));

        $semRotulo = static fn (?int $n): string => $n === null ? '—' : number_format($n, 0, ',', '.');

        return [
            'view' => 'relatorio',
            'status' => 200,
            'titulo' => 'Relatório',
            'dados' => [
                'erroCarga' => false,
                'filtros' => $f,
                'errosFiltro' => $f['erros'],
                'opcoesTipo' => RelatorioAtendimentoDao::TIPOS,
                'opcoesPorPagina' => RelatorioAtendimentoDao::POR_PAGINA_OPCOES,
                'atalhos' => $atalhos,
                'resumo' => [
                    'total' => $resumo['rotulo'],
                    'recebimentos' => $semRotulo($resumo['recebimentos']),
                    'expedicoes' => $semRotulo($resumo['expedicoes']),
                    'truncado' => $resumo['truncado'],
                ],
                'itens' => $itens,
                'cabecalhos' => $this->cabecalhosOrdenacao($f),
                'contador' => $contador,
                'total' => $total,
                'temFiltros' => $temFiltros,
                'mensagemVazio' => $temFiltros
                    ? 'Nenhum atendimento concluído encontrado com estes filtros.'
                    : 'Nenhum atendimento concluído nos últimos ' . self::DIAS_PADRAO . ' dias.',
                'pagina' => $f['pagina'],
                'paginas' => $paginas,
                'urlAnterior' => $f['pagina'] > 1 ? self::CAMINHO . '?' . $this->query($f, ['pagina' => $f['pagina'] - 1]) : null,
                'urlProxima' => $f['pagina'] < $paginas ? self::CAMINHO . '?' . $this->query($f, ['pagina' => $f['pagina'] + 1]) : null,
                'urlLimpar' => self::CAMINHO,
                'urlExportar' => self::CAMINHO_CSV . '?' . $this->query($f, ['pagina' => 1, 'por_pagina' => RelatorioAtendimentoDao::POR_PAGINA_PADRAO]),
                'tetoCsvRotulo' => number_format(RelatorioAtendimentoDao::TETO_CSV, 0, ',', '.'),
            ],
        ];
    }

    /** CSV (UTF-8 com BOM, separador ;), em fluxo; usa os mesmos filtros e a mesma ordenacao da tela. */
    public function exportar(): void
    {
        $f = $this->lerFiltros($_GET, $this->hoje());
        $nome = 'relatorio-atendimentos-' . $this->hoje()->format('Ymd') . '.csv';

        $this->prepararSaidaCsv($nome);
        $saida = fopen('php://output', 'wb');
        fwrite($saida, "\xEF\xBB\xBF");
        fputcsv($saida, self::CABECALHO_CSV, ';', '"', '');

        $escritas = 0;
        try {
            $truncado = $this->dao->exportar($this->filtrosDao($f), function (array $l) use ($saida, &$escritas): void {
                $tipo = (string) $l['tipo'];
                fputcsv($saida, self::linhaCsv(
                    self::formatarDataHora((string) $l['concluido_em']),
                    strtoupper(trim((string) ($l['placa'] ?? ''))),
                    trim((string) ($l['cliente_nome'] ?? '')),
                    RelatorioAtendimentoDao::TIPOS[$tipo] ?? $tipo
                ), ';', '"', '');
                $escritas++;
                if ($escritas % 1000 === 0) {
                    fflush($saida);
                }
            });
        } catch (Throwable $e) {
            error_log('gestao: relatorio_csv_falhou ' . get_class($e));
            fputcsv($saida, self::linhaCsv('Erro ao gerar o arquivo. Tente novamente.', '', '', ''), ';', '"', '');
            fclose($saida);
            exit;
        }
        if ($truncado) {
            fputcsv($saida, self::linhaCsv('Aviso: arquivo limitado aos primeiros ' . number_format(RelatorioAtendimentoDao::TETO_CSV, 0, ',', '.') . ' registros. Refine o período para ver o restante.', '', '', ''), ';', '"', '');
        }
        fclose($saida);
        exit;
    }

    /** Neutraliza formula de planilha: celula que comece por = + - @ (apos espacos), tab, CR ou LF recebe ' na frente. */
    public static function celulaCsv(string $valor): string
    {
        if ($valor !== '' && preg_match('/\A[ ]*[=+\-@\t\r\n]/', $valor) === 1) {
            return "'" . $valor;
        }

        return $valor;
    }

    /** @return list<string> */
    public static function linhaCsv(string ...$celulas): array
    {
        return array_map([self::class, 'celulaCsv'], $celulas);
    }

    public static function formatarDataHora(string $valor): string
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/', $valor, $m) === 1 ? $m[3] . '/' . $m[2] . '/' . $m[1] . ' ' . $m[4] . ':' . $m[5] : $valor;
    }

    private function prepararSaidaCsv(string $nome): void
    {
        if (headers_sent()) {
            error_log('gestao: relatorio_csv_cabecalhos_ja_enviados');
            exit;
        }
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        http_response_code(200);
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $nome . '"');
        header('Cache-Control: no-store, private');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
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

        $tipo = $texto('tipo');
        if ($tipo !== '' && !isset(RelatorioAtendimentoDao::TIPOS[$tipo])) {
            $tipo = '';
            $erros['tipo'] = 'O tipo é inválido e foi ignorado. Escolha Recebimento ou Expedição.';
        }

        $placa = '';
        $bruto = trim($texto('placa'));
        if ($bruto !== '') {
            if (RelatorioAtendimentoDao::placaValida($bruto)) {
                $placa = $bruto;
            } else {
                $erros['placa'] = 'A placa é inválida e foi ignorada. Use só letras e números, com ou sem hífen (até ' . RelatorioAtendimentoDao::PLACA_MAX . ' caracteres).';
            }
        }

        $cliente = '';
        $bruto = $texto('cliente');
        if (trim($bruto) !== '') {
            $candidato = RelatorioAtendimentoDao::textoCliente($bruto);
            if ($candidato !== '' && RelatorioAtendimentoDao::clienteValido($candidato)) {
                $cliente = $candidato;
            } else {
                $erros['cliente'] = 'O nome do cliente é inválido e foi ignorado. Use até ' . RelatorioAtendimentoDao::CLIENTE_MAX . ' caracteres, sem caracteres de controle.';
            }
        }

        $ordem = $texto('ordem');
        $ordem = in_array($ordem, RelatorioAtendimentoDao::ordensValidas(), true) ? $ordem : 'quando';
        $dir = strtolower($texto('dir'));
        if ($dir !== 'asc' && $dir !== 'desc') {
            $dir = self::dirPadrao($ordem);
        }

        $porPagina = GestaoContexto::inteiroPositivo($texto('por_pagina')) ?? RelatorioAtendimentoDao::POR_PAGINA_PADRAO;
        $porPagina = RelatorioAtendimentoDao::porPaginaEfetivo($porPagina);
        $pagina = GestaoContexto::inteiroPositivo($texto('pagina')) ?? 1;

        return [
            'de' => $de, 'ate' => $ate, 'tipo' => $tipo, 'placa' => $placa, 'cliente' => $cliente,
            'ordem' => $ordem, 'dir' => $dir, 'por_pagina' => $porPagina, 'pagina' => $pagina, 'erros' => $erros,
            'periodo_padrao' => !$periodoPedido,
        ];
    }

    private function lerData(string $texto, string $campo, string $rotulo, array &$erros): string
    {
        if ($texto === '') {
            return '';
        }
        if (RelatorioAtendimentoDao::dataValida($texto) !== null) {
            return $texto;
        }
        $erros[$campo] = $rotulo . ' é inválida e foi ignorada. Use o formato AAAA-MM-DD.';

        return '';
    }

    private static function dirPadrao(string $ordem): string
    {
        return $ordem === 'quando' ? 'desc' : 'asc';
    }

    private function filtrosDao(array $f): array
    {
        return [
            'de' => $f['de'], 'ate' => $f['ate'], 'tipo' => $f['tipo'], 'placa' => $f['placa'], 'cliente' => $f['cliente'],
            'ordem' => $f['ordem'], 'dir' => strtoupper($f['dir']),
        ];
    }

    /** Query string da tela/CSV. de e ate saem sempre (mesmo vazios) para manter "todo o periodo" entre as paginas. */
    private function query(array $f, array $extra = []): string
    {
        $v = array_merge($f, $extra);
        $q = ['de' => (string) $v['de'], 'ate' => (string) $v['ate']];
        foreach (['tipo', 'placa', 'cliente'] as $k) {
            if (($v[$k] ?? '') !== '') {
                $q[$k] = (string) $v[$k];
            }
        }
        if ($v['ordem'] !== 'quando' || $v['dir'] !== 'desc') {
            $q['ordem'] = (string) $v['ordem'];
            $q['dir'] = (string) $v['dir'];
        }
        if ((int) $v['por_pagina'] !== RelatorioAtendimentoDao::POR_PAGINA_PADRAO) {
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
