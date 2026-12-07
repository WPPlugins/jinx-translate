<?php

  namespace Jinx\Translate\Compat;

  use Jinx\Translate\Core\MetaConfig;

  /**
   * Seo plugins (Rank Math, Yoast Seo): texts are translated by default,
   * custom canonical URLs are never inherited from the original.
   */
  class Seo
  {

    /**
     * Text fields that have to be translated
     */
    const TRANSLATE = [
      // Rank Math
      'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword',
      'rank_math_facebook_title', 'rank_math_facebook_description',
      'rank_math_twitter_title', 'rank_math_twitter_description',
      'rank_math_breadcrumb_title',
      // Yoast Seo
      '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw',
      '_yoast_wpseo_opengraph-title', '_yoast_wpseo_opengraph-description',
      '_yoast_wpseo_twitter-title', '_yoast_wpseo_twitter-description',
      '_yoast_wpseo_bctitle',
    ];

    /**
     * Fields that belong to each language version itself (a canonical of the original would hide the translation)
     */
    const PER_TRANSLATION = ['rank_math_canonical_url', '_yoast_wpseo_canonical'];

    public function init(): void
    {
      add_filter('jinx_translate_default_meta_modes', [$this, 'defaultModes']);
      add_filter('jinx_translate_meta_not_synced', [$this, 'notSynced']);
      add_filter('jinx_translate_meta_labels', [$this, 'labels']);
      add_action('jinx_translate_post_saved', [$this, 'dropInherited'], 10, 2);
      add_action('jinx_translate_translation_synced', [$this, 'dropInherited'], 10, 2);
    }

    /**
     * Remove per-translation values that were copied from the original by earlier versions
     */
    public function dropInherited($translationId, $sourceId): void
    {
      foreach (self::PER_TRANSLATION as $key) {
        $value = get_post_meta($translationId, $key, true);
        if ($value !== '' && $value === get_post_meta($sourceId, $key, true)) {
          delete_post_meta($translationId, $key);
        }
      }
    }

    public function defaultModes($modes)
    {
      return array_merge(array_fill_keys(self::TRANSLATE, MetaConfig::TRANSLATE), $modes);
    }

    public function notSynced($keys)
    {
      return array_merge($keys, self::PER_TRANSLATION);
    }

    public function labels($labels)
    {
      return $labels + [
        'rank_math_facebook_title'       => 'Rank Math: Facebook-Titel',
        'rank_math_facebook_description' => 'Rank Math: Facebook-Beschreibung',
        'rank_math_twitter_title'        => 'Rank Math: X/Twitter-Titel',
        'rank_math_twitter_description'  => 'Rank Math: X/Twitter-Beschreibung',
        'rank_math_breadcrumb_title'     => 'Rank Math: Breadcrumb-Titel',
        '_yoast_wpseo_twitter-title'     => 'Yoast: X/Twitter-Titel',
        '_yoast_wpseo_twitter-description' => 'Yoast: X/Twitter-Beschreibung',
        '_yoast_wpseo_bctitle'           => 'Yoast: Breadcrumb-Titel',
      ];
    }
  }
