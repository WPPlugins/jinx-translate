<?php

  namespace Jinx\Translate\Compat;

  use Jinx\Translate\Core\BlockTranslator;
  use Jinx\Translate\Core\Language;
  use Jinx\Translate\Core\LanguageRouter;

  /**
   * Page cache compatibility.
   *
   * Every language has its own URL (prefix or ?lang=), so caches keep the languages apart by
   * themselves. What caches can't know: a change on one language version also changes the
   * others (language switcher, hreflang), and string/term translations change every page.
   */
  class Cache
  {

    private $purgedAll = false;

    public function init(): void
    {
      // A post and its translations always together
      add_action('jinx_translate_post_saved', [$this, 'purgeVersions'], 20, 2);
      add_action('jinx_translate_translation_synced', [$this, 'purgeVersions'], 20, 2);

      // Site-wide changes
      add_action('jinx_translate_strings_saved', [$this, 'purgeAll']);
      add_action('jinx_translate_terms_saved', [$this, 'purgeAll']);
      add_action('updated_option', [$this, 'purgeOnSettings']);

      // Jinx Fast-Cache: whenever it flushes/warms a URL, include the other language versions
      add_filter('jinx_fast_cache_flush', [$this, 'expandUrls']);
      add_filter('jinx_fast_cache_warm', [$this, 'expandUrls']);
    }

    /**
     * All language versions of a post: original + translations (IDs)
     */
    private function versions($postId)
    {
      $source = BlockTranslator::getSourcePost((int) $postId);
      if (!$source) {
        return [];
      }
      return array_values(array_unique(array_merge([$source->ID], array_values(BlockTranslator::translationsOf($source->ID)))));
    }

    public function purgeVersions($translationId, $sourceId): void
    {
      foreach ($this->versions($sourceId) as $id) {
        $this->purgePost($id);
      }
    }

    /**
     * Purge one post in the common cache plugins
     */
    public function purgePost($postId): void
    {
      $url = LanguageRouter::exactPermalink($postId);

      clean_post_cache($postId); // several cache plugins listen to this

      if (function_exists('rocket_clean_post')) {
        rocket_clean_post($postId); // WP Rocket
      }
      if (function_exists('w3tc_flush_post')) {
        w3tc_flush_post($postId); // W3 Total Cache
      }
      if (function_exists('wp_cache_post_change')) {
        wp_cache_post_change($postId); // WP Super Cache
      }
      if (function_exists('wpfc_clear_post_cache_by_id')) {
        wpfc_clear_post_cache_by_id($postId); // WP Fastest Cache
      }
      if ($url && function_exists('sg_cachepress_purge_cache')) {
        sg_cachepress_purge_cache($url); // SiteGround Optimizer
      }
      do_action('litespeed_purge_post', $postId); // LiteSpeed Cache
      do_action('cache_enabler_clear_page_cache_by_post', $postId); // Cache Enabler

      do_action('jinx_translate_purge_post', $postId, $url);
    }

    /**
     * Purge the whole page cache (once per request)
     */
    public function purgeAll(): void
    {
      if ($this->purgedAll) {
        return;
      }
      $this->purgedAll = true;

      if (function_exists('rocket_clean_domain')) {
        rocket_clean_domain();
      }
      if (function_exists('w3tc_flush_all')) {
        w3tc_flush_all();
      }
      if (function_exists('wp_cache_clear_cache')) {
        wp_cache_clear_cache();
      }
      if (function_exists('wpfc_clear_all_cache')) {
        wpfc_clear_all_cache(true);
      }
      if (function_exists('sg_cachepress_purge_everything')) {
        sg_cachepress_purge_everything();
      }
      do_action('litespeed_purge_all');
      do_action('cache_enabler_clear_complete_cache');

      do_action('jinx_translate_purge_all');
    }

    /**
     * Settings that affect every page (URL format, switcher in menus, languages, …)
     */
    public function purgeOnSettings($option): void
    {
      $siteWide = ['jinx_translate_url_format', 'jinx_translate_menu_switcher', 'jinx_translate_post_types', 'jinx_translate_taxonomies', 'jinx_translate_base_language', 'jinx_translate_meta_config'];
      if (in_array($option, $siteWide, true)) {
        $this->purgeAll();
      }
    }

    /**
     * Add the other language versions of the given URLs (same path in every language, plus
     * the translations/original of a post with their own slugs)
     */
    public function expandUrls($urls)
    {
      if (!is_array($urls) || !$urls || count(Language::all()) < 2) {
        return $urls;
      }
      $result = $urls;
      foreach ($urls as $url) {
        if (!is_string($url) || $url === '') {
          continue;
        }
        foreach (Language::slugs() as $slug) {
          $result[] = LanguageRouter::getLanguageUrl($url, $slug);
        }
        $postId = url_to_postid(LanguageRouter::stripLanguage($url));
        if ($postId) {
          foreach ($this->versions($postId) as $id) {
            $permalink = LanguageRouter::exactPermalink($id);
            if ($permalink) {
              $result[] = $permalink;
            }
          }
        }
      }
      return array_values(array_unique($result));
    }
  }
