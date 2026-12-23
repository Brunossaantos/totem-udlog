<?php
?>
<?php if ($erroCarga): ?>
<div class="gestao-estado gestao-estado--erro" id="relatorio-erro-carga" role="alert"><?= gestaoIcone('alerta') ?><span>Não foi possível carregar o relatório agora. Tente novamente em instantes.</span></div>
<?php return; endif; ?>
<section class="gestao-painel-relatorio" id="relatorio-painel">
<div class="gestao-nota-permanente" id="relatorio-nota"><?= gestaoIcone('info') ?><p>Atendimentos <strong>concluídos</strong> no totem (check-in feito), de Recebimento e de Expedição. Atendimentos cancelados, bloqueados ou ainda em andamento não aparecem. A data e a hora são as da conclusão.</p></div>

<div class="gestao-resumo" id="relatorio-resumo" role="group" aria-label="Resumo do filtro atual">
<div class="gestao-resumo__cartao gestao-resumo__cartao--total" id="resumo-total">
<span class="gestao-resumo__rotulo"><?= gestaoIcone('atendimentos') ?><span>Total</span></span>
<span class="gestao-resumo__valor" id="resumo-total-valor"><?= h($resumo['total']) ?></span>
</div>
<div class="gestao-resumo__cartao gestao-resumo__cartao--recebimento" id="resumo-recebimentos">
<span class="gestao-resumo__rotulo"><?= gestaoIcone('recebimento') ?><span>Recebimentos</span></span>
<span class="gestao-resumo__valor" id="resumo-recebimentos-valor"><?= h($resumo['recebimentos']) ?></span>
</div>
<div class="gestao-resumo__cartao gestao-resumo__cartao--expedicao" id="resumo-expedicoes">
<span class="gestao-resumo__rotulo"><?= gestaoIcone('expedicao') ?><span>Expedições</span></span>
<span class="gestao-resumo__valor" id="resumo-expedicoes-valor"><?= h($resumo['expedicoes']) ?></span>
</div>
</div>
<?php if ($resumo['truncado']): ?>
<p class="gestao-relatorio__ajuda" id="resumo-truncado"><?= gestaoIcone('info') ?><span>Há mais registros do que a tela consegue contar. A divisão por tipo só aparece com um período menor ou com um filtro.</span></p>
<?php endif; ?>

<form class="gestao-filtros" id="relatorio-filtros" method="get" action="/gestao/atendimentos.php" role="search" aria-label="Filtros do relatório">
<div class="gestao-campo<?= isset($errosFiltro['de']) ? ' gestao-campo--erro' : '' ?>">
<label class="gestao-campo__rotulo" for="filtro-de">De</label>
<input class="gestao-campo__entrada" id="filtro-de" name="de" type="date" value="<?= h($filtros['de']) ?>"<?= isset($errosFiltro['de']) ? ' aria-invalid="true" aria-describedby="erro-de"' : '' ?>>
<?php if (isset($errosFiltro['de'])): ?>
<span class="gestao-campo__erro" id="erro-de" role="alert"><?= gestaoIcone('alerta') ?><span class="gestao-sr">Erro: </span><?= h($errosFiltro['de']) ?></span>
<?php endif; ?>
</div>
<div class="gestao-campo<?= isset($errosFiltro['ate']) ? ' gestao-campo--erro' : '' ?>">
<label class="gestao-campo__rotulo" for="filtro-ate">Até</label>
<input class="gestao-campo__entrada" id="filtro-ate" name="ate" type="date" value="<?= h($filtros['ate']) ?>"<?= isset($errosFiltro['ate']) ? ' aria-invalid="true" aria-describedby="erro-ate"' : '' ?>>
<?php if (isset($errosFiltro['ate'])): ?>
<span class="gestao-campo__erro" id="erro-ate" role="alert"><?= gestaoIcone('alerta') ?><span class="gestao-sr">Erro: </span><?= h($errosFiltro['ate']) ?></span>
<?php endif; ?>
</div>
<div class="gestao-atalhos" id="relatorio-atalhos-periodo" role="group" aria-label="Atalhos de período">
<?php foreach ($atalhos as $at): ?>
<a class="gestao-botao gestao-botao--secundario gestao-botao--pequeno<?= $at['ativo'] ? ' gestao-botao--ativo' : '' ?>" id="<?= h($at['id']) ?>" href="<?= h($at['href']) ?>"<?= $at['ativo'] ? ' aria-current="true"' : '' ?>><span><?= h($at['rotulo']) ?></span></a>
<?php endforeach; ?>
</div>
<div class="gestao-campo<?= isset($errosFiltro['tipo']) ? ' gestao-campo--erro' : '' ?>">
<label class="gestao-campo__rotulo" for="filtro-tipo">Tipo</label>
<select class="gestao-campo__entrada" id="filtro-tipo" name="tipo"<?= isset($errosFiltro['tipo']) ? ' aria-invalid="true" aria-describedby="erro-tipo"' : '' ?>>
<option value="">Todos</option>
<?php foreach ($opcoesTipo as $valor => $rotulo): ?>
<option value="<?= h($valor) ?>"<?= $filtros['tipo'] === $valor ? ' selected' : '' ?>><?= h($rotulo) ?></option>
<?php endforeach; ?>
</select>
<?php if (isset($errosFiltro['tipo'])): ?>
<span class="gestao-campo__erro" id="erro-tipo" role="alert"><?= gestaoIcone('alerta') ?><span class="gestao-sr">Erro: </span><?= h($errosFiltro['tipo']) ?></span>
<?php endif; ?>
</div>
<div class="gestao-campo<?= isset($errosFiltro['placa']) ? ' gestao-campo--erro' : '' ?>">
<label class="gestao-campo__rotulo" for="filtro-placa">Placa</label>
<input class="gestao-campo__entrada" id="filtro-placa" name="placa" type="text" maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false" value="<?= h($filtros['placa']) ?>"<?= isset($errosFiltro['placa']) ? ' aria-invalid="true" aria-describedby="erro-placa"' : '' ?>>
<?php if (isset($errosFiltro['placa'])): ?>
<span class="gestao-campo__erro" id="erro-placa" role="alert"><?= gestaoIcone('alerta') ?><span class="gestao-sr">Erro: </span><?= h($errosFiltro['placa']) ?></span>
<?php endif; ?>
</div>
<div class="gestao-campo<?= isset($errosFiltro['cliente']) ? ' gestao-campo--erro' : '' ?>">
<label class="gestao-campo__rotulo" for="filtro-cliente">Cliente</label>
<input class="gestao-campo__entrada" id="filtro-cliente" name="cliente" type="text" maxlength="100" autocomplete="off" value="<?= h($filtros['cliente']) ?>"<?= isset($errosFiltro['cliente']) ? ' aria-invalid="true" aria-describedby="erro-cliente"' : '' ?>>
<?php if (isset($errosFiltro['cliente'])): ?>
<span class="gestao-campo__erro" id="erro-cliente" role="alert"><?= gestaoIcone('alerta') ?><span class="gestao-sr">Erro: </span><?= h($errosFiltro['cliente']) ?></span>
<?php endif; ?>
</div>
<div class="gestao-campo">
<label class="gestao-campo__rotulo" for="filtro-por-pagina">Linhas por página</label>
<select class="gestao-campo__entrada" id="filtro-por-pagina" name="por_pagina">
<?php foreach ($opcoesPorPagina as $n): ?>
<option value="<?= (int) $n ?>"<?= (int) $filtros['por_pagina'] === (int) $n ? ' selected' : '' ?>><?= (int) $n ?></option>
<?php endforeach; ?>
</select>
</div>
<?php if ($filtros['ordem'] !== 'quando' || $filtros['dir'] !== 'desc'): ?>
<input type="hidden" name="ordem" value="<?= h($filtros['ordem']) ?>">
<input type="hidden" name="dir" value="<?= h($filtros['dir']) ?>">
<?php endif; ?>
<div class="gestao-barra-acoes">
<button class="gestao-botao gestao-botao--primario" id="btn-aplicar-filtros" type="submit"><span>Aplicar filtros</span></button>
<a class="gestao-botao gestao-botao--secundario" id="btn-limpar-filtros" href="<?= h($urlLimpar) ?>"><span>Limpar filtros</span></a>
</div>
</form>

<div class="gestao-relatorio__barra" id="relatorio-barra">
<p class="gestao-contador" id="relatorio-contador" role="status"><?= h($contador) ?></p>
<?php if ($total > 0): ?>
<div class="gestao-relatorio__exportar">
<a class="gestao-botao gestao-botao--secundario" id="btn-exportar-csv" href="<?= h($urlExportar) ?>"><?= gestaoIcone('baixar') ?><span>Exportar CSV</span></a>
<span class="gestao-relatorio__ajuda" id="exportar-ajuda">Mesmos filtros e mesma ordem da tela, até <?= h($tetoCsvRotulo) ?> linhas.</span>
</div>
<?php endif; ?>
</div>

<?php if ($total === 0): ?>
<div class="gestao-estado gestao-estado--vazio" id="relatorio-vazio"><?= gestaoIcone('atendimentos') ?><span><?= h($mensagemVazio) ?></span><?php if ($temFiltros): ?> <a class="gestao-link" id="relatorio-vazio-limpar" href="<?= h($urlLimpar) ?>">Limpar filtros</a><?php endif; ?></div>
<?php else: ?>
<div class="gestao-tabela-wrap gestao-tabela-wrap--relatorio" role="region" aria-label="Tabela de atendimentos concluídos" tabindex="0">
<table class="gestao-tabela gestao-tabela--relatorio" id="relatorio-tabela">
<caption class="gestao-tabela__legenda">Atendimentos concluídos no totem</caption>
<thead>
<tr>
<?php foreach (['quando' => 'col-rel-quando', 'placa' => 'col-rel-placa', 'cliente' => 'col-rel-cliente', 'tipo' => 'col-rel-tipo'] as $chave => $classe): ?>
<th scope="col" class="<?= $classe ?>" aria-sort="<?= h($cabecalhos[$chave]['aria']) ?>"><a class="gestao-ordenar" href="<?= h($cabecalhos[$chave]['href']) ?>"><?= h($cabecalhos[$chave]['rotulo']) ?></a></th>
<?php endforeach; ?>
</tr>
</thead>
<tbody>
<?php foreach ($itens as $i): ?>
<tr class="gestao-tabela__linha" data-tipo="<?= h($i['tipo_slug']) ?>">
<td class="col-rel-quando"><?= gestaoData($i['quando']) ?></td>
<td class="col-rel-placa"><?php if ($i['placa'] !== ''): ?><span class="gestao-placa"><?= h($i['placa']) ?></span><?php else: ?><span class="gestao-celula-sec">Não informada</span><?php endif; ?></td>
<td class="col-rel-cliente"><?php if ($i['cliente'] !== ''): ?><span class="gestao-celula-principal"><?= h($i['cliente']) ?></span><?php else: ?><span class="gestao-celula-sec">Não informado</span><?php endif; ?></td>
<td class="col-rel-tipo"><span class="gestao-selo gestao-selo--<?= h($i['tipo_slug']) ?>"><?= gestaoIcone($i['tipo_slug'] === 'recebimento' ? 'recebimento' : 'expedicao') ?><span><?= h($i['tipo_rotulo']) ?></span></span></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<nav class="gestao-paginacao" id="relatorio-paginacao" aria-label="Paginação">
<?php if ($urlAnterior !== null): ?>
<a class="gestao-botao gestao-botao--secundario" id="pag-anterior" href="<?= h($urlAnterior) ?>" rel="prev"><span>Anterior</span></a>
<?php else: ?>
<span class="gestao-botao gestao-botao--secundario gestao-botao--desabilitado" id="pag-anterior" aria-disabled="true"><span>Anterior</span></span>
<?php endif; ?>
<span class="gestao-paginacao__posicao" id="pag-posicao">Página <?= (int) $pagina ?> de <?= (int) $paginas ?></span>
<?php if ($urlProxima !== null): ?>
<a class="gestao-botao gestao-botao--secundario" id="pag-proxima" href="<?= h($urlProxima) ?>" rel="next"><span>Próxima</span></a>
<?php else: ?>
<span class="gestao-botao gestao-botao--secundario gestao-botao--desabilitado" id="pag-proxima" aria-disabled="true"><span>Próxima</span></span>
<?php endif; ?>
</nav>
<?php endif; ?>
</section>
