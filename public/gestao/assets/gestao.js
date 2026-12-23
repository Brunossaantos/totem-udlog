(function () {
    'use strict';

    var SVG_NS = 'http://www.w3.org/2000/svg';
    var CHAVE_SIDEBAR = 'gestao.sidebar';

    function icone(nome) {
        var svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('class', 'gestao-icone');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        var uso = document.createElementNS(SVG_NS, 'use');
        uso.setAttribute('href', '#i-' + nome);
        svg.appendChild(uso);
        return svg;
    }

    function criar(tag, classe, texto) {
        var el = document.createElement(tag);
        if (classe) { el.className = classe; }
        if (texto !== undefined) { el.textContent = texto; }
        return el;
    }

    function lerPreferencia() {
        try { return window.localStorage.getItem(CHAVE_SIDEBAR); } catch (e) { return null; }
    }

    function gravarPreferencia(valor) {
        try { window.localStorage.setItem(CHAVE_SIDEBAR, valor); } catch (e) { }
    }

    function iniciarSidebar() {
        var app = document.getElementById('gestao-app');
        var sidebar = document.getElementById('gestao-sidebar');
        if (!app || !sidebar) { return; }

        var botao = criar('button', 'gestao-recolher');
        botao.type = 'button';
        botao.id = 'gestao-recolher';
        botao.setAttribute('aria-controls', 'gestao-sidebar');
        botao.appendChild(icone('recolher'));
        var rotulo = criar('span', 'gestao-recolher__rotulo', 'Recolher menu');
        botao.appendChild(rotulo);
        sidebar.appendChild(botao);

        function aplicar(recolhida) {
            app.classList.toggle('gestao-app--recolhida', recolhida);
            botao.setAttribute('aria-expanded', recolhida ? 'false' : 'true');
            var texto = recolhida ? 'Expandir menu' : 'Recolher menu';
            rotulo.textContent = texto;
            botao.setAttribute('aria-label', texto);
            botao.title = texto;
            var links = sidebar.querySelectorAll('.gestao-menu__link');
            for (var i = 0; i < links.length; i++) {
                if (recolhida) {
                    links[i].setAttribute('aria-label', links[i].getAttribute('title') || links[i].textContent);
                } else {
                    links[i].removeAttribute('aria-label');
                }
            }
        }

        var pref = lerPreferencia();
        var inicial = pref === 'recolhida' ? true : pref === 'expandida' ? false : window.innerWidth < 1100;
        aplicar(inicial);

        botao.addEventListener('click', function () {
            var agora = !app.classList.contains('gestao-app--recolhida');
            aplicar(agora);
            gravarPreferencia(agora ? 'recolhida' : 'expandida');
        });

        iniciarMenuMovel(app, sidebar);
    }

    function iniciarMenuMovel(app, sidebar) {
        var topo = document.getElementById('gestao-topo');
        if (!topo) { return; }
        var mq = window.matchMedia ? window.matchMedia('(max-width: 767px)') : null;
        document.documentElement.classList.add('gestao-js');

        var abrir = criar('button', 'gestao-botao gestao-botao--secundario gestao-menu-abrir');
        abrir.type = 'button';
        abrir.id = 'gestao-menu-abrir';
        abrir.setAttribute('aria-controls', 'gestao-sidebar');
        abrir.setAttribute('aria-expanded', 'false');
        abrir.setAttribute('aria-label', 'Abrir menu');
        var svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('class', 'gestao-icone');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        svg.setAttribute('viewBox', '0 0 24 24');
        var tracos = document.createElementNS(SVG_NS, 'path');
        tracos.setAttribute('d', 'M3 6h18M3 12h18M3 18h18');
        svg.appendChild(tracos);
        abrir.appendChild(svg);
        abrir.appendChild(criar('span', '', 'Menu'));
        topo.insertBefore(abrir, topo.firstChild);

        var fechar = criar('button', 'gestao-botao gestao-botao--secundario gestao-menu-fechar');
        fechar.type = 'button';
        fechar.id = 'gestao-menu-fechar';
        fechar.appendChild(icone('fechar'));
        fechar.appendChild(criar('span', '', 'Fechar menu'));
        sidebar.insertBefore(fechar, sidebar.firstChild);

        var fundo = criar('div', 'gestao-menu-fundo');
        fundo.id = 'gestao-menu-fundo';
        fundo.setAttribute('aria-hidden', 'true');
        app.appendChild(fundo);

        function definir(aberto, devolverFoco) {
            app.classList.toggle('gestao-app--menu-aberto', aberto);
            document.body.classList.toggle('gestao-menu-travado', aberto);
            abrir.setAttribute('aria-expanded', aberto ? 'true' : 'false');
            abrir.setAttribute('aria-label', aberto ? 'Fechar menu' : 'Abrir menu');
            if (aberto) {
                var atual = sidebar.querySelector('.gestao-menu__link[aria-current]') || sidebar.querySelector('.gestao-menu__link');
                if (atual) { atual.focus(); }
            } else if (devolverFoco) {
                abrir.focus();
            }
        }

        abrir.addEventListener('click', function () { definir(!app.classList.contains('gestao-app--menu-aberto'), true); });
        fechar.addEventListener('click', function () { definir(false, true); });
        fundo.addEventListener('click', function () { definir(false, true); });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && app.classList.contains('gestao-app--menu-aberto') && !document.querySelector('dialog[open]')) {
                definir(false, true);
            }
        });
        if (mq) {
            var aoMudar = function () { if (!mq.matches) { definir(false, false); } };
            if (typeof mq.addEventListener === 'function') { mq.addEventListener('change', aoMudar); }
            else if (typeof mq.addListener === 'function') { mq.addListener(aoMudar); }
        }
        window.addEventListener('pageshow', function () { definir(false, false); });
    }

    function iniciarMostrarSenha() {
        var campos = document.querySelectorAll('input[data-alternar-senha]');
        Array.prototype.forEach.call(campos, function (campo) {
            var rotulo = criar('label', 'gestao-mostrar');
            var caixa = document.createElement('input');
            caixa.type = 'checkbox';
            caixa.setAttribute('aria-controls', campo.id);
            rotulo.appendChild(caixa);
            rotulo.appendChild(criar('span', '', 'Mostrar senha'));
            var erro = document.getElementById('erro-' + campo.id);
            var ancora = erro && erro.parentNode === campo.parentNode ? erro : campo;
            ancora.insertAdjacentElement('afterend', rotulo);
            caixa.addEventListener('change', function () {
                campo.type = caixa.checked ? 'text' : 'password';
            });
        });
        window.addEventListener('pageshow', function () {
            Array.prototype.forEach.call(campos, function (campo) { campo.type = 'password'; });
            var caixas = document.querySelectorAll('.gestao-mostrar input');
            Array.prototype.forEach.call(caixas, function (c) { c.checked = false; });
        });
    }

    function iniciarRequisitos() {
        var campo = document.querySelector('input[data-requisitos]');
        if (!campo) { return; }
        var lista = document.getElementById(campo.getAttribute('data-requisitos'));
        var form = campo.form;
        if (!lista) { return; }
        var login = form ? (form.getAttribute('data-login') || '').toLowerCase() : '';
        var codificador = typeof TextEncoder === 'function' ? new TextEncoder() : null;

        var itens = {};
        Array.prototype.forEach.call(lista.querySelectorAll('[data-requisito]'), function (li) {
            var texto = li.textContent;
            li.textContent = '';
            var estado = criar('span', 'gestao-requisitos__estado', '');
            estado.hidden = true;
            var rotulo = criar('span', '', texto);
            li.appendChild(icone('ponto'));
            li.appendChild(estado);
            li.appendChild(rotulo);
            itens[li.getAttribute('data-requisito')] = { li: li, estado: estado };
        });

        function marcar(chave, atendido) {
            var item = itens[chave];
            if (!item) { return; }
            item.li.classList.toggle('gestao-requisitos__item--ok', atendido === true);
            item.li.classList.toggle('gestao-requisitos__item--falha', atendido === false);
            item.estado.hidden = atendido === null;
            item.estado.textContent = atendido === null ? '' : (atendido ? 'Atendido:' : 'Não atendido:');
            var antigo = item.li.querySelector('svg');
            var novo = icone(atendido === null ? 'ponto' : (atendido ? 'ok' : 'inativo'));
            item.li.replaceChild(novo, antigo);
        }

        function avaliar() {
            var valor = campo.value;
            var vazio = valor.length === 0;
            var bytes = codificador ? codificador.encode(valor).length : valor.length;
            marcar('minimo', vazio ? null : Array.from(valor).length >= 12);
            marcar('maximo', vazio ? null : bytes <= 72);
            marcar('login', vazio ? null : valor.toLowerCase() !== login);
        }
        campo.addEventListener('input', avaliar);
        avaliar();
    }

    var dialogo = null;

    function montarDialogo() {
        var d = document.createElement('dialog');
        d.className = 'gestao-dialogo';
        d.id = 'gestao-dialogo';
        d.setAttribute('aria-labelledby', 'gestao-dialogo-titulo');
        d.setAttribute('aria-describedby', 'gestao-dialogo-texto');

        var corpo = criar('div', 'gestao-dialogo__corpo');
        var titulo = criar('h2', 'gestao-dialogo__titulo');
        titulo.id = 'gestao-dialogo-titulo';
        var texto = criar('p', 'gestao-dialogo__texto');
        texto.id = 'gestao-dialogo-texto';
        var alvo = criar('p', 'gestao-dialogo__alvo');
        var acoes = criar('div', 'gestao-dialogo__acoes');
        var blocoNome = criar('div', 'gestao-campo gestao-dialogo__extra');
        blocoNome.hidden = true;
        var rotuloNome = criar('label', 'gestao-campo__rotulo', 'Para confirmar, digite o nome do totem');
        rotuloNome.setAttribute('for', 'gestao-dialogo-nome');
        var entradaNome = document.createElement('input');
        entradaNome.type = 'text';
        entradaNome.id = 'gestao-dialogo-nome';
        entradaNome.className = 'gestao-campo__entrada';
        entradaNome.maxLength = 100;
        entradaNome.setAttribute('autocomplete', 'off');
        entradaNome.setAttribute('autocapitalize', 'characters');
        entradaNome.setAttribute('spellcheck', 'false');
        entradaNome.setAttribute('aria-describedby', 'gestao-dialogo-nome-estado');
        var estadoNome = criar('p', 'gestao-dialogo__estado');
        estadoNome.id = 'gestao-dialogo-nome-estado';
        estadoNome.setAttribute('role', 'status');
        estadoNome.setAttribute('aria-live', 'polite');
        blocoNome.appendChild(rotuloNome);
        blocoNome.appendChild(entradaNome);
        blocoNome.appendChild(estadoNome);

        var rotuloCaixa = criar('label', 'gestao-dialogo__caixa');
        rotuloCaixa.hidden = true;
        rotuloCaixa.setAttribute('for', 'gestao-dialogo-atendimento');
        var entradaCaixa = document.createElement('input');
        entradaCaixa.type = 'checkbox';
        entradaCaixa.id = 'gestao-dialogo-atendimento';
        var textoCaixa = criar('span', 'gestao-dialogo__caixa-texto');
        rotuloCaixa.appendChild(entradaCaixa);
        rotuloCaixa.appendChild(textoCaixa);

        var cancelar = criar('button', 'gestao-botao gestao-botao--secundario', 'Cancelar');
        cancelar.type = 'button';
        cancelar.id = 'gestao-dialogo-cancelar';
        var confirmar = criar('button', 'gestao-botao gestao-botao--primario');
        confirmar.type = 'button';
        confirmar.id = 'gestao-dialogo-confirmar';
        acoes.appendChild(cancelar);
        acoes.appendChild(confirmar);
        corpo.appendChild(titulo);
        corpo.appendChild(texto);
        corpo.appendChild(alvo);
        corpo.appendChild(blocoNome);
        corpo.appendChild(rotuloCaixa);
        corpo.appendChild(acoes);
        d.appendChild(corpo);
        document.body.appendChild(d);

        var obj = {
            el: d, titulo: titulo, texto: texto, alvo: alvo, cancelar: cancelar, confirmar: confirmar, origem: null,
            blocoNome: blocoNome, entradaNome: entradaNome, estadoNome: estadoNome, nomeEsperado: null,
            rotuloCaixa: rotuloCaixa, entradaCaixa: entradaCaixa, textoCaixa: textoCaixa
        };

        d.addEventListener('keydown', function (e) {
            if (e.key !== 'Tab') { return; }
            var lista = [entradaNome, entradaCaixa, cancelar, confirmar].filter(function (el) {
                return !el.disabled && el.getClientRects().length > 0;
            });
            if (lista.length === 0) { return; }
            var ativo = document.activeElement;
            var dentro = lista.indexOf(ativo) !== -1;
            if (e.shiftKey && (!dentro || ativo === lista[0])) { e.preventDefault(); lista[lista.length - 1].focus(); }
            else if (!e.shiftKey && (!dentro || ativo === lista[lista.length - 1])) { e.preventDefault(); lista[0].focus(); }
        });
        d.addEventListener('click', function (e) { if (e.target === d) { d.close('cancelar'); } });
        cancelar.addEventListener('click', function () { d.close('cancelar'); });
        entradaNome.addEventListener('input', function () { atualizarConfirmacao(obj); });
        entradaCaixa.addEventListener('change', function () { atualizarConfirmacao(obj); });
        d.addEventListener('close', function () {
            if (d.returnValue !== 'confirmar') { limparCamposOrigem(obj); }
        });

        dialogo = obj;
        return dialogo;
    }

    function normalizarNome(valor) {
        return String(valor).replace(/^[ \t]+|[ \t]+$/g, '').toLowerCase();
    }

    function atualizarConfirmacao(d) {
        var liberado = true;
        if (d.nomeEsperado !== null) {
            var digitado = normalizarNome(d.entradaNome.value);
            var confere = digitado !== '' && digitado === normalizarNome(d.nomeEsperado);
            liberado = liberado && confere;
            d.estadoNome.textContent = digitado === '' ? '' : (confere ? 'O nome confere.' : 'O nome ainda não confere.');
        }
        if (!d.rotuloCaixa.hidden) {
            liberado = liberado && d.entradaCaixa.checked;
        }
        d.confirmar.disabled = !liberado;
    }

    function camposDoFormulario(botao) {
        var form = botao.form;
        return {
            nome: form ? form.querySelector('input[name="nome_confirmacao"]') : null,
            caixa: form ? form.querySelector('input[name="confirmar_atendimento"]') : null
        };
    }

    function limparCamposOrigem(d) {
        d.entradaNome.value = '';
        d.entradaCaixa.checked = false;
        if (d.origem) {
            var campos = camposDoFormulario(d.origem);
            if (campos.nome) { campos.nome.value = ''; }
            if (campos.caixa) { campos.caixa.checked = false; }
        }
    }

    function pedirConfirmacao(botao) {
        var d = dialogo || montarDialogo();
        var destrutivo = botao.getAttribute('data-confirmar-destrutivo') === '1';
        d.origem = botao;

        d.titulo.textContent = '';
        if (destrutivo) { d.titulo.appendChild(icone('alerta')); }
        d.titulo.appendChild(document.createTextNode(botao.getAttribute('data-confirmar-titulo') || 'Confirmar'));
        d.texto.textContent = botao.getAttribute('data-confirmar') || '';
        d.alvo.textContent = botao.getAttribute('data-confirmar-alvo') || '';
        d.alvo.hidden = d.alvo.textContent === '';
        d.confirmar.textContent = '';
        if (destrutivo) { d.confirmar.appendChild(icone('alerta')); }
        d.confirmar.appendChild(criar('span', '', botao.getAttribute('data-confirmar-rotulo') || 'Confirmar'));
        d.confirmar.className = 'gestao-botao ' + (destrutivo ? 'gestao-botao--destrutivo-cheio' : 'gestao-botao--primario');
        d.el.classList.toggle('gestao-dialogo--destrutivo', destrutivo);

        var campos = camposDoFormulario(botao);
        d.nomeEsperado = campos.nome ? (botao.getAttribute('data-confirmar-alvo') || '') : null;
        d.blocoNome.hidden = !campos.nome;
        d.entradaNome.value = '';
        d.estadoNome.textContent = '';
        d.rotuloCaixa.hidden = !campos.caixa;
        d.entradaCaixa.checked = false;
        if (campos.caixa) {
            var rotuloOriginal = campos.caixa.closest('label');
            d.textoCaixa.textContent = rotuloOriginal ? rotuloOriginal.textContent.trim() : 'Confirmo.';
        }
        d.confirmar.disabled = false;
        atualizarConfirmacao(d);

        d.confirmar.onclick = function () {
            var origem = d.origem;
            if (d.confirmar.disabled) { return; }
            if (campos.nome) { campos.nome.value = d.entradaNome.value; }
            if (campos.caixa) { campos.caixa.checked = true; }
            d.el.close('confirmar');
            if (origem && origem.form) {
                if (typeof origem.form.requestSubmit === 'function') { origem.form.requestSubmit(origem); }
                else { origem.form.submit(); }
            }
        };
        d.el.returnValue = '';
        d.el.showModal();
        d.cancelar.focus();
    }

    function iniciarConfirmacao() {
        var teste = document.createElement('dialog');
        if (typeof teste.showModal !== 'function') { return; }
        Array.prototype.forEach.call(document.querySelectorAll('.gestao-confirmacao-inline'), function (el) {
            el.classList.add('gestao-confirmacao-inline--oculta');
        });
        document.addEventListener('click', function (e) {
            var alvo = e.target instanceof Element ? e.target.closest('button[data-confirmar]') : null;
            if (!alvo || alvo.disabled) { return; }
            e.preventDefault();
            pedirConfirmacao(alvo);
        });
    }

    function selecionar(el) {
        var sel = window.getSelection();
        var faixa = document.createRange();
        faixa.selectNodeContents(el);
        sel.removeAllRanges();
        sel.addRange(faixa);
    }

    function copiarFallback(el) {
        try {
            selecionar(el);
            return document.execCommand('copy') === true;
        } catch (e) {
            return false;
        }
    }

    function iniciarCopiar() {
        var blocos = document.querySelectorAll('[data-copiar-de]');
        Array.prototype.forEach.call(blocos, function (bloco) {
            var fonte = document.getElementById(bloco.getAttribute('data-copiar-de'));
            if (!fonte) { return; }
            var botao = criar('button', 'gestao-botao gestao-botao--secundario');
            botao.type = 'button';
            var idBotao = bloco.getAttribute('data-copiar-id');
            botao.id = idBotao && /^[a-z][a-z0-9-]{0,40}$/.test(idBotao) ? idBotao : 'btn-copiar-senha';
            var objeto = bloco.getAttribute('data-copiar-objeto') === 'a URL' ? 'a URL' : 'a senha';
            var rotuloAria = bloco.getAttribute('data-copiar-aria');
            if (rotuloAria) { botao.setAttribute('aria-label', rotuloAria); }
            botao.appendChild(icone('copiar'));
            botao.appendChild(criar('span', '', bloco.getAttribute('data-copiar-rotulo') || 'Copiar'));
            Array.prototype.forEach.call(bloco.querySelectorAll('[data-copiar-alternativa]'), function (alt) {
                if (alt.parentNode) { alt.parentNode.removeChild(alt); }
            });
            var status = criar('span', 'gestao-copiar-status');
            status.id = document.getElementById('copiar-status') ? 'copiar-status-' + botao.id : 'copiar-status';
            status.setAttribute('role', 'status');
            status.setAttribute('aria-live', 'polite');
            bloco.appendChild(botao);
            bloco.appendChild(status);

            function resultado(ok) {
                selecionar(fonte);
                status.textContent = ok ? 'Copiado.' : 'Não foi possível copiar. Selecione ' + objeto + ' e use Ctrl+C.';
            }
            botao.addEventListener('click', function () {
                var texto = fonte.textContent;
                if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                    navigator.clipboard.writeText(texto).then(function () { resultado(true); }, function () { resultado(copiarFallback(fonte)); });
                } else {
                    resultado(copiarFallback(fonte));
                }
            });
        });
    }

    function iniciarFlash() {
        var flash = document.getElementById('gestao-flash');
        try {
            var url = new URL(window.location.href);
            if (url.searchParams.has('msg')) {
                url.searchParams.delete('msg');
                window.history.replaceState(null, '', url.pathname + url.search + url.hash);
            }
        } catch (e) { }
        if (!flash) { return; }

        function remover() {
            if (flash.parentNode) { flash.parentNode.removeChild(flash); }
        }
        var fechar = criar('button', 'gestao-flash__fechar');
        fechar.type = 'button';
        fechar.id = 'gestao-flash-fechar';
        fechar.appendChild(icone('fechar'));
        fechar.appendChild(criar('span', '', 'Dispensar'));
        fechar.addEventListener('click', function () {
            remover();
            var principal = document.getElementById('conteudo');
            if (principal) { principal.focus(); }
        });
        flash.appendChild(fechar);

    }

    function iniciarAntiDuploClique() {
        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (!(form instanceof HTMLFormElement) || e.defaultPrevented) { return; }
            if (form.getAttribute('aria-busy') === 'true') {
                e.preventDefault();
                return;
            }
            form.setAttribute('aria-busy', 'true');
            window.setTimeout(function () {
                var botoes = form.querySelectorAll('button:not([type="button"]), input[type="submit"]');
                Array.prototype.forEach.call(botoes, function (b) {
                    if (!b.disabled) {
                        b.disabled = true;
                        b.setAttribute('data-gestao-desabilitado', '1');
                    }
                });
            }, 0);
        });
        window.addEventListener('pageshow', function (e) {
            if (!e.persisted) { return; }
            Array.prototype.forEach.call(document.querySelectorAll('form[aria-busy]'), function (f) { f.removeAttribute('aria-busy'); });
            Array.prototype.forEach.call(document.querySelectorAll('[data-gestao-desabilitado]'), function (b) {
                b.disabled = false;
                b.removeAttribute('data-gestao-desabilitado');
            });
        });
    }

    // ===== Web Service (2026-12-23): modal "Mensagens da chamada" =====
    // O link "Visualizar" ja aponta para a pagina de detalhe (funciona sem JavaScript). Com JavaScript, o clique
    // abre este <dialog> e busca o mesmo registro em JSON (Accept: application/json). Todo texto vindo do servidor
    // entra por textContent (nunca innerHTML): o JSON enviado/retornado contem dados pessoais e texto de terceiros.
    var modalChamada = null;
    var pedidoChamada = 0;
    var abortarChamada = null;

    function montarModalChamada() {
        var d = document.createElement('dialog');
        d.className = 'gestao-dialogo gestao-dialogo--chamada';
        d.id = 'gestao-chamada';
        d.setAttribute('aria-labelledby', 'gestao-chamada-titulo');

        var cab = criar('div', 'gestao-chamada__cab');
        var titulo = criar('h2', 'gestao-chamada__titulo', 'Mensagens da chamada');
        titulo.id = 'gestao-chamada-titulo';
        var fecharCab = criar('button', 'gestao-botao gestao-botao--secundario gestao-botao--pequeno');
        fecharCab.type = 'button';
        fecharCab.id = 'gestao-chamada-fechar-topo';
        fecharCab.setAttribute('aria-label', 'Fechar mensagens da chamada');
        fecharCab.appendChild(icone('fechar'));
        fecharCab.appendChild(criar('span', '', 'Fechar'));
        cab.appendChild(titulo);
        cab.appendChild(fecharCab);

        var corpo = criar('div', 'gestao-chamada__corpo');
        corpo.id = 'gestao-chamada-corpo';
        corpo.tabIndex = -1;

        var rodape = criar('div', 'gestao-chamada__rodape');
        var fechar = criar('button', 'gestao-botao gestao-botao--primario', 'Fechar');
        fechar.type = 'button';
        fechar.id = 'gestao-chamada-fechar';
        rodape.appendChild(fechar);

        d.appendChild(cab);
        d.appendChild(corpo);
        d.appendChild(rodape);
        document.body.appendChild(d);

        var obj = { el: d, corpo: corpo, fechar: fechar, fecharCab: fecharCab, origem: null };
        function fecharModal() { d.close(); }
        fechar.addEventListener('click', fecharModal);
        fecharCab.addEventListener('click', fecharModal);
        d.addEventListener('click', function (e) { if (e.target === d) { d.close(); } });
        d.addEventListener('close', function () {
            pedidoChamada++;
            if (abortarChamada) { try { abortarChamada.abort(); } catch (e) { } abortarChamada = null; }
            if (obj.origem && document.contains(obj.origem)) { obj.origem.focus(); }
            obj.origem = null;
        });
        modalChamada = obj;
        return obj;
    }

    function chipStatus(slug, rotulo) {
        var nomes = { sucesso: 'ok', erro: 'erro', indeterminado: 'alerta' };
        var seguro = nomes[slug] ? slug : 'indeterminado';
        var chip = criar('span', 'gestao-ws-status gestao-ws-status--' + seguro);
        chip.appendChild(icone(nomes[seguro]));
        chip.appendChild(criar('span', '', rotulo));
        return chip;
    }

    function linhaChamada(dl, rotulo, conteudo) {
        dl.appendChild(criar('dt', '', rotulo));
        var dd = document.createElement('dd');
        if (typeof conteudo === 'string') { dd.textContent = conteudo; } else { dd.appendChild(conteudo); }
        dl.appendChild(dd);
    }

    function blocoJson(corpo, rotulo, id, texto, aviso, vazio) {
        var h = criar('h3', 'gestao-chamada__sub', rotulo);
        h.id = id + '-titulo';
        corpo.appendChild(h);
        if (aviso) {
            var av = criar('p', 'gestao-ws-aviso');
            av.appendChild(icone('alerta'));
            av.appendChild(criar('span', '', aviso));
            corpo.appendChild(av);
        }
        if (texto === null) {
            var sem = criar('p', 'gestao-ws-sem-resposta', vazio);
            sem.id = id + '-vazia';
            corpo.appendChild(sem);
            return;
        }
        var pre = criar('pre', 'gestao-json', texto);
        pre.id = id;
        pre.tabIndex = 0;
        pre.setAttribute('aria-labelledby', h.id);
        corpo.appendChild(pre);
    }

    function mostrarChamada(m, dados) {
        var c = m.corpo;
        c.textContent = '';
        var dl = criar('dl', 'gestao-dados');
        dl.id = 'chamada-contexto';
        var servico = criar('span');
        servico.appendChild(document.createTextNode(String(dados.servico || '') + ' '));
        servico.appendChild(criar('code', 'gestao-ws-codigo', String(dados.endpoint || '')));
        linhaChamada(dl, 'Serviço', servico);
        linhaChamada(dl, 'Início', String(dados.inicio || ''));
        linhaChamada(dl, 'Fim', String(dados.fim || '') + ' (duração ' + String(dados.duracao || '') + ')');
        var situacao = criar('span');
        situacao.appendChild(chipStatus(String(dados.situacao_slug || ''), String(dados.situacao || '')));
        var extra = [];
        if (dados.http !== null && dados.http !== undefined) { extra.push('HTTP ' + String(dados.http)); }
        if (dados.motivo) { extra.push(String(dados.motivo)); }
        if (extra.length > 0) { situacao.appendChild(criar('span', 'gestao-celula-sec', extra.join(' - '))); }
        linhaChamada(dl, 'Situação', situacao);
        linhaChamada(dl, 'CNPJ de acesso', dados.cnpj ? String(dados.cnpj) : '—');
        linhaChamada(dl, 'Nr. docto integração', dados.docto ? String(dados.docto) : 'Não informado');
        linhaChamada(dl, 'Item', String(dados.item));
        if (dados.id_atendimento !== null && dados.id_atendimento !== undefined) {
            linhaChamada(dl, 'Atendimento', String(dados.id_atendimento));
        }
        c.appendChild(dl);

        var nota = criar('p', 'gestao-ws-aviso');
        nota.appendChild(icone('info'));
        nota.appendChild(criar('span', '', 'Conteúdo completo, com dados pessoais e sem máscara. Dos anexos aparecem só o nome e o tamanho em KB.'));
        c.appendChild(nota);

        blocoJson(c, 'Mensagem enviada', 'chamada-enviada', String(dados.enviada || ''), dados.enviada_truncada ? 'Mensagem cortada no limite de armazenamento.' : '', '');
        blocoJson(c, 'Mensagem retornada', 'chamada-retornada', dados.retornada === null || dados.retornada === undefined ? null : String(dados.retornada),
            dados.retornada_truncada ? 'Resposta cortada em 64 KB.' : '',
            'Sem resposta' + (dados.motivo ? ' (' + String(dados.motivo) + ')' : '') + '.');
    }

    function mostrarErroChamada(m, texto, href) {
        var c = m.corpo;
        c.textContent = '';
        var p = criar('p', 'gestao-chamada__estado', texto);
        p.id = 'chamada-modal-erro';
        p.setAttribute('role', 'alert');
        c.appendChild(p);
        var a = criar('a', 'gestao-link', 'Abrir a chamada em uma página');
        a.href = href;
        c.appendChild(a);
    }

    function abrirChamada(link) {
        var m = modalChamada || montarModalChamada();
        var href = link.getAttribute('href') || '';
        var meu = ++pedidoChamada;
        if (abortarChamada) { try { abortarChamada.abort(); } catch (e) { } }
        abortarChamada = typeof AbortController === 'function' ? new AbortController() : null;
        m.origem = link;
        m.corpo.textContent = '';
        var carregando = criar('p', 'gestao-chamada__estado', 'Carregando as mensagens...');
        carregando.id = 'chamada-modal-carregando';
        carregando.setAttribute('role', 'status');
        m.corpo.appendChild(carregando);
        if (!m.el.open) { m.el.showModal(); }
        m.fechar.focus();

        var opcoes = { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } };
        if (abortarChamada) { opcoes.signal = abortarChamada.signal; }
        window.fetch(href, opcoes).then(function (resposta) {
            return resposta.json().then(function (json) { return { ok: resposta.ok, json: json }; }, function () { return { ok: false, json: null }; });
        }).then(function (r) {
            if (meu !== pedidoChamada || !m.el.open) { return; }
            if (r.ok && r.json && r.json.sucesso === true && r.json.dados) {
                mostrarChamada(m, r.json.dados);
            } else {
                mostrarErroChamada(m, r.json && r.json.erro ? String(r.json.erro) : 'Não foi possível carregar as mensagens agora.', href);
            }
        }, function () {
            if (meu !== pedidoChamada || !m.el.open) { return; }
            mostrarErroChamada(m, 'Não foi possível carregar as mensagens agora.', href);
        });
    }

    function iniciarChamadas() {
        var teste = document.createElement('dialog');
        if (typeof teste.showModal !== 'function' || typeof window.fetch !== 'function') { return; }
        document.addEventListener('click', function (e) {
            if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) { return; }
            var alvo = e.target instanceof Element ? e.target.closest('a[data-chamada-id]') : null;
            if (!alvo) { return; }
            e.preventDefault();
            abrirChamada(alvo);
        });
    }

    function iniciar() {
        iniciarChamadas();
        iniciarSidebar();
        iniciarMostrarSenha();
        iniciarRequisitos();
        iniciarConfirmacao();
        iniciarCopiar();
        iniciarFlash();
        iniciarAntiDuploClique();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', iniciar);
    } else {
        iniciar();
    }
}());
