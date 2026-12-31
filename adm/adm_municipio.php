<?php
// =========================================================================
// /adm/adm_municipio.php — Importa os municípios da Bahia (fonte: IBGE)
// Somente Master. Pode ser executado novamente sem duplicar registros.
// =========================================================================
declare(strict_types=1);

require_once __DIR__ . '/../sys/config.php';
require_once __DIR__ . '/../sys/fn_sessao.php';
require_once __DIR__ . '/../sys/fn_acesso.php';

inicia_sessao();
exigir_master();

const IBGE_URL_BA = 'https://servicodados.ibge.gov.br/api/v1/localidades/estados/29/municipios';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf  = $_SESSION['csrf_token'];
$flash = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf']) || !hash_equals($csrf, $_POST['csrf'])) {
        $flash = ['tipo' => 'danger', 'texto' => 'Sessão expirada. Recarregue a página.'];
    } else {
        $ch = curl_init(IBGE_URL_BA);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_ENCODING, '');   // o IBGE responde compactado
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        $raw  = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $lista = $raw !== false && $http === 200 ? json_decode((string) $raw, true) : null;

        if (!is_array($lista) || count($lista) < 400) {
            app_log('[adm_municipio] Resposta inesperada do IBGE (HTTP ' . $http . ')', 'ERRO');
            $flash = ['tipo' => 'danger', 'texto' => 'Não foi possível obter a lista do IBGE. Tente novamente.'];
        } else {
            try {
                $pdo = db();
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('REPLACE INTO cad_municipio (ID, nome) VALUES (:id, :nome)');
                foreach ($lista as $m) {
                    $stmt->execute([':id' => (int) $m['id'], ':nome' => (string) $m['nome']]);
                }
                $pdo->commit();
                $flash = ['tipo' => 'success', 'texto' => count($lista) . ' municípios importados.'];
            } catch (PDOException $e) {
                if (db()->inTransaction()) db()->rollBack();
                app_log('[adm_municipio] ' . $e->getMessage(), 'ERRO');
                $flash = ['tipo' => 'danger', 'texto' => 'Erro ao gravar. A tabela cad_municipio foi criada?'];
            }
        }
    }
}

try {
    $total = (int) db()->query('SELECT COUNT(*) FROM cad_municipio')->fetchColumn();
} catch (PDOException $e) {
    $total = 0;
}

$pageTitle = 'Municípios — FBAF';
$activeNav = '';
require_once __DIR__ . '/../lay/cabecalho.php';
?>

<section class="card" style="max-width:600px; margin:0 auto;">
    <h1>Municípios da Bahia</h1>

    <?php if ($flash !== null): ?>
        <div class="alert alert-<?= htmlspecialchars($flash['tipo'], ENT_QUOTES, 'UTF-8') ?>" role="alert">
            <?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <p class="muted">Cadastrados: <strong><?= $total ?></strong></p>

    <form method="post">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <button type="submit" class="btn">Importar do IBGE</button>
        <a href="/adm/adm_clube.php" class="btn btn-secondary">Voltar</a>
    </form>
</section>

<?php
require_once __DIR__ . '/../lay/rodape.php';
