<?php

  namespace Jinx\Translate\Admin;

  class Settings
  {

    public function init(): void
    {
      add_action('admin_menu', [$this, 'registerAdminMenu']);
      add_action('admin_init', [$this, 'registerSettings']);
      add_action('parent_file', [$this, 'highlightCurrentMenu']);
    }

    public function registerAdminMenu(): void
    {
      // Top level menu
      add_menu_page(
        __('Jinx Translate', 'jinx-translate'),
        __('Jinx Translate', 'jinx-translate'),
        'manage_options',
        'jinx-translate',
        [$this, 'renderSettingsPage'],
        'dashicons-translation',
        80
      );

      // Settings submenu
      add_submenu_page(
        'jinx-translate',
        __('Settings', 'jinx-translate'),
        __('Settings', 'jinx-translate'),
        'manage_options',
        'jinx-translate',
        [$this, 'renderSettingsPage']
      );

      // Languages taxonomy submenu (Points to standard WP term screen)
      add_submenu_page(
        'jinx-translate',
        __('Sprachen', 'jinx-translate'),
        __('Sprachen', 'jinx-translate'),
        'manage_options',
        'edit-tags.php?taxonomy=jinx_language'
      );
    }

    // Fix highlighting for taxonomy page under custom menu
    public function highlightCurrentMenu($parentFile)
    {
      global $current_screen;
      if ($current_screen && $current_screen->taxonomy === 'jinx_language') {
        return 'jinx-translate';
      }
      return $parentFile;
    }

    public function registerSettings(): void
    {
      $keys = function($value) {
        return array_values(array_filter(array_map('sanitize_key', (array) $value)));
      };
      $flag = function($value) {
        return $value === '1' || $value === 1 || $value === true ? '1' : '0';
      };
      register_setting('jinx_translate_options', 'jinx_translate_post_types', ['sanitize_callback' => $keys]);
      register_setting('jinx_translate_options', 'jinx_translate_taxonomies', ['sanitize_callback' => $keys]);
      register_setting('jinx_translate_options', \Jinx\Translate\Core\MetaConfig::OPTION, ['sanitize_callback' => [\Jinx\Translate\Core\MetaConfig::class, 'sanitize']]);
      register_setting('jinx_translate_options', 'jinx_translate_api_provider', ['sanitize_callback' => function($value) {
        return in_array($value, ['none', 'ai', 'deepl', 'google'], true) ? $value : 'none';
      }]);
      register_setting('jinx_translate_options', 'jinx_translate_api_key', ['sanitize_callback' => 'sanitize_text_field']);
      register_setting('jinx_translate_options', 'jinx_translate_auto_publish', ['sanitize_callback' => $flag]);
      register_setting('jinx_translate_options', 'jinx_translate_auto_detect', ['sanitize_callback' => $flag]);
      register_setting('jinx_translate_options', 'jinx_translate_url_format', ['sanitize_callback' => function($value) {
        return $value === 'prefix' ? 'prefix' : 'param';
      }]);
      register_setting('jinx_translate_options', 'jinx_translate_ai_provider', ['sanitize_callback' => 'sanitize_text_field']);
      register_setting('jinx_translate_options', 'jinx_translate_ai_model', ['sanitize_callback' => 'sanitize_text_field']);
      register_setting('jinx_translate_options', 'jinx_translate_ai_instructions', ['sanitize_callback' => 'sanitize_textarea_field']);
      register_setting('jinx_translate_options', \Jinx\Translate\Core\MenuSwitcher::OPTION, ['sanitize_callback' => [\Jinx\Translate\Core\MenuSwitcher::class, 'sanitize']]);
    }

    public function renderSettingsPage(): void
    {
      if (!current_user_can('manage_options')) {
        return;
      }

      $postTypes = get_post_types(['public' => true], 'objects');
      $taxonomies = get_taxonomies(['public' => true], 'objects');

      $activePostTypes = get_option('jinx_translate_post_types', ['post', 'page']);
      $activeTaxonomies = get_option('jinx_translate_taxonomies', ['category', 'post_tag']);
      $metaTypes = [];
      foreach ((array) get_option('jinx_translate_post_types', ['post', 'page']) as $postType) {
        if (post_type_exists($postType) && $postType !== 'attachment') {
          $metaTypes[$postType] = \Jinx\Translate\Core\MetaConfig::discover($postType);
        }
      }
      $apiProvider = get_option('jinx_translate_api_provider', 'none');
      $apiKey = get_option('jinx_translate_api_key', '');
      $autoPublish = get_option('jinx_translate_auto_publish', '0');
      $autoDetect = get_option('jinx_translate_auto_detect', '0');
      $urlFormat = get_option('jinx_translate_url_format', 'param');
      $aiAvailable = \Jinx\Translate\Core\ApiClient::aiAvailable();
      $aiProvider = get_option('jinx_translate_ai_provider', '');
      $aiModel = get_option('jinx_translate_ai_model', '');
      $aiInstructions = get_option('jinx_translate_ai_instructions', '');
      $aiProviders = $this->getAiProviders();
      $menuSwitcher = \Jinx\Translate\Core\MenuSwitcher::settings();
      $availableMenus = \Jinx\Translate\Core\MenuSwitcher::availableMenus();

      include JINX_TRANSLATE_PATH.'templates/admin/settings.php';
    }

    /**
     * Option fields of the language switcher, shared by the settings page and the classic widget
     *
     * @param array    $values Current values (see Switcher::defaults())
     * @param callable $field  key => [ id, name ]
     */
    public static function renderSwitcherFields(array $values, callable $field): void
    {
      $values = \Jinx\Translate\Core\Switcher::normalize($values);
      list($id, $name) = $field('style');
      ?>
      <p>
        <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html__('Darstellung', 'jinx-translate'); ?></label><br>
        <select id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>">
          <option value="list" <?php echo selected($values['style'], 'list', false); ?>><?php echo esc_html__('Liste', 'jinx-translate'); ?></option>
          <option value="dropdown" <?php echo selected($values['style'], 'dropdown', false); ?>><?php echo esc_html__('Dropdown', 'jinx-translate'); ?></option>
        </select>
      </p>
      <?php list($id, $name) = $field('name'); ?>
      <p>
        <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html__('Name der Sprache', 'jinx-translate'); ?></label><br>
        <select id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>">
          <option value="name" <?php echo selected($values['name'], 'name', false); ?>><?php echo esc_html__('Name (z. B. Englisch)', 'jinx-translate'); ?></option>
          <option value="native" <?php echo selected($values['name'], 'native', false); ?>><?php echo esc_html__('Nativer Name (z. B. English)', 'jinx-translate'); ?></option>
          <option value="code" <?php echo selected($values['name'], 'code', false); ?>><?php echo esc_html__('Kürzel (z. B. EN)', 'jinx-translate'); ?></option>
          <option value="none" <?php echo selected($values['name'], 'none', false); ?>><?php echo esc_html__('Kein Name (nur Flagge)', 'jinx-translate'); ?></option>
        </select>
      </p>
      <?php
      $checkboxes = [
        'flags'             => __('Flaggen anzeigen', 'jinx-translate'),
        'hide_current'      => __('Aktuelle Sprache ausblenden', 'jinx-translate'),
        'hide_untranslated' => __('Sprachen ohne Übersetzung ausblenden', 'jinx-translate'),
      ];
      foreach ($checkboxes as $key => $label) {
        list($id, $name) = $field($key);
        ?>
        <p>
          <input type="hidden" name="<?php echo esc_attr($name); ?>" value="0">
          <label for="<?php echo esc_attr($id); ?>"><input type="checkbox" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="1" <?php echo checked($values[$key], true, false); ?>> <?php echo esc_html($label); ?></label>
        </p>
        <?php
      }
    }

    /**
     * Providers registered in the WordPress AI Client (Settings → Connectors)
     */
    private function getAiProviders()
    {
      $providers = [];
      if (!class_exists(\WordPress\AiClient\AiClient::class)) {
        return $providers;
      }
      try {
        $registry = \WordPress\AiClient\AiClient::defaultRegistry();
        foreach ($registry->getRegisteredProviderIds() as $providerId) {
          $class = $registry->getProviderClassName($providerId);
          $label = $class::metadata()->getName();
          if (!$registry->isProviderConfigured($providerId)) {
            $label .= ' '.__('(nicht konfiguriert)', 'jinx-translate');
          }
          $providers[$providerId] = $label;
        }
      } catch (\Throwable $e) {
        // Registry not ready
      }
      return $providers;
    }
  }
