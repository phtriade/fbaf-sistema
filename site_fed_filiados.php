<?php
// =========================================================================
// /site_fed_filiados.php — Federação: Filiados
//
// Lista pública em três blocos (Ativo, Pendente, Inativo), por matrícula.
// IDs abaixo de 1100 são apenas logins e não aparecem.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/sys/config.php';
require_once __DIR__ . '/sys/fn_sessao.php';

inicia_sessao();

const FILIADO_MATRICULA_MIN = 1100;

$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$dataBr = static function (?string $data): string {
    $d = DateTime::createFromFormat('!Y-m-d', substr((string) $data, 0, 10));
    return ($d !== false && (int) $d->format('Y') > 0) ? $d->format('d/m/Y') : '—';
};

// Nome curto; na falta dele, primeiro e último nome do nome completo
$nomeExibido = static function (array $u): string {
    $curto = trim((string) ($u['curto'] ?? ''));
    if ($curto !== '') return $curto;

    $partes = preg_split('/\s+/u', trim((string) ($u['nome'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
    if (empty($partes)) return '—';
    return count($partes) === 1 ? $partes[0] : $partes[0] . ' ' . end($partes);
};

$blocos = [
    'Ativo'    => ['titulo' => 'Ativos',    'classe' => 'ativo',    'lista' => []],
    'Pendente' => ['titulo' => 'Pendentes', 'classe' => 'pendente', 'lista' => []],
    'Inativo'  => ['titulo' => 'Inativos',  'classe' => 'inativo',  'lista' => []],
];
$erro = false;

try {
    // Página pública: busca somente as colunas exibidas
    $stmt = db()->prepare(
        'SELECT ID, curto, nome, dtFiliado, regularidade FROM cad_usuario
          WHERE ID >= :min ORDER BY ID'
    );
    $stmt->execute([':min' => FILIADO_MATRICULA_MIN]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $reg = (string) ($u['regularidade'] ?? '');
        if (isset($blocos[$reg])) $blocos[$reg]['lista'][] = $u;
    }
} catch (PDOException $e) {
    app_log('[site_fed_filiados] ' . $e->getMessage(), 'ERRO');
    $erro = true;
}

$pageTitle   = 'Filiados — Federação — FBAF';
$activeNav   = 'site_federacao';
$fedAtivo    = 'filiados';
$layCssExtra = ['layout_site_federacao'];
require_once __DIR__ . '/lay/cabecalho_pub.php';
require_once __DIR__ . '/lay/menu_federacao.php';

if ($erro): ?>
    <section class="card fed-bloco">
        <p class="muted">Não foi possível carregar os filiados agora.</p>
    </section>
<?php else: foreach ($blocos as $bloco): ?>
    <section class="card fed-bloco fil-bloco">
        <h2 class="fil-titulo fil-<?= $bloco['classe'] ?>"><?= $bloco['titulo'] ?> (<?= count($bloco['lista']) ?>)</h2>

        <?php if (empty($bloco['lista'])): ?>
            <p class="muted fil-vazio">Nenhum filiado nesta situação.</p>
        <?php else: ?>
            <table class="fil-tabela">
                <thead>
                    <tr>
                        <th scope="col">Matrícula FBAF</th>
                        <th scope="col">Nome</th>
                        <th scope="col">Filiação</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($bloco['lista'] as $u): ?>
                        <tr>
                            <td><?= (int) $u['ID'] ?></td>
                            <td><?= $h($nomeExibido($u)) ?></td>
                            <td><?= $dataBr($u['dtFiliado']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
<?php endforeach; endif;

require_once __DIR__ . '/lay/rodape.php';
