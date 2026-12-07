<?php

  namespace Jinx\Translate\Core;

  use Jinx\Translate\Admin\EditorSource;
  use Jinx\Translate\Admin\TranslationEditor;

  /**
   * Translation of terms (categories, tags, product categories, …).
   *
   * Terms are shared by all languages; name, slug and description are stored per language in
   * term meta and swapped in the frontend. Translated slugs are resolved back in the request.
   */
  class TermTranslator implements EditorSource
  {

    const PAGE = 'jinx-translate-terms';
    const PER_PAGE = 20;
    const FIELDS = ['name', 'slug', 'description'];

    public function init(): void
    {
      add_action('admin_menu', [$this, 'addMenuPage']);
      TranslationEditor::registerSource('terms', $this);

      add_filter('get_term', [$this, 'translateTerm'], 10, 2);
      add_filter('get_terms', [$this, 'translateTerms'], 10, 2);
      add_filter('request', [$this, 'resolveSlugs'], 5);
    }

    public static function taxonomies()
    {
      static $cache = null, $option = null;
      $current = get_option('jinx_translate_taxonomies', []);
      // Plugins register taxonomies during init: only cache once everything is loaded
      if ($cache === null || $option !== $current || !did_action('wp_loaded')) {
        $option = $current;
        $cache = array_values(array_diff(array_filter((array) $current, 'taxonomy_exists'), ['jinx_language']));
      }
      return $cache;
    }

    /**
     * Slugs are only translated for taxonomies with own URLs; attribute terms (pa_*) identify variations
     */
    public static function translatesSlug($taxonomy)
    {
      $object = get_taxonomy($taxonomy);
      return $object && $object->public && $object->rewrite && strpos($taxonomy, 'pa_') !== 0;
    }

    private static function metaKey($lang)
    {
      return '_jinx_term_'.$lang;
    }

    private static function slugMetaKey($lang)
    {
      return '_jinx_term_slug_'.$lang;
    }

    /**
     * Stored translations of a term: [ field => [ 't' => text, 'h' => hash of the original ] ]
     */
    public static function stored($termId, $lang)
    {
      $stored = get_term_meta($termId, self::metaKey($lang), true);
      return is_array($stored) ? $stored : [];
    }

    /* ---------- Frontend ---------- */

    private function activeLanguage()
    {
      static $resolving = false;
      if ($resolving || is_admin() && !wp_doing_ajax() || !did_action('init')) {
        return '';
      }
      $resolving = true;
      $lang = Language::current();
      $resolving = false;
      return $lang && $lang !== Language::base() ? $lang : '';
    }

    public function translateTerm($term, $taxonomy)
    {
      if (!$term instanceof \WP_Term || !in_array($taxonomy, self::taxonomies(), true)) {
        return $term;
      }
      $lang = $this->activeLanguage();
      if (!$lang) {
        return $term;
      }
      $stored = self::stored($term->term_id, $lang);
      if (!$stored) {
        return $term;
      }

      // Never modify the cached object
      $term = clone $term;
      foreach (self::FIELDS as $field) {
        if ($field === 'slug' && !self::translatesSlug($taxonomy)) {
          continue;
        }
        if (isset($stored[$field]['t']) && $stored[$field]['t'] !== '') {
          $term->$field = $stored[$field]['t'];
        }
      }
      return $term;
    }

    public function translateTerms($terms, $taxonomies)
    {
      // Only translatable taxonomies; checked first, the language lookup itself loads jinx_language terms
      if (!is_array($terms) || !$terms || !array_intersect((array) $taxonomies, self::taxonomies()) || !$this->activeLanguage()) {
        return $terms;
      }
      foreach ($terms as $index => $term) {
        if ($term instanceof \WP_Term) {
          $terms[$index] = $this->translateTerm($term, $term->taxonomy);
        }
      }
      return $terms;
    }

    /**
     * /en/category/news/ → original slug of the term with the English slug "news"
     */
    public function resolveSlugs($queryVars)
    {
      $lang = Language::requested();
      if (is_admin() || !$lang || $lang === Language::base()) {
        return $queryVars;
      }
      foreach (self::taxonomies() as $taxonomy) {
        $object = get_taxonomy($taxonomy);
        $var = $taxonomy === 'category' ? 'category_name' : ($taxonomy === 'post_tag' ? 'tag' : $object->query_var);
        if (!$var || empty($queryVars[$var]) || !self::translatesSlug($taxonomy)) {
          continue;
        }
        // Hierarchical paths: translate every segment
        $segments = array_map(function($slug) use ($taxonomy, $lang) {
          return $this->originalSlug($slug, $taxonomy, $lang);
        }, explode('/', $queryVars[$var]));
        $queryVars[$var] = implode('/', $segments);
      }
      return $queryVars;
    }

    private function originalSlug($slug, $taxonomy, $lang)
    {
      global $wpdb;
      // Direct query: term objects would come back with the translated slug (get_term filter)
      $original = $wpdb->get_var($wpdb->prepare(
        "SELECT t.slug FROM {$wpdb->terms} t
			JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = %s
			JOIN {$wpdb->termmeta} tm ON tm.term_id = t.term_id AND tm.meta_key = %s AND tm.meta_value = %s
			LIMIT 1",
        $taxonomy,
        self::slugMetaKey($lang),
        sanitize_title($slug)
      ));
      return $original ?: $slug;
    }

    /* ---------- Admin page ---------- */

    public function addMenuPage(): void
    {
      add_submenu_page(
        'jinx-translate',
        __('Begriffe übersetzen', 'jinx-translate'),
        __('Begriffe übersetzen', 'jinx-translate'),
        'manage_categories',
        self::PAGE,
        [$this, 'renderPage']
      );
    }

    public function renderPage(): void
    {
      $taxonomies = self::taxonomies();
      $selected = isset($_GET['domain']) ? sanitize_key(wp_unslash($_GET['domain'])) : '';
      if (!in_array($selected, $taxonomies, true)) {
        $selected = $taxonomies[0] ?? '';
      }

      echo '<div class="wrap jinx-translate-wrap"><h1>'.esc_html__('Begriffe übersetzen', 'jinx-translate').'</h1>';
      if (!$selected) {
        printf(
          '<p>%s <a href="%s">%s</a></p></div>',
          esc_html__('Es sind noch keine übersetzbaren Taxonomien ausgewählt.', 'jinx-translate'),
          esc_url(admin_url('admin.php?page=jinx-translate&tab=general')),
          esc_html__('Zu den Einstellungen', 'jinx-translate')
        );
        return;
      }

      $domains = [];
      foreach ($taxonomies as $taxonomy) {
        $domains[$taxonomy] = (int) wp_count_terms(['taxonomy' => $taxonomy, 'hide_empty' => false]);
      }
      $labels = [];
      foreach ($taxonomies as $taxonomy) {
        $labels[$taxonomy] = get_taxonomy($taxonomy)->labels->name;
      }

      TranslationEditor::render('terms', [
        'domain' => $selected,
        'lang'   => isset($_GET['lang']) ? sanitize_title(wp_unslash($_GET['lang'])) : '',
      ], [
        'domains'       => $domains,
        'domain_labels' => $labels,
        'domain_label'  => __('Taxonomie', 'jinx-translate'),
        'all_label'     => __('Alle Begriffe', 'jinx-translate'),
      ]);
      echo '</div>';
    }

    /* ---------- EditorSource ---------- */

    public function editorCan(array $request)
    {
      return current_user_can('manage_categories') && in_array($request['domain'] ?? '', self::taxonomies(), true);
    }

    public function editorSourceLang(array $request)
    {
      return Language::base();
    }

    public function editorAiArgs(array $request)
    {
      $taxonomy = get_taxonomy($request['domain'] ?? '');
      return [
        'type'  => 'content',
        'title' => $taxonomy ? $taxonomy->labels->name : '',
      ];
    }

    /**
     * Fields of a term to translate: id => [ text, context, html ]
     */
    private function termFields(\WP_Term $term)
    {
      $fields = ["t{$term->term_id}:name" => ['text' => $term->name, 'context' => __('Name', 'jinx-translate'), 'html' => false]];
      if (self::translatesSlug($term->taxonomy)) {
        $fields["t{$term->term_id}:slug"] = ['text' => urldecode($term->slug), 'context' => __('Slug (URL)', 'jinx-translate'), 'html' => false];
      }
      if (trim($term->description) !== '') {
        $fields["t{$term->term_id}:description"] = ['text' => $term->description, 'context' => __('Beschreibung', 'jinx-translate'), 'html' => $term->description !== wp_strip_all_tags($term->description)];
      }
      return $fields;
    }

    private function status($source, $entry)
    {
      if (empty($entry['t'])) {
        return 'new';
      }
      return ($entry['h'] ?? '') === md5($source) ? 'done' : 'outdated';
    }

    public function editorLoad(array $request)
    {
      $taxonomy = $request['domain'];
      $lang = $request['lang'];
      $page = max(1, intval($request['page'] ?? 1));
      $args = ['taxonomy' => $taxonomy, 'hide_empty' => false, 'orderby' => 'name'];
      if (!empty($request['search'])) {
        $args['search'] = $request['search'];
      }

      $total = (int) wp_count_terms($args);
      $terms = get_terms($args + ['number' => self::PER_PAGE, 'offset' => ($page - 1) * self::PER_PAGE]);

      $items = [];
      $done = 0;
      $count = 0;
      foreach (is_wp_error($terms) ? [] : $terms as $term) {
        $stored = self::stored($term->term_id, $lang);
        foreach ($this->termFields($term) as $id => $field) {
          $name = substr($id, strpos($id, ':') + 1);
          $status = $this->status($field['text'], $stored[$name] ?? null);
          $count++;
          if ($status === 'done') {
            $done++;
          }
          if (!empty($request['filter']) && $request['filter'] !== $status) {
            continue;
          }
          $items[] = [
            'id'          => $id,
            'source'      => $field['text'],
            'source_html' => $field['html'] ? wp_kses_post($field['text']) : '',
            'translation' => $stored[$name]['t'] ?? '',
            'context'     => $field['context'],
            'status'      => $status,
            'html'        => $field['html'],
            'group'       => $term->name,
          ];
        }
      }

      return [
        'items' => $items,
        'total' => $total,
        'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
        'stats' => ['total' => $count, 'done' => $done],
      ];
    }

    public function editorSave(array $request, array $translations)
    {
      $lang = $request['lang'];
      $taxonomy = $request['domain'];
      $saved = 0;
      $byTerm = [];

      foreach ($translations as $id => $value) {
        if (!preg_match('/^t(\d+):(name|slug|description)$/', $id, $m)) {
          continue;
        }
        $byTerm[(int) $m[1]][$m[2]] = $value;
      }

      foreach ($byTerm as $termId => $values) {
        $term = get_term($termId, $taxonomy);
        if (!$term instanceof \WP_Term) {
          continue;
        }
        $sources = wp_list_pluck(array_combine(
          array_map(function($id) { return substr($id, strpos($id, ':') + 1); }, array_keys($this->termFields($term))),
          array_values($this->termFields($term))
        ), 'text');
        $stored = self::stored($termId, $lang);

        foreach ($values as $field => $value) {
          if (!isset($sources[$field])) {
            continue;
          }
          if (trim($value) === '') {
            unset($stored[$field]);
            continue;
          }
          if ($field === 'slug') {
            $value = urldecode(sanitize_title($value));
          } elseif ($field === 'name') {
            $value = sanitize_text_field($value);
          } elseif (!current_user_can('unfiltered_html')) {
            $value = wp_kses_post($value);
          }
          $stored[$field] = ['t' => $value, 'h' => md5($sources[$field])];
          $saved++;
        }

        update_term_meta($termId, self::metaKey($lang), wp_slash($stored));
        if (!empty($stored['slug']['t'])) {
          update_term_meta($termId, self::slugMetaKey($lang), sanitize_title($stored['slug']['t']));
        } else {
          delete_term_meta($termId, self::slugMetaKey($lang));
        }
      }

      clean_term_cache(array_keys($byTerm), $taxonomy);
      do_action('jinx_translate_terms_saved', $taxonomy, $lang);

      return [
        /* translators: %d: number of saved fields */
        'message' => sprintf(_n('%d Feld gespeichert.', '%d Felder gespeichert.', $saved, 'jinx-translate'), $saved),
        'stats'   => $this->editorLoad($request + ['page' => 1])['stats'],
      ];
    }
  }
