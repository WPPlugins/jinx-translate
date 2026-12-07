<?php

  namespace Jinx\Translate\Admin;

  use Jinx\Translate\Core\Language;

  /**
   * Language filter for the admin post lists, switchable via the admin bar.
   * Stored per user, defaults to the original (base) language.
   */
  class AdminLanguage
  {

    const META = 'jinx_admin_language';
    const ALL = 'all';

    public function init(): void
    {
      add_action('admin_init', [$this, 'handleSwitch']);
      add_action('admin_bar_menu', [$this, 'adminBar'], 100);
      add_action('admin_enqueue_scripts', [$this, 'adminBarStyle']);
      add_action('pre_get_posts', [$this, 'filterList']);
    }

    public static function current()
    {
      // Per site in a network (falls back to the former network-wide value)
      $lang = get_user_option(self::META);
      if ($lang === self::ALL || ($lang && Language::get($lang))) {
        return $lang;
      }
      return Language::base() ?: self::ALL;
    }

    public function handleSwitch(): void
    {
      if (!isset($_GET['jinx_admin_lang']) || !current_user_can('edit_posts')) {
        return;
      }
      check_admin_referer('jinx_admin_lang');

      $lang = sanitize_title(wp_unslash($_GET['jinx_admin_lang']));
      if ($lang === self::ALL || Language::get($lang)) {
        update_user_option(get_current_user_id(), self::META, $lang);
      }
      wp_safe_redirect(remove_query_arg(['jinx_admin_lang', '_wpnonce', 'paged']));
      exit;
    }

    /**
     * Flag of a language as maintained in its settings (custom image or emoji)
     */
    private function flag(\WP_Term $term)
    {
      return Language::flagHtml($term, 'jinx-ab-flag');
    }

    public function adminBar(\WP_Admin_Bar $bar): void
    {
      if (!is_admin() || !current_user_can('edit_posts') || count(Language::all()) < 2) {
        return;
      }

      $current = self::current();
      $term = Language::get($current);
      $icon = $term && $this->flag($term) ? $this->flag($term) : '<span class="ab-icon dashicons dashicons-translation"></span>';
      $title = $term ? strtoupper($term->slug) : __('Alle Sprachen', 'jinx-translate');

      $bar->add_node([
        'id'    => 'jinx-admin-lang',
        'title' => $icon.'<span class="ab-label">'.esc_html($title).'</span>',
        'href'  => false,
        'meta'  => ['title' => __('Sprache der Beitragslisten', 'jinx-translate')],
      ]);

      $options = [self::ALL => ['<span class="jinx-ab-flag dashicons dashicons-translation"></span>', __('Alle Sprachen', 'jinx-translate')]];
      foreach (Language::all() as $language) {
        $options[$language->slug] = [
          $this->flag($language),
          $language->name.($language->slug === Language::base() ? ' '.__('(Original)', 'jinx-translate') : ''),
        ];
      }

      foreach ($options as $slug => $option) {
        $bar->add_node([
          'parent' => 'jinx-admin-lang',
          'id'     => 'jinx-admin-lang-'.$slug,
          'title'  => $option[0].'<span class="jinx-ab-name">'.esc_html($option[1]).'</span>'.($slug === $current ? '<span class="jinx-ab-check">✓</span>' : ''),
          'href'   => wp_nonce_url(add_query_arg('jinx_admin_lang', $slug), 'jinx_admin_lang'),
          'meta'   => ['class' => $slug === $current ? 'jinx-ab-current' : ''],
        ]);
      }
    }

    public function adminBarStyle(): void
    {
      if (is_admin_bar_showing() && current_user_can('edit_posts') && count(Language::all()) >= 2) {
        wp_enqueue_style('jinx-translate-admin-bar', JINX_TRANSLATE_URL.'assets/css/admin-bar.css', ['admin-bar'], filemtime(JINX_TRANSLATE_PATH.'assets/css/admin-bar.css'));
      }
    }

    /**
     * Restrict the post list tables and the posts offered in the menu editor to the chosen language
     */
    public function filterList($query): void
    {
      if (!is_admin() || !$this->isFilteredQuery($query)) {
        return;
      }

      $postType = $query->get('post_type') ?: 'post';
      if (!in_array($postType, (array) get_option('jinx_translate_post_types', ['post', 'page']), true)) {
        return;
      }

      $lang = self::current();
      if ($lang === self::ALL || $query->get('jinx_language')) {
        return;
      }

      $condition = ['taxonomy' => 'jinx_language', 'field' => 'slug', 'terms' => $lang];
      if ($lang === Language::base()) {
        // Posts without language are originals
        $condition = [
          'relation' => 'OR',
          $condition,
          ['taxonomy' => 'jinx_language', 'operator' => 'NOT EXISTS'],
        ];
      }

      $taxQuery = $query->get('tax_query') ?: [];
      $taxQuery[] = $condition;
      $query->set('tax_query', $taxQuery);
    }

    private function isFilteredQuery($query)
    {
      global $pagenow;
      if ($pagenow === 'edit.php') {
        return $query->is_main_query();
      }
      // Meta boxes of the menu editor ("Alle anzeigen", "Neueste") and their search
      return $pagenow === 'nav-menus.php'
        || (wp_doing_ajax() && sanitize_key(wp_unslash($_REQUEST['action'] ?? '')) === 'menu-quick-search');
    }
  }
