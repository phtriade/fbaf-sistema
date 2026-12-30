<?php
// =========================================================================
// /sys/fn_recupera.php — Recuperação de senha (e-mail e CPF+dtNasc)
//
// Este arquivo fica em /sys (bloqueado via .htaccess) e só deve ser
// incluído por outros scripts PHP via require_once.
//
// Fluxos:
//   1) via e-mail:
//        - cria token de uso único em cad_recupera (grava só o hash SHA-256)
//        - envia e-mail com o link (nenhuma senha é alterada nem enviada)
//        - ao abrir o link, o dono do e-mail define a nova senha
//   2) via CPF + dtNasc + nome (somente usuário):
//        - valida os três campos
//        - permite trocar a senha imediatamente
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/fn_sessao.php';

const RECUPERA_EXPIRA_HORAS   = 1;
const RECUPERA_INTERVALO_SEG  = 120; // intervalo mínimo entre pedidos da mesma conta
const RECUPERA_SENHA_MIN_LEN  = 6;

// =========================================================================
// Helpers de token
// =========================================================================

function _recupera_gerarCodigo(): string
{
    return bin2hex(random_bytes(32)); // 64 chars hex
}

function _recupera_hash(string $codigo): string
{
    return hash('sha256', $codigo); // 64 chars, cabe em cad_recupera.codigo
}

/**
 * Cria um token em cad_recupera. Retorna o código (string) ou false.
 */
function recupera_criarToken(?int $idUsuario, ?int $idClube): ?string
{
    if (($idUsuario === null && $idClube === null) || ($idUsuario !== null && $idClube !== null)) {
        return null;
    }

    try {
        $codigo  = _recupera_gerarCodigo();
        $expira  = date('Y-m-d H:i:s', time() + RECUPERA_EXPIRA_HORAS * 3600);

        $stmt = db()->prepare(
            'INSERT INTO cad_recupera (idUsuario, idClube, codigo, dtCriacao, dtExpira, usado)
             VALUES (:u, :c, :cod, :dc, :de, 0)'
        );
        $stmt->execute([
            ':u'   => $idUsuario,
            ':c'   => $idClube,
            ':cod' => _recupera_hash($codigo),
            ':dc'  => date('Y-m-d H:i:s'),
            ':de'  => $expira,
        ]);
        return $codigo;
    } catch (PDOException $e) {
        app_log('[fn_recupera::criarToken] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

/**
 * Busca um token válido (não usado, não expirado).
 * Retorna ['ID'=>int, 'idUsuario'=>?int, 'idClube'=>?int] ou null.
 */
function recupera_buscarToken(string $codigo): ?array
{
    if ($codigo === '') return null;
    try {
        $stmt = db()->prepare(
            'SELECT ID, idUsuario, idClube
               FROM cad_recupera
              WHERE codigo = :c
                AND usado = 0
                AND dtExpira >= :agora
              LIMIT 1'
        );
        $stmt->execute([':c' => _recupera_hash($codigo), ':agora' => date('Y-m-d H:i:s')]);
        $row = $stmt->fetch();
        if ($row === false) return null;
        return [
            'ID'        => (int) $row['ID'],
            'idUsuario' => ($row['idUsuario'] !== null) ? (int) $row['idUsuario'] : null,
            'idClube'   => ($row['idClube']   !== null) ? (int) $row['idClube']   : null,
        ];
    } catch (PDOException $e) {
        app_log('[fn_recupera::buscarToken] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

// =========================================================================
// Envio de e-mail (isolado — trocar aqui por SMTP/SendGrid se necessário)
// =========================================================================

/**
 * Envia o link de recuperação. O link NUNCA é gravado em log.
 */
function recupera_enviarEmail(string $para, string $nome, string $link): bool
{
    $assunto = 'FBAF - Recuperacao de senha';
    $body = "Olá, {$nome}.\n\n"
          . "Para definir uma nova senha, acesse o link abaixo em até "
          . RECUPERA_EXPIRA_HORAS . " hora:\n"
          . "{$link}\n\n"
          . "Se você não solicitou, ignore este e-mail. Sua senha continua a mesma.\n\n"
          . "Federação Baiana de Arco e Flecha";

    if (!function_exists('mail')) return false;

    $host = parse_url(BASE_URL, PHP_URL_HOST) ?: 'localhost';
    $headers = "From: no-reply@{$host}\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n";
    return @mail($para, $assunto, $body, $headers);
}

// =========================================================================
// Fluxo 1 — Recuperação via e-mail
// =========================================================================

/**
 * Procura um cadastro (usuário ou clube) pelo e-mail.
 * Retorna ['tipo'=>'usuario'|'clube', 'ID'=>int, 'nome'=>string, 'email'=>string] ou null.
 */
function recupera_buscarPorEmail(string $email): ?array
{
    $email = trim($email);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return null;

    try {
        $stmt = db()->prepare('SELECT ID, nome, email FROM cad_usuario WHERE email = :e LIMIT 1');
        $stmt->execute([':e' => $email]);
        $u = $stmt->fetch();
        if ($u !== false) {
            return ['tipo' => 'usuario', 'ID' => (int) $u['ID'], 'nome' => (string) $u['nome'], 'email' => (string) $u['email']];
        }

        $stmt = db()->prepare('SELECT ID, nome, email FROM cad_clube WHERE email = :e LIMIT 1');
        $stmt->execute([':e' => $email]);
        $c = $stmt->fetch();
        if ($c !== false) {
            return ['tipo' => 'clube', 'ID' => (int) $c['ID'], 'nome' => (string) $c['nome'], 'email' => (string) $c['email']];
        }
    } catch (PDOException $e) {
        app_log('[fn_recupera::buscarPorEmail] ' . $e->getMessage(), 'ERRO');
    }
    return null;
}

/**
 * Há um pedido recente para a mesma conta? (evita disparo repetido de e-mails)
 */
function recupera_pedidoRecente(string $coluna, int $id): bool
{
    // $coluna vem somente deste arquivo: 'idUsuario' ou 'idClube'
    $stmt = db()->prepare(
        "SELECT ID FROM cad_recupera WHERE {$coluna} = :id AND usado = 0 AND dtCriacao > :lim LIMIT 1"
    );
    $stmt->execute([':id' => $id, ':lim' => date('Y-m-d H:i:s', time() - RECUPERA_INTERVALO_SEG)]);
    return $stmt->fetch() !== false;
}

/**
 * Invalida todos os links pendentes da conta.
 */
function recupera_invalidarTokens(string $coluna, int $id): void
{
    $stmt = db()->prepare("UPDATE cad_recupera SET usado = 1 WHERE {$coluna} = :id AND usado = 0");
    $stmt->execute([':id' => $id]);
}

/**
 * Cria o token e envia o link. NÃO altera a senha.
 * O endereço do site vem de BASE_URL (config.php), nunca do cabeçalho Host.
 */
function recupera_porEmail(string $email): bool
{
    if (!defined('BASE_URL') || BASE_URL === '') {
        app_log('[fn_recupera::porEmail] Defina BASE_URL em sys/config.php', 'ERRO');
        return false;
    }

    $alvo = recupera_buscarPorEmail($email);
    if ($alvo === null) return false;

    $ehUsuario = $alvo['tipo'] === 'usuario';
    $coluna    = $ehUsuario ? 'idUsuario' : 'idClube';

    try {
        if (recupera_pedidoRecente($coluna, $alvo['ID'])) return true;
        recupera_invalidarTokens($coluna, $alvo['ID']);
    } catch (PDOException $e) {
        app_log('[fn_recupera::porEmail] ' . $e->getMessage(), 'ERRO');
        return false;
    }

    $codigo = recupera_criarToken($ehUsuario ? $alvo['ID'] : null, $ehUsuario ? null : $alvo['ID']);
    if ($codigo === null) return false;

    $link = rtrim(BASE_URL, '/') . '/cad/recupera.php?codigo=' . urlencode($codigo);
    return recupera_enviarEmail($alvo['email'], $alvo['nome'], $link);
}

/**
 * Consome o link e grava a nova senha, numa única transação.
 * Retorna ['tipo','ID'] ou null (link inválido/expirado/usado ou falha).
 */
function recupera_redefinirSenha(string $codigo, string $novaSenha): ?array
{
    if (strlen($novaSenha) < RECUPERA_SENHA_MIN_LEN) return null;

    $tok = recupera_buscarToken($codigo);
    if ($tok === null) return null;

    $ehUsuario = $tok['idUsuario'] !== null;
    $id        = $ehUsuario ? $tok['idUsuario'] : $tok['idClube'];
    if ($id === null) return null;

    require_once __DIR__ . '/../cad/' . ($ehUsuario ? 'fn_usuario.php' : 'fn_clube.php');

    $pdo = db();
    try {
        $pdo->beginTransaction();

        // Só um pedido consegue consumir o token
        $stmt = $pdo->prepare('UPDATE cad_recupera SET usado = 1 WHERE ID = :id AND usado = 0');
        $stmt->execute([':id' => $tok['ID']]);

        $ok = $stmt->rowCount() === 1
            && ($ehUsuario ? setSenhaUsuario($id, $novaSenha) : setSenhaClube($id, $novaSenha));

        if (!$ok) {
            $pdo->rollBack();
            return null;
        }

        recupera_invalidarTokens($ehUsuario ? 'idUsuario' : 'idClube', $id);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        app_log('[fn_recupera::redefinirSenha] ' . $e->getMessage(), 'ERRO');
        return null;
    }

    return ['tipo' => $ehUsuario ? 'usuario' : 'clube', 'ID' => $id];
}

// =========================================================================
// Fluxo 2 — Recuperação via nome + dtNasc + CPF (usuário apenas)
// =========================================================================

/**
 * Valida nome + dtNasc + CPF. Retorna ID do usuário ou null.
 * CPF é comparado por dígitos (aceita com/sem máscara).
 */
function recupera_validarCpfDtNasc(string $nome, string $dtNasc, string $cpf): ?int
{
    $nome   = trim($nome);
    $cpfNum = preg_replace('/\D/', '', $cpf);

    if ($nome === '' || $dtNasc === '' || strlen($cpfNum) !== 11) return null;

    try {
        $stmt = db()->prepare(
            'SELECT ID
               FROM cad_usuario
              WHERE REPLACE(REPLACE(REPLACE(cpf, ".", ""), "-", ""), " ", "") = :c
                AND dtNasc = :d
                AND UPPER(TRIM(nome)) = UPPER(:n)
              LIMIT 1'
        );
        $stmt->execute([':c' => $cpfNum, ':d' => $dtNasc, ':n' => $nome]);
        $row = $stmt->fetch();
        return $row === false ? null : (int) $row['ID'];
    } catch (PDOException $e) {
        app_log('[fn_recupera::validarCpfDtNasc] ' . $e->getMessage(), 'ERRO');
        return null;
    }
}

/**
 * Salva nova senha para o usuário (após validação de nome+dtNasc+CPF).
 */
function recupera_salvarSenhaUsuario(int $idUsuario, string $novaSenha): bool
{
    require_once __DIR__ . '/../cad/fn_usuario.php';
    return setSenhaUsuario($idUsuario, $novaSenha);
}