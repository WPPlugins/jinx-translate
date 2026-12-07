<?php

  namespace Jinx\Translate\Core;

  class LanguageRouter
  {

    public function init(): void
    {
      // Run on template_redirect so we can do safe redirects before output
      add_action('template_redirect', [$this, 'detectAndRedirect'], 1);
      add_action('template_redirect', [$this, 'redirectToTranslation'], 2);

      // Strip /xx/ prefixes before WordPress parses the request, restore them afterwards
      add_filter('do_parse_request', [$this, 'handlePrefixRouting'], 1);
      add_action('parse_request', [$this, 'restoreRequestUri'], 1);
      add_filter('request', [$this, 'resolveTranslatedSlug']);

      // Filters to rewrite generated URLs
      add_filter('home_url', [$this, 'filterHomeUrl'], 10, 2);
      add_filter('post_link', [$this, 'filterPostLink'], 10, 2);
      add_filter('page_link', [$this, 'filterPostLink'], 10, 2);
      add_filter('post_type_link', [$this, 'filterPostLink'], 10, 2);
      add_filter('term_link', [$this, 'filterTermLink'], 10, 3);

      // The same slug may exist once per language
      add_filter('wp_unique_post_slug', [$this, 'allowSlugPerLanguage'], 10, 6);
    }

    /**
     * URL without language prefix / lang parameter
     */
    public static function stripLanguage($url)
    {
      $url = remove_query_arg('lang', $url);
      $home = rtrim(get_option('home'), '/').'/';
      if (strpos($url, $home) === 0) {
        $path = substr($url, strlen($home));
        $first = strtok($path, '/?#');
        if ($first !== false && in_array($first, Language::slugs(), true)) {
          return $home.ltrim(substr($path, strlen($first)), '/');
        }
      }
      return $url;
    }

    /**
     * URL of the current request, based on the configured site address (never the Host header)
     */
    public static function currentUrl()
    {
      $home = wp_parse_url(get_option('home'));
      $origin = ($home['scheme'] ?? 'http').'://'.($home['host'] ?? '').(isset($home['port']) ? ':'.$home['port'] : '');
      return $origin.esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '/'));
    }

    private static function isPrefixFormat()
    {
      return get_option('jinx_translate_url_format', 'param') === 'prefix';
    }

    /**
     * Get the URL with the correct language format applied.
     * An existing language prefix/parameter is replaced, never doubled.
     */
    public static function getLanguageUrl($url, $langSlug)
    {
      if (!self::isPrefixFormat()) {
        return add_query_arg('lang', $langSlug, $url);
      }

      // Avoid using home_url() here to prevent infinite loops when called from the home_url filter.
      $homeUrl = rtrim(get_option('home'), '/').'/';
      $homeUrlAlt = set_url_scheme($homeUrl, strpos($homeUrl, 'https:') === 0 ? 'http' : 'https');

      foreach ([$homeUrl, $homeUrlAlt] as $home) {
        if (strpos($url, $home) !== 0 && $url.'/' !== $home) {
          continue;
        }
        $path = ltrim((string) substr($url, strlen($home)), '/');

        // Strip an existing language prefix
        $parts = explode('/', $path, 2);
        $first = strtok($parts[0], '?#');
        if ($first !== false && in_array($first, Language::slugs(), true)) {
          $path = substr($path, strlen($first));
          $path = ltrim($path, '/');
        }

        return $home.$langSlug.'/'.$path;
      }

      // Fallback if not a standard internal URL
      return $url;
    }

    private $originalUri = null;

    /**
     * WP::parse_request() derives the home path from home_url(), which must stay unprefixed meanwhile
     */
    private $parsing = false;

    public function handlePrefixRouting($doParse)
    {
      if (is_admin() || !self::isPrefixFormat() || !isset($_SERVER['REQUEST_URI'])) {
        return $doParse;
      }

      $homePath = '/'.trim((string) wp_parse_url(get_option('home'), PHP_URL_PATH), '/');
      $homePath = rtrim($homePath, '/').'/';
      $uri = esc_url_raw(wp_unslash($_SERVER['REQUEST_URI']));
      if (strpos($uri, $homePath) !== 0) {
        return $doParse;
      }

      $rest = substr($uri, strlen($homePath));
      if (!preg_match('#^([a-z0-9_-]+)(/|\?|$)#i', $rest, $m) || !in_array($m[1], Language::slugs(), true)) {
        return $doParse;
      }

      $_GET['lang'] = $m[1];
      $this->originalUri = $uri;
      $this->parsing = true;
      // Let WordPress resolve the underlying post/page without the language prefix
      $_SERVER['REQUEST_URI'] = $homePath.ltrim(substr($rest, strlen($m[1])), '/');
      return $doParse;
    }

    /**
     * Put the prefix back, redirect_canonical() compares against the real request URI
     */
    public function restoreRequestUri($wp): void
    {
      if ($this->originalUri !== null) {
        $_SERVER['REQUEST_URI'] = $this->originalUri;
        $wp->set_query_var('lang', $_GET['lang']);
        $this->originalUri = null;
      }
      $this->parsing = false;
    }

    /**
     * Find a post by slug in a language (posts without language belong to the base language)
     */
    private function findBySlug($slug, $lang, $postType)
    {
      global $wpdb;
      $languagePosts = "SELECT tr.object_id FROM {$wpdb->term_relationships} tr
			JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'jinx_language'
			JOIN {$wpdb->terms} t ON t.term_id = tt.term_id";
      $condition = $wpdb->prepare("p.ID IN ( $languagePosts WHERE t.slug = %s )", $lang);
      if ($lang === Language::base()) {
        // Posts without language are originals in the base language
        $condition = "( $condition OR p.ID NOT IN ( $languagePosts ) )";
      }
      $statuses = is_user_logged_in() ? ['publish', 'private', 'draft', 'future', 'pending'] : ['publish'];

      $id = $wpdb->get_var($wpdb->prepare(
        "SELECT p.ID FROM {$wpdb->posts} p
			WHERE p.post_name = %s AND p.post_type = %s
			AND p.post_status IN (".implode(',', array_fill(0, count($statuses), '%s')).")
			AND $condition
			LIMIT 1",
        array_merge([$slug, $postType], $statuses)
      ));
      return $id ? get_post((int) $id) : null;
    }

    /**
     * Resolve /en/slug to the post with that slug in English (slugs may repeat across languages)
     */
    public function resolveTranslatedSlug($queryVars)
    {
      // Runs inside WP::parse_request(), the prefix was already detected in do_parse_request
      $lang = Language::requested();
      if (is_admin() || !$lang || !self::isPrefixFormat()) {
        return $queryVars;
      }

      if (!empty($queryVars['pagename'])) {
        $post = $this->findBySlug(basename($queryVars['pagename']), $lang, 'page');
        if ($post) {
          unset($queryVars['pagename']);
          $queryVars['page_id'] = $post->ID;
        }
      } elseif (!empty($queryVars['name'])) {
        $postType = $queryVars['post_type'] ?? 'post';
        $post = $this->findBySlug($queryVars['name'], $lang, $postType);
        if ($post) {
          unset($queryVars['name']);
          $queryVars['p'] = $post->ID;
          $queryVars['post_type'] = $post->post_type;
        }
      }

      return $queryVars;
    }

    /**
     * An original opened with another language prefix (/en/datenschutz) leads to its published translation
     */
    public function redirectToTranslation(): void
    {
      if (!is_singular() || !self::isPrefixFormat()) {
        return;
      }
      $lang = Language::requested();
      $post = get_queried_object();
      if (!$lang || !$post instanceof \WP_Post) {
        return;
      }

      $postLang = Language::ofPost($post->ID);
      if ($postLang === $lang) {
        return;
      }

      $target = self::translationFor($post, $lang);
      if ($target && $target->ID !== $post->ID) {
        wp_safe_redirect(get_permalink($target), 301);
        exit;
      }
    }

    /**
     * The published version of a post in a language (original or translation), null if none
     */
    public static function translationFor(\WP_Post $post, $lang)
    {
      $source = BlockTranslator::getSourcePost($post->ID);
      $target = Language::ofPost($source->ID) === $lang ? $source : BlockTranslator::findTranslation($source->ID, $lang);
      if (!$target || (get_post_status($target) !== 'publish' && !current_user_can('read_post', $target->ID))) {
        return null;
      }
      return $target;
    }

    public function filterHomeUrl($url, $path)
    {
      if (is_admin() || $this->parsing || !self::isPrefixFormat()) {
        return $url;
      }
      // Only modify if we are currently viewing a specific language
      $currentLang = Language::requested();
      if ($currentLang && !preg_match('#^/?(wp-admin|wp-content|wp-includes)\b#', (string) $path)) {
        return self::getLanguageUrl($url, $currentLang);
      }
      return $url;
    }

    /**
     * Post links always carry the language of the post itself
     */
    public function filterPostLink($permalink, $post)
    {
      // In the frontend, links point to the published version in the current language (menus, content, WooCommerce, …)
      $target = $this->versionForLink(get_post($post));
      if ($target) {
        return get_permalink($target);
      }

      if (!self::isPrefixFormat()) {
        return $permalink;
      }
      $post = get_post($post);
      $lang = $post ? Language::termOfPost($post->ID) : '';
      if (!$lang) {
        $lang = Language::requested();
      }
      return $lang ? self::getLanguageUrl($permalink, $lang) : $permalink;
    }

    /**
     * Published translation/original of a post in the requested language, null if the link stays
     */
    /**
     * Permalink of exactly this post (no switch to the current language), e.g. for the language switcher
     */
    public static function exactPermalink($post)
    {
      self::$exact = true;
      $url = get_permalink($post);
      self::$exact = false;
      return $url;
    }

    private static $exact = false;

    private function versionForLink($post)
    {
      static $resolving = false, $cache = [];
      if ($resolving || self::$exact || !$post instanceof \WP_Post || is_admin() && !wp_doing_ajax()) {
        return null;
      }
      $lang = Language::requested();
      if (!$lang || !in_array($post->post_type, (array) get_option('jinx_translate_post_types', ['post', 'page']), true)) {
        return null;
      }
      $key = $post->ID.':'.$lang;
      if (!array_key_exists($key, $cache)) {
        $resolving = true;
        $target = Language::ofPost($post->ID) === $lang ? null : self::translationFor($post, $lang);
        $resolving = false;
        $cache[$key] = $target && $target->ID !== $post->ID && $target->post_status === 'publish' ? $target : null;
      }
      return $cache[$key];
    }

    public function filterTermLink($termlink, $term, $taxonomy)
    {
      if (!self::isPrefixFormat()) {
        return $termlink;
      }
      $currentLang = Language::requested();
      return $currentLang ? self::getLanguageUrl($termlink, $currentLang) : $termlink;
    }

    /**
     * Undo the "-2" suffix when the conflicting posts are in other languages
     */
    public function allowSlugPerLanguage($slug, $postId, $postStatus, $postType, $postParent, $originalSlug)
    {
      if ($slug === $originalSlug || !$postId) {
        return $slug;
      }
      $lang = Language::ofPost($postId);

      $conflicts = get_posts([
        'post_name__in'    => [$originalSlug],
        'post_type'        => $postType,
        'post_status'      => 'any',
        'post__not_in'     => [$postId],
        'posts_per_page'   => -1,
        'fields'           => 'ids',
        'suppress_filters' => true,
      ]);
      foreach ($conflicts as $conflictId) {
        $sameParent = !is_post_type_hierarchical($postType) || (int) wp_get_post_parent_id($conflictId) === (int) $postParent;
        if ($sameParent && Language::ofPost($conflictId) === $lang) {
          return $slug; // real conflict within the language, keep WordPress' suffix
        }
      }
      return $originalSlug;
    }

    public function detectAndRedirect(): void
    {
      if (is_admin() || wp_doing_ajax() || wp_doing_cron()) {
        return;
      }

      // Don't interfere with REST API requests
      if (defined('REST_REQUEST') && REST_REQUEST) {
        return;
      }

      $autoDetect = get_option('jinx_translate_auto_detect', '0');
      if ($autoDetect !== '1') {
        return;
      }

      $cookieName = 'jinx_language_detected';
      $currentLangInUrl = Language::requested();

      // If user explicitly requests a language, we remember it and stop auto-redirecting
      if ($currentLangInUrl) {
        if (sanitize_title(wp_unslash($_COOKIE[$cookieName] ?? '')) !== $currentLangInUrl) {
          setcookie($cookieName, $currentLangInUrl, time() + YEAR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN);
        }
        return;
      }

      // If we already detected or user set a cookie, load that language if no lang parameter is present
      if (isset($_COOKIE[$cookieName])) {
        $this->redirectToLang(sanitize_title(wp_unslash($_COOKIE[$cookieName])));
        return;
      }

      // Determine language from browser
      $browserLang = $this->getBrowserLanguage();
      $match = '';
      foreach (Language::all() as $lang) {
        // E.g., if browser is 'de-DE' or 'de', and slug is 'de'
        if (stripos($browserLang, $lang->slug) === 0) {
          $match = $lang->slug;
          break;
        }
      }

      // Fallback to base language if no match
      if (!$match) {
        $match = Language::base();
      }

      if ($match) {
        setcookie($cookieName, $match, time() + YEAR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN);
        $this->redirectToLang($match);
      }
    }

    private function getBrowserLanguage()
    {
      if (isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
        $langs = explode(',', sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT_LANGUAGE'])));
        if (!empty($langs)) {
          // Returns something like 'de-DE' or 'en-US'
          return trim($langs[0]);
        }
      }
      return '';
    }

    private function redirectToLang($langSlug): void
    {
      if (!in_array($langSlug, Language::slugs(), true) || Language::requested() === $langSlug) {
        return;
      }

      $url = self::currentUrl();
      if (is_singular() && ($target = self::translationFor(get_queried_object(), $langSlug))) {
        $url = get_permalink($target);
      }
      // Depends on cookie/browser: a page cache must never store this redirect
      if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
      }
      nocache_headers();
      header('Vary: Accept-Language, Cookie', false);
      wp_safe_redirect(self::getLanguageUrl($url, $langSlug));
      exit;
    }
  }
