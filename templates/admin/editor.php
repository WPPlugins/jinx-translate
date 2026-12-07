<?php
/**
 * Shared translation editor (original left, translation right).
 *
 * @var string                 $mode
 * @var array                  $request
 * @var array                  $view
 * @var \WP_Term[]             $languages
 * @var string                 $sourceLang
 * @var string                 $targetLang
 * @var \Jinx\Translate\Core\ApiClient $api
 */
if (!defined('ABSPATH')) {
  exit;
}

$sourceTerm = \Jinx\Translate\Core\Language::get($sourceLang);
?>
<div class="jinx-editor" id="jinx-editor" data-mode="<?php echo esc_attr($mode); ?>">

  <div class="jinx-editor__toolbar">
    <div class="jinx-editor__filters">
      <?php if (!empty($view['domains'])) : ?>
        <label class="jinx-editor__field">
          <span><?php echo esc_html($view['domain_label'] ?? __('Domain', 'jinx-translate')); ?></span>
          <select id="jinx-editor-domain">
            <?php foreach ($view['domains'] ?? [] as $domain => $count) : ?>
              <option value="<?php echo esc_attr($domain); ?>" <?php echo selected($request['domain'] ?? '', $domain, false); ?>><?php echo esc_html($view['domain_labels'][$domain] ?? $domain); ?> (<?php echo intval($count); ?>)</option>
            <?php endforeach; ?>
          </select>
        </label>
      <?php endif; ?>

      <label class="jinx-editor__field">
        <span><?php echo esc_html($sourceTerm ? $sourceTerm->name : strtoupper($sourceLang)); ?> &rarr;</span>
        <select id="jinx-editor-lang">
          <?php foreach ($languages as $language) : ?>
            <?php if ($language->slug === $sourceLang) continue; ?>
            <option value="<?php echo esc_attr($language->slug); ?>" <?php echo selected($targetLang, $language->slug, false); ?>><?php echo esc_html($language->name); ?></option>
          <?php endforeach; ?>
        </select>
      </label>

      <?php if (in_array($mode, ['strings', 'terms'], true)) : ?>
        <label class="jinx-editor__field jinx-editor__search">
          <span class="screen-reader-text"><?php echo esc_html__('Suche', 'jinx-translate'); ?></span>
          <input type="search" id="jinx-editor-search" placeholder="<?php echo esc_attr__('Original oder Übersetzung suchen…', 'jinx-translate'); ?>" value="<?php echo esc_attr($request['search'] ?? ''); ?>">
        </label>
      <?php endif; ?>

      <label class="jinx-editor__field">
        <span class="screen-reader-text"><?php echo esc_html__('Filter', 'jinx-translate'); ?></span>
        <select id="jinx-editor-filter">
          <option value=""><?php echo esc_html__('Alle', 'jinx-translate'); ?></option>
          <option value="new"><?php echo esc_html__('Unübersetzt', 'jinx-translate'); ?></option>
          <option value="done"><?php echo esc_html__('Übersetzt', 'jinx-translate'); ?></option>
          <?php if ($mode === 'content') : ?>
            <option value="outdated"><?php echo esc_html__('Original geändert', 'jinx-translate'); ?></option>
          <?php endif; ?>
        </select>
      </label>
    </div>

    <div class="jinx-editor__actions">
      <?php if ($api->isConfigured()) : ?>
        <button type="button" class="button" data-action="ai-empty"><span class="dashicons dashicons-superhero-alt"></span> <?php echo esc_html__('Leere mit KI übersetzen', 'jinx-translate'); ?></button>
        <button type="button" class="button" data-action="ai-selected" disabled><?php echo esc_html__('Markierte übersetzen', 'jinx-translate'); ?></button>
        <?php if (in_array($mode, ['strings', 'terms'], true)) : ?>
          <button type="button" class="button" data-action="ai-domain"><?php echo esc_html($view['all_label'] ?? __('Ganze Domain', 'jinx-translate')); ?></button>
        <?php endif; ?>
        <button type="button" class="button jinx-editor__cancel" data-action="cancel" hidden><?php echo esc_html__('Abbrechen', 'jinx-translate'); ?></button>
      <?php else : ?>
        <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=jinx-translate')); ?>"><?php echo esc_html__('KI / API einrichten', 'jinx-translate'); ?></a>
      <?php endif; ?>
      <?php $xliffKey = $mode === 'content' ? ($request['post_id'] ?? '') : ($request['domain'] ?? ''); ?>
      <a class="button jinx-editor__xliff" href="<?php echo esc_url(\Jinx\Translate\Core\XliffHandler::exportUrl($mode, $xliffKey, $targetLang)); ?>" title="<?php echo esc_attr__('Diese Ansicht als XLIFF exportieren (Import unter Jinx Translate → XLIFF)', 'jinx-translate'); ?>"><span class="dashicons dashicons-download"></span> XLIFF</a>
      <button type="button" class="button button-primary" data-action="save"><?php echo esc_html($view['save_label'] ?? __('Speichern', 'jinx-translate')); ?></button>
    </div>
  </div>

  <div class="jinx-editor__status" aria-live="polite">
    <span class="jinx-editor__message"></span>
    <span class="jinx-editor__count"></span>
    <div class="jinx-editor__progress" hidden><span></span></div>
  </div>

  <div class="jinx-editor__head">
    <label class="jinx-editor__check"><input type="checkbox" id="jinx-editor-check-all"><span class="screen-reader-text"><?php echo esc_html__('Alle markieren', 'jinx-translate'); ?></span></label>
    <div>
      <?php echo esc_html__('Original', 'jinx-translate'); ?>
      <span class="jinx-editor__hint"><?php echo esc_html__('Formatierungen lassen sich über die Leiste am Eingabefeld übernehmen', 'jinx-translate'); ?></span>
    </div>
    <div>
      <?php echo esc_html__('Übersetzung', 'jinx-translate'); ?>
      <span class="jinx-editor__hint jinx-editor__shortcuts">
        <kbd>⌘/Strg</kbd>+<kbd>Enter</kbd> <?php echo esc_html__('nächste leere Zeile', 'jinx-translate'); ?>
        &middot; <kbd>Alt</kbd>+<kbd>↑↓</kbd> <?php echo esc_html__('Zeile wechseln', 'jinx-translate'); ?>
        <?php if ($api->isConfigured()) : ?>
          &middot; <kbd>⌘/Strg</kbd>+<kbd>⇧</kbd>+<kbd>Enter</kbd> <?php echo esc_html__('KI', 'jinx-translate'); ?>
        <?php endif; ?>
        &middot; <kbd>⌘/Strg</kbd>+<kbd>S</kbd> <?php echo esc_html__('speichern', 'jinx-translate'); ?>
      </span>
    </div>
  </div>
  <div class="jinx-editor__rows" id="jinx-editor-rows"></div>

  <div class="jinx-editor__pagination" hidden>
    <button type="button" class="button" data-action="prev">&lsaquo;</button>
    <span class="jinx-editor__page"></span>
    <button type="button" class="button" data-action="next">&rsaquo;</button>
  </div>
</div>
