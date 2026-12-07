<?php
/**
 * XLIFF import/export
 *
 * @var \WP_Term[]  $languages
 * @var string      $base
 * @var \WP_Post[]  $posts
 * @var string[]    $domains
 * @var string[]    $taxonomies
 * @var array|false $report
 */
if (!defined('ABSPATH')) {
  exit;
}
?>
<div class="wrap jinx-translate-wrap jinx-xliff">
  <h1><?php echo esc_html__('XLIFF Import / Export', 'jinx-translate'); ?></h1>
  <p class="description" style="max-width:780px">
    <?php echo esc_html__('XLIFF ist das Austauschformat von Übersetzungsbüros und Übersetzungsprogrammen (CAT-Tools). Exportierte Dateien enthalten die Texte genau so wie der Übersetzungs-Editor – inklusive vorhandener Übersetzungen – und können nach der Bearbeitung wieder importiert werden.', 'jinx-translate'); ?>
  </p>

  <?php foreach ($report ?: [] as $line) : ?>
    <div class="notice notice-<?php echo esc_attr($line[0] === 'success' ? 'success' : ($line[0] === 'warning' ? 'warning' : 'error')); ?>"><p><?php echo esc_html($line[1]); ?></p></div>
  <?php endforeach; ?>

  <div class="jinx-translate-grid">
    <div class="jinx-translate-card">
      <h2><?php echo esc_html__('Export', 'jinx-translate'); ?></h2>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('jinx_xliff_export'); ?>
        <input type="hidden" name="action" value="jinx_xliff_export">

        <p class="jinx-xliff-modes">
          <label><input type="radio" name="mode" value="content" checked> <?php echo esc_html__('Inhalte', 'jinx-translate'); ?></label>
          <label><input type="radio" name="mode" value="strings" <?php echo disabled(!$domains, true, false); ?>> <?php echo esc_html__('Strings', 'jinx-translate'); ?></label>
          <label><input type="radio" name="mode" value="terms" <?php echo disabled(!$taxonomies, true, false); ?>> <?php echo esc_html__('Begriffe', 'jinx-translate'); ?></label>
        </p>

        <div class="jinx-xliff-pick" data-mode="content">
          <input type="search" class="jinx-xliff-filter" placeholder="<?php echo esc_attr__('Inhalte filtern…', 'jinx-translate'); ?>">
          <div class="jinx-xliff-list">
            <?php foreach ($posts as $post) : ?>
              <label data-title="<?php echo esc_attr(strtolower(get_the_title($post))); ?>">
                <input type="checkbox" name="keys[]" value="<?php echo intval($post->ID); ?>">
                <?php echo esc_html(get_the_title($post) ?: __('(ohne Titel)', 'jinx-translate')); ?>
                <small><?php echo esc_html(get_post_type_object($post->post_type)->labels->singular_name ?? $post->post_type); ?></small>
              </label>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="jinx-xliff-pick" data-mode="strings" hidden>
          <select name="keys[]" disabled>
            <?php foreach ($domains as $domain) : ?>
              <option value="<?php echo esc_attr($domain); ?>"><?php echo esc_html($domain); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="jinx-xliff-pick" data-mode="terms" hidden>
          <select name="keys[]" disabled>
            <?php foreach ($taxonomies as $taxonomy) : ?>
              <option value="<?php echo esc_attr($taxonomy); ?>"><?php echo esc_html(get_taxonomy($taxonomy)->labels->name); ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <p>
          <label for="jinx-xliff-lang"><strong><?php echo esc_html__('Zielsprache', 'jinx-translate'); ?></strong></label><br>
          <select name="lang" id="jinx-xliff-lang">
            <?php foreach ($languages as $language) : ?>
              <?php if ($language->slug === $base) continue; ?>
              <option value="<?php echo esc_attr($language->slug); ?>"><?php echo esc_html($language->name); ?></option>
            <?php endforeach; ?>
          </select>
        </p>
        <p><label><input type="checkbox" name="only_open" value="1"> <?php echo esc_html__('Nur unübersetzte und geänderte Einträge', 'jinx-translate'); ?></label></p>
        <?php submit_button(__('XLIFF exportieren', 'jinx-translate'), 'primary', 'submit', false); ?>
      </form>
    </div>

    <div class="jinx-translate-card">
      <h2><?php echo esc_html__('Import', 'jinx-translate'); ?></h2>
      <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('jinx_xliff_import'); ?>
        <input type="hidden" name="action" value="jinx_xliff_import">
        <p><?php echo esc_html__('Übersetzte XLIFF-Datei hochladen. Inhalt und Sprache werden automatisch erkannt; leere Übersetzungen werden übersprungen.', 'jinx-translate'); ?></p>
        <p><input type="file" name="xliff_file" accept=".xlf,.xliff,.xml" required></p>
        <?php submit_button(__('XLIFF importieren', 'jinx-translate'), 'primary', 'submit', false); ?>
      </form>
    </div>
  </div>
</div>
