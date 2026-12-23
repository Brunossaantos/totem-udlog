<?php

namespace App\Dao;

use DateTimeImmutable;
use PDO;
use PDOException;

/**
 * Leitura de tb_integracao_log para a tela "Web Service" da Gestao (so admin). A escrita e de
 * App\Dao\IntegracaoLogDao. A listagem NUNCA le as colunas das mensagens (so metadados): o corpo so e lido
 * por id em detalhe(), quando o admin abre a chamada.
 *
 * O log guarda os dados completos (sem mascara) por decisao do usuario e nao tem retencao: a tabela cresce
 * sem limite. O custo da listagem e limitado pelo periodo, pelos indices (iniciado_em, servico+iniciado_em,
 * status+iniciado_em, id_atendimento, docto, cnpj), por TETO_CONTAGEM e por MAX_PAGINA.
 */
final class WebServiceLogDao
{
    public const POR_PAGINA_PADRAO = 25;

    public const POR_PAGINA_OPCOES = [25, 50, 100];

    public const TETO_CONTAGEM = 10000;

    public const MAX_PAGINA = 400;

    public const SERVICOS = ['talent' => 'Talent', 'sic' => 'SIC'];

    public const STATUS = ['sucesso' => 'Sucesso', 'erro' => 'Erro', 'indeterminado' => 'Indeterminado'];

    public const DOCTO_MAX = 60;

    /** Whitelist de ordenacao (chave da URL => expressao SQL); nada vindo da URL entra no SQL. */
    private const ORDEM_SQL = [
        'inicio' => 'l.iniciado_em',
        'fim' => 'l.finalizado_em',
        'servico' => 'l.servico',
        'status' => 'l.status',
        'docto' => 'l.nr_docto_integracao',
    ];

    private const SELECT_LISTA = 'l.id_integracao_log, l.servico, l.endpoint, l.id_atendimento, l.nr_docto_integracao, l.item, l.cnpj_acesso,
        l.iniciado_em, l.finalizado_em, l.duracao_ms, l.http_status, l.status';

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

    /** True quando o erro e "tabela inexistente" (migration 026 ainda nao aplicada neste banco). */
    public static function tabelaAusente(\Throwable $e): bool
    {
        return $e instanceof PDOException && ((int) ($e->errorInfo[1] ?? 0) === 1146 || (string) $e->getCode() === '42S02');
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

    /** Docto de busca: ate 60 caracteres, sem controle (o dado e texto livre vindo da OC/nota). */
    public static function doctoValido(string $texto): bool
    {
        return preg_match('/\A[^\p{C}]{1,' . self::DOCTO_MAX . '}\z/u', $texto) === 1;
    }

    /** Aceita CNPJ digitado com ou sem pontuacao; devolve so digitos (1 a 14) ou null. */
    public static function cnpjDigitos(string $texto): ?string
    {
        if (preg_match('/\A[0-9.\/ -]{1,25}\z/D', $texto) !== 1) {
            return null;
        }
        $digitos = preg_replace('/\D/', '', $texto);

        return is_string($digitos) && $digitos !== '' && strlen($digitos) <= 14 ? $digitos : null;
    }

    public static function paginaEfetiva(int $pagina): int
    {
        return max(1, min(self::MAX_PAGINA, $pagina));
    }

    public static function porPaginaEfetivo(int $porPagina): int
    {
        return in_array($porPagina, self::POR_PAGINA_OPCOES, true) ? $porPagina : self::POR_PAGINA_PADRAO;
    }

    private static function diaSeguinte(string $data): string
    {
        return (new DateTimeImmutable($data))->modify('+1 day')->format('Y-m-d');
    }

    /**
     * Filtros ja validados pelo controller; qualquer valor invalido aqui derruba a consulta (retorno vazio),
     * nunca vira SQL.
     *
     * @return array{where:string,binds:array<string,array{0:mixed,1:int}>,ordem:string,dir:string}|null
     */
    private function montarWhere(array $f): ?array
    {
        $cond = ['1 = 1'];
        $binds = [];

        foreach (['de' => '>=', 'ate' => '<'] as $chave => $op) {
            $x = $f[$chave] ?? null;
            if ($x === null || $x === '') {
                continue;
            }
            $d = self::dataValida($x);
            if ($d === null) {
                return null;
            }
            $cond[] = 'l.iniciado_em ' . $op . ' :' . $chave;
            $binds[$chave] = [($chave === 'ate' ? self::diaSeguinte($d) : $d) . ' 00:00:00', PDO::PARAM_STR];
        }

        $x = $f['servico'] ?? null;
        if ($x !== null && $x !== '') {
            if (!is_string($x) || !isset(self::SERVICOS[$x])) {
                return null;
            }
            $cond[] = 'l.servico = :servico';
            $binds['servico'] = [$x, PDO::PARAM_STR];
        }

        $x = $f['status'] ?? null;
        if ($x !== null && $x !== '') {
            if (!is_string($x) || !isset(self::STATUS[$x])) {
                return null;
            }
            $cond[] = 'l.status = :status';
            $binds['status'] = [$x, PDO::PARAM_STR];
        }

        $x = $f['docto'] ?? null;
        if ($x !== null && $x !== '') {
            if (!is_string($x) || !self::doctoValido($x)) {
                return null;
            }
            $cond[] = "l.nr_docto_integracao LIKE :docto ESCAPE '|'";
            $binds['docto'] = [self::escaparLike($x) . '%', PDO::PARAM_STR];
        }

        $x = $f['cnpj'] ?? null;
        if ($x !== null && $x !== '') {
            if (!is_string($x) || preg_match('/\A[0-9]{1,14}\z/D', $x) !== 1) {
                return null;
            }
            $cond[] = "l.cnpj_acesso LIKE :cnpj ESCAPE '|'";
            $binds['cnpj'] = [$x . '%', PDO::PARAM_STR];
        }

        $x = $f['atendimento'] ?? null;
        if ($x !== null && $x !== '') {
            if (!is_int($x) || $x < 1) {
                return null;
            }
            $cond[] = 'l.id_atendimento = :atendimento';
            $binds['atendimento'] = [$x, PDO::PARAM_INT];
        }

        $ordem = $f['ordem'] ?? 'inicio';
        $ordem = is_string($ordem) && isset(self::ORDEM_SQL[$ordem]) ? $ordem : 'inicio';
        $dir = is_string($f['dir'] ?? null) ? strtoupper($f['dir']) : '';
        if ($dir !== 'ASC' && $dir !== 'DESC') {
            $dir = $ordem === 'inicio' || $ordem === 'fim' ? 'DESC' : 'ASC';
        }

        return ['where' => implode(' AND ', $cond), 'binds' => $binds, 'ordem' => $ordem, 'dir' => $dir];
    }

    private function vincular(\PDOStatement $stmt, array $binds): void
    {
        foreach ($binds as $nome => [$valor, $tipo]) {
            $stmt->bindValue($nome, $valor, $tipo);
        }
    }

    /**
     * Conta no maximo TETO_CONTAGEM + 1 linhas. Lanca PDOException (inclusive tabela ausente).
     *
     * @return array{total:int,truncado:bool,rotulo:string}
     */
    public function contar(array $filtros): array
    {
        $m = $this->montarWhere($filtros);
        if ($m === null) {
            return ['total' => 0, 'truncado' => false, 'rotulo' => '0'];
        }
        $sql = 'SELECT COUNT(*) FROM (SELECT 1 FROM tb_integracao_log l WHERE ' . $m['where'] . ' LIMIT :teto) t';
        $stmt = $this->pdo->prepare($sql);
        $this->vincular($stmt, $m['binds']);
        $stmt->bindValue('teto', self::TETO_CONTAGEM + 1, PDO::PARAM_INT);
        $stmt->execute();
        $total = (int) $stmt->fetchColumn();

        if ($total > self::TETO_CONTAGEM) {
            return ['total' => self::TETO_CONTAGEM, 'truncado' => true, 'rotulo' => 'mais de ' . number_format(self::TETO_CONTAGEM, 0, ',', '.')];
        }

        return ['total' => $total, 'truncado' => false, 'rotulo' => number_format($total, 0, ',', '.')];
    }

    /** Linhas so com metadados (nunca as mensagens). */
    public function listar(array $filtros, int $pagina, int $porPagina): array
    {
        $m = $this->montarWhere($filtros);
        if ($m === null) {
            return [];
        }
        $pagina = self::paginaEfetiva($pagina);
        $porPagina = self::porPaginaEfetivo($porPagina);

        $sql = 'SELECT ' . self::SELECT_LISTA . ' FROM tb_integracao_log l WHERE ' . $m['where']
            . ' ORDER BY ' . self::ORDEM_SQL[$m['ordem']] . ' ' . ($m['dir'] === 'ASC' ? 'ASC' : 'DESC') . ', l.id_integracao_log DESC'
            . ' LIMIT :limite OFFSET :deslocamento';
        $stmt = $this->pdo->prepare($sql);
        $this->vincular($stmt, $m['binds']);
        $stmt->bindValue('limite', $porPagina, PDO::PARAM_INT);
        $stmt->bindValue('deslocamento', ($pagina - 1) * $porPagina, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Registro completo (com as mensagens) ou null. */
    public function detalhe(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tb_integracao_log WHERE id_integracao_log = :id');
        $stmt->bindValue('id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $linha = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($linha) ? $linha : null;
    }
}
