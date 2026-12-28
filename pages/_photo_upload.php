<?php
// Zonas de subida de fotos, una por tipo. Las usan add.php y edit.php;
// app.js les da el clic, el arrastre y la vista previa.
?>
<div class="photo-upload-grid">
  <?php foreach (PHOTO_TYPES as $type => $info): ?>
  <div>
    <label for="photos_<?= $type ?>"><?= $info['icon'] ?> <?= $info['label'] ?></label>
    <div class="upload-zone">
      <input type="file" name="photos_<?= $type ?>[]" id="photos_<?= $type ?>" accept="image/jpeg,image/png,image/webp,image/gif" multiple>
      <div class="upload-zone-icon"><?= $info['icon'] ?></div>
      <div class="upload-zone-text"><?= $type === 'mini' ? 'Fotos de la miniatura' : 'Fotos del auto real' ?></div>
      <div class="upload-zone-sub">Hacé clic o arrastrá · JPG, PNG, WebP</div>
      <div class="upload-preview"></div>
    </div>
  </div>
  <?php endforeach; ?>
</div>
