<?php

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../app/Views/gestao/_helpers.php';

use App\Controller\GestaoWebServiceController;

$ctx = gestaoPagina('Mensagens da chamada', 'webservice', 'admin', ['metodos' => ['GET']]);
gestaoRenderizar($ctx, (new GestaoWebServiceController($ctx))->detalhe());
