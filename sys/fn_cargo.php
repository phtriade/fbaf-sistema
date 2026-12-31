<?php
// =========================================================================
// /sys/fn_cargo.php — Cargos da diretoria (cad_usuario.cargo)
//
// É independente de acessDiretoria: não muda permissão nenhuma.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/config.php';

const CARGO_MAX    = 30;
const CARGO_COMITE = 'Comitê';
const CARGO_EMAIL_PADRAO = 'fbaf.arco@gmail.com';

/** Cargos com um único ocupante => e-mail institucional */
const CARGOS_UNICOS = [
    'Presidente'                 => 'presidencia@fbaf.org.br',
    'Vice-Presidente'            => 'vice-presidencia@fbaf.org.br',
    'Dir. Administrativa'        => 'admin@fbaf.org.br',
    'Dir. Finanças e Patrimônio' => 'financeiro@fbaf.org.br',
    'Dir. Técnica'               => 'tecnica@fbaf.org.br',
    'Dir. Marketing'             => CARGO_EMAIL_PADRAO,
];

function cargoEmail(string $cargo): string
{
    return CARGOS_UNICOS[$cargo] ?? CARGO_EMAIL_PADRAO;
}

function cargoEhComite(string $cargo): bool
{
    return str_starts_with($cargo, CARGO_COMITE);
}

/**
 * Lê os campos 'cargo' e 'cargo_comite' do formulário.
 *
 * @return array{0: ?string, 1: ?string}  [cargo ou null, mensagem de erro]
 */
function cargoDoPost(array $post): array
{
    $cargo = trim((string) ($post['cargo'] ?? ''));

    if ($cargo === '') return [null, null];
    if (isset(CARGOS_UNICOS[$cargo]) || $cargo === 'Conselho Fiscal') return [$cargo, null];

    if ($cargo === CARGO_COMITE) {
        $nome = trim((string) preg_replace('/\s+/u', ' ', (string) ($post['cargo_comite'] ?? '')));
        if ($nome === '') return [null, 'Informe o nome do comitê.'];
        $completo = CARGO_COMITE . ' ' . $nome;
        if (mb_strlen($completo) > CARGO_MAX) {
            return [null, 'Nome do comitê muito longo (máximo ' . (CARGO_MAX - mb_strlen(CARGO_COMITE) - 1) . ' letras).'];
        }
        return [$completo, null];
    }

    return [null, 'Cargo inválido.'];
}

/**
 * Para cargos únicos: tira o cargo de quem o ocupava.
 *
 * @return string[]  nomes de quem perdeu o cargo
 */
function cargoLiberarOutros(?string $cargo, int $idNovo): array
{
    if ($cargo === null || !isset(CARGOS_UNICOS[$cargo])) return [];

    $stmt = db()->prepare('SELECT nome FROM cad_usuario WHERE cargo = :c AND ID <> :id');
    $stmt->execute([':c' => $cargo, ':id' => $idNovo]);
    $nomes = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!empty($nomes)) {
        $stmt = db()->prepare('UPDATE cad_usuario SET cargo = NULL WHERE cargo = :c AND ID <> :id');
        $stmt->execute([':c' => $cargo, ':id' => $idNovo]);
    }
    return $nomes;
}

/** Usuários que têm algum cargo, em ordem de nome. */
function cargoOcupantes(): array
{
    return db()->query(
        "SELECT ID, nome, foto, cargo FROM cad_usuario
          WHERE cargo IS NOT NULL AND cargo <> ''
          ORDER BY nome"
    )->fetchAll(PDO::FETCH_ASSOC);
}

/** Campos do formulário (usados no Master e na tela da Presidência). */
function cargoCamposHtml(string $atual, string $nomeComite = ''): string
{
    $h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

    $sel = $atual;
    if ($atual !== CARGO_COMITE && cargoEhComite($atual)) {
        $sel        = CARGO_COMITE;
        $nomeComite = trim(mb_substr($atual, mb_strlen(CARGO_COMITE)));
    }

    $opcoes = ['' => '— Sem cargo —'];
    foreach (array_keys(CARGOS_UNICOS) as $c) $opcoes[$c] = $c;
    $opcoes['Conselho Fiscal'] = 'Conselho Fiscal';
    $opcoes[CARGO_COMITE]      = 'Comitê (informe o nome)';

    $html = '<div class="form-field"><label for="cargo">Cargo na diretoria</label><select id="cargo" name="cargo">';
    foreach ($opcoes as $valor => $rotulo) {
        $html .= '<option value="' . $h($valor) . '"' . ($sel === $valor ? ' selected' : '') . '>' . $h($rotulo) . '</option>';
    }
    $html .= '</select></div>';
    $html .= '<div class="form-field"><label for="cargo_comite">Nome do comitê (só se escolher Comitê)</label>'
          .  '<input type="text" id="cargo_comite" name="cargo_comite" maxlength="' . (CARGO_MAX - mb_strlen(CARGO_COMITE) - 1) . '"'
          .  ' placeholder="Ex.: de Ética" value="' . $h($nomeComite) . '"></div>';
    return $html;
}
