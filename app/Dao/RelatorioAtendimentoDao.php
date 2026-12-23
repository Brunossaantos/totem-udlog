<?php

namespace App\Dao;

use DateTimeImmutable;
use PDO;

/**
 * Consulta do Relatorio de atendimentos da Gestao (somente leitura, banco do totem).
 *
 * "Passou pelo totem" = atendimento CONCLUIDO (status = 'concluido', gravado junto com
 * talent_enviado_em em AtendimentoDao::gravarResultadoEnvioTalent). Cancelados, em
 * andamento e bloqueados nunca entram. So devolve data/hora, placa, cliente (nome) e tipo:
 * nenhuma coluna de dado pessoal (CPF, CNH, motorista, ajudante, CNPJ) e lida.
 *
 * Nao ha indice por data/tipo em tb_atendimento: o custo e limitado pelo teto da contagem,
 * por MAX_PAGINA e pelo teto do CSV.
 */
final class RelatorioAtendimentoDao
{
    public const POR_PAGINA_PADRAO = 25;

    public const POR_PAGINA_OPCOES = [25, 50, 100];

    public const TETO_CONTAGEM = 10000;

    public const MAX_PAGINA = 400;

    public const TETO_CSV = 20000;

    public const TIPOS = ['recebimento' => 'Recebimento', 'expedicao' => 'Expedição'];

    public const PLACA_MAX = 8;

    public const CLIENTE_MAX = 100;

    /** Data/hora de conclusao; COALESCE so por seguranca (hoje todo concluido grava talent_enviado_em). */
    private const QUANDO_SQL = 'COALESCE(a.talent_enviado_em, a.atualizado_em)';

    /** Whitelist de ordenacao (chave da URL => expressao SQL); nada vindo da URL entra no SQL. */
    private const ORDEM_SQL = [
        'quando' => self::QUANDO_SQL,
        'placa' => 'a.placa',
        'cliente' => 'a.cliente_nome',
        'tipo' => 'a.tipo',
    ];

    private const SELECT_COLUNAS = 'a.tipo, a.placa, a.cliente_nome, ' . self::QUANDO_SQL . ' AS concluido_em';

    public function __construct(private PDO $pdo)
    {
    }

    public static function ordensValidas(): array
    {
        return array_keys(self::ORDEM_SQL);
    }

    public static function escaparLike(string $texto): string
    {
        return str_replace(['|', '%', '_', '\\'], ['||', '|%', '|_', '|\\'], $texto);
    }

    public static function normalizarPlaca(string $texto): string
    {
        return \Util\Placa::normalizar($texto);
    }

    public static function placaValida(string $texto): bool
    {
        if (preg_match('/\A[A-Za-z0-9 -]{1,20}\z/D', $texto) !== 1) {
            return false;
        }
        $n = self::normalizarPlaca($texto);

        return $n !== '' && strlen($n) <= self::PLACA_MAX;
    }

    /** Texto de cliente ja aparado e com espacos colapsados. */
    public static function textoCliente(string $texto): string
    {
        $colapsado = preg_replace('/\s+/u', ' ', trim($texto));

        return is_string($colapsado) ? $colapsado : '';
    }

    public static function clienteValido(string $texto): bool
    {
        return preg_match('/\A[^\p{C}]{1,' . self::CLIENTE_MAX . '}\z/u', $texto) === 1;
    }

    public static function dataValida(mixed $v): ?string
    {
        if (!is_string($v) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $v) !== 1) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if ($d === false || $d->format('Y-m-d') !== $v) {
            return null;
        }
        $ano = (int) $d->format('Y');

        return ($ano >= 1970 && $ano <= 2100) ? $v : null;
    }

    public static function paginaEfetiva(int $pagina): int
    {
        return max(1, min(self::MAX_PAGINA, $pagina));
    }

    public static function porPaginaEfetivo(int $porPagina): int
    {
        return in_array($porPagina, self::POR_PAGINA_OPCOES, true) ? $porPagina : self::POR_PAGINA_PADRAO;
    }

    /**
     * Normaliza os filtros recebidos. Filtro invalido derruba a consulta inteira (retorno vazio),
     * nunca vira SQL; o controller ja descarta o que for invalido antes de chamar.
     *
     * @return array{validos:array<string,mixed>,invalidos:list<string>}
     */
    public static function normalizarFiltros(array $f): array
    {
        $v = ['de' => null, 'ate' => null, 'tipo' => null, 'placa' => null, 'cliente' => null];
        $invalidos = [];

        foreach (['de', 'ate'] as $chave) {
            $x = $f[$chave] ?? null;
            if ($x === null || $x === '') {
                continue;
            }
            $d = self::dataValida($x);
            if ($d === null) {
                $invalidos[] = $chave;
            } else {
                $v[$chave] = $d;
            }
        }

        $x = $f['tipo'] ?? null;
        if ($x !== null && $x !== '') {
            if (is_string($x) && isset(self::TIPOS[$x])) {
                $v['tipo'] = $x;
            } else {
                $invalidos[] = 'tipo';
            }
        }

        $x = $f['placa'] ?? null;
        if ($x !== null && $x !== '') {
            $texto = is_string($x) ? trim($x) : '';
            if ($texto !== '' && self::placaValida($texto)) {
                $v['placa'] = self::normalizarPlaca($texto);
            } else {
                $invalidos[] = 'placa';
            }
        }

        $x = $f['cliente'] ?? null;
        if ($x !== null && $x !== '') {
            $texto = is_string($x) ? self::textoCliente($x) : '';
            if ($texto !== '' && self::clienteValido($texto)) {
                $v['cliente'] = $texto;
            } else {
                $invalidos[] = 'cliente';
            }
        }

        $ordem = $f['ordem'] ?? null;
        $ordem = is_string($ordem) && isset(self::ORDEM_SQL[$ordem]) ? $ordem : 'quando';
        $dir = $f['dir'] ?? null;
        $dir = is_string($dir) ? strtoupper($dir) : '';
        if ($dir !== 'ASC' && $dir !== 'DESC') {
            $dir = $ordem === 'quando' ? 'DESC' : 'ASC';
        }
        $v['ordem'] = $ordem;
        $v['dir'] = $dir;

        return ['validos' => $v, 'invalidos' => $invalidos];
    }

    private static function diaSeguinte(string $data): string
    {
        return (new DateTimeImmutable($data))->modify('+1 day')->format('Y-m-d');
    }

    /** @return array{where:string,binds:array<string,array{0:mixed,1:int}>,ordem:string,dir:string}|null */
    private function montarWhere(array $filtros): ?array
    {
        $n = self::normalizarFiltros($filtros);
        if ($n['invalidos'] !== []) {
            return null;
        }
        $f = $n['validos'];

        $cond = ["a.status = 'concluido'"];
        $binds = [];

        if ($f['de'] !== null) {
            $cond[] = self::QUANDO_SQL . ' >= :de';
            $binds['de'] = [$f['de'] . ' 00:00:00', PDO::PARAM_STR];
        }
        if ($f['ate'] !== null) {
            $cond[] = self::QUANDO_SQL . ' < :ate';
            $binds['ate'] = [self::diaSeguinte($f['ate']) . ' 00:00:00', PDO::PARAM_STR];
        }
        if ($f['tipo'] !== null) {
            $cond[] = 'a.tipo = :tipo';
            $binds['tipo'] = [$f['tipo'], PDO::PARAM_STR];
        }
        if ($f['placa'] !== null) {
            $cond[] = "REPLACE(REPLACE(UPPER(a.placa), '-', ''), ' ', '') LIKE :placa ESCAPE '|'";
            $binds['placa'] = ['%' . self::escaparLike($f['placa']) . '%', PDO::PARAM_STR];
        }
        if ($f['cliente'] !== null) {
            $cond[] = "a.cliente_nome COLLATE utf8mb4_unicode_ci LIKE :cliente ESCAPE '|'";
            $binds['cliente'] = ['%' . self::escaparLike($f['cliente']) . '%', PDO::PARAM_STR];
        }

        return ['where' => implode(' AND ', $cond), 'binds' => $binds, 'ordem' => $f['ordem'], 'dir' => $f['dir']];
    }

    private function ordenarPor(array $m): string
    {
        return self::ORDEM_SQL[$m['ordem']] . ' ' . ($m['dir'] === 'ASC' ? 'ASC' : 'DESC') . ', a.id_atendimento DESC';
    }

    private function vincular(\PDOStatement $stmt, array $binds): void
    {
        foreach ($binds as $nome => [$valor, $tipo]) {
            $stmt->bindValue($nome, $valor, $tipo);
        }
    }

    /**
     * Totais do filtro (cartoes-resumo). Conta no maximo TETO_CONTAGEM + 1 linhas; acima do teto
     * o total vira "mais de N" e a divisao por tipo fica indisponivel (null).
     *
     * @return array{total:int,recebimentos:?int,expedicoes:?int,truncado:bool,rotulo:string}
     */
    public function contar(array $filtros): array
    {
        $m = $this->montarWhere($filtros);
        if ($m === null) {
            return ['total' => 0, 'recebimentos' => 0, 'expedicoes' => 0, 'truncado' => false, 'rotulo' => '0'];
        }
        $sql = "SELECT COUNT(*) AS total, COALESCE(SUM(t.tipo = 'recebimento'), 0) AS rec, COALESCE(SUM(t.tipo = 'expedicao'), 0) AS exp_"
            . ' FROM (SELECT a.tipo FROM tb_atendimento a WHERE ' . $m['where'] . ' LIMIT :teto) t';
        $stmt = $this->pdo->prepare($sql);
        $this->vincular($stmt, $m['binds']);
        $stmt->bindValue('teto', self::TETO_CONTAGEM + 1, PDO::PARAM_INT);
        $stmt->execute();
        $l = $stmt->fetch(PDO::FETCH_ASSOC);
        $total = (int) ($l['total'] ?? 0);

        if ($total > self::TETO_CONTAGEM) {
            return ['total' => self::TETO_CONTAGEM, 'recebimentos' => null, 'expedicoes' => null, 'truncado' => true, 'rotulo' => 'mais de ' . number_format(self::TETO_CONTAGEM, 0, ',', '.')];
        }

        return ['total' => $total, 'recebimentos' => (int) ($l['rec'] ?? 0), 'expedicoes' => (int) ($l['exp_'] ?? 0), 'truncado' => false, 'rotulo' => number_format($total, 0, ',', '.')];
    }

    /** @return list<array{tipo:string,placa:?string,cliente_nome:?string,concluido_em:string}> */
    public function listar(array $filtros, int $pagina, int $porPagina): array
    {
        $m = $this->montarWhere($filtros);
        if ($m === null) {
            return [];
        }
        $pagina = self::paginaEfetiva($pagina);
        $porPagina = self::porPaginaEfetivo($porPagina);

        $sql = 'SELECT ' . self::SELECT_COLUNAS . ' FROM tb_atendimento a WHERE ' . $m['where']
            . ' ORDER BY ' . $this->ordenarPor($m)
            . ' LIMIT :limite OFFSET :deslocamento';
        $stmt = $this->pdo->prepare($sql);
        $this->vincular($stmt, $m['binds']);
        $stmt->bindValue('limite', $porPagina, PDO::PARAM_INT);
        $stmt->bindValue('deslocamento', ($pagina - 1) * $porPagina, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Leitura em fluxo para o CSV: cursor sem buffer (uma linha por vez na memoria do PHP),
     * no maximo TETO_CSV linhas. Devolve true se havia mais linhas que o teto (truncado).
     * Nenhuma outra consulta pode usar esta conexao enquanto o cursor estiver aberto.
     *
     * @param callable(array):void $porLinha
     */
    public function exportar(array $filtros, callable $porLinha, int $teto = self::TETO_CSV): bool
    {
        $m = $this->montarWhere($filtros);
        if ($m === null) {
            return false;
        }
        $sql = 'SELECT ' . self::SELECT_COLUNAS . ' FROM tb_atendimento a WHERE ' . $m['where']
            . ' ORDER BY ' . $this->ordenarPor($m)
            . ' LIMIT :limite';
        // o atributo precisa estar na CONEXAO (como statement ele e ignorado com prepares emulados)
        $bufferAnterior = $this->pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        try {
            $stmt = $this->pdo->prepare($sql);
            $this->vincular($stmt, $m['binds']);
            $stmt->bindValue('limite', $teto + 1, PDO::PARAM_INT);
            $stmt->execute();

            $n = 0;
            $truncado = false;
            while (($linha = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if ($n >= $teto) {
                    $truncado = true;
                    break;
                }
                $porLinha($linha);
                $n++;
            }
            $stmt->closeCursor();
        } finally {
            $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, (bool) $bufferAnterior);
        }

        return $truncado;
    }
}
