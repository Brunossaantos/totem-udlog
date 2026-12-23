<?php
?>
<?php if ($erroCarga): ?>
<div class="gestao-estado gestao-estado--erro" id="webservice-erro-carga" role="alert"><?= gestaoIcone('alerta') ?><span>Não foi possível carregar o log de Web Service agora. Tente novamente em instantes.</span></div>
<?php return; endif; ?>
<section class="gestao-painel-webservice" id="webservice-painel">
<div class="gestao-nota-permanente" id="webservice-nota"><?= gestaoIcone('info') ?><p><strong>Log de acesso aos Web Services Talent e SIC.</strong> Cada linha é uma chamada feita pelo totem. As mensagens enviadas e retornadas ficam gravadas <strong>completas, inclusive dados pessoais</strong> (CPF, CNH e nomes), sem máscara. Só administradores veem esta tela e os registros <strong>não são apagados</strong>. Dos anexos só aparecem o nome e o tamanho em KB. Chamadas anteriores à criação deste log não aparecem.</p></div>
<?php if ($tabelaAusente): ?>
<div class="gestao-estado gestao-estado--aviso" id="webservice-tabela-ausente" role="status"><?= gestaoIcone('alerta') ?><span>O log de Web Service ainda não está disponível neste ambiente. A tabela do banco de dados ainda não foi criada. Avise quem administra o sistema. Nenhuma chamada está sendo registrada até lá.</span></div>
</section>
<?php return; endif; ?>

<form class="gestao-filtros" id="webservice-filtros" method="get" action="/gestao/webservice.php" role="search" aria-label="Filtros do log de Web Service">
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
<div class="gestao-atalhos" id="webservice-atalhos-periodo" role="group" aria-label="Atalhos de período">
<?php foreach ($atalhos as $at): ?>
<a class="gestao-botao gestao-botao--secundario gestao-botao--pequeno<?= $at['ativo'] ? ' gestao-botao--ativo' : '' ?>" id="<?= h($at['id']) ?>" href="<?= h($at['href']) ?>"<?= $at['ativo'] ? ' aria-current="true"' : '' ?>><span><?= h($at['rotulo']) ?></span></a>
<?php endforeach; ?>
</div>
<div class="gestao-campo<?= isset($errosFiltro['servico']) ? ' gestao-campo--erro' : '' ?>">
<label class="gestao-campo__rotulo" for="filtro-servico">Web Service</label>
<select class="gestao-campo__entrada" id="filtro-servico" name="servico"<?= isset($errosFiltro['servico']) ? ' aria-invalid="true" aria-describedby="erro-servico"' : '' ?>>
<option value="">Todos</option>
<?php foreach ($opcoesServico as $valor => $rotulo): ?>
<option value="<?= h($valor) ?>"<?= $filtros['servico'] === $valor ? ' selected' : '' ?>><?= h($rotulo) ?></option>
<?php endforeach; ?>
</select>
<?php if (isset($errosFiltro['servico'])): ?>
<span class="gestao-campo__erro" id="erro-servico" role="alert"><?= gestaoIcone('alerta') ?><span class="gestao-sr">Erro: </span><?= h($errosFiltro['servico']) ?></span>
<?php endif; ?>
</div>
<div class="gestao-campo<?= isset($errosFiltro['status']) ? ' gestao-campo--erro' : '' ?>">
<label class="gestao-campo__rotulo" for="filtro-status">Status</label>
<select class="gestao-campo__entrada" id="filtro-status" name="status"<?= isset($errosFiltro['status']) ? ' aria-invalid="true" aria-describedby="erro-status"' : '' ?>>
<option value="">Todos</option>
<?php foreach ($opcoesStatus as $valor => $rotulo): ?>
<option value="<?= h($valor) ?>"<?= $filtros['status'] === $valor ? ' selected' : '' ?>><?= h($rotulo) ?></option>
<?php endforeach; ?>
</select>
<?php if (isset($errosFiltro['status'])): ?>
<span class="gestao-campo__erro" id="erro-status" role="alert"><?= gestaoIcone('alerta') ?><span class="gestao-sr">Erro: </span><?= h($errosFiltro['status']) ?></span>
<?php endif; ?>
</div>
<div class="gestao-campo<?= isset($errosFiltro['docto']) ? ' gestao-campo--erro' : '' ?>">
<label class="gestao-campo__rotulo" for="filtro-docto">Nr. docto integração</label>
<input class="gestao-campo__entrada" id="filtro-docto" name="docto" type="text" maxlength="60" autocomplete="off" spellcheck="false" value="<?= h($filtros['docto']) ?>"<?= isset($errosFiltro['docto']) ? ' aria-invalid="true" aria-describedby="erro-docto"' : '' ?>>
<?php if (isset($errosFiltro['docto'])): ?>
<span class="gestao-campo__erro" id="erro-docto" role="alert"><?= gestaoIcone('alerta') ?><span class="gestao-sr">Erro: </span><?= h($errosFiltro['docto']) ?></span>
<?php endif; ?>
</div>
<div class="gestao-campo<?= isset($errosFiltro['cnpj']) ? ' gestao-campo--erro' : '' ?>">
<label class="gestao-campo__rotulo" for="filtro-cnpj">CNPJ de acesso</label>
<input class="gestao-campo__entrada" id="filtro-cnpj" name="cnpj" type="text" inputmode="numeric" maxlength="25" autocomplete="off" spellcheck="false" value="<?= h($filtros['cnpj']) ?>"<?= isset($errosFiltro['cnpj']) ? ' aria-invalid="true" aria-describedby="erro-cnpj"' : '' ?>>
<?php if (isset($errosFiltro['cnpj'])): ?>
<span class="gestao-campo__erro" id="erro-cnpj" role="alert"><?= gestaoIcone('alerta') ?><span class="gestao-sr">Erro: </span><?= h($errosFiltro['cnpj']) ?></span>
<?php endif; ?>
</div>
<div class="gestao-campo<?= isset($errosFiltro['atendimento']) ? ' gestao-campo--erro' : '' ?>">
<label class="gestao-campo__rotulo" for="filtro-atendimento">Atendimento (nº)</label>
<input class="gestao-campo__entrada" id="filtro-atendimento" name="atendimento" type="text" inputmode="numeric" maxlength="10" autocomplete="off" spellcheck="false" value="<?= h($filtros['atendimento']) ?>"<?= isset($errosFiltro['atendimento']) ? ' aria-invalid="true" aria-describedby="erro-atendimento"' : '' ?>>
<?php if (isset($errosFiltro['atendimento'])): ?>
<span class="gestao-campo__erro" id="erro-atendimento" role="alert"><?= gestaoIcone('alerta') ?><span class="gestao-sr">Erro: </span><?= h($errosFiltro['atendimento']) ?></span>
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
<?php if ($filtros['ordem'] !== 'inicio' || $filtros['dir'] !== 'desc'): ?>
<input type="hidden" name="ordem" value="<?= h($filtros['ordem']) ?>">
<input type="hidden" name="dir" value="<?= h($filtros['dir']) ?>">
<?php endif; ?>
<div class="gestao-barra-acoes">
<button class="gestao-botao gestao-botao--primario" id="btn-aplicar-filtros" type="submit"><span>Aplicar filtros</span></button>
<a class="gestao-botao gestao-botao--secundario" id="btn-limpar-filtros" href="<?= h($urlLimpar) ?>"><span>Limpar filtros</span></a>
</div>
</form>

<div class="gestao-relatorio__barra" id="webservice-barra">
<p class="gestao-contador" id="webservice-contador" role="status"><?= h($contador) ?></p>
</div>

<?php if ($total === 0): ?>
<div class="gestao-estado gestao-estado--vazio" id="webservice-vazio"><?= gestaoIcone('webservice') ?><span><?= h($mensagemVazio) ?></span><?php if ($temFiltros): ?> <a class="gestao-link" id="webservice-vazio-limpar" href="<?= h($urlLimpar) ?>">Limpar filtros</a><?php endif; ?></div>
<?php else: ?>
<div class="gestao-tabela-wrap gestao-tabela-wrap--webservice" role="region" aria-label="Tabela de chamadas aos Web Services" tabindex="0">
<table class="gestao-tabela gestao-tabela--webservice" id="webservice-tabela">
<caption class="gestao-tabela__legenda">Log de acesso aos Web Services Talent e SIC</caption>
<thead>
<tr>
<th scope="col" class="col-ws-inicio" aria-sort="<?= h($cabecalhos['inicio']['aria']) ?>"><a class="gestao-ordenar" href="<?= h($cabecalhos['inicio']['href']) ?>"><?= h($cabecalhos['inicio']['rotulo']) ?></a></th>
<th scope="col" class="col-ws-fim" aria-sort="<?= h($cabecalhos['fim']['aria']) ?>"><a class="gestao-ordenar" href="<?= h($cabecalhos['fim']['href']) ?>"><?= h($cabecalhos['fim']['rotulo']) ?></a></th>
<th scope="col" class="col-ws-servico" aria-sort="<?= h($cabecalhos['servico']['aria']) ?>"><a class="gestao-ordenar" href="<?= h($cabecalhos['servico']['href']) ?>"><?= h($cabecalhos['servico']['rotulo']) ?></a></th>
<th scope="col" class="col-ws-endpoint">Endpoint</th>
<th scope="col" class="col-ws-docto" aria-sort="<?= h($cabecalhos['docto']['aria']) ?>"><a class="gestao-ordenar" href="<?= h($cabecalhos['docto']['href']) ?>"><?= h($cabecalhos['docto']['rotulo']) ?></a></th>
<th scope="col" class="col-ws-item">Item</th>
<th scope="col" class="col-ws-cnpj">CNPJ acesso</th>
<th scope="col" class="col-ws-status" aria-sort="<?= h($cabecalhos['status']['aria']) ?>"><a class="gestao-ordenar" href="<?= h($cabecalhos['status']['href']) ?>"><?= h($cabecalhos['status']['rotulo']) ?></a></th>
<th scope="col" class="col-ws-acao col-detalhe">Mensagens</th>
</tr>
</thead>
<tbody>
<?php
$iconeStatus = ['sucesso' => 'ok', 'erro' => 'erro', 'indeterminado' => 'alerta'];
foreach ($itens as $i):
?>
<tr class="gestao-tabela__linha" data-id="<?= (int) $i['id'] ?>" data-servico="<?= h($i['servico_slug']) ?>" data-status="<?= h($i['status_slug']) ?>">
<td class="col-ws-inicio"><?php if ($i['inicio']['iso'] !== ''): ?><time datetime="<?= h($i['inicio']['iso']) ?>"><span class="gestao-ws-data"><?= h($i['inicio']['data']) ?></span> <span class="gestao-ws-hora"><?= h($i['inicio']['hora']) ?></span></time><?php else: ?><?= h($i['inicio']['data']) ?><?php endif; ?></td>
<td class="col-ws-fim"><?php if ($i['fim']['iso'] !== ''): ?><time datetime="<?= h($i['fim']['iso']) ?>"><span class="gestao-ws-data"><?= h($i['fim']['data']) ?></span> <span class="gestao-ws-hora"><?= h($i['fim']['hora']) ?></span></time><span class="gestao-celula-sec gestao-ws-duracao"><?= h($i['duracao']) ?></span><?php else: ?><?= h($i['fim']['data']) ?><?php endif; ?></td>
<td class="col-ws-servico"><span class="gestao-selo gestao-selo--ws-<?= h($i['servico_slug']) ?>"><span><?= h($i['servico_rotulo']) ?></span></span></td>
<td class="col-ws-endpoint"><code class="gestao-ws-codigo"><?= h($i['endpoint']) ?></code></td>
<td class="col-ws-docto"><?php if ($i['docto'] !== ''): ?><span class="gestao-celula-principal"><?= h($i['docto']) ?></span><?php else: ?><span class="gestao-celula-sec">Não informado</span><?php endif; ?></td>
<td class="col-ws-item"><?= (int) $i['item'] ?></td>
<td class="col-ws-cnpj"><?php if ($i['cnpj'] !== ''): ?><?= gestaoCnpj($i['cnpj']) ?><?php else: ?><span class="gestao-celula-sec">—</span><?php endif; ?></td>
<td class="col-ws-status"><span class="gestao-ws-status gestao-ws-status--<?= h($i['status_slug']) ?>"><?= gestaoIcone($iconeStatus[$i['status_slug']] ?? 'info') ?><span><?= h($i['status_rotulo']) ?></span></span><?php if ($i['http'] !== null): ?><span class="gestao-celula-sec gestao-ws-http">HTTP <?= (int) $i['http'] ?></span><?php endif; ?></td>
<td class="col-ws-acao col-detalhe"><a class="gestao-botao gestao-botao--secundario gestao-botao--pequeno" data-chamada-id="<?= (int) $i['id'] ?>" href="<?= h($i['href']) ?>"><span>Visualizar</span><span class="gestao-sr"> mensagens da chamada <?= h($i['servico_rotulo']) ?> de <?= h($i['inicio']['data'] . ' ' . $i['inicio']['hora']) ?></span></a></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<nav class="gestao-paginacao" id="webservice-paginacao" aria-label="Paginação">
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
