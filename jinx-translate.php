<?php

  /**
   * Plugin Name: Jinx Translate
   * Description: Bietet die Möglichkeit, beliebige Inhalte in WordPress in beliebige Sprachen zu übersetzen, inkl. Gutenberg Blöcke und XLIFF Import/Export.
   * Version: 1.3.0
   * Requires at least: 6.5
   * Requires PHP: 8.0
   * Author: Jinx Digital
   * Author URI: https://jinx-digital.com
   * License: GPLv2 or later
   * License URI: https://www.gnu.org/licenses/gpl-2.0.html
   * Text Domain: jinx-translate
   * Domain Path: /languages
   */

  if (!defined('ABSPATH')) {
    exit;
  }

  define('JINX_TRANSLATE_VERSION', '1.3.0');
  define('JINX_TRANSLATE_PATH', plugin_dir_path(__FILE__));
  define('JINX_TRANSLATE_URL', plugin_dir_url(__FILE__));

  /**
   * Admin assets: registered everywhere, enqueued on the plugin's own screens (other screens enqueue by handle)
   */
  add_action('admin_enqueue_scripts', function($hook) {
    wp_register_style('jinx-translate-admin', JINX_TRANSLATE_URL.'assets/css/admin.css', [], filemtime(JINX_TRANSLATE_PATH.'assets/css/admin.css'));
    wp_register_script('jinx-translate-admin', JINX_TRANSLATE_URL.'assets/js/admin.js', [], filemtime(JINX_TRANSLATE_PATH.'assets/js/admin.js'), true);
    if (strpos($hook, 'jinx-translate') !== false || (get_current_screen()->taxonomy ?? '') === 'jinx_language') {
      wp_enqueue_style('jinx-translate-admin');
      wp_enqueue_script('jinx-translate-admin');
    }
  }, 5);

  // classes are loaded on demand: Jinx\…\Foo\Bar → src/Foo/Bar.php
  spl_autoload_register(function($class) {
    $prefix = 'Jinx\\Translate\\';
    if (strncmp($class, $prefix, strlen($prefix)) === 0) {
      $file = __DIR__.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
      if (file_exists($file)) {
        require $file;
      }
    }
  });

  /**
   * Initialize the plugin.
   */
  function jinx_translate_init(): void
  {
    // Initialize core components
    $db = new \Jinx\Translate\Core\Database();
    $db->init();

    $metaConfig = new \Jinx\Translate\Core\MetaConfig();
    $metaConfig->init();

    $taxonomy = new \Jinx\Translate\Core\LanguageTaxonomy();
    $taxonomy->init();

    $settings = new \Jinx\Translate\Admin\Settings();
    $settings->init();

    $editor = new \Jinx\Translate\Admin\TranslationEditor();
    $editor->init();

    $stringTranslator = new \Jinx\Translate\Core\StringTranslator();
    $stringTranslator->init();

    $adminLanguage = new \Jinx\Translate\Admin\AdminLanguage();
    $adminLanguage->init();

    $termTranslator = new \Jinx\Translate\Core\TermTranslator();
    $termTranslator->init();

    $stringManager = new \Jinx\Translate\Admin\StringManager();
    $stringManager->init();

    $blockTranslator = new \Jinx\Translate\Core\BlockTranslator();
    $blockTranslator->init();

    $frontendLanguage = new \Jinx\Translate\Core\FrontendLanguage();
    $frontendLanguage->init();

    $search = new \Jinx\Translate\Core\Search();
    $search->init();

    $router = new \Jinx\Translate\Core\LanguageRouter();
    $router->init();

    $xliff = new \Jinx\Translate\Core\XliffHandler();
    $xliff->init();

    $blocks = new \Jinx\Translate\Blocks\LanguageSwitcher();
    $blocks->init();

    $menuSwitcher = new \Jinx\Translate\Core\MenuSwitcher();
    $menuSwitcher->init();

    // Menus and widgets for all or selected languages
    (new \Jinx\Translate\Core\MenuLanguage())->init();
    (new \Jinx\Translate\Core\WidgetLanguage())->init();

    // Multisite: per-site caches have to follow switch_to_blog()
    add_action('switch_blog', function() {
      \Jinx\Translate\Core\Language::reset();
      \Jinx\Translate\Core\MetaConfig::reset();
    });

    // Integrations
    (new \Jinx\Translate\Compat\Seo())->init();
    (new \Jinx\Translate\Compat\Cache())->init();
    if (class_exists('WooCommerce')) {
      (new \Jinx\Translate\Compat\WooCommerce())->init();
    }
  }
  add_action('plugins_loaded', 'jinx_translate_init');

  /**
   * Output (or return) the language switcher, e.g. in a theme template:
   * jinx_language_switcher( [ 'style' => 'dropdown', 'flags' => true, 'name' => 'native', 'hide_current' => true, 'hide_untranslated' => true ] );
   *
   * @param array $args See \Jinx\Translate\Core\Switcher::defaults()
   * @param bool  $echo Print instead of returning the markup
   * @return string
   */
  function jinx_language_switcher($args = [], $echo = true)
  {
    \Jinx\Translate\Core\Switcher::enqueueStyle();
    $html = \Jinx\Translate\Core\Switcher::render($args);
    if ($echo) {
      echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in Switcher::render()
    }
    return $html;
  }

  /**
   * Activation Hook
   */
  register_activation_hook(__FILE__, function($networkWide = false) {
    \Jinx\Translate\Core\Database::activate($networkWide);

    // Create default language taxonomy to flush rewrite rules safely
    $metaConfig = new \Jinx\Translate\Core\MetaConfig();
    $metaConfig->init();

    $taxonomy = new \Jinx\Translate\Core\LanguageTaxonomy();
    $taxonomy->registerTaxonomy();
    flush_rewrite_rules();
  });

  /**
   * Deactivation Hook
   */
  register_deactivation_hook(__FILE__, function() {
    flush_rewrite_rules();
  });
