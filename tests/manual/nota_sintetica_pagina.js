// Gerador de pagina sintetica parecida com uma DANFE (so para testes/amostras; nenhum dado real).
// Exporta uma funcao AUTOCONTIDA (sem closure) para ser injetada no navegador:
//   const fn = require('./nota_sintetica_pagina.js');  page.evaluate(`window.__pagina = ${fn}`)
// desenharPagina(larguraPagina, alturaPagina, opcoes) -> canvas da pagina EM PE.
// opcoes.ruido (0..1): ruido por pixel, para simular foto incompressivel (pior caso).
// desenharFrameScanner(larguraFrame, alturaFrame, opcoes) -> canvas PAISAGEM como a camera entrega
// (a pagina em pe girada 90 graus horario; a captura gira 270 e devolve a pagina em pe).
module.exports = function desenharPagina(largura, altura, opcoes) {
    opcoes = opcoes || {};
    let semente = 12345;
    const rnd = () => { semente = (semente * 1664525 + 1013904223) >>> 0; return semente / 4294967296; };
    const digitos = n => { let s = ''; for (let i = 0; i < n; i++) s += Math.floor(rnd() * 10); return s; };
    const frame = !!opcoes.frame;
    const lp = frame ? altura : largura;
    const ap = frame ? largura : altura;
    const pag = document.createElement('canvas');
    pag.width = lp; pag.height = ap;
    const x = pag.getContext('2d');
    const u = lp / 2448;
    x.fillStyle = '#f4f4f1'; x.fillRect(0, 0, lp, ap);
    x.fillStyle = '#fff'; x.fillRect(40 * u, 40 * u, lp - 80 * u, ap - 80 * u);
    x.strokeStyle = '#222'; x.lineWidth = 3 * u; x.fillStyle = '#111';
    const fonte = (px, mono, peso) => { x.font = (peso || '') + ' ' + Math.round(px * u) + 'px ' + (mono ? 'Courier New, monospace' : 'Arial, sans-serif'); };
    const caixa = (a, b, c, d) => x.strokeRect(a * u, b * u, c * u, d * u);
    const txt = (t, a, b) => x.fillText(t, a * u, b * u);
    caixa(70, 70, 2308, 3124);
    caixa(70, 70, 1100, 330); fonte(34, false, 'bold'); txt('EMITENTE FICTICIO COMERCIO LTDA', 90, 130);
    fonte(24); txt('RUA DAS FLORES 1000 - CENTRO - CIDADE EXEMPLO/UF', 90, 180); txt('CNPJ 00.000.000/0001-00  IE 000.000.000.000', 90, 225); txt('FONE (00) 0000-0000', 90, 270);
    caixa(1170, 70, 560, 330); fonte(58, false, 'bold'); txt('DANFE', 1330, 160);
    fonte(24); txt('Documento Auxiliar da', 1260, 205); txt('Nota Fiscal Eletronica', 1260, 240);
    fonte(30, false, 'bold'); txt('N\u00ba 000.123.456', 1230, 310); txt('SERIE 001', 1230, 355);
    caixa(1730, 70, 648, 330); fonte(22); txt('CHAVE DE ACESSO', 1750, 105);
    for (let i = 0; i < 110; i++) { const w = (1 + Math.floor(rnd() * 4)) * 2.2; x.fillRect((1750 + i * 5.6) * u, 120 * u, w * u, 140 * u); }
    fonte(21, true, 'bold');
    const chave = digitos(44);
    txt(chave.replace(/(\d{4})/g, '$1 ').trim().slice(0, 25), 1750, 300);
    txt(chave.replace(/(\d{4})/g, '$1 ').trim().slice(25), 1750, 335);
    fonte(22); txt('Consulta de autenticidade no portal nacional da NF-e', 1750, 375);
    caixa(70, 400, 1500, 110); fonte(20); txt('NATUREZA DA OPERACAO', 85, 430); fonte(30); txt('VENDA DE MERCADORIA ADQUIRIDA DE TERCEIROS', 85, 480);
    caixa(1570, 400, 808, 110); fonte(20); txt('PROTOCOLO DE AUTORIZACAO DE USO', 1585, 430); fonte(28, true); txt(digitos(15) + ' 01/01/2026 10:00', 1585, 480);
    caixa(70, 510, 2308, 330); fonte(26, false, 'bold'); txt('DESTINATARIO / REMETENTE', 85, 545);
    fonte(24); txt('NOME / RAZAO SOCIAL', 85, 590); fonte(32); txt('CLIENTE FICTICIO DISTRIBUIDORA S.A.', 85, 630);
    fonte(24); txt('CNPJ / CPF', 1700, 590); fonte(32); txt('11.111.111/0001-11', 1700, 630);
    fonte(24); txt('ENDERECO', 85, 690); fonte(28); txt('AV DOS EXEMPLOS 2000 SALA 10 - BAIRRO NOVO', 85, 730);
    fonte(24); txt('MUNICIPIO', 85, 790); fonte(28); txt('CIDADE EXEMPLO', 85, 825); txt('UF', 1200, 825); txt('DATA DA EMISSAO 01/01/2026', 1500, 825);
    fonte(26, false, 'bold'); txt('CALCULO DO IMPOSTO', 85, 880);
    caixa(70, 890, 2308, 120);
    for (let i = 0; i < 6; i++) { fonte(18); txt(['BASE CALC. ICMS', 'VALOR ICMS', 'BASE CALC. ST', 'VALOR ST', 'VALOR FRETE', 'VALOR TOTAL DA NOTA'][i], 85 + i * 380, 925); fonte(28, true); txt((rnd() * 99999).toFixed(2), 85 + i * 380, 985); }
    fonte(26, false, 'bold'); txt('DADOS DOS PRODUTOS / SERVICOS', 85, 1055);
    const cols = [70, 260, 1000, 1180, 1300, 1420, 1560, 1760, 1960, 2160, 2378];
    const nomes = ['CODIGO', 'DESCRICAO DO PRODUTO', 'NCM', 'CFOP', 'UN', 'QTDE', 'VL UNIT', 'VL TOTAL', 'BC ICMS', 'VL ICMS'];
    fonte(17, false, 'bold');
    for (let c = 0; c < nomes.length; c++) txt(nomes[c], cols[c] + 8, 1100);
    const linhas = 36;
    for (let r = 0; r < linhas; r++) {
        const yy = 1120 + r * 56;
        x.lineWidth = 1 * u; x.strokeStyle = '#555';
        x.beginPath(); x.moveTo(70 * u, yy * u); x.lineTo(2378 * u, yy * u); x.stroke();
        fonte(19, true);
        txt(digitos(6), cols[0] + 8, yy + 36);
        txt('PRODUTO EXEMPLO ' + digitos(3) + ' CAIXA 12X1KG', cols[1] + 8, yy + 36);
        txt(digitos(8), cols[2] + 8, yy + 36); txt('5102', cols[3] + 8, yy + 36); txt('CX', cols[4] + 8, yy + 36);
        txt((rnd() * 99).toFixed(2), cols[5] + 8, yy + 36); txt((rnd() * 999).toFixed(2), cols[6] + 8, yy + 36);
        txt((rnd() * 9999).toFixed(2), cols[7] + 8, yy + 36); txt((rnd() * 9999).toFixed(2), cols[8] + 8, yy + 36); txt((rnd() * 999).toFixed(2), cols[9] + 8, yy + 36);
    }
    x.lineWidth = 2 * u; x.strokeStyle = '#222';
    for (const cx of cols) { x.beginPath(); x.moveTo(cx * u, 1080 * u); x.lineTo(cx * u, (1120 + linhas * 56) * u); x.stroke(); }
    const yq = 1120 + linhas * 56 + 40;
    caixa(70, yq, 2308, 3190 - yq);
    fonte(20); txt('DADOS ADICIONAIS', 85, yq + 35); fonte(18); txt('INFORMACOES COMPLEMENTARES: PEDIDO ' + digitos(8) + ' - DOCUMENTO EMITIDO POR ME OU EPP', 85, yq + 70);
    const qr = 300 * u, qx = 2050 * u, qy = (yq + 30) * u, mod = 12 * u;
    x.fillStyle = '#fff'; x.fillRect(qx - 10 * u, qy - 10 * u, qr + 20 * u, qr + 20 * u); x.fillStyle = '#000';
    for (let i = 0; i < Math.floor(qr / mod); i++) for (let j = 0; j < Math.floor(qr / mod); j++) if (rnd() > 0.5) x.fillRect(qx + i * mod, qy + j * mod, mod, mod);
    for (const [a, b] of [[0, 0], [1, 0], [0, 1]]) { const s = 7 * mod; x.fillStyle = '#000'; x.fillRect(qx + a * (qr - s), qy + b * (qr - s), s, s); x.fillStyle = '#fff'; x.fillRect(qx + a * (qr - s) + mod, qy + b * (qr - s) + mod, s - 2 * mod, s - 2 * mod); x.fillStyle = '#000'; x.fillRect(qx + a * (qr - s) + 2 * mod, qy + b * (qr - s) + 2 * mod, s - 4 * mod, s - 4 * mod); }
    if (opcoes.ruido) {
        const img = x.getImageData(0, 0, lp, ap), d = img.data, k = opcoes.ruido * 255;
        for (let i = 0; i < d.length; i += 4) { const n = (rnd() - 0.5) * k; d[i] += n; d[i + 1] += n; d[i + 2] += n; }
        x.putImageData(img, 0, 0);
    }
    if (!frame) return pag;
    const fr = document.createElement('canvas');
    fr.width = largura; fr.height = altura;
    const f = fr.getContext('2d');
    f.translate(largura / 2, altura / 2);
    f.rotate(Math.PI / 2);
    f.drawImage(pag, -lp / 2, -ap / 2);
    return fr;
};
