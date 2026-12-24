<?php // SPDX-License-Identifier: AGPL-3.0-only ?>
<div class="source-prefix" id="<?= e($prefixScope) ?>-prefix-wrap" hidden>
  <label for="<?= e($prefixScope) ?>-prefix"><?= e(tr('回源前缀（选填）')) ?></label>
  <div class="source-prefix-row">
    <input id="<?= e($prefixScope) ?>-prefix" name="source_prefix" maxlength="63" autocomplete="off" spellcheck="false" placeholder="<?= e(tr('留空自动生成')) ?>" pattern="[A-Za-z0-9]([A-Za-z0-9\-]{0,61}[A-Za-z0-9])?" aria-describedby="<?= e($prefixScope) ?>-suffix" disabled>
    <span id="<?= e($prefixScope) ?>-suffix"></span>
    <button type="button" class="secondary small" data-generate-prefix="<?= e($prefixScope) ?>"><?= e(tr('生成')) ?></button>
  </div>
</div>
