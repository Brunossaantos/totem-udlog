<?php

namespace Util;

final class LogCatalogo
{
    public const NIVEIS = ['INFO', 'AVISO', 'ERRO'];

    public const ORIGENS = ['API', 'RECEBIMENTO', 'EXPEDICAO', 'CRON', 'GESTAO'];

    public const JANELA_PADRAO = 300;

    public const CHAVES_GERAIS = ['id_atendimento', 'id_totem', 'tipo', 'excecao', 'http'];

    public const MOTIVOS = [
        'https_obrigatorio', 'indisponivel', 'muitas_tentativas', 'nao_autorizado',
        'arquivo_muito_grande', 'corpo_invalido', 'dados_invalidos', 'pdf_invalido',
        'metodo_nao_permitido', 'auditoria_indisponivel', 'erro_banco', 'timeout',
        'falha_inesperada', 'config_ausente', 'config_invalida', 'lock_ocupado',
        'categoria_desconhecida', 'chave_desconhecida', 'valor_invalido',
        'categoria_interna', 'teto_diario', 'teto_total', 'teto_categoria',
        'baixa_pendente', 'pendencia_nao_registrada',
        'caminho_invalido', 'tamanho_invalido', 'nao_e_pdf', 'sha256_divergente',
        'leitura_falhou', 'prefixo_cnpj_divergente',
    ];

    public const CATEGORIAS_ERRO_TALENT = [
        'erro_validacao', 'erro_autenticacao', 'nao_encontrado', 'conflito',
        'erro_servidor', 'timeout', 'erro_indeterminado', 'erro_conexao',
        'erro_http', 'resposta_ilegivel', 'erro_montagem_payload',
    ];

    public const CATEGORIAS_ERRO_SIC = [
        'erro_validacao', 'erro_autenticacao', 'nao_encontrado', 'conflito', 'regra_negocio',
        'erro_servidor', 'timeout', 'erro_indeterminado', 'erro_conexao', 'erro_http',
        'resposta_ilegivel', 'config_ausente', 'excecao',
        'sem_nrcnh', 'placa_invalida', 'dados_obrigatorios', 'payload_invalido',
    ];

    public const CODIGOS_SIC = [
        'CORPO_VAZIO', 'JSON_INVALIDO', 'TIPO_INVALIDO', 'PLACA_INVALIDA', 'CNPJ_INVALIDO',
        'MOTORISTA_INVALIDO', 'NAO_AUTORIZADO', 'PRE_ENTRADA_NAO_ENCONTRADA', 'PRE_ENTRADA_AMBIGUA',
        'UPDATE_NAO_APLICADO', 'CLIENTE_NAO_CADASTRADO', 'METODO', 'BANCO_INDISPONIVEL',
        'ERRO_INTERNO', 'NAO_CONFIGURADO',
    ];

    public const CODIGOS_SIC_LOG = [
        'corpo_vazio', 'json_invalido', 'tipo_invalido', 'placa_invalida', 'cnpj_invalido',
        'motorista_invalido', 'nao_autorizado', 'pre_entrada_nao_encontrada', 'pre_entrada_ambigua',
        'update_nao_aplicado', 'cliente_nao_cadastrado', 'metodo', 'banco_indisponivel',
        'erro_interno', 'nao_configurado',
    ];

    public const MOTIVOS_DOCUMENTO = [
        'crlv_vencido', 'crlv_exercicio_futuro', 'placa_reboque_igual_cavalo', 'placa_divergente',
        'cnh_vencida', 'leitura_failed', 'vio_result_ausente', 'qr_type_inesperado',
        'paginas_divergentes', 'excecao_avaliacao', 'placeholder', 'placa_invalida',
        'uf_invalida', 'exercicio_invalido', 'tipo_invalido_campo', 'campos_cnh_invalidos',
        'persistencia_nao_vigente', 'motivo_indisponivel',
    ];

    public const DOCUMENTOS = ['cnh', 'crlv', 'crlv_reboque'];

    public const FLUXOS_DOCUMENTO = ['qr', 'manual', 'confirmacao'];

    public const ETAPAS = [
        'placa', 'dados_encontrados', 'cliente', 'digitalizacao_notas', 'balcao_portaria',
        'exp_cnh', 'exp_crlv', 'exp_crlv_reboque', 'exp_aguarde_documentos', 'exp_confirmacao',
        'rec_cnh', 'rec_crlv', 'rec_crlv_reboque', 'rec_aguarde_documentos', 'rec_confirmacao',
        'outra',
    ];

    public const ENCERRADO_POR = [
        'motorista', 'inatividade', 'guiche_crlv', 'abandono_24h',
        'talent_sem_registro', 'excesso_notas', 'voltar_inicio', 'reconciliado_iniciar', 'nao_informado',
    ];

    public const JOBS = [
        'abandonar_atendimentos', 'limpar_notas_quarentena', 'limpar_anexos_oc',
        'limpar_rate_limit_ocr', 'limpar_logs_gestao', 'inativar_ordens_antigas',
    ];

    public const DOMINIO = [
        'motivo' => ['enum', self::MOTIVOS],
        'categoria_erro' => ['enum', self::CATEGORIAS_ERRO_TALENT],
        'categoria_erro_sic' => ['enum', self::CATEGORIAS_ERRO_SIC],
        'codigo_sic' => ['enum', self::CODIGOS_SIC_LOG],
        'documento' => ['enum', self::DOCUMENTOS],
        'fluxo' => ['enum', self::FLUXOS_DOCUMENTO],
        'tentativa' => ['int', 1, 999],
        'motivo_codigo' => ['enum', self::MOTIVOS_DOCUMENTO],
        'exercicio_informado' => ['int', 0, 32767],
        'exercicio_atual' => ['int', 0, 9999],
        'final_digito' => ['int', 0, 9],
        'etapa' => ['enum', self::ETAPAS],
        'encerrado_por' => ['enum', self::ENCERRADO_POR],
        'ultimo_documento' => ['enum', self::DOCUMENTOS],
        'ultimo_motivo' => ['enum', self::MOTIVOS_DOCUMENTO],
        'job' => ['enum', self::JOBS],
        'logs_apagados' => ['int', 0, 999999999],
        'auditoria_apagados' => ['int', 0, 999999999],
        'lotes' => ['int', 0, 99999],
        'itens' => ['int', 0, 99999],
        'falhas' => ['int', 0, 99999],
    ];

    public const ORDEM_DOMINIO = ['alvo', 'job', 'motivo', 'categoria_erro', 'categoria_erro_sic', 'codigo_sic', 'documento', 'fluxo', 'tentativa', 'motivo_codigo', 'exercicio_informado', 'exercicio_atual', 'final_digito', 'etapa', 'encerrado_por', 'ultimo_documento', 'ultimo_motivo', 'logs_apagados', 'auditoria_apagados', 'lotes', 'itens', 'falhas'];

    public const CATEGORIAS = [
        'totem_nao_autorizado' => [
            'origem' => 'API', 'nivel' => 'AVISO',
            'mensagem' => 'Requisição à API com token de totem informado e inválido.',
            'janela' => 900, 'contexto' => [], 'throttle_escrita' => true,
        ],
        'oc_consulta_falhou' => [
            'origem' => 'EXPEDICAO', 'nivel' => 'ERRO',
            'mensagem' => 'Falha ao consultar a ordem de coleta.',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'excecao', 'http', 'motivo'],
        ],
        'oc_baixa_falhou' => [
            'origem' => 'EXPEDICAO', 'nivel' => 'ERRO',
            'mensagem' => 'Falha ao dar baixa na ordem de coleta.',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'excecao', 'http', 'motivo'],
        ],
        'banco_coletas_indisponivel' => [
            'origem' => 'por_tipo', 'nivel' => 'ERRO',
            'mensagem' => 'Banco de gestão de coletas indisponível.',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'excecao'],
        ],
        'n8n_anexo_recusado' => [
            'origem' => 'API', 'nivel' => 'AVISO',
            'mensagem' => 'Anexo de ordem de coleta recusado pela API.',
            'janela' => 300, 'contexto' => ['http', 'motivo'], 'throttle_escrita' => true,
        ],
        'n8n_anexo_erro' => [
            'origem' => 'API', 'nivel' => 'ERRO',
            'mensagem' => 'Erro ao processar o anexo de ordem de coleta.',
            'janela' => 300, 'contexto' => ['excecao', 'http', 'motivo'],
        ],
        'sic_consulta_recusada' => [
            'origem' => 'API', 'nivel' => 'AVISO',
            'mensagem' => 'Consulta de ordens de coleta do SIC recusada pela API.',
            'janela' => 300, 'contexto' => ['http', 'motivo'], 'throttle_escrita' => true,
        ],
        'sic_consulta_erro' => [
            'origem' => 'API', 'nivel' => 'ERRO',
            'mensagem' => 'Erro ao processar a consulta de ordens de coleta do SIC.',
            'janela' => 300, 'contexto' => ['excecao', 'http', 'motivo'],
        ],
        'talent_erro_reprocessavel' => [
            'origem' => 'por_tipo', 'nivel' => 'ERRO',
            'mensagem' => 'Talent recusou o check-in (erro reprocessável).',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'excecao', 'http', 'categoria_erro'],
        ],
        'talent_indeterminado' => [
            'origem' => 'por_tipo', 'nivel' => 'ERRO',
            'mensagem' => 'Envio ao Talent com resultado indeterminado.',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'excecao', 'http', 'categoria_erro'],
        ],
        'sic_falha' => [
            'origem' => 'por_tipo', 'nivel' => 'ERRO',
            'mensagem' => 'Envio ao SIC não concluído (envio único, sem reenvio).',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'http', 'categoria_erro_sic', 'codigo_sic'],
        ],
        'vio_falha_integracao' => [
            'origem' => 'por_tipo', 'nivel' => 'ERRO',
            'mensagem' => 'Falha na integração de leitura de documento (VIO).',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'excecao', 'http', 'documento', 'motivo'],
        ],
        'vio_erro_interno' => [
            'origem' => 'por_tipo', 'nivel' => 'ERRO',
            'mensagem' => 'Erro interno no processamento de documento (VIO).',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'excecao', 'documento', 'motivo'],
        ],
        'erro_banco_pdo' => [
            'origem' => 'por_tipo', 'nivel' => 'ERRO',
            'mensagem' => 'Falha de banco de dados.',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'excecao'],
        ],
        'erro_tecnico' => [
            'origem' => 'por_tipo', 'nivel' => 'ERRO',
            'mensagem' => 'Erro técnico inesperado.',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'excecao', 'http', 'motivo'],
        ],
        'rate_limit_ocr_excedido' => [
            'origem' => 'RECEBIMENTO', 'nivel' => 'AVISO',
            'mensagem' => 'Limite de leitura de notas excedido pelo totem.',
            'janela' => 600, 'contexto' => ['id_atendimento', 'id_totem'],
        ],
        'etiqueta_pdf_falhou' => [
            'origem' => 'por_tipo', 'nivel' => 'ERRO',
            'mensagem' => 'Falha ao gerar o PDF da etiqueta.',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'excecao'],
        ],
        'etiqueta_config_invalida' => [
            'origem' => 'por_tipo', 'nivel' => 'ERRO',
            'mensagem' => 'Configuração da etiqueta inválida.',
            'janela' => 3600, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'motivo'],
        ],
        'impressao_config_falhou' => [
            'origem' => 'por_tipo', 'nivel' => 'ERRO',
            'mensagem' => 'Falha ao ler a configuração do serviço de impressão.',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'excecao', 'motivo'],
        ],
        'cron_resumo' => [
            'origem' => 'CRON', 'nivel' => 'INFO',
            'mensagem' => 'Rotina agendada concluída.',
            'janela' => 300, 'contexto' => ['job', 'logs_apagados', 'auditoria_apagados', 'lotes', 'itens', 'falhas'],
        ],
        'cron_falhou' => [
            'origem' => 'CRON', 'nivel' => 'ERRO',
            'mensagem' => 'Rotina agendada falhou.',
            'janela' => 300, 'contexto' => ['excecao', 'job', 'motivo', 'logs_apagados', 'auditoria_apagados', 'lotes', 'itens', 'falhas'],
        ],
        'gestao_erro_interno' => [
            'origem' => 'GESTAO', 'nivel' => 'ERRO',
            'mensagem' => 'Erro interno na Gestão Totem.',
            'janela' => 300, 'contexto' => ['excecao', 'http', 'motivo'],
        ],
        'auditoria_falhou' => [
            'origem' => 'GESTAO', 'nivel' => 'ERRO',
            'mensagem' => 'Falha ao gravar a trilha de auditoria.',
            'janela' => 300, 'contexto' => ['excecao'],
        ],
        'documento_reprovado' => [
            'origem' => 'por_tipo', 'nivel' => 'AVISO',
            'mensagem' => 'Documento reprovado na validação.',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'documento', 'fluxo', 'tentativa', 'motivo_codigo', 'exercicio_informado', 'exercicio_atual', 'final_digito'],
        ],
        'documento_reescaneado' => [
            'origem' => 'por_tipo', 'nivel' => 'INFO',
            'mensagem' => 'Novo envio do documento após reprovação.',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'documento', 'fluxo', 'tentativa'],
        ],
        'atendimento_cancelado' => [
            'origem' => 'por_tipo', 'nivel' => 'INFO',
            'mensagem' => 'Atendimento encerrado antes da conclusão.',
            'janela' => 300, 'contexto' => ['id_atendimento', 'id_totem', 'tipo', 'etapa', 'encerrado_por', 'ultimo_documento', 'ultimo_motivo'],
        ],
        'log_parametro_invalido' => [
            'origem' => 'API', 'nivel' => 'AVISO',
            'mensagem' => 'Chamada de log descartada por parâmetro inválido.',
            'janela' => 300, 'contexto' => [], 'interna' => true,
        ],
        'log_suprimido' => [
            'origem' => 'API', 'nivel' => 'AVISO',
            'mensagem' => 'Registros de log suprimidos pelo teto de volume.',
            'janela' => 900, 'contexto' => [], 'interna' => true,
        ],
    ];

    public static function obter(string $categoria): ?array
    {
        return self::CATEGORIAS[$categoria] ?? null;
    }
}
