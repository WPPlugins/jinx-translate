<?php

  namespace Jinx\Translate\Core;

  class LanguageTaxonomy
  {

    public function init(): void
    {
      add_action('init', [$this, 'registerTaxonomy'], 0);
      add_action('admin_enqueue_scripts', [$this, 'enqueueMedia']);
      add_action('jinx_language_add_form_fields', [$this, 'addCustomFields']);
      add_action('jinx_language_edit_form_fields', [$this, 'editCustomFields'], 10, 2);
      add_action('created_jinx_language', [$this, 'saveCustomFields'], 10, 2);
      add_action('edited_jinx_language', [$this, 'saveCustomFields'], 10, 2);
    }

    public function enqueueMedia($hook): void
    {
      if (($hook === 'edit-tags.php' || $hook === 'term.php') && (get_current_screen()->taxonomy ?? '') === 'jinx_language') {
        wp_enqueue_media();
      }
    }

    public function registerTaxonomy(): void
    {
      $labels = [
        'name'              => _x('Languages', 'taxonomy general name', 'jinx-translate'),
        'singular_name'     => _x('Language', 'taxonomy singular name', 'jinx-translate'),
        'search_items'      => __('Search Languages', 'jinx-translate'),
        'all_items'         => __('All Languages', 'jinx-translate'),
        'parent_item'       => __('Parent Language', 'jinx-translate'),
        'parent_item_colon' => __('Parent Language:', 'jinx-translate'),
        'edit_item'         => __('Edit Language', 'jinx-translate'),
        'update_item'       => __('Update Language', 'jinx-translate'),
        'add_new_item'      => __('Add New Language', 'jinx-translate'),
        'new_item_name'     => __('New Language Name', 'jinx-translate'),
        'menu_name'         => __('Languages', 'jinx-translate'),
      ];

      $args = [
        'hierarchical'      => false,
        'labels'            => $labels,
        'show_ui'           => true,
        'show_in_menu'      => false, // Hide from post type submenus, we show it under our custom top-level menu
        'show_admin_column' => true,
        'query_var'         => true,
        'rewrite'           => ['slug' => 'language'],
        'show_in_rest'      => true,
      ];

      $postTypes = get_option('jinx_translate_post_types', ['post', 'page']);

      register_taxonomy('jinx_language', $postTypes, $args);
    }

    private function getFlagPresets()
    {
      return [
        'none' => __('No Flag', 'jinx-translate'),
        '🇬🇧' => '🇬🇧 English (UK)',
        '🇺🇸' => '🇺🇸 English (US)',
        '🇩🇪' => '🇩🇪 Deutsch',
        '🇦🇹' => '🇦🇹 Österreich',
        '🇨🇭' => '🇨🇭 Schweiz',
        '🇪🇸' => '🇪🇸 Español',
        '🇫🇷' => '🇫🇷 Français',
        '🇮🇹' => '🇮🇹 Italiano',
        '🇵🇹' => '🇵🇹 Português',
        '🇳🇱' => '🇳🇱 Nederlands',
        '🇷🇺' => '🇷🇺 Русский',
        '🇨🇳' => '🇨🇳 中文',
        '🇯🇵' => '🇯🇵 日本語',
        '🇰🇷' => '🇰🇷 한국어',
        '🇮🇳' => '🇮🇳 हिन्दी',
        '🇹🇷' => '🇹🇷 Türkçe',
        '🇵🇱' => '🇵🇱 Polski',
        '🇨🇿' => '🇨🇿 Čeština',
        '🇸🇪' => '🇸🇪 Svenska',
        '🇩🇰' => '🇩🇰 Dansk',
        '🇫🇮' => '🇫🇮 Suomi',
      ];
    }

    public function addCustomFields(): void
    {
      $presets = $this->getFlagPresets();
      wp_nonce_field('jinx_language_fields', 'jinx_language_nonce', false);
      ?>
      <div class="form-field">
        <label for="jinx_native_name"><?php echo esc_html__('Name (in native language)', 'jinx-translate'); ?></label>
        <input type="text" name="jinx_native_name" id="jinx_native_name" value="">
        <p><?php echo esc_html__('Example: Español for Spanish.', 'jinx-translate'); ?></p>
      </div>
      <div class="form-field">
        <label for="jinx_iso_code"><?php echo esc_html__('ISO Code', 'jinx-translate'); ?></label>
        <input type="text" name="jinx_iso_code" id="jinx_iso_code" value="">
        <p><?php echo esc_html__('Example: es, en, de. This is used as prefix/slug.', 'jinx-translate'); ?></p>
      </div>
      <div class="form-field">
        <label for="jinx_flag_preset"><?php echo esc_html__('Default Flag', 'jinx-translate'); ?></label>
        <select name="jinx_flag_preset" id="jinx_flag_preset">
          <?php foreach ($presets as $value => $label) : ?>
            <option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($label); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label><?php echo esc_html__('Upload custom flag (Overrides Default Flag)', 'jinx-translate'); ?></label>
        <div id="jinx_flag_preview" class="jinx-flag-preview"></div>
        <input type="hidden" name="jinx_flag_custom_id" id="jinx_flag_custom_id" value="">
        <button type="button" class="button" id="jinx_upload_flag_btn" data-title="<?php echo esc_attr__('Select Flag', 'jinx-translate'); ?>" data-button="<?php echo esc_attr__('Select', 'jinx-translate'); ?>"><?php echo esc_html__('Select Image', 'jinx-translate'); ?></button>
        <button type="button" class="button" id="jinx_remove_flag_btn" style="display:none;"><?php echo esc_html__('Remove Image', 'jinx-translate'); ?></button>
      </div>
      <div class="form-field">
        <label for="jinx_locale"><?php echo esc_html__('WordPress-Sprache (Locale)', 'jinx-translate'); ?></label>
        <?php $this->renderLocaleInput(''); ?>
        <p><?php echo esc_html__('Z. B. en_GB oder fr_FR. Leer lassen für die automatische Zuordnung über ISO-Code und Flagge. Fehlende Sprachpakete werden beim Speichern installiert.', 'jinx-translate'); ?></p>
      </div>
      <div class="form-field">
        <label for="jinx_is_base_language">
          <input type="checkbox" name="jinx_is_base_language" id="jinx_is_base_language" value="1">
          <?php echo esc_html__('Set as base language', 'jinx-translate'); ?>
        </label>
        <p><?php echo esc_html__('The base language is the default language of your original content.', 'jinx-translate'); ?></p>
      </div>
      <?php
    }

    public function editCustomFields($term, $taxonomy): void
    {
      $nativeName = get_term_meta($term->term_id, 'jinx_native_name', true);
      $isoCode = get_term_meta($term->term_id, 'jinx_iso_code', true);
      $preset = get_term_meta($term->term_id, 'jinx_flag_preset', true);
      $customId = get_term_meta($term->term_id, 'jinx_flag_custom_id', true);
      $presets = $this->getFlagPresets();

      $baseLanguage = get_option('jinx_translate_base_language', '');
      $isBase = ($baseLanguage === $term->slug);
      ?>
      <tr class="form-field">
        <th scope="row"><label for="jinx_native_name"><?php echo esc_html__('Name (in native language)', 'jinx-translate'); ?></label></th>
        <td>
          <?php wp_nonce_field('jinx_language_fields', 'jinx_language_nonce', false); ?>
          <input type="text" name="jinx_native_name" id="jinx_native_name" value="<?php echo esc_attr($nativeName); ?>">
          <p class="description"><?php echo esc_html__('Example: Español for Spanish.', 'jinx-translate'); ?></p>
        </td>
      </tr>
      <tr class="form-field">
        <th scope="row"><label for="jinx_iso_code"><?php echo esc_html__('ISO Code', 'jinx-translate'); ?></label></th>
        <td>
          <input type="text" name="jinx_iso_code" id="jinx_iso_code" value="<?php echo esc_attr($isoCode); ?>">
          <p class="description"><?php echo esc_html__('Example: es, en, de. This is used as prefix/slug.', 'jinx-translate'); ?></p>
        </td>
      </tr>
      <tr class="form-field">
        <th scope="row"><label for="jinx_flag_preset"><?php echo esc_html__('Default Flag', 'jinx-translate'); ?></label></th>
        <td>
          <select name="jinx_flag_preset" id="jinx_flag_preset">
            <?php foreach ($presets as $value => $label) : ?>
              <option value="<?php echo esc_attr($value); ?>" <?php echo selected($preset, $value, false); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
          </select>
        </td>
      </tr>
      <tr class="form-field">
        <th scope="row"><label><?php echo esc_html__('Upload custom flag', 'jinx-translate'); ?></label></th>
        <td>
          <div id="jinx_flag_preview" class="jinx-flag-preview">
            <?php if ($customId) : ?>
              <?php echo wp_get_attachment_image($customId, 'thumbnail', false, ['class' => 'jinx-flag-img']); ?>
            <?php endif; ?>
          </div>
          <input type="hidden" name="jinx_flag_custom_id" id="jinx_flag_custom_id" value="<?php echo esc_attr($customId); ?>">
          <button type="button" class="button" id="jinx_upload_flag_btn" data-title="<?php echo esc_attr__('Select Flag', 'jinx-translate'); ?>" data-button="<?php echo esc_attr__('Select', 'jinx-translate'); ?>"><?php echo esc_html__('Select Image', 'jinx-translate'); ?></button>
          <button type="button" class="button" id="jinx_remove_flag_btn" style="<?php echo $customId ? '' : 'display:none;'; ?>"><?php echo esc_html__('Remove Image', 'jinx-translate'); ?></button>
          <p class="description"><?php echo esc_html__('Overrides the Default Flag.', 'jinx-translate'); ?></p>
        </td>
      </tr>
      <tr class="form-field">
        <th scope="row"><label for="jinx_locale"><?php echo esc_html__('WordPress-Sprache (Locale)', 'jinx-translate'); ?></label></th>
        <td>
          <?php $this->renderLocaleInput(get_term_meta($term->term_id, 'jinx_locale', true), Language::locale($term->slug)); ?>
          <p class="description"><?php echo esc_html__('Lädt die Übersetzungen von WordPress, Theme und Plugins (z. B. WooCommerce) für diese Sprache. Leer = automatisch. Fehlende Sprachpakete werden beim Speichern installiert.', 'jinx-translate'); ?></p>
        </td>
      </tr>
      <tr class="form-field">
        <th scope="row"><label><?php echo esc_html__('Base Language', 'jinx-translate'); ?></label></th>
        <td>
          <label for="jinx_is_base_language">
            <input type="checkbox" name="jinx_is_base_language" id="jinx_is_base_language" value="1" <?php echo checked($isBase, true, false); ?>>
            <?php echo esc_html__('This is the base language', 'jinx-translate'); ?>
          </label>
          <p class="description"><?php echo esc_html__('Only one language can be the base language.', 'jinx-translate'); ?></p>
        </td>
      </tr>
      <?php
    }

    private function renderLocaleInput($value, $placeholder = ''): void
    {
      $installed = array_merge(['en_US'], get_available_languages());
      ?>
      <input type="text" name="jinx_locale" id="jinx_locale" value="<?php echo esc_attr($value); ?>" placeholder="<?php echo esc_attr($placeholder); ?>" list="jinx-locales" class="regular-text" pattern="[a-z]{2,3}(_[A-Za-z0-9_]+)?">
      <datalist id="jinx-locales">
        <?php foreach (array_unique(array_merge($installed, ['de_DE', 'de_AT', 'de_CH', 'en_GB', 'fr_FR', 'es_ES', 'it_IT', 'nl_NL', 'pl_PL', 'pt_PT', 'pt_BR', 'cs_CZ', 'da_DK', 'sv_SE', 'tr_TR', 'ru_RU'])) as $locale) : ?>
          <option value="<?php echo esc_attr($locale); ?>"><?php echo esc_html($locale.(in_array($locale, $installed, true) ? ' ✓' : '')); ?></option>
        <?php endforeach; ?>
      </datalist>
      <?php
    }

    /**
     * Install the WordPress language pack of a locale if missing
     */
    public static function ensureLanguagePack($locale): void
    {
      if (!$locale || $locale === 'en_US' || in_array($locale, get_available_languages(), true) || !current_user_can('install_languages')) {
        return;
      }
      require_once ABSPATH.'wp-admin/includes/translation-install.php';
      if (wp_can_install_language_pack()) {
        wp_download_language_pack($locale);
      }
    }

    public function saveCustomFields($termId, $ttId): void
    {
      // Our fields only: terms created elsewhere (wp_insert_term, REST) leave the meta alone
      if (!isset($_POST['jinx_language_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['jinx_language_nonce'])), 'jinx_language_fields')
        || !current_user_can(get_taxonomy('jinx_language')->cap->edit_terms)) {
        return;
      }
      $term = get_term($termId);
      $termSlug = $term->slug;

      if (isset($_POST['jinx_native_name'])) {
        update_term_meta($termId, 'jinx_native_name', sanitize_text_field(wp_unslash($_POST['jinx_native_name'])));
      }
      if (isset($_POST['jinx_iso_code'])) {
        $iso = sanitize_title(wp_unslash($_POST['jinx_iso_code']));
        update_term_meta($termId, 'jinx_iso_code', $iso);

        // Force the term slug to be the ISO code if one is provided
        if (!empty($iso) && $iso !== $term->slug) {
          remove_action('edited_jinx_language', [$this, 'saveCustomFields'], 10);
          wp_update_term($termId, 'jinx_language', [
            'slug' => $iso
          ]);
          add_action('edited_jinx_language', [$this, 'saveCustomFields'], 10, 2);
          $termSlug = $iso;
        }
      }
      if (isset($_POST['jinx_flag_preset'])) {
        update_term_meta($termId, 'jinx_flag_preset', sanitize_text_field(wp_unslash($_POST['jinx_flag_preset'])));
      }
      if (isset($_POST['jinx_flag_custom_id'])) {
        update_term_meta($termId, 'jinx_flag_custom_id', absint($_POST['jinx_flag_custom_id']));
      }

      if (isset($_POST['jinx_locale'])) {
        $locale = preg_replace('/[^A-Za-z0-9_]/', '', sanitize_text_field(wp_unslash($_POST['jinx_locale'])));
        update_term_meta($termId, 'jinx_locale', $locale);
        self::ensureLanguagePack($locale ?: Language::guessLocale($termSlug, get_term_meta($termId, 'jinx_flag_preset', true)));
      }

      if (!empty($_POST['jinx_is_base_language'])) {
        update_option('jinx_translate_base_language', $termSlug);
      } else {
        // If unchecked and it was the base language, we might want to clear it
        // Or we just let another language be set as base later.
        // Actually, standard behavior: if unchecked, clear it.
        $currentBase = get_option('jinx_translate_base_language', '');
        if ($currentBase === $termSlug) {
          delete_option('jinx_translate_base_language');
        }
      }
    }
  }
