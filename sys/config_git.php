<?php
declare(strict_types=1);

// ------------------------------------------------------------
// Função de Inicio da Sessão
// ------------------------------------------------------------
function inicia_sessao(): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => !empty($_SERVER['HTTPS']),
            'path'     => '/',
        ]);
        session_start();
    }
}

define('BASE_URL', 'https://suitable-deepskyblue-lapwing-41.hostingersite.com/');

// ------------------------------------------------------------
// Erros: nunca exibir detalhes ao usuário; registrar em /log
// ------------------------------------------------------------
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../log/php_error.log');
error_reporting(E_ALL);

// ------------------------------------------------------------
// Credenciais do banco (Hostinger)
// ------------------------------------------------------------
define('DB_HOST', 'localhost'); 
define('DB_PORT', '0000');
define('DB_NAME', 'name');
define('DB_USER', 'user');
define('DB_PASS', 'pass'); 
define('DB_CHARSET', 'utf8mb4');


// ------------------------------------------------------------
// ASAAS — API de pagamentos
// ------------------------------------------------------------
//defines

// ------------------------------------------------------------
// Timezone
// ------------------------------------------------------------
date_default_timezone_set('America/Bahia');

// ------------------------------------------------------------
// Conexão PDO (singleton simples)
//
// IMPORTANTE: NÃO faz try/catch aqui. Se a conexão falhar,
// o PDOException sobe para quem chamou db():
//   - em páginas normais: o handler global (no fim deste arquivo)
//     captura e mostra "Erro interno do servidor."
//   - em páginas de diagnóstico (ex.: index.php): o try/catch local
//     captura e mostra a mensagem real de erro.
// ------------------------------------------------------------
function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        DB_HOST, DB_PORT, DB_NAME, DB_CHARSET
    );

    // Se falhar, o PDOException propaga (não capturamos aqui)
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_PERSISTENT         => false,
    ]);

    return $pdo;
}

// ------------------------------------------------------------
// Log de aplicação (arquivo em /log)
// ------------------------------------------------------------
function app_log(string $mensagem, string $nivel = 'INFO'): void
{
    $arquivo = __DIR__ . '/../log/app.log';
    $linha = sprintf(
        "[%s] [%s] %s%s",
        date('Y-m-d H:i:s'),
        $nivel,
        $mensagem,
        PHP_EOL
    );
    @file_put_contents($arquivo, $linha, FILE_APPEND | LOCK_EX);
}

// ------------------------------------------------------------
// Handler global de exceções NÃO capturadas.
// Roda apenas quando a exceção "escapa" do código (páginas normais
// que não fazem try/catch em db()). Mantém a segurança: o usuário
// final vê só "Erro interno do servidor.", mas o erro real vai
// para o php_error.log.
// ------------------------------------------------------------
set_exception_handler(static function (Throwable $e): void {
    // Registra o erro real no log
    error_log(sprintf(
        '[UNCAUGHT] %s em %s:%d',
        $e->getMessage(),
        $e->getFile(),
        $e->getLine()
    ));

    // Evita "headers already sent" se o erro ocorreu após saída parcial
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }

    echo 'Erro interno do servidor.';
    exit;
});
