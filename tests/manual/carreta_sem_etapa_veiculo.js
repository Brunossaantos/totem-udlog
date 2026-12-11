// Regressao do front sem a etapa "Veiculo" (decisao do usuario): timeline sem "Veiculo", Recebimento e
// Expedicao chamam salvar-veiculo {id_atendimento, possui_carreta}, manual do CRLV da carreta com placa
// obrigatoria enviada em preencher-manual, confirmacao sem select e sem id_tipo_veiculo, alinhamento
// CPF/Validade da CNH e flag desligada. API mockada por servidor HTTP local. Uso: node tests/manual/carreta_sem_etapa_veiculo.js
const http = require('http'), fs = require('fs'), path = require('path'), os = require('os');
let puppeteer;
try { puppeteer = require('puppeteer'); } catch (e) { puppeteer = require(path.join(process.env.APPDATA || os.homedir(), 'npm', 'node_modules', 'puppeteer')); }
const A = path.join(__dirname, '..', '..', 'public', 'totem', 'assets');
const INDEX = `<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/app.css"></head><body data-totem-token="TESTE" data-totem-nome="qa"><div id="app"></div><script type="application/json" id="lgpd-termo-dados">{"versao":"t","hash":"t","texto":"t"}</script><script type="application/json" id="assets-versoes">{}</script><script src="/assets/app.js"></script></body></html>`;

const cfg = { ativo: true, exigeCarreta: true };
const chamadas = [];
const srv = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://x');
    if (u.pathname === '/') { res.setHeader('Content-Type', 'text/html; charset=utf-8'); return res.end(INDEX); }
    if (u.pathname === '/assets/app.js') { res.setHeader('Content-Type', 'text/javascript'); return res.end(fs.readFileSync(A + '/app.js')); }
    if (u.pathname === '/assets/app.css') { res.setHeader('Content-Type', 'text/css'); return res.end(fs.readFileSync(A + '/app.css')); }
    if (u.pathname === '/api/atendimento.php' || u.pathname === '/api/documento.php') {
        let b = '';
        req.on('data', (c) => b += c);
        req.on('end', () => {
            const acao = u.searchParams.get('acao');
            const corpo = JSON.parse(b || '{}');
            chamadas.push({ acao, corpo });
            res.setHeader('Content-Type', 'application/json');
            if (acao === 'tipos-veiculo') {
                return res.end(JSON.stringify({ sucesso: true, dados: cfg.ativo
                    ? { ativo: true, tipos: [{ id: 1, nome: 'Truck', qtd_placas: 1 }], tipos_veiculo_talent: ['Truck'], tipos_reboque_talent: ['Bitrem'] }
                    : { ativo: false, tipos: [] } }));
            }
            if (acao === 'salvar-veiculo') return res.end(JSON.stringify({ sucesso: true, dados: { exige_carreta: cfg.exigeCarreta && corpo.possui_carreta === true } }));
            if (acao === 'preencher-manual') return res.end(JSON.stringify({ sucesso: true, dados: { pode_avancar: true } }));
            if (acao === 'avancar-etapa-documentos') return res.end(JSON.stringify({ sucesso: true, dados: { proxima_tela: 'exp_cnh' } }));
            return res.end(JSON.stringify({ sucesso: true, dados: {} }));
        });
        return;
    }
    res.statusCode = 404; res.end('x');
});

const esp = (ms) => new Promise((r) => setTimeout(r, ms));
let passou = 0, falhou = 0;
const ok = (c, t) => { if (c) passou++; else { falhou++; console.log('FALHA: ' + t); } };
const acoes = () => chamadas.map((c) => c.acao);

(async () => {
    await new Promise((r) => srv.listen(0, '127.0.0.1', r));
    const b = await puppeteer.launch({ executablePath: process.env.CHROME || (fs.existsSync('C:/Program Files/Google/Chrome/Application/chrome.exe') ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : undefined), headless: 'new', args: ['--no-sandbox'] });
    const pg = await b.newPage();
    await pg.setViewport({ width: 768, height: 1366 });
    const erros = [];
    pg.on('pageerror', (e) => erros.push(e.message));
    await pg.goto(`http://127.0.0.1:${srv.address().port}/`);
    await esp(300);

    const fonte = fs.readFileSync(path.join(A, 'app.js'), 'utf8');
    for (const nome of ['telaRecVeiculo', 'avancarVeiculoRec', 'montarVeiculoDados', 'validarVeiculoDados', 'filtrarPlacaCarreta', 'aoMudarTipoVeiculo', 'iniciarVeiculoDados', 'iniciarTipoVeiculoConfirma', 'verificarCarretaDisponivel', 'veiculoUi', 'confirmaTipos', 'confTipoVeiculoId', 'campoPlacaCarreta', 'rec_veiculo', 'state.exp.placaCarreta', 'state.rec.placaCarreta', 'tipoVeiculoTexto', 'tipoReboqueTexto', 'id_tipo_veiculo']) {
        ok(!fonte.includes(nome), `codigo morto removido: ${nome}`);
    }

    const tl = await pg.evaluate(() => {
        iniciarApp();
        const r = {};
        for (const [fluxo, tela, extra] of [['rec', 'rec_cliente', {}], ['rec', 'rec_cnh_qr', { exigeCarreta: true }], ['exp', 'exp_dados', { possuiCarreta: 'sim' }], ['exp', 'exp_cnh_qr', { possuiCarreta: 'nao' }]]) {
            state[fluxo] = Object.assign(fluxo === 'exp' ? estadoExpVazio() : estadoRecVazio(), extra);
            state.tela = tela;
            atualizarTimeline();
            r[fluxo + ':' + tela] = [...document.querySelectorAll('.timeline .rotulo')].map((e) => e.textContent);
        }
        return r;
    });
    for (const k of Object.keys(tl)) ok(!tl[k].includes('Veículo') && tl[k].length >= 6, `timeline ${k} sem item Veículo (${tl[k]})`);
    ok(tl['rec:rec_cliente'].join() === 'Placa,Notas,Cliente,CNH,CRLV,Confirmação,Ajudante,Etiqueta', `timeline rec: ordem (${tl['rec:rec_cliente']})`);
    ok(tl['rec:rec_cnh_qr'].includes('CRLV carreta') && tl['exp:exp_dados'].includes('CRLV carreta') && !tl['exp:exp_cnh_qr'].includes('CRLV carreta'), 'timeline: CRLV carreta so com carreta');

    for (const modo of ['sim', 'nao', 'excede']) {
        chamadas.length = 0; cfg.ativo = true;
        const r = await pg.evaluate(async (modo) => {
            const destinos = [];
            window.ir = (t) => { destinos.push(t); state.tela = t; };
            state.idAtendimento = 7; state.tipo = 'recebimento';
            state.rec = estadoRecVazio();
            state.rec.possuiCarreta = modo === 'sim' ? 'sim' : (modo === 'nao' ? 'nao' : '');
            await irParaDocumentosRec();
            return { destinos, exige: state.rec.exigeCarreta };
        }, modo);
        const sv = chamadas.filter((c) => c.acao === 'salvar-veiculo');
        ok(sv.length === 1 && JSON.stringify(sv[0].corpo) === JSON.stringify({ id_atendimento: 7, possui_carreta: modo === 'sim' }), `rec ${modo}: salvar-veiculo {id_atendimento, possui_carreta} (${JSON.stringify(sv.map((s) => s.corpo))})`);
        ok(r.destinos.join() === 'rec_cnh_qr', `rec ${modo}: vai direto para rec_cnh_qr (${r.destinos})`);
        ok(r.exige === (modo === 'sim'), `rec ${modo}: exigeCarreta vem de exige_carreta (${r.exige})`);
    }
    chamadas.length = 0; cfg.ativo = false;
    const rOff = await pg.evaluate(async () => { const d = []; window.ir = (t) => { d.push(t); }; state.rec = estadoRecVazio(); await irParaDocumentosRec(); return d; });
    ok(!acoes().includes('salvar-veiculo') && rOff.join() === 'rec_cnh_qr', `rec flag off: sem salvar-veiculo, segue rec_cnh_qr (${acoes()})`);
    cfg.ativo = true;

    chamadas.length = 0;
    const modalRec = await pg.evaluate(async () => {
        const destinos = [];
        window.ir = (t) => { destinos.push(t); state.tela = t; };
        state.idAtendimento = 7; state.rec = estadoRecVazio();
        abrirModalPossuiCarreta('rec', () => irParaDocumentosRec());
        document.getElementById('btnPossuiCarretaSim').click();
        await new Promise((r) => setTimeout(r, 400));
        return { destinos, possui: state.rec.possuiCarreta };
    });
    const svm = chamadas.filter((c) => c.acao === 'salvar-veiculo');
    ok(modalRec.possui === 'sim' && svm.length === 1 && svm[0].corpo.possui_carreta === true && modalRec.destinos.join() === 'rec_cnh_qr', 'rec: modal Possui carreta Sim -> salvar-veiculo {possui_carreta:true} -> rec_cnh_qr');

    for (const modo of ['sim', 'nao']) {
        chamadas.length = 0;
        const r = await pg.evaluate(() => {
            window.ir = (t) => { state.tela = t; };
            state.idAtendimento = 9; state.tipo = 'expedicao'; state.tela = 'exp_dados'; state.placa = 'ABC1D23';
            state.exp = estadoExpVazio();
            state.dados = { cliente_nome: 'ACME', cliente_cnpj: '11111111000191', numero: 'OC1', veiculo: 'Truck' };
            document.getElementById('tela').innerHTML = telaDados();
            const rot = [...document.querySelectorAll('#tela label')].map((l) => l.textContent);
            return { rot, selects: document.querySelectorAll('#tela select').length, ids: ['campoTipoVeiculo', 'campoPlacaCarreta', 'campoTipoPlaca1', 'blocoCarreta'].filter((i) => document.getElementById(i)) };
        });
        ok(r.selects === 0 && r.ids.length === 0 && !r.rot.some((t) => /Carreta/.test(t)) && ['Cliente', 'CNPJ', 'Ordem de coleta'].every((t) => r.rot.includes(t)), `exp_dados ${modo}: sem select/Tipo Carreta/Placa Carreta; mantem Cliente, CNPJ, Ordem (${r.rot})`);
            await pg.evaluate(async (modo) => { state.exp.possuiCarreta = modo; await avancarDados(); }, modo);
        const a = acoes();
        const sv = chamadas.find((c) => c.acao === 'salvar-veiculo');
        ok(sv && JSON.stringify(sv.corpo) === JSON.stringify({ id_atendimento: 9, possui_carreta: modo === 'sim' }), `exp ${modo}: salvar-veiculo novo contrato (${JSON.stringify(sv && sv.corpo)})`);
        ok(a.indexOf('salvar-veiculo') < a.indexOf('avancar-etapa-documentos') && a.includes('avancar-etapa-documentos') && !a.includes('tipos-veiculo'), `exp ${modo}: salvar-veiculo antes de avancar-etapa-documentos (${a})`);
        ok(await pg.evaluate(() => state.exp.exigeCarreta) === (modo === 'sim'), `exp ${modo}: exigeCarreta de exige_carreta`);
    }
    chamadas.length = 0;
    await pg.evaluate(async () => { state.exp = estadoExpVazio(); state.exp.possuiCarreta = ''; document.getElementById('tela').innerHTML = telaDados(); await avancarDados(); });
    ok(!acoes().includes('salvar-veiculo') && acoes().includes('avancar-etapa-documentos'), `exp flag off: sem salvar-veiculo, fluxo legado (${acoes()})`);

    cfg.ativo = false;
    for (const fluxo of ['exp', 'rec']) {
        const tela = fluxo === 'exp' ? 'telaExpCrlvReboqueManual' : 'telaRecCrlvReboqueManual';
        const conf = fluxo === 'exp' ? 'expConfirmarCrlvReboqueManual' : 'recConfirmarCrlvReboqueManual';
        const P = fluxo + 'ManualCrlvPlaca';
        const montar = (placa) => pg.evaluate(async (fluxo, tela, conf, P, placa) => {
            window.ir = (t) => { state.tela = t; };
            state.idAtendimento = 5; state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento'; state.placa = 'VEI1A23';
            state[fluxo] = Object.assign(fluxo === 'exp' ? estadoExpVazio() : estadoRecVazio(), { exigeCarreta: true });
            document.getElementById('tela').innerHTML = window[tela]();
            const inicial = document.getElementById(P).value;
            const el = document.getElementById(P);
            const attrs = { max: el.getAttribute('maxlength'), cap: el.getAttribute('autocapitalize'), on: el.getAttribute('oninput') };
            const rot = el.parentElement.querySelector('label').textContent;
            el.value = placa; el.dispatchEvent(new Event('input'));
            const filtrado = el.value;
            document.getElementById(fluxo + 'ManualCrlvExercicio').value = '2026';
            document.getElementById(fluxo + 'ManualCrlvUf').value = 'SP';
            await window[conf]();
            return { inicial, attrs, rot, filtrado };
        }, fluxo, tela, conf, P, placa);
        chamadas.length = 0;
        let m = await montar('');
        ok(m.inicial === '' && m.rot === 'Placa da carreta' && m.attrs.max === '7' && m.attrs.cap === 'characters' && /filtrarPlacaEntrada/.test(m.attrs.on), `${fluxo} manual carreta: campo Placa da carreta vazio, ATTR_PLACA 7 caracteres (${JSON.stringify(m)})`);
        ok(!acoes().includes('preencher-manual'), `${fluxo} manual carreta: placa vazia bloqueia o envio`);
        chamadas.length = 0;
        await montar('ABC12');
        ok(!acoes().includes('preencher-manual'), `${fluxo} manual carreta: placa incompleta bloqueia o envio`);
        chamadas.length = 0;
        m = await montar('abc-1d23!x');
        const pm = chamadas.find((c) => c.acao === 'preencher-manual');
        ok(m.filtrado === 'ABC1D23', `${fluxo} manual carreta: mascara filtra/maiusculiza (${m.filtrado})`);
        ok(pm && pm.corpo.tipo === 'crlv_reboque' && pm.corpo.placa === 'ABC1D23' && pm.corpo.exercicio === '2026' && pm.corpo.uf === 'SP' && pm.corpo.id_atendimento === 5, `${fluxo} manual carreta: payload crlv_reboque com placa (${JSON.stringify(pm && pm.corpo)})`);
        ok(!JSON.stringify(chamadas).includes('VEI1A23'), `${fluxo} manual carreta: placa do veiculo nao vaza para a carreta`);
    }

    cfg.ativo = true;
    const dadosConf = (extra) => Object.assign({ motorista_nome: 'JOAO DA SILVA', motorista_cpf: '12345678909', cnh_validade: '2030-01-01', crlv_ano: '2020', crlv_uf: 'SP', crlv_rntc: '123456789', crlv_tipo_veiculo: 'CAMINHAO', numero: 'OC1', cliente_nome: 'ACME' }, extra);
    for (const fluxo of ['exp', 'rec']) {
        chamadas.length = 0;
        const r = await pg.evaluate(async (fluxo, d) => {
            iniciarApp();
            window.ir = (t) => { state.tela = t; };
            state.idAtendimento = 3; state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento'; state.placa = 'ABC1D23';
            state[fluxo] = fluxo === 'exp' ? estadoExpVazio() : estadoRecVazio();
            state.dados = d;
            state.tela = fluxo + '_confirma'; renderTela();
            const val = (id) => { const e = document.getElementById(id); return e ? e.value : null; };
            const ro = (id) => { const e = document.getElementById(id); return !!e && e.readOnly; };
            const r = {
                selects: document.querySelectorAll('#tela select:not(#confCrlvUf)').length,
                tipoV: val('confVeiculoTipoTalent'), tipoVro: ro('confVeiculoTipoTalent'),
                tipoR: val('confReboqueTipoTalent'), tipoRro: ro('confReboqueTipoTalent'),
                placaR: val('confReboquePlaca'), placaRro: ro('confReboquePlaca'),
                crlvEditavel: !!document.getElementById('confCrlvTipoVeiculo'),
                cartao: [...document.querySelectorAll('.conf-cartao-titulo')].map((e) => e.textContent).join('|'),
                html: document.getElementById('tela').innerHTML,
            };
            await confirmarDados();
            return r;
        }, fluxo, dadosConf({ veiculo_tipo_talent: 'Cavalo Mecânico <b>X</b>', reboque_tipo_talent: 'Fechada/Baú', placa_reboque: 'REB1A23', exige_carreta: '1', id_tipo_veiculo: '4' }));
        const se = chamadas.find((c) => c.acao === 'salvar-etapa');
        ok(r.selects === 0 && r.tipoV === 'Cavalo Mecânico <b>X</b>' && r.tipoVro && r.tipoR === 'Fechada/Baú' && r.tipoRro && r.placaR === 'REB1A23' && r.placaRro, `${fluxo} confirmacao flag on: sem select, tipo veiculo/carreta e placa da carreta somente leitura (${JSON.stringify({ ...r, html: 0 })})`);
        ok(!r.crlvEditavel && /Motorista\|Veículo\|Carreta\|Atendimento/.test(r.cartao) && !/<b>X<\/b>/.test(r.html), `${fluxo} confirmacao flag on: bloco Carreta mantido e texto escapado`);
        ok(se && !('id_tipo_veiculo' in se.corpo.dados) && se.corpo.dados.crlv_tipo_veiculo === 'CAMINHAO' && Object.keys(se.corpo.dados).sort().join() === 'cnh_numero,cnh_validade,crlv_ano,crlv_rntc,crlv_tipo_veiculo,crlv_uf,motorista_cpf,motorista_nome', `${fluxo} confirmacao: payload sem id_tipo_veiculo (${se && Object.keys(se.corpo.dados)})`);

        chamadas.length = 0;
        const off = await pg.evaluate(async (fluxo, d) => {
            state.dados = d; state.tela = fluxo + '_confirma'; renderTela();
            const r = { crlvEditavel: !!document.getElementById('confCrlvTipoVeiculo'), tipoV: !!document.getElementById('confVeiculoTipoTalent'), carreta: !!document.getElementById('confReboquePlaca') };
            document.getElementById('confCrlvTipoVeiculo').value = 'EDITADO';
            await confirmarDados();
            return r;
        }, fluxo, dadosConf({}));
        const se2 = chamadas.find((c) => c.acao === 'salvar-etapa');
        ok(off.crlvEditavel && !off.tipoV && !off.carreta && se2 && se2.corpo.dados.crlv_tipo_veiculo === 'EDITADO' && !('id_tipo_veiculo' in se2.corpo.dados), `${fluxo} confirmacao flag off: Tipo de veiculo do CRLV editavel e legado`);
    }

    for (const vp of [{ width: 768, height: 1366 }, { width: 1152, height: 1920 }, { width: 600, height: 1366 }]) {
        await pg.setViewport(vp);
        await esp(100);
        const V = vp.width;
        const al = await pg.evaluate(() => {
            iniciarApp();
            const topo = (id) => Math.round(document.getElementById(id).getBoundingClientRect().top * 10) / 10;
            const r = {};
            for (const fluxo of ['exp', 'rec']) {
                state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento'; state.placa = 'ABC1D23';
                state[fluxo] = fluxo === 'exp' ? estadoExpVazio() : estadoRecVazio();
                state.dados = { motorista_nome: 'JOAO DA SILVA', motorista_cpf: '12345678909', cnh_validade: '2030-01-01', crlv_ano: '2020', crlv_uf: 'SP', crlv_rntc: '123456789', crlv_tipo_veiculo: 'CAMINHAO', numero: 'OC1', cliente_nome: 'ACME' };
                state.tela = fluxo + '_confirma'; renderTela();
                const lab = document.querySelector('label[for="confCnhValidade"]');
                r[fluxo + 'ConfLinhas'] = Math.round(lab.getBoundingClientRect().height / (parseFloat(getComputedStyle(lab).lineHeight) || 23));
                r[fluxo + 'Conf'] = [topo('confCpf'), topo('confCnhValidade')];
                r[fluxo + 'ConfAlt'] = [document.getElementById('confCpf').getBoundingClientRect().height, document.getElementById('confCnhValidade').getBoundingClientRect().height];
                state.tela = fluxo + '_cnh_manual'; renderTela();
                r[fluxo + 'Manual'] = [topo(fluxo + 'ManualCnhNome'), topo(fluxo + 'ManualCnhCpf')];
                state.tela = fluxo + '_crlv_manual'; renderTela();
                r[fluxo + 'CrlvManual'] = ['Placa', 'Exercicio', 'Uf', 'Rntc'].map((n) => topo(fluxo + 'ManualCrlv' + n));
            }
            return r;
        });
        for (const fluxo of ['exp', 'rec']) {
            ok(Math.abs(al[fluxo + 'Conf'][0] - al[fluxo + 'Conf'][1]) <= 1, `${V} ${fluxo} confirmacao: topo do CPF e da Validade da CNH iguais (${al[fluxo + 'Conf']}, rotulo ${al[fluxo + 'ConfLinhas']} linha(s))`);
            ok(Math.abs(al[fluxo + 'ConfAlt'][0] - al[fluxo + 'ConfAlt'][1]) <= 1, `${V} ${fluxo} confirmacao: CPF e Validade com a mesma altura (${al[fluxo + 'ConfAlt']})`);
            ok(Math.abs(al[fluxo + 'Manual'][0] - al[fluxo + 'Manual'][1]) <= 1, `${V} ${fluxo} CNH manual: topo do Nome e do CPF iguais (${al[fluxo + 'Manual']})`);
            ok(Math.abs(al[fluxo + 'CrlvManual'][0] - al[fluxo + 'CrlvManual'][1]) <= 1 && Math.abs(al[fluxo + 'CrlvManual'][2] - al[fluxo + 'CrlvManual'][3]) <= 1, `${V} ${fluxo} CRLV manual: inputs lado a lado alinhados (${al[fluxo + 'CrlvManual']})`);
        }
        if (V === 600) ok(al.expConfLinhas >= 2 && al.recConfLinhas >= 2, `${V}: rotulo da Validade da CNH quebra em 2 linhas e os campos seguem alinhados (${al.expConfLinhas},${al.recConfLinhas})`);
    }
    await pg.setViewport({ width: 768, height: 1366 });

    ok(/MENSAGENS_REPROVACAO_DOCUMENTO = \{[^}]*placa_reboque_igual_cavalo: '[^']*carreta[^']*cavalo[^']*'/.test(fonte), 'QR: motivo placa_reboque_igual_cavalo tem mensagem legivel no modal de reprovacao');
    const msgIgual = await pg.evaluate(() => (typeof MENSAGENS_REPROVACAO_DOCUMENTO !== 'undefined' ? MENSAGENS_REPROVACAO_DOCUMENTO.placa_reboque_igual_cavalo : null));
    ok(typeof msgIgual === 'string' && msgIgual.includes('placa da carreta'), 'QR: mensagem carregada no app.js em execucao (' + msgIgual + ')');
    ok(erros.length === 0, 'sem excecoes na pagina ' + erros.join(';'));
    const { execFileSync } = require('child_process');
    try { execFileSync(process.execPath, ['--check', path.join(A, 'app.js')]); ok(true, 'sintaxe'); } catch (e) { ok(false, 'node --check app.js'); }

    console.log(`carreta_sem_etapa_veiculo: ${passou + falhou} verificacoes, ${falhou} falhas`);
    await b.close(); srv.close();
    process.exit(falhou ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
