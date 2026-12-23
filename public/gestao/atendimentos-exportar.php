<?php

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../app/Views/gestao/_helpers.php';

use App\Controller\GestaoRelatorioController;

$ctx = gestaoPagina('Relatório', 'atendimentos', 'admin', ['metodos' => ['GET']]);
(new GestaoRelatorioController($ctx))->exportar();
