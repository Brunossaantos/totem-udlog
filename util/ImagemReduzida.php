<?php

namespace Util;

/**
 * Reduz o JPEG de uma nota fiscal SOMENTE para o anexo enviado ao Talent (o arquivo em storage nunca e alterado).
 * Qualquer falha devolve "usar o original" (null); nunca lanca excecao.
 */
class ImagemReduzida
{
    public const ALVO_BYTES = 300 * 1024;
    public const LADO_MAX_PX = 2000;
    public const LADO_PISO_PX = 1600;
    public const QUALIDADES = [80, 70, 60, 50];
    public const PASSO_ESCALA = 0.9;

    private const MARGEM_MEMORIA_BYTES = 8 * 1024 * 1024;
    private const FATOR_MENOR_QUALIDADE = 0.45;

    /**
     * Bytes do JPEG reduzido, ou null = usar o arquivo original como esta.
     *
     * @param array{alvo_bytes?:int,lado_max?:int,lado_piso?:int,qualidades?:int[],passo?:float,id_atendimento?:int,info?:array} $opcoes
     *        `info` (por referencia, opcional) recebe: motivo, encodes, largura, altura, qualidade, bytes.
     */
    public static function reduzir(string $caminho, array &$opcoes = []): ?string
    {
        $alvo = (int) ($opcoes['alvo_bytes'] ?? self::ALVO_BYTES);
        $ladoMax = (int) ($opcoes['lado_max'] ?? self::LADO_MAX_PX);
        $ladoPiso = (int) ($opcoes['lado_piso'] ?? self::LADO_PISO_PX);
        $qualidades = $opcoes['qualidades'] ?? self::QUALIDADES;
        $passo = (float) ($opcoes['passo'] ?? self::PASSO_ESCALA);
        $idAtendimento = (int) ($opcoes['id_atendimento'] ?? 0);
        $info = ['motivo' => null, 'encodes' => 0, 'largura' => null, 'altura' => null, 'qualidade' => null, 'bytes' => null];
        $opcoes['info'] = &$info;

        $src = null;
        try {
            if (!is_file($caminho) || $alvo <= 0 || $ladoMax <= 0 || $ladoPiso <= 0 || !is_array($qualidades) || count($qualidades) === 0 || $passo <= 0 || $passo >= 1) {
                $info['motivo'] = 'arquivo_ou_parametro_invalido';

                return null;
            }
            clearstatcache(true, $caminho);
            $tamanhoOriginal = (int) @filesize($caminho);
            $dim = @getimagesize($caminho);
            if ($dim === false || ($dim[2] ?? 0) !== IMAGETYPE_JPEG || $dim[0] <= 0 || $dim[1] <= 0) {
                $info['motivo'] = 'nao_jpeg';

                return null;
            }
            $sw = (int) $dim[0];
            $sh = (int) $dim[1];
            $maior = max($sw, $sh);

            if ($maior <= $ladoMax && $tamanhoOriginal > 0 && $tamanhoOriginal <= $alvo) {
                $info['motivo'] = 'ja_reduzida';

                return null;
            }
            if (isset($dim['channels']) && (int) $dim['channels'] !== 3 && (int) $dim['channels'] !== 1) {
                $info['motivo'] = 'canais_nao_suportados';

                return null;
            }
            if (!function_exists('imagecreatefromjpeg') || !function_exists('imagejpeg') || !function_exists('imagecopyresampled')) {
                $info['motivo'] = 'gd_indisponivel';

                return null;
            }
            if (!self::memoriaSuficiente($sw, $sh, $tamanhoOriginal)) {
                $info['motivo'] = 'memoria_insuficiente';
                error_log(sprintf('ImagemReduzida: fallback_original id_atendimento=%d categoria=memoria_insuficiente', $idAtendimento));

                return null;
            }

            $src = @imagecreatefromjpeg($caminho);
            if ($src === false) {
                $src = null;
                $info['motivo'] = 'decodificacao_falhou';
                error_log(sprintf('ImagemReduzida: fallback_original id_atendimento=%d categoria=decodificacao_falhou', $idAtendimento));

                return null;
            }

            $piso = min($ladoPiso, $maior);
            $lado = min($ladoMax, $maior);
            $menor = null;
            $encodes = 0;

            while (true) {
                $ultimoNivel = $lado <= $piso;
                $fator = $lado / $maior;
                $w = max(1, (int) round($sw * $fator));
                $h = max(1, (int) round($sh * $fator));
                $img = ($w === $sw && $h === $sh) ? $src : self::redimensionar($src, $sw, $sh, $w, $h);
                if ($img === null) {
                    $info['motivo'] = 'redimensionamento_falhou';
                    error_log(sprintf('ImagemReduzida: fallback_original id_atendimento=%d categoria=redimensionamento_falhou', $idAtendimento));

                    return null;
                }

                $primeiro = true;
                foreach ($qualidades as $q) {
                    $bytes = self::codificar($img, (int) $q);
                    if ($bytes === null) {
                        if ($img !== $src) {
                            imagedestroy($img);
                        }
                        $info['motivo'] = 'codificacao_falhou';
                        error_log(sprintf('ImagemReduzida: fallback_original id_atendimento=%d categoria=codificacao_falhou', $idAtendimento));

                        return null;
                    }
                    $encodes++;
                    $tam = strlen($bytes);
                    if ($tam <= $alvo) {
                        $menor = ['bytes' => $bytes, 'w' => $w, 'h' => $h, 'q' => (int) $q, 'alvo' => true];
                        break 2;
                    }
                    if ($menor === null || $tam < strlen($menor['bytes'])) {
                        $menor = ['bytes' => $bytes, 'w' => $w, 'h' => $h, 'q' => (int) $q, 'alvo' => false];
                    }
                    if ($primeiro && !$ultimoNivel && $tam * self::FATOR_MENOR_QUALIDADE > $alvo) {
                        break;
                    }
                    $primeiro = false;
                    unset($bytes);
                }
                if ($img !== $src) {
                    imagedestroy($img);
                }
                $img = null;
                if ($ultimoNivel) {
                    break;
                }
                $lado = max($piso, (int) round($lado * $passo));
            }

            if (isset($img) && $img !== null && $img !== $src) {
                imagedestroy($img);
            }

            $info['encodes'] = $encodes;
            if ($menor === null) {
                $info['motivo'] = 'sem_resultado';

                return null;
            }
            if ($tamanhoOriginal > 0 && strlen($menor['bytes']) >= $tamanhoOriginal) {
                $info['motivo'] = 'original_menor_ou_igual';

                return null;
            }
            $info['motivo'] = $menor['alvo'] ? 'reduzida' : 'reduzida_acima_do_alvo';
            $info['largura'] = $menor['w'];
            $info['altura'] = $menor['h'];
            $info['qualidade'] = $menor['q'];
            $info['bytes'] = strlen($menor['bytes']);

            return $menor['bytes'];
        } catch (\Throwable $e) {
            $info['motivo'] = 'excecao';
            error_log(sprintf('ImagemReduzida: fallback_original id_atendimento=%d categoria=excecao', $idAtendimento));

            return null;
        } finally {
            if ($src !== null && $src !== false) {
                @imagedestroy($src);
            }
        }
    }

    public static function memoriaSuficiente(int $largura, int $altura, int $tamanhoArquivo, ?int $limiteBytes = null, ?int $usoAtual = null): bool
    {
        $limite = $limiteBytes ?? self::limiteMemoriaBytes();
        if ($limite < 0) {
            return true;
        }
        $uso = $usoAtual ?? memory_get_usage();
        $necessario = ($largura * $altura * 4 * 2) + ($tamanhoArquivo * 2) + self::MARGEM_MEMORIA_BYTES;

        return $uso + $necessario <= $limite;
    }

    public static function limiteMemoriaBytes(): int
    {
        $v = trim((string) ini_get('memory_limit'));
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (int) $v;
        switch (strtolower(substr($v, -1))) {
            case 'g':
                $n *= 1024;
                // no break
            case 'm':
                $n *= 1024;
                // no break
            case 'k':
                $n *= 1024;
        }

        return $n > 0 ? $n : -1;
    }

    private static function redimensionar(\GdImage $origem, int $sw, int $sh, int $tw, int $th): ?\GdImage
    {
        $atual = $origem;
        $cw = $sw;
        $ch = $sh;
        while ($cw / $tw > 2 || $ch / $th > 2) {
            $nw = max($tw, (int) round($cw / 2));
            $nh = max($th, (int) round($ch / 2));
            $prox = self::copiar($atual, $cw, $ch, $nw, $nh);
            if ($atual !== $origem) {
                imagedestroy($atual);
            }
            if ($prox === null) {
                return null;
            }
            $atual = $prox;
            $cw = $nw;
            $ch = $nh;
        }
        $final = self::copiar($atual, $cw, $ch, $tw, $th);
        if ($atual !== $origem) {
            imagedestroy($atual);
        }

        return $final;
    }

    private static function copiar(\GdImage $de, int $dw, int $dh, int $tw, int $th): ?\GdImage
    {
        $novo = @imagecreatetruecolor($tw, $th);
        if ($novo === false) {
            return null;
        }
        if (!@imagecopyresampled($novo, $de, 0, 0, 0, 0, $tw, $th, $dw, $dh)) {
            imagedestroy($novo);

            return null;
        }

        return $novo;
    }

    private static function codificar(\GdImage $img, int $qualidade): ?string
    {
        ob_start();
        $ok = @imagejpeg($img, null, max(1, min(100, $qualidade)));
        $bytes = (string) ob_get_clean();
        if (!$ok || $bytes === '' || substr($bytes, 0, 3) !== "\xFF\xD8\xFF") {
            return null;
        }

        return $bytes;
    }
}
