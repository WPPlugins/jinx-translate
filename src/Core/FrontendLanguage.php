<?php

  namespace Jinx\Translate\Core;

  /**
   * Makes the frontend speak the requested language:
   * switches the WordPress locale (WordPress, theme and plugin translations, <html lang>)
   * and outputs hreflang alternates for search engines.
   */
  class FrontendLanguage
  {

    public function init(): void
    {
      // After the language taxonomy is registered (init, 0), before most plugins load their texts
      add_action('init', [$this, 'switchLocale'], 1);
      add_action('wp_head', [$this, 'hreflangLinks'], 2);
      add_action('admin_init', function() {
        $page = sanitize_key(wp_unslash($_GET['page'] ?? ''));
        $taxonomy = sanitize_key(wp_unslash($_GET['taxonomy'] ?? ''));
        if (strpos((string) $page, 'jinx-translat') === 0 || $taxonomy === 'jinx_language') {
          self::installMissingPacks();
        }
      });
    }

    /**
     * Frontend requests (incl. wc-ajax / REST calls with language prefix or ?lang=)
     */
    private function isFrontend()
    {
      return !is_admin() || wp_doing_ajax() && !empty($_REQUEST['lang']);
    }

    public function switchLocale(): void
    {
      if (!$this->isFrontend()) {
        return;
      }
      $lang = Language::requested();
      if (!$lang) {
        return;
      }
      $locale = self::availableLocale(Language::locale($lang));
      if ($locale && $locale !== determine_locale()) {
        switch_to_locale($locale);
      }
    }

    /**
     * WordPress can only switch to installed locales: fall back to an installed variant of the
     * same language (en_GB → en_US, de_AT → de_DE), '' if there is none
     */
    public static function availableLocale($locale)
    {
      $installed = array_merge(['en_US'], get_available_languages());
      if (in_array($locale, $installed, true)) {
        return $locale;
      }
      $language = strtok($locale, '_');
      foreach ($installed as $candidate) {
        if (strtok($candidate, '_') === $language) {
          return $candidate;
        }
      }
      return '';
    }

    /**
     * Install missing language packs when the Jinx Translate admin is opened
     */
    public static function installMissingPacks(): void
    {
      if (!current_user_can('install_languages')) {
        return;
      }
      $tried = (array) get_option('jinx_translate_language_packs_tried', []);
      foreach (Language::all() as $term) {
        $locale = Language::locale($term->slug);
        if ($locale && !in_array($locale, $tried, true)) {
          $tried[] = $locale;
          LanguageTaxonomy::ensureLanguagePack($locale);
        }
      }
      update_option('jinx_translate_language_packs_tried', $tried, false);
    }

    /**
     * <link rel="alternate" hreflang="…"> for every language with a published version of this page
     */
    public function hreflangLinks(): void
    {
      if (is_404() || is_search() || count(Language::all()) < 2) {
        return;
      }

      $links = [];
      $default = '';
      foreach (Switcher::items(['hide_untranslated' => true, 'flags' => false]) as $item) {
        $links[Language::hreflang($item['slug'])] = $item['url'];
        if ($item['slug'] === Language::base()) {
          $default = $item['url'];
        }
      }
      if (count($links) < 2) {
        return;
      }
      if ($default) {
        $links['x-default'] = $default;
      }

      foreach (apply_filters('jinx_translate_hreflang_links', $links) as $hreflang => $url) {
        printf('<link rel="alternate" hreflang="%s" href="%s" />'."\n", esc_attr($hreflang), esc_url($url));
      }
    }
  }
