<?php

  namespace Jinx\Translate\Core;

  /**
   * Central helper for language lookups.
   */
  class Language
  {

    private static $current = null;
    private static $terms = null;

    /**
     * Forget cached data, e.g. after switch_to_blog() in a network
     */
    public static function reset(): void
    {
      self::$terms = null;
      self::$current = null;
    }

    /**
     * All configured languages (jinx_language terms)
     *
     * @return \WP_Term[]
     */
    public static function all()
    {
      if (self::$terms === null) {
        // Too early (e.g. home_url before init): don't cache the empty result
        if (!taxonomy_exists('jinx_language')) {
          return [];
        }
        $terms = get_terms([
          'taxonomy'   => 'jinx_language',
          'hide_empty' => false,
        ]);
        self::$terms = is_wp_error($terms) ? [] : $terms;
      }
      return self::$terms;
    }

    public static function slugs()
    {
      return wp_list_pluck(self::all(), 'slug');
    }

    public static function get($slug)
    {
      foreach (self::all() as $term) {
        if ($term->slug === $slug) {
          return $term;
        }
      }
      return null;
    }

    public static function base()
    {
      $base = get_option('jinx_translate_base_language', '');
      if (!$base) {
        $all = self::all();
        $base = $all ? $all[0]->slug : '';
      }
      return $base;
    }

    /**
     * Human readable name for prompts and UI, e.g. "Englisch (English, en)"
     */
    public static function label($slug)
    {
      $term = self::get($slug);
      if (!$term) {
        return $slug;
      }
      $native = get_term_meta($term->term_id, 'jinx_native_name', true);
      $parts = array_filter(array_unique([$native, $term->slug]));
      return $term->name.($parts ? ' ('.implode(', ', $parts).')' : '');
    }

    /**
     * Language of the current frontend request (param, prefix or base language)
     */
    public static function current()
    {
      if (self::$current !== null) {
        return self::$current;
      }

      $lang = self::requested();
      if (!$lang) {
        // No languages yet: the language WordPress was set up in (the option, get_locale() may already be switched)
        $lang = self::base() ?: strtolower(strtok(get_option('WPLANG') ?: 'en_US', '_'));
      }

      if (did_action('init')) {
        self::$current = $lang;
      }
      return $lang;
    }

    /**
     * Language explicitly requested via ?lang= or URL prefix, '' if none
     */
    public static function requested()
    {
      $lang = isset($_GET['lang']) ? sanitize_title(wp_unslash($_GET['lang'])) : '';

      // Prefix routing is resolved in parse_request, which runs after init, so parse the URI directly
      if (!$lang && get_option('jinx_translate_url_format', 'param') === 'prefix' && isset($_SERVER['REQUEST_URI'])) {
        $homePath = trim((string) wp_parse_url(get_option('home'), PHP_URL_PATH), '/');
        $path = trim((string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_PATH), '/');
        if ($homePath && strpos($path, $homePath) === 0) {
          $path = trim(substr($path, strlen($homePath)), '/');
        }
        $first = strtok($path, '/');
        if ($first && in_array($first, self::slugs(), true)) {
          $lang = $first;
        }
      }

      return $lang && in_array($lang, self::slugs(), true) ? $lang : '';
    }

    /**
     * WordPress locale of a language (e.g. en_GB), used to load WordPress/theme/plugin translations
     */
    public static function locale($slug)
    {
      $term = self::get($slug);
      $locale = $term ? get_term_meta($term->term_id, 'jinx_locale', true) : '';
      if ($locale) {
        return $locale;
      }
      if ($slug === self::base()) {
        return get_option('WPLANG') ?: 'en_US';
      }
      return self::guessLocale($slug, $term ? get_term_meta($term->term_id, 'jinx_flag_preset', true) : '');
    }

    /**
     * Default locale for a language code, the flag decides between variants (🇬🇧 → en_GB)
     */
    public static function guessLocale($slug, $flag = '')
    {
      $byFlag = ['🇬🇧' => 'en_GB', '🇺🇸' => 'en_US', '🇦🇹' => 'de_AT', '🇨🇭' => 'de_CH', '🇩🇪' => 'de_DE', '🇧🇷' => 'pt_BR', '🇵🇹' => 'pt_PT'];
      if (isset($byFlag[$flag]) && strpos($byFlag[$flag], substr($slug, 0, 2)) === 0) {
        return $byFlag[$flag];
      }
      $map = [
        'de' => 'de_DE', 'en' => 'en_US', 'fr' => 'fr_FR', 'es' => 'es_ES', 'it' => 'it_IT', 'nl' => 'nl_NL',
        'pt' => 'pt_PT', 'pl' => 'pl_PL', 'cs' => 'cs_CZ', 'sv' => 'sv_SE', 'da' => 'da_DK', 'fi' => 'fi',
        'ru' => 'ru_RU', 'tr' => 'tr_TR', 'ja' => 'ja', 'zh' => 'zh_CN', 'ko' => 'ko_KR', 'el' => 'el',
        'hu' => 'hu_HU', 'ro' => 'ro_RO', 'uk' => 'uk', 'nb' => 'nb_NO', 'no' => 'nb_NO', 'hr' => 'hr', 'sk' => 'sk_SK',
      ];
      return $map[strtolower($slug)] ?? strtolower($slug);
    }

    /**
     * Language tag for hreflang / lang attributes, e.g. en-GB
     */
    public static function hreflang($slug)
    {
      return str_replace('_', '-', self::locale($slug));
    }

    /**
     * Flag as maintained for the language (custom image or emoji preset), '' if none
     */
    public static function flagHtml(\WP_Term $term, $class = 'jinx-flag')
    {
      $customId = get_term_meta($term->term_id, 'jinx_flag_custom_id', true);
      if ($customId && ($url = wp_get_attachment_image_url($customId, 'thumbnail'))) {
        return '<img class="'.esc_attr($class).'" src="'.esc_url($url).'" alt="">';
      }
      $preset = get_term_meta($term->term_id, 'jinx_flag_preset', true);
      return $preset && $preset !== 'none' ? '<span class="'.esc_attr($class).'" aria-hidden="true">'.esc_html($preset).'</span>' : '';
    }

    /**
     * Explicit language of a post ('' if it has none)
     */
    public static function termOfPost($postId)
    {
      $terms = get_the_terms($postId, 'jinx_language');
      return $terms && !is_wp_error($terms) ? $terms[0]->slug : '';
    }

    /**
     * Language of a post (falls back to the base language)
     */
    public static function ofPost($postId)
    {
      // get_the_terms() uses the object term cache (primed for posts of a query)
      $terms = get_the_terms($postId, 'jinx_language');
      if ($terms && !is_wp_error($terms)) {
        return $terms[0]->slug;
      }
      return self::base();
    }
  }
