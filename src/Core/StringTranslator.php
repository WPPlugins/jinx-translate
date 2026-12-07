<?php

  namespace Jinx\Translate\Core;

  class StringTranslator
  {

    const OPTIONS_DOMAIN = 'wp-options';

    private $translations = [];
    private $currentLang = '';
    private $loaded = false;

    public function init(): void
    {
      add_action('init', [$this, 'loadTranslations']);

      // Site title and tagline per language (also used by Seo plugins, e.g. %sitename%)
      foreach (self::translatableOptions() as $option) {
        add_filter("option_{$option}", [$this, 'translateOption'], 10, 2);
        add_action("update_option_{$option}", [$this, 'registerOptionStrings']);
      }
      add_action('admin_init', [$this, 'registerOptionStrings']);
      add_filter('gettext', [$this, 'translateString'], 20, 3);
      add_filter('gettext_with_context', [$this, 'translateStringWithContext'], 20, 4);
    }

    public function getCurrentLanguage()
    {
      if (empty($this->currentLang)) {
        $this->currentLang = Language::current();
      }
      return $this->currentLang;
    }

    public static function flushCache($lang = null): void
    {
      $langs = $lang ? [$lang] : Language::slugs();
      foreach ($langs as $slug) {
        delete_transient('jinx_strings_'.$slug);
      }
    }

    public static function translatableOptions()
    {
      return (array) apply_filters('jinx_translate_options', ['blogname', 'blogdescription']);
    }

    /**
     * Keep the option strings in the string table (domain "wp-options", context = option name).
     * A changed option updates the original in place, so existing translations stay attached.
     */
    public function registerOptionStrings(): void
    {
      global $wpdb;
      $tableStrings = $wpdb->prefix.'jinx_strings';
      foreach (self::translatableOptions() as $option) {
        remove_filter("option_{$option}", [$this, 'translateOption'], 10);
        $value = (string) get_option($option, '');
        add_filter("option_{$option}", [$this, 'translateOption'], 10, 2);
        if (trim($value) === '') {
          continue;
        }
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, original_value FROM $tableStrings WHERE domain = %s AND context = %s", self::OPTIONS_DOMAIN, $option));
        if (!$row) {
          $wpdb->insert($tableStrings, ['domain' => self::OPTIONS_DOMAIN, 'name' => $option, 'original_value' => $value, 'context' => $option]);
        } elseif ($row->original_value !== $value) {
          $wpdb->update($tableStrings, ['original_value' => $value], ['id' => $row->id]);
          self::flushCache();
        }
      }
    }

    public function translateOption($value, $option)
    {
      // Languages are known after init (taxonomy); the backend shows the original
      if (!did_action('init') || (is_admin() && !wp_doing_ajax()) || !is_string($value) || $value === '') {
        return $value;
      }
      if ($this->getCurrentLanguage() === Language::base()) {
        return $value;
      }
      if (!$this->loaded) {
        $this->loadTranslations();
      }
      return $this->translations[self::OPTIONS_DOMAIN.'||'.$option.'||'.$value] ?? $value;
    }

    public function loadTranslations(): void
    {
      if (is_admin() && !wp_doing_ajax()) {
        return; // Don't translate backend unless specified
      }
      if ($this->loaded) {
        return;
      }
      $this->loaded = true;

      $lang = $this->getCurrentLanguage();
      $cached = get_transient('jinx_strings_'.$lang);
      if (is_array($cached)) {
        $this->translations = $cached;
        return;
      }

      global $wpdb;
      $tableStrings = $wpdb->prefix.'jinx_strings';
      $tableTranslations = $wpdb->prefix.'jinx_string_translations';

      $results = $wpdb->get_results($wpdb->prepare("
			SELECT s.original_value, s.context, s.domain, t.translated_value
			FROM $tableStrings s
			JOIN $tableTranslations t ON s.id = t.string_id
			WHERE t.language = %s AND t.translated_value <> ''
		", $lang));

      foreach ((array) $results as $row) {
        $key = $row->domain.'||'.$row->context.'||'.$row->original_value;
        $this->translations[$key] = $row->translated_value;
      }

      set_transient('jinx_strings_'.$lang, $this->translations, DAY_IN_SECONDS);
    }

    public function translateString($translation, $text, $domain)
    {
      $key = $domain.'||||'.$text;
      if (isset($this->translations[$key])) {
        return $this->translations[$key];
      }

      // Optional: Auto-register string if not found
      // $this->registerString($text, $domain, '');

      return $translation;
    }

    public function translateStringWithContext($translation, $text, $context, $domain)
    {
      $key = $domain.'||'.$context.'||'.$text;
      if (isset($this->translations[$key])) {
        return $this->translations[$key];
      }

      return $translation;
    }

    public function registerString($text, $domain, $context = ''): void
    {
      global $wpdb;
      $tableStrings = $wpdb->prefix.'jinx_strings';

      $exists = $wpdb->get_var($wpdb->prepare("
			SELECT id FROM $tableStrings
			WHERE original_value = %s AND domain = %s AND context = %s
		", $text, $domain, $context));

      if (!$exists) {
        $wpdb->insert($tableStrings, [
          'domain'         => $domain,
          'name'           => wp_trim_words($text, 5),
          'original_value' => $text,
          'context'        => $context
        ]);
      }
    }
  }
