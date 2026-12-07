<?php

  namespace Jinx\Translate\Core;

  /**
   * Which post meta of which post type is translated:
   *
   * - original:  not translatable, translations always read the value of the original (live)
   * - copy:      translatable, but 1:1 copied from the original until a translation is entered
   * - translate: has to be translated (counts in the progress, included in machine translation)
   */
  class MetaConfig
  {

    const OPTION = 'jinx_translate_meta_config';
    const ORIGINAL = 'original';
    const COPY = 'copy';
    const TRANSLATE = 'translate';

    private static $config = null;
    private static $resolving = false;

    public static function reset(): void
    {
      self::$config = null;
    }

    public function init(): void
    {
      add_filter('get_post_metadata', [$this, 'readFromOriginal'], 10, 4);
      add_action('admin_init', [$this, 'migrateLegacyOption']);
    }

    /**
     * Meta that belongs to each post itself and is never taken from the original
     */
    public static function internalKeys()
    {
      return apply_filters('jinx_translate_meta_not_synced', [
        '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_encloseme', '_pingme',
        '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug',
        '_jinx_segments', '_jinx_translation_of', '_jinx_translation_group', '_jinx_meta_keys',
      ]);
    }

    public static function isInternal($key)
    {
      return in_array($key, self::internalKeys(), true) || strpos($key, '_jinx') === 0;
    }

    public static function config()
    {
      if (self::$config === null) {
        $config = get_option(self::OPTION, []);
        self::$config = is_array($config) ? $config : [];
      }
      return self::$config;
    }

    /**
     * Modes used when nothing is configured, e.g. Seo fields of Rank Math / Yoast: [ key => mode ]
     */
    public static function defaultModes($postType)
    {
      // Called on every meta read of translations: filter once per post type and request
      static $cache = [];
      if (!isset($cache[$postType]) || !did_action('wp_loaded')) {
        $cache[$postType] = (array) apply_filters('jinx_translate_default_meta_modes', [], $postType);
      }
      return $cache[$postType];
    }

    public static function mode($postType, $key)
    {
      $mode = self::config()[$postType][$key] ?? self::defaultModes($postType)[$key] ?? self::ORIGINAL;
      return in_array($mode, [self::ORIGINAL, self::COPY, self::TRANSLATE], true) ? $mode : self::ORIGINAL;
    }

    /**
     * Keys that appear in the editor: [ key => copy|translate ]
     */
    public static function editableKeys($postType)
    {
      $modes = array_merge(self::defaultModes($postType), self::config()[$postType] ?? []);
      return array_filter($modes, function($mode) {
        return in_array($mode, [self::COPY, self::TRANSLATE], true);
      });
    }

    public static function sanitize($value)
    {
      $clean = [];
      foreach ((array) $value as $postType => $keys) {
        $postType = sanitize_key($postType);
        foreach ((array) $keys as $key => $mode) {
          $key = sanitize_text_field($key);
          // Settings form: [ on => 0|1, mode => copy|translate ]
          if (is_array($mode)) {
            $mode = !empty($mode['on']) ? ($mode['mode'] ?? self::TRANSLATE) : self::ORIGINAL;
          }
          if ($key === '' || !in_array($mode, [self::ORIGINAL, self::COPY, self::TRANSLATE], true)) {
            continue;
          }
          // Only store deviations from the default (defaults can be switched off explicitly)
          $default = self::defaultModes($postType)[$key] ?? self::ORIGINAL;
          if ($mode !== $default) {
            $clean[$postType][$key] = $mode;
          }
        }
      }
      self::$config = null;
      return $clean;
    }

    /**
     * Old setting "Meta Keys" (comma separated, all post types) becomes "translate"
     */
    public function migrateLegacyOption(): void
    {
      $legacy = get_option('jinx_translate_meta_keys', null);
      if ($legacy === null) {
        return;
      }
      $config = self::config();
      foreach (array_filter(array_map('trim', explode(',', (string) $legacy))) as $key) {
        foreach ((array) get_option('jinx_translate_post_types', ['post', 'page']) as $postType) {
          $config[$postType][$key] = $config[$postType][$key] ?? self::TRANSLATE;
        }
      }
      update_option(self::OPTION, $config);
      delete_option('jinx_translate_meta_keys');
      self::$config = null;
    }

    /**
     * Known Seo fields
     */
    public static function knownLabels()
    {
      return apply_filters('jinx_translate_meta_labels', [
        '_yoast_wpseo_title'                 => 'Yoast: SEO-Titel',
        '_yoast_wpseo_metadesc'              => 'Yoast: Meta-Beschreibung',
        '_yoast_wpseo_focuskw'               => 'Yoast: Fokus-Keyphrase',
        '_yoast_wpseo_opengraph-title'       => 'Yoast: Social-Titel',
        '_yoast_wpseo_opengraph-description' => 'Yoast: Social-Beschreibung',
        'rank_math_title'                    => 'Rank Math: SEO-Titel',
        'rank_math_description'              => 'Rank Math: Meta-Beschreibung',
        'rank_math_focus_keyword'            => 'Rank Math: Fokus-Keyword',
        '_aioseo_title'                      => 'AIOSEO: Titel',
        '_aioseo_description'                => 'AIOSEO: Beschreibung',
      ]);
    }

    public static function label($postType, $key)
    {
      $known = self::knownLabels();
      if (isset($known[$key])) {
        return $known[$key];
      }
      $registered = get_registered_meta_keys('post', $postType);
      return !empty($registered[$key]['description']) ? $registered[$key]['description'] : $key;
    }

    /**
     * Meta keys used by a post type (existing values, registered meta, configured keys)
     *
     * @return array [ key => [ 'label', 'example', 'mode', 'suggest' ] ]
     */
    public static function discover($postType)
    {
      global $wpdb;

      $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT pm.meta_key, MAX(pm.meta_value) AS example
			FROM {$wpdb->postmeta} pm
			JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			LEFT JOIN {$wpdb->postmeta} tr ON tr.post_id = p.ID AND tr.meta_key = '_jinx_translation_of'
			WHERE p.post_type = %s AND p.post_status NOT IN ( 'auto-draft', 'trash', 'inherit' )
				AND tr.meta_id IS NULL -- examples from originals only
			GROUP BY pm.meta_key
			ORDER BY pm.meta_key
			LIMIT 300",
        $postType
      ));

      $known = self::knownLabels();
      $keys = [];
      foreach ($rows as $row) {
        $keys[$row->meta_key] = $row->example;
      }
      foreach (array_keys(get_registered_meta_keys('post', $postType)) as $key) {
        $keys += [$key => ''];
      }
      foreach (array_keys(self::config()[$postType] ?? []) as $key) {
        $keys += [$key => ''];
      }

      $fields = [];
      foreach ($keys as $key => $example) {
        // Hidden meta is technical, except known Seo fields
        if (self::isInternal($key) || ($key[0] === '_' && !isset($known[$key]) && !isset(self::config()[$postType][$key]))) {
          continue;
        }
        $value = maybe_unserialize($example);
        $fields[$key] = [
          'label'   => self::label($postType, $key),
          'example' => is_string($value) ? wp_html_excerpt(wp_strip_all_tags($value), 50, '…') : (is_scalar($value) ? (string) $value : __('(Liste/Objekt)', 'jinx-translate')),
          'mode'    => self::mode($postType, $key),
          'suggest' => is_string($value) && self::looksLikeText($value),
        ];
      }

      uasort($fields, function($a, $b) {
        return [!$a['suggest'], $a['label']] <=> [!$b['suggest'], $b['label']];
      });
      return $fields;
    }

    /**
     * Prose rather than numbers, URLs or identifiers
     */
    public static function looksLikeText($value)
    {
      $text = wp_strip_all_tags((string) $value);
      return strlen($value) <= 5000
        && preg_match('/\p{L}{2}/u', $text)
        && !preg_match('#^(https?:|mailto:|field_)#', $value)
        && !preg_match('/^[a-z0-9_-]+$/', $value);
    }

    /**
     * Translations read "not translatable" meta from their original
     */
    public function readFromOriginal($value, $objectId, $metaKey, $single)
    {
      if (self::$resolving || $value !== null || ($metaKey !== '' && self::isInternal($metaKey))) {
        return $value;
      }

      self::$resolving = true;
      $sourceId = (int) get_post_meta($objectId, '_jinx_translation_of', true);
      if (!$sourceId || $sourceId === (int) $objectId) {
        self::$resolving = false;
        return $value;
      }
      $postType = get_post_type($objectId);

      // All meta at once (e.g. WooCommerce product data): original values for "not translatable" keys
      if ($metaKey === '') {
        $own = get_post_meta($objectId);
        foreach (get_post_meta($sourceId) as $key => $values) {
          if (!self::isInternal($key) && self::mode($postType, $key) === self::ORIGINAL) {
            $own[$key] = $values;
          }
        }
        self::$resolving = false;
        return $own;
      }

      // A field the original doesn't have doesn't exist for the translation either (metadata_exists())
      $useOriginal = self::mode($postType, $metaKey) === self::ORIGINAL && metadata_exists('post', $sourceId, $metaKey);
      $original = $useOriginal ? get_post_meta($sourceId, $metaKey, $single) : null;
      self::$resolving = false;

      if (!$useOriginal) {
        return $value;
      }
      return $single ? [$original] : $original;
    }

  }
