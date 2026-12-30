<?php
// ============================================================
// /lay/rodape.php — Rodapé padrão do site + scripts globais
//
// Fecha <main> e .site-wrap abertos em cabecalho.php,
// renderiza o footer (.site-footer) e carrega os JS globais:
//   - layout_cabecalho.js  (menu dropdown do cabeçalho)
//   - layout.js    (helpers de diálogo modal)
//
// JS específico de página (opcional):
//   defina $layJsExtra = ['layout_cad_agenda']; antes do require
//
// Requer que lay_asset_url() já esteja definida (cabecalho.php).
// ============================================================
declare(strict_types=1);

// Fallback caso rodape.php seja incluído sem cabecalho.php
if (!function_exists('lay_asset_url')) {
    function lay_asset_url(string $arquivo): string
    {
        $path = __DIR__ . '/' . $arquivo;
        $v = @filemtime($path);
        if ($v === false) {
            if (function_exists('app_log')) {
                app_log("[lay_asset_url] Arquivo não encontrado: $arquivo", 'ERRO');
            }
            $v = 1;
        }
        return '/lay/' . $arquivo . '?v=' . $v;
    }
}

// JS do módulo (cad, evt, fin, adm) carregado pela pasta da página em execução
$layModulo  = basename(dirname($_SERVER['SCRIPT_NAME'] ?? ''));
$layJsExtra = $layJsExtra ?? [];
if (in_array($layModulo, ['cad', 'evt', 'fin', 'adm'], true)
    && is_file(__DIR__ . '/layout_' . $layModulo . '.js')) {
    $layJsExtra = array_unique(array_merge(['layout_' . $layModulo], $layJsExtra));
}
?>
    </main>

    <footer class="site-footer">
        <div class="site-footer-inner">
            <p>&copy; <?= date('Y') ?> FBAF — Federação Baiana de Arco e Flecha</p>
        </div>
    </footer>

</div><!-- /.site-wrap -->

<script src="<?= htmlspecialchars(lay_asset_url('layout_cabecalho.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars(lay_asset_url('layout.js'), ENT_QUOTES, 'UTF-8') ?>"></script>

<?php foreach ($layJsExtra as $js): ?>
    <script src="<?= htmlspecialchars(lay_asset_url($js . '.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<?php endforeach; ?>

</body>
</html>
