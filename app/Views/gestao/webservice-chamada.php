<?php
?>
<?php if ($erroCarga): ?>
<div class="gestao-estado gestao-estado--erro" id="chamada-erro-carga" role="alert"><?= gestaoIcone('alerta') ?><span>Não foi possível carregar a chamada agora. Tente novamente em instantes.</span></div>
<p><a class="gestao-botao gestao-botao--secundario" id="chamada-voltar" href="<?= h($urlVoltar) ?>"><span>Voltar para a lista</span></a></p>
<?php return; endif; ?>
<?php if ($tabelaAusente): ?>
<div class="gestao-estado gestao-estado--aviso" id="chamada-tabela-ausente" role="status"><?= gestaoIcone('alerta') ?><span>O log de Web Service ainda não está disponível neste ambiente. A tabela do banco de dados ainda não foi criada. Avise quem administra o sistema.</span></div>
<p><a class="gestao-botao gestao-botao--secundario" id="chamada-voltar" href="<?= h($urlVoltar) ?>"><span>Voltar para a lista</span></a></p>
<?php return; endif; ?>
<?php if ($registro === null): ?>
<div class="gestao-estado gestao-estado--vazio" id="chamada-nao-encontrada" role="alert"><?= gestaoIcone('alerta') ?><span>Chamada não encontrada.</span></div>
<p><a class="gestao-botao gestao-botao--secundario" id="chamada-voltar" href="<?= h($urlVoltar) ?>"><span>Voltar para a lista</span></a></p>
<?php return; endif; ?>
<?php
$iconeStatus = ['sucesso' => 'ok', 'erro' => 'erro', 'indeterminado' => 'alerta'];
?>
<div class="gestao-barra-acoes">
<a class="gestao-botao gestao-botao--secundario" id="chamada-voltar" href="<?= h($urlVoltar) ?>"><span>Voltar para a lista</span></a>
</div>
<section class="gestao-cartao gestao-cartao--chamada" id="chamada-detalhe" data-id-chamada="<?= (int) $registro['id'] ?>" data-status="<?= h($registro['situacao_slug']) ?>">
<h2 class="gestao-cartao__titulo">Mensagens da chamada</h2>
<div class="gestao-nota-permanente" id="chamada-nota"><?= gestaoIcone('info') ?><p>Conteúdo completo, com dados pessoais e sem máscara. Dos anexos aparecem só o nome e o tamanho em KB.</p></div>
<dl class="gestao-dados" id="chamada-contexto">
<dt>Serviço</dt><dd id="chamada-servico"><?= h($registro['servico']) ?> <code class="gestao-ws-codigo"><?= h($registro['endpoint']) ?></code></dd>
<dt>Início</dt><dd id="chamada-inicio"><?= h($registro['inicio']) ?></dd>
<dt>Fim</dt><dd id="chamada-fim"><?= h($registro['fim']) ?> <span class="gestao-celula-sec">(duração <?= h($registro['duracao']) ?>)</span></dd>
<dt>Situação</dt><dd id="chamada-situacao"><span class="gestao-ws-status gestao-ws-status--<?= h($registro['situacao_slug']) ?>"><?= gestaoIcone($iconeStatus[$registro['situacao_slug']] ?? 'info') ?><span><?= h($registro['situacao']) ?></span></span><?php if ($registro['http'] !== null): ?> <span class="gestao-celula-sec">HTTP <?= (int) $registro['http'] ?></span><?php endif; ?><?php if ($registro['motivo'] !== null): ?> <span class="gestao-celula-sec"><?= h($registro['motivo']) ?></span><?php endif; ?></dd>
<dt>CNPJ de acesso</dt><dd id="chamada-cnpj"><?= $registro['cnpj'] !== '' ? h($registro['cnpj']) : '—' ?></dd>
<dt>Nr. docto integração</dt><dd id="chamada-docto"><?= $registro['docto'] !== '' ? h($registro['docto']) : 'Não informado' ?></dd>
<dt>Item</dt><dd id="chamada-item"><?= (int) $registro['item'] ?></dd>
<?php if ($registro['id_atendimento'] !== null): ?>
<dt>Atendimento</dt><dd id="chamada-atendimento"><?= (int) $registro['id_atendimento'] ?></dd>
<?php endif; ?>
</dl>
<h3 class="gestao-cartao__subtitulo" id="chamada-enviada-titulo">Mensagem enviada</h3>
<?php if ($registro['enviada_truncada']): ?><p class="gestao-ws-aviso" id="chamada-enviada-truncada"><?= gestaoIcone('alerta') ?><span>Mensagem cortada no limite de armazenamento.</span></p><?php endif; ?>
<pre class="gestao-json" id="chamada-enviada" tabindex="0" aria-labelledby="chamada-enviada-titulo"><?= h($registro['enviada']) ?></pre>
<h3 class="gestao-cartao__subtitulo" id="chamada-retornada-titulo">Mensagem retornada</h3>
<?php if ($registro['retornada_truncada']): ?><p class="gestao-ws-aviso" id="chamada-retornada-truncada"><?= gestaoIcone('alerta') ?><span>Resposta cortada em 64 KB.</span></p><?php endif; ?>
<?php if ($registro['retornada'] === null): ?>
<p class="gestao-ws-sem-resposta" id="chamada-retornada-vazia">Sem resposta<?= $registro['motivo'] !== null ? ' (' . h($registro['motivo']) . ')' : '' ?>.</p>
<?php else: ?>
<pre class="gestao-json" id="chamada-retornada" tabindex="0" aria-labelledby="chamada-retornada-titulo"><?= h($registro['retornada']) ?></pre>
<?php endif; ?>
</section>
