<?php
// /fin/index.php — aponta para o painel financeiro
declare(strict_types=1);

require_once __DIR__ . '/_init.php';

header('Location: /fin/painel.php', true, 303);
exit;