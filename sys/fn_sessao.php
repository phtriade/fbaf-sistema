<?php
// ==================================================================================
// /sys/fn_sessao.php
// Gerenciamento de sessão de autenticação (leitura/escrita em $_SESSION).
//
// Chaves usadas em $_SESSION:
//   user_id    (int)    ID em cad_usuario ou cad_clube
//   user_tipo  (string) 'usuario' | 'clube'
//   user_nome  (string)
//   user_email (string)
//
// Este arquivo é "puro sessão": não fala com o banco.
// ==================================================================================
declare(strict_types=1);

require_once __DIR__ . '/config.php';

// Chaves da sessão (centralizadas para evitar strings mágicas espalhadas)
const SESS_USER_ID    = 'user_id';
const SESS_USER_TIPO  = 'user_tipo';
const SESS_USER_NOME  = 'user_nome';
const SESS_USER_EMAIL = 'user_email';

/**
 * Inicia sessão de USUÁRIO (pessoa física) após autenticação bem-sucedida.
 * $row deve conter pelo menos: ID, nome, email (linha de getUsuarioByEmail).
 *
 * @param  array<string,mixed> $row
 * @return void
 */
function sessao_iniciar_login_usuario(array $row): void
{
    inicia_sessao();
    session_regenerate_id(true);

    $_SESSION[SESS_USER_ID]    = (int) $row['ID'];
    $_SESSION[SESS_USER_TIPO]  = 'usuario';
    $_SESSION[SESS_USER_NOME]  = (string) ($row['nome'] ?? '');
    $_SESSION[SESS_USER_EMAIL] = (string) ($row['email'] ?? '');
}

/**
 * Inicia sessão de CLUBE após autenticação bem-sucedida.
 * $row deve conter pelo menos: ID, nome, email (linha de getClubeByEmail).
 *
 * @param  array<string,mixed> $row
 * @return void
 */
function sessao_iniciar_login_clube(array $row): void
{
    inicia_sessao();
    session_regenerate_id(true);

    $_SESSION[SESS_USER_ID]    = (int) $row['ID'];
    $_SESSION[SESS_USER_TIPO]  = 'clube';
    $_SESSION[SESS_USER_NOME]  = (string) ($row['nome'] ?? '');
    $_SESSION[SESS_USER_EMAIL] = (string) ($row['email'] ?? '');
}

/**
 * Encerra a sessão: limpa $_SESSION, expira o cookie e destrói a sessão.
 *
 * @return void
 */
function sessao_encerrar(): void
{
    inicia_sessao();

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $p['path'],
            $p['domain'],
            $p['secure'],
            $p['httponly']
        );
    }

    session_destroy();
}

// =========================================================================
// Leitura do estado de login
// =========================================================================

/**
 * Há alguém logado?
 */
function usuario_logado(): bool
{
    inicia_sessao();
    return !empty($_SESSION[SESS_USER_ID]) && !empty($_SESSION[SESS_USER_TIPO]);
}

/**
 * Tipo do usuário logado ('usuario' | 'clube') ou null.
 */
function usuario_tipo(): ?string
{
    if (!usuario_logado()) {
        return null;
    }
    return $_SESSION[SESS_USER_TIPO];
}

/**
 * ID do usuário logado (int) ou null.
 */
function usuario_id(): ?int
{
    return usuario_logado() ? (int) $_SESSION[SESS_USER_ID] : null;
}

/**
 * Nome do usuário logado ou null.
 */
function usuario_nome(): ?string
{
    return usuario_logado() ? ($_SESSION[SESS_USER_NOME] ?? null) : null;
}

/**
 * Email do usuário logado ou null.
 */
function usuario_email(): ?string
{
    return usuario_logado() ? ($_SESSION[SESS_USER_EMAIL] ?? null) : null;
}

// =========================================================================
// Guardas para páginas protegidas
// =========================================================================

/**
 * Exige que haja alguém logado. Redireciona para o login se não.
 * Retorna o tipo ('usuario' | 'clube') do logado.
 *
 * @return string
 */
function exigir_login(): string
{
    if (!usuario_logado()) {
        header('Location: /cad/login.php', true, 303);
        exit;
    }
    return $_SESSION[SESS_USER_TIPO];
}

/**
 * Exige que o tipo logado seja exatamente $tipo.
 * - Não logado → redireciona para login
 * - Logado com outro tipo → 403
 *
 * @param  string $tipo 'usuario' | 'clube'
 * @return void
 */
function exigir_tipo(string $tipo): void
{
    $atual = exigir_login();
    if ($atual !== $tipo) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        exit('Acesso negado.');
    }
}

/** Exige usuário (pessoa física). */
function exigir_usuario(): void
{
    exigir_tipo('usuario');
}

/** Exige clube. */
function exigir_clube(): void
{
    exigir_tipo('clube');
}