<?php

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../app/Views/gestao/_helpers.php';

use App\Controller\GestaoWebServiceController;

$ctx = gestaoPagina('Web Service', 'webservice', 'admin', ['metodos' => ['GET']]);
gestaoRenderizar($ctx, (new GestaoWebServiceController($ctx))->listar());
