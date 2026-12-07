<?php

  namespace Jinx\Translate\Core;

  /**
   * Lists in the frontend (blog, archives, search, feeds) only show content of the current language.
   * Originals without language belong to the base language, post types that are not translatable
   * are always shown.
   */
  class Search
  {

    public function init(): void
    {
      add_action('pre_get_posts', [$this, 'markQuery']);
      add_filter('posts_where', [$this, 'filterWhere'], 10, 2);

      // Previous/next post links use their own SQL
      add_filter('get_previous_post_where', [$this, 'adjacentWhere'], 10, 5);
      add_filter('get_next_post_where', [$this, 'adjacentWhere'], 10, 5);
    }

    /**
     * Adjacent posts stay within the language of the current post
     */
    public function adjacentWhere($where, $inSameTerm, $excludedTerms, $taxonomy, $post)
    {
      if (!$post || !in_array($post->post_type, (array) get_option('jinx_translate_post_types', ['post', 'page']), true)) {
        return $where;
      }
      $lang = Language::ofPost($post->ID);
      return Language::get($lang) ? $where.' AND '.$this->languageCondition($lang, 'p.ID') : $where;
    }

    /**
     * SQL condition: post (column) is in the language; for the base language also posts without language
     */
    private function languageCondition($lang, $column)
    {
      global $wpdb;
      $languageTerms = "SELECT tr.object_id FROM {$wpdb->term_relationships} tr
			JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
			WHERE tt.taxonomy = 'jinx_language'";
      $conditions = ["$column IN ($languageTerms AND ".$wpdb->prepare('t.slug = %s', $lang).')'];
      if ($lang === Language::base()) {
        $conditions[] = "$column NOT IN ($languageTerms)";
      }
      return '( '.implode(' OR ', $conditions).' )';
    }

    /**
     * All list queries in the frontend: main query (blog, archives, search, feeds) and further
     * loops like query blocks or "related posts". Lookups of specific posts are left alone,
     * get_posts() is not affected (suppress_filters).
     */
    public function markQuery($query): void
    {
      if (is_admin() || $query->is_singular() || $query->get('jinx_all_languages')) {
        return;
      }
      foreach (['p', 'page_id', 'name', 'pagename', 'attachment_id'] as $var) {
        if ($query->get($var)) {
          return;
        }
      }
      if ($query->get('post__in') || $query->get('post_parent__in')) {
        return;
      }
      if ($query->is_main_query() && !($query->is_home() || $query->is_archive() || $query->is_search() || $query->is_feed())) {
        return;
      }
      // Only a configured language filters: without languages (fresh install) everything stays visible
      $lang = Language::current();
      if (Language::get($lang)) {
        $query->set('jinx_language_filter', $lang);
      }
    }

    public function filterWhere($where, $query)
    {
      $lang = $query->get('jinx_language_filter');
      if (!$lang) {
        return $where;
      }
      global $wpdb;

      $types = array_diff((array) get_option('jinx_translate_post_types', ['post', 'page']), ['attachment']);
      if (!$types) {
        return $where;
      }
      $typesSql = implode(',', array_map(function($type) use ($wpdb) {
        return $wpdb->prepare('%s', $type);
      }, $types));

      return $where." AND ( {$wpdb->posts}.post_type NOT IN ($typesSql) OR ".$this->languageCondition($lang, "{$wpdb->posts}.ID").' )';
    }
  }
