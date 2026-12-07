<?php

  namespace Jinx\Translate\Core;

  use Jinx\Translate\Admin\AdminLanguage;

  /**
   * Classic menus per language:
   * - a menu is bound to all or to selected languages (term meta)
   * - menu locations are assigned per language; the WordPress assignment (theme_mod) is the one
   *   for all languages and is used where a language has no own assignment
   * The admin language (admin bar) decides which menus and which assignments are edited in Design → Menüs.
   */
  class MenuLanguage
  {

    const META = 'jinx_languages';
    const OPTION = 'jinx_translate_menu_locations'; // [ lang => [ location => menu id ] ]

    public function init(): void
    {
      add_filter('theme_mod_nav_menu_locations', [$this, 'locations']);
      add_filter('pre_set_theme_mod_nav_menu_locations', [$this, 'saveLocations'], 10, 2);
      add_action('wp_create_nav_menu', [$this, 'saveMenu']);
      add_action('wp_update_nav_menu', [$this, 'saveMenu']);
      add_action('wp_delete_nav_menu', [$this, 'forgetMenu']);
      add_filter('wp_get_nav_menus', [$this, 'editableMenus']);
      add_filter('get_user_option_nav_menu_recently_edited', [$this, 'recentlyEdited']);
      add_action('admin_footer-nav-menus.php', [$this, 'languageField']);
      add_action('admin_enqueue_scripts', [$this, 'enqueueScript']);
      add_action('admin_notices', [$this, 'notice']);
    }

    public static function languages($menuId)
    {
      return LanguageScope::sanitize(get_term_meta((int) $menuId, self::META, true));
    }

    private static function map()
    {
      return (array) get_option(self::OPTION, []);
    }

    private static function isMenuScreen()
    {
      global $pagenow;
      return is_admin() && $pagenow === 'nav-menus.php';
    }

    /**
     * Backend: the assignments of the admin language. Frontend: own assignment of the language,
     * else the one for all languages, only menus of that language
     */
    public function locations($locations)
    {
      $locations = (array) $locations;
      if (LanguageScope::isBackend()) {
        $lang = AdminLanguage::current();
        return $lang === AdminLanguage::ALL ? $locations : (array) (self::map()[$lang] ?? []);
      }

      $lang = Language::current();
      $locations = array_replace($locations, (array) (self::map()[$lang] ?? []));
      return array_filter($locations, function($menuId) use ($lang) {
        return $menuId && is_nav_menu($menuId) && LanguageScope::matches(self::languages($menuId), $lang);
      });
    }

    /**
     * Only menus of the location's language (or for all languages) can be assigned
     */
    public function saveLocations($value, $old)
    {
      $value = array_filter(array_map('absint', (array) $value));
      if (!LanguageScope::isBackend()) {
        return $value;
      }

      $lang = AdminLanguage::current();
      if ($lang === AdminLanguage::ALL) {
        return array_filter($value, function($menuId) {
          return !self::languages($menuId);
        });
      }

      $map = self::map();
      $map[$lang] = array_filter($value, function($menuId) use ($lang) {
        return LanguageScope::matches(self::languages($menuId), $lang);
      });
      update_option(self::OPTION, $map, false);
      return $old === false ? [] : $old;
    }

    public function saveMenu($menuId): void
    {
      if (isset($_POST['jinx_menu_languages_sent'], $_POST['jinx_menu_languages_nonce']) && current_user_can('edit_theme_options')
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['jinx_menu_languages_nonce'])), 'jinx_menu_languages')) {
        update_term_meta($menuId, self::META, LanguageScope::sanitize(wp_unslash($_POST['jinx_menu_languages'] ?? [])));
      } elseif (doing_action('wp_create_nav_menu') && LanguageScope::isBackend() && AdminLanguage::current() !== AdminLanguage::ALL) {
        update_term_meta($menuId, self::META, [AdminLanguage::current()]);
      }
    }

    public function forgetMenu($menuId): void
    {
      $map = self::map();
      foreach ($map as $lang => $locations) {
        $map[$lang] = array_diff((array) $locations, [(int) $menuId]);
      }
      update_option(self::OPTION, $map, false);
    }

    /**
     * Design → Menüs offers the menus of the admin language (and those for all languages).
     * With "Alle Sprachen" every menu can be edited, but only menus for all languages can be assigned.
     */
    public function editableMenus($menus)
    {
      if (!self::isMenuScreen() || count(Language::all()) < 2) {
        return $menus;
      }

      $lang = AdminLanguage::current();
      $locationsScreen = sanitize_key(wp_unslash($_GET['action'] ?? '')) === 'locations';
      $result = [];
      foreach ($menus as $menu) {
        $languages = self::languages($menu->term_id);
        $editable = $lang === AdminLanguage::ALL ? !$locationsScreen || !$languages : LanguageScope::matches($languages, $lang);
        if ($editable) {
          $menu = clone $menu;
          $menu->name .= ' ('.LanguageScope::label($languages).')';
          $result[] = $menu;
        }
      }
      return $result;
    }

    /**
     * Don't reopen a menu of another language after switching the admin language
     */
    public function recentlyEdited($menuId)
    {
      $lang = AdminLanguage::current();
      if (self::isMenuScreen() && $menuId && $lang !== AdminLanguage::ALL && !LanguageScope::matches(self::languages($menuId), $lang)) {
        return 0;
      }
      return $menuId;
    }

    /**
     * Language checkboxes in the menu settings (WordPress has no hook there, so they are moved in by script)
     */
    public function languageField(): void
    {
      global $nav_menu_selected_id;
      if (count(Language::all()) < 2) {
        return;
      }

      $lang = AdminLanguage::current();
      $languages = $nav_menu_selected_id ? self::languages($nav_menu_selected_id) : ($lang === AdminLanguage::ALL ? [] : [$lang]);
      // Locations for all languages only take menus for all languages
      $hideLocations = $lang === AdminLanguage::ALL && $languages;
      ?>
      <fieldset class="menu-settings-group" id="jinx-menu-languages"<?php echo $hideLocations ? ' data-hide-locations' : ''; ?> hidden>
        <legend class="menu-settings-group-name howto"><?php echo esc_html__('Sprachen', 'jinx-translate'); ?></legend>
        <div class="menu-settings-input">
          <input type="hidden" name="jinx_menu_languages_sent" value="1">
          <?php wp_nonce_field('jinx_menu_languages', 'jinx_menu_languages_nonce', false); ?>
          <?php echo LanguageScope::field('jinx_menu_languages', $languages); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in field(); ?>
          <?php if ($hideLocations) : ?>
            <span class="description" style="display:block"><?php echo esc_html__('Positionen für dieses Menü werden mit der passenden Sprache in der Admin-Leiste zugewiesen.', 'jinx-translate'); ?></span>
          <?php endif; ?>
        </div>
      </fieldset>
      <?php
    }

    public function enqueueScript($hook): void
    {
      if ($hook === 'nav-menus.php' && count(Language::all()) >= 2) {
        wp_enqueue_script('jinx-translate-admin');
      }
    }

    public function notice(): void
    {
      if (!self::isMenuScreen() || count(Language::all()) < 2) {
        return;
      }
      $lang = AdminLanguage::current();
      if ($lang === AdminLanguage::ALL) {
        $text = __('Menü-Positionen für alle Sprachen: hier sind nur Menüs ohne Sprachbindung zuweisbar. Positionen einer Sprache weist du zu, indem du oben in der Admin-Leiste die Sprache wählst.', 'jinx-translate');
      } else {
        /* translators: %s: language name */
        $text = sprintf(__('Menüs und Menü-Positionen für %s. Positionen ohne eigene Zuweisung verwenden die Zuweisung für alle Sprachen.', 'jinx-translate'), Language::label($lang));
      }
      echo '<div class="notice notice-info"><p>'.esc_html($text).'</p></div>';
    }
  }
