<?php
// =========================================================================
// /cad/clube_campos_site.php — Campos do clube exibidos na página pública
// Incluído dentro do <form> de cad/clube_perfil.php e adm/adm_clube_edit.php
// Usa: $formData e $municipios
// =========================================================================
declare(strict_types=1);

$_h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<div class="form-field">
    <label for="descricao">Apresentação do clube</label>
    <textarea id="descricao" name="descricao" rows="5" maxlength="500"><?= $_h($formData['descricao']) ?></textarea>
    <small class="muted">Aparece na página pública de clubes. Máximo de 500 caracteres.</small>
</div>

<div class="form-field">
    <label for="telefone">WhatsApp</label>
    <input type="tel" id="telefone" name="telefone" maxlength="20" placeholder="(71) 99999-9999"
           value="<?= $_h($formData['telefone']) ?>">
</div>

<div class="form-field">
    <label for="instagram">Instagram</label>
    <input type="text" id="instagram" name="instagram" maxlength="100" placeholder="@seuclube"
           value="<?= $_h($formData['instagram']) ?>">
</div>

<div class="form-field">
    <label for="idMunicipio">Município da sede</label>
    <select id="idMunicipio" name="idMunicipio">
        <option value="">— Selecione —</option>
        <?php foreach ($municipios as $m): ?>
            <option value="<?= (int) $m['ID'] ?>" <?= (string) $m['ID'] === (string) $formData['idMunicipio'] ? 'selected' : '' ?>><?= $_h($m['nome']) ?></option>
        <?php endforeach; ?>
    </select>
    <?php if (empty($municipios)): ?>
        <small class="muted">A lista de municípios ainda não foi importada pela administração.</small>
    <?php endif; ?>
</div>
