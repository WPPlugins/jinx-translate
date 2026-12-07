<?php
if (!defined('ABSPATH')) {
  exit;
}
?>
<div class="wrap jinx-translate-wrap">
  <h1><?php echo esc_html__('String Translation', 'jinx-translate'); ?></h1>

  <?php if (isset($_GET['scanned'])) : ?>
    <div class="notice notice-success is-dismissible"><p><?php echo esc_html(sprintf(/* translators: %d: number of new strings */ __('Scan abgeschlossen: %d neue Strings gefunden.', 'jinx-translate'), intval($_GET['scanned']))); ?></p></div>
  <?php elseif (isset($_GET['flushed'])) : ?>
    <div class="notice notice-success is-dismissible"><p><?php echo esc_html__('Domain wurde geleert.', 'jinx-translate'); ?></p></div>
  <?php elseif (isset($_GET['lang_saved'])) : ?>
    <div class="notice notice-success is-dismissible"><p><?php echo esc_html__('Quellsprache gespeichert.', 'jinx-translate'); ?></p></div>
  <?php endif; ?>

  <div class="jinx-translate-grid">

    <!-- Scanner Box -->
    <div class="jinx-translate-card">
      <h2><?php echo esc_html__('Scan Source Code for Strings', 'jinx-translate'); ?></h2>
      <p><?php echo esc_html__('Select a plugin or theme to scan its PHP files for translatable texts (textdomains) and load them into the database.', 'jinx-translate'); ?></p>

      <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
        <?php wp_nonce_field('jinx_scan_strings_nonce'); ?>
        <input type="hidden" name="action" value="jinx_scan_strings">
        <select name="scan_path" required>
          <option value=""><?php echo esc_html__('-- Please select --', 'jinx-translate'); ?></option>
          <optgroup label="<?php echo esc_attr__('Plugins', 'jinx-translate'); ?>">
            <?php foreach ($plugins as $path => $data) : ?>
              <?php if (dirname($path) === '.') continue; ?>
              <option value="plugin:<?php echo esc_attr(dirname($path)); ?>"><?php echo esc_html($data['Name']); ?></option>
            <?php endforeach; ?>
          </optgroup>
          <optgroup label="<?php echo esc_attr__('Themes', 'jinx-translate'); ?>">
            <?php foreach ($themes as $slug => $theme) : ?>
              <option value="theme:<?php echo esc_attr($slug); ?>"><?php echo esc_html($theme->get('Name')); ?></option>
            <?php endforeach; ?>
          </optgroup>
        </select>
        <?php submit_button(__('Scan Now', 'jinx-translate'), 'secondary', 'submit', false); ?>
      </form>
    </div>

    <?php if ($selectedDomain) : ?>
      <!-- Domain settings -->
      <div class="jinx-translate-card">
        <h2><?php echo esc_html(sprintf(/* translators: %s: text domain */ __('Domain „%s“', 'jinx-translate'), $selectedDomain)); ?></h2>

        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" style="margin-bottom: 15px;">
          <?php wp_nonce_field('jinx_save_domain_language_nonce'); ?>
          <input type="hidden" name="action" value="jinx_save_domain_language">
          <input type="hidden" name="domain" value="<?php echo esc_attr($selectedDomain); ?>">

          <label for="domain_language"><strong><?php echo esc_html__('Source Language:', 'jinx-translate'); ?></strong></label>
          <select name="domain_language" id="domain_language">
            <?php foreach ($languages as $lang) : ?>
              <option value="<?php echo esc_attr($lang->slug); ?>" <?php echo selected($domainLanguage, $lang->slug, false); ?>><?php echo esc_html($lang->name); ?></option>
            <?php endforeach; ?>
          </select>
          <?php submit_button(__('Save Source', 'jinx-translate'), 'secondary', 'submit', false); ?>
        </form>

        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post" onsubmit="return confirm('<?php echo esc_js(__('Are you sure you want to delete all strings and translations for this domain?', 'jinx-translate')); ?>');">
          <?php wp_nonce_field('jinx_flush_domain_nonce'); ?>
          <input type="hidden" name="action" value="jinx_flush_domain">
          <input type="hidden" name="domain" value="<?php echo esc_attr($selectedDomain); ?>">
          <?php submit_button(__('Flush Domain', 'jinx-translate'), 'delete', 'submit', false); ?>
        </form>
      </div>
    <?php endif; ?>
  </div>

  <?php if (!$selectedDomain) : ?>
    <p><?php echo esc_html__('Noch keine Strings vorhanden. Bitte zuerst ein Plugin oder Theme scannen.', 'jinx-translate'); ?></p>
  <?php elseif (count($languages) < 2) : ?>
    <p><?php echo esc_html__('Please create languages first.', 'jinx-translate'); ?></p>
  <?php else : ?>
    <?php
    \Jinx\Translate\Admin\TranslationEditor::render('strings', [
      'domain' => $selectedDomain,
      'lang'   => isset($_GET['lang']) ? sanitize_title(wp_unslash($_GET['lang'])) : '',
    ], [
      'domains' => $dbDomains,
    ]);
    ?>
  <?php endif; ?>
</div>
