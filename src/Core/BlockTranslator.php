<?php

  namespace Jinx\Translate\Core;

  use Jinx\Translate\Admin\EditorSource;
  use Jinx\Translate\Admin\TranslationEditor;

  /**
   * Translation of posts/pages through the shared editor.
   *
   * Translations are separate posts linked to the original via `_jinx_translation_of`
   * and `_jinx_translation_group`. The translated segments are stored in `_jinx_segments`
   * on the translated post together with a hash of their source, so changed originals
   * can be detected and only the affected segments need to be translated again.
   */
  class BlockTranslator implements EditorSource
  {

    const PAGE = 'jinx-translation-editor';

    public function init(): void
    {
      add_action('admin_menu', [$this, 'addTranslationEditorPage']);
      add_action('add_meta_boxes', [$this, 'addMetaBox']);
      add_action('admin_init', [$this, 'registerColumns']);
      add_action('wp_after_insert_post', [$this, 'resyncTranslations'], 20, 2);
      add_filter('get_edit_post_link', [$this, 'listEditLink'], 10, 2);
      add_filter('post_row_actions', [$this, 'rowActions'], 10, 2);
      add_filter('page_row_actions', [$this, 'rowActions'], 10, 2);
      add_action('admin_enqueue_scripts', [$this, 'columnStyle']);

      TranslationEditor::registerSource('content', $this);
    }

    public static function editorUrl($postId, $lang = '')
    {
      return add_query_arg(array_filter([
        'page'    => self::PAGE,
        'post_id' => $postId,
        'lang'    => $lang,
      ]), admin_url('admin.php'));
    }

    private function postTypes()
    {
      return (array) get_option('jinx_translate_post_types', ['post', 'page']);
    }

    public function addTranslationEditorPage(): void
    {
      add_submenu_page(
        'jinx-translate',
        __('Inhalte übersetzen', 'jinx-translate'),
        __('Inhalte übersetzen', 'jinx-translate'),
        'edit_posts',
        self::PAGE,
        [$this, 'renderEditorPage']
      );
    }

    /* ---------- Linking ---------- */

    /**
     * The original post for any post of a translation group
     */
    public static function getSourcePost($postId)
    {
      $sourceId = (int) get_post_meta($postId, '_jinx_translation_of', true);
      return get_post($sourceId ?: $postId);
    }

    /**
     * The translation of a source post into the given language
     */
    /**
     * All language versions of an original: [ lang => post ID ]
     * One query for all languages, cached until posts or terms change.
     */
    public static function translationsOf($sourceId)
    {
      global $wpdb;
      static $requestCache = [];

      $sourceId = (int) $sourceId;
      $version = wp_cache_get_last_changed('posts').':'.wp_cache_get_last_changed('terms');
      $key = "translations_{$sourceId}_".md5($version);
      if (isset($requestCache[$key])) {
        return $requestCache[$key];
      }
      $map = wp_cache_get($key, 'jinx_translate');
      if (is_array($map)) {
        return $requestCache[$key] = $map;
      }

      // Every original with translations carries a group: posts without one have no translations
      $group = get_post_meta($sourceId, '_jinx_translation_group', true);
      if (!$group) {
        return $requestCache[$key] = [];
      }

      $languageJoin = "JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
			JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'jinx_language'
			JOIN {$wpdb->terms} t ON t.term_id = tt.term_id";

      $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT p.ID, t.slug FROM {$wpdb->posts} p
			JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_jinx_translation_of' AND pm.meta_value = %s
			$languageJoin
			WHERE p.post_status NOT IN ('trash', 'auto-draft', 'inherit') ORDER BY p.ID",
        (string) $sourceId
      ));

      // Translations created before `_jinx_translation_of` existed are only linked via the group
      if (!$rows) {
        $rows = array_merge($wpdb->get_results($wpdb->prepare(
          "SELECT p.ID, t.slug FROM {$wpdb->posts} p
				JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_jinx_translation_group' AND pm.meta_value = %s
				$languageJoin
				WHERE p.post_status NOT IN ('trash', 'auto-draft', 'inherit') AND p.ID <> %d ORDER BY p.ID",
          $group,
          $sourceId
        )), $rows); // direct links win
      }

      $map = [];
      foreach ($rows as $row) {
        $map[$row->slug] = (int) $row->ID;
      }
      wp_cache_set($key, $map, 'jinx_translate', HOUR_IN_SECONDS);
      return $requestCache[$key] = $map;
    }

    /**
     * The translation of a source post into the given language
     */
    public static function findTranslation($sourceId, $lang)
    {
      $map = self::translationsOf($sourceId);
      return isset($map[$lang]) ? get_post($map[$lang]) : null;
    }

    /**
     * Links "→ EN" etc. for a post
     */
    private function translationLinks($post)
    {
      $source = self::getSourcePost($post->ID);
      $sourceLang = Language::ofPost($source->ID);
      $links = [];
      foreach (Language::all() as $language) {
        if ($language->slug === $sourceLang) {
          continue;
        }
        $translation = self::findTranslation($source->ID, $language->slug);
        $links[] = [
          'lang'        => $language,
          'url'         => self::editorUrl($source->ID, $language->slug),
          'translation' => $translation,
        ];
      }
      return $links;
    }

    /* ---------- Editing translations from the post lists ---------- */

    private $rawEditLink = false;

    private function isListScreen()
    {
      global $pagenow;
      return is_admin() && $pagenow === 'edit.php';
    }

    /**
     * In the post lists, translations open in the translation editor by default
     */
    public function listEditLink($link, $postId)
    {
      if ($this->rawEditLink || !$this->isListScreen() || !in_array(get_post_type($postId), $this->postTypes(), true)) {
        return $link;
      }
      $source = self::getSourcePost($postId);
      if (!$source || $source->ID === (int) $postId) {
        return $link;
      }
      return self::editorUrl($source->ID, Language::ofPost($postId));
    }

    /**
     * Additional "In WordPress bearbeiten" for translations
     */
    public function rowActions($actions, $post)
    {
      if (!in_array($post->post_type, $this->postTypes(), true) || !current_user_can('edit_post', $post->ID)) {
        return $actions;
      }
      if (self::getSourcePost($post->ID)->ID === $post->ID) {
        return $actions;
      }

      $this->rawEditLink = true;
      $wpLink = get_edit_post_link($post->ID);
      $this->rawEditLink = false;

      $result = [];
      foreach ($actions as $key => $action) {
        if ($key === 'edit') {
          // replace the link text whatever language WordPress shows "Edit" in
          $action = preg_replace('#>[^<>]*</a>#', '>'.esc_html__('Übersetzen', 'jinx-translate').'</a>', $action, 1);
        }
        $result[$key] = $action;
        if ($key === 'edit') {
          $result['jinx_wp_edit'] = sprintf('<a href="%s">%s</a>', esc_url($wpLink), esc_html__('In WordPress bearbeiten', 'jinx-translate'));
        }
      }
      return $result;
    }

    /* ---------- Languages column in the post lists ---------- */

    public function registerColumns(): void
    {
      foreach ($this->postTypes() as $postType) {
        add_filter("manage_{$postType}_posts_columns", [$this, 'addColumn']);
        add_action("manage_{$postType}_posts_custom_column", [$this, 'renderColumn'], 10, 2);
      }
    }

    public function addColumn($columns)
    {
      // Replaces the plain taxonomy column
      unset($columns['taxonomy-jinx_language']);
      $result = [];
      foreach ($columns as $key => $label) {
        $result[$key] = $label;
        if ($key === 'title') {
          $result['jinx_languages'] = __('Sprachen', 'jinx-translate');
        }
      }
      return isset($result['jinx_languages']) ? $result : $result + ['jinx_languages' => __('Sprachen', 'jinx-translate')];
    }

    public function renderColumn($column, $postId): void
    {
      if ($column !== 'jinx_languages') {
        return;
      }
      $post = get_post($postId);
      $source = self::getSourcePost($postId);
      $own = Language::get(Language::ofPost($postId));
      $isTranslation = $source->ID !== $post->ID;
      $canEdit = current_user_can('edit_post', $source->ID);

      echo '<div class="jinx-col">';
      if ($own) {
        printf(
          '<span class="jinx-col__own" title="%s">%s<strong>%s</strong>%s</span>',
          esc_attr($isTranslation ? __('Übersetzung', 'jinx-translate') : __('Original', 'jinx-translate')),
          wp_kses_post(Language::flagHtml($own, 'jinx-col__flag')),
          esc_html(strtoupper($own->slug)),
          $isTranslation ? '' : ' <span class="jinx-col__hint">'.esc_html__('Original', 'jinx-translate').'</span>'
        );
      }

      echo '<span class="jinx-col__langs">';
      foreach (Language::all() as $language) {
        if ($own && $language->slug === $own->slug) {
          continue;
        }
        // The original of a translation
        if ($isTranslation && $language->slug === Language::ofPost($source->ID)) {
          printf(
            '<a class="jinx-col__lang is-source" href="%s" title="%s">%s%s</a>',
            esc_url(get_edit_post_link($source->ID)),
            esc_attr(sprintf(/* translators: %s: post title */ __('Original: „%s“ bearbeiten', 'jinx-translate'), get_the_title($source))),
            wp_kses_post(Language::flagHtml($language, 'jinx-col__flag')),
            esc_html(strtoupper($language->slug))
          );
          continue;
        }

        $translation = self::findTranslation($source->ID, $language->slug);
        if (!$translation) {
          $status = 'missing';
          $title = __('Fehlt – Übersetzung anlegen', 'jinx-translate');
        } elseif ($translation->post_status === 'publish') {
          $status = 'publish';
          $title = __('Veröffentlicht – im Übersetzer bearbeiten', 'jinx-translate');
        } else {
          $status = 'draft';
          $title = sprintf(/* translators: %s: post status label */ __('%s – im Übersetzer bearbeiten', 'jinx-translate'), get_post_status_object($translation->post_status)->label ?? $translation->post_status);
        }
        $inner = Language::flagHtml($language, 'jinx-col__flag').esc_html(strtoupper($language->slug)).($status === 'missing' ? ' +' : '');

        if ($canEdit) {
          printf('<a class="jinx-col__lang is-%s" href="%s" title="%s">%s</a>', esc_attr($status), esc_url(self::editorUrl($source->ID, $language->slug)), esc_attr($language->name.': '.$title), wp_kses_post($inner));
        } else {
          printf('<span class="jinx-col__lang is-%s" title="%s">%s</span>', esc_attr($status), esc_attr($language->name), wp_kses_post($inner));
        }
      }
      echo '</span></div>';
    }

    public function columnStyle($hook): void
    {
      if ($hook === 'edit.php' && in_array(get_current_screen()->post_type ?? '', $this->postTypes(), true)) {
        wp_enqueue_style('jinx-translate-admin');
      }
    }

    public function addMetaBox($postType): void
    {
      if (in_array($postType, $this->postTypes(), true)) {
        add_meta_box('jinx-translate', __('Übersetzungen', 'jinx-translate'), [$this, 'renderMetaBox'], $postType, 'side');
      }
    }

    public function renderMetaBox($post): void
    {
      $source = self::getSourcePost($post->ID);
      if ($source->ID !== $post->ID) {
        printf(
          '<p>%s <a href="%s">%s</a></p>',
          esc_html__('Übersetzung von:', 'jinx-translate'),
          esc_url(get_edit_post_link($source->ID)),
          esc_html(get_the_title($source))
        );
      }
      echo '<ul class="jinx-translate-metabox">';
      foreach ($this->translationLinks($post) as $link) {
        printf(
          '<li><strong>%s</strong> <a class="button button-small" href="%s">%s</a>%s</li>',
          esc_html($link['lang']->name),
          esc_url($link['url']),
          esc_html($link['translation'] ? __('Bearbeiten', 'jinx-translate') : __('Übersetzen', 'jinx-translate')),
          $link['translation'] ? ' <span class="jinx-status">'.esc_html(get_post_status_object($link['translation']->post_status)->label ?? '').'</span>' : ''
        );
      }
      echo '</ul>';
    }

    /* ---------- Pages ---------- */

    public function renderEditorPage(): void
    {
      $postId = isset($_GET['post_id']) ? absint($_GET['post_id']) : 0;

      if (!$postId) {
        $this->renderPicker();
        return;
      }

      $post = self::getSourcePost($postId);
      if (!$post || !current_user_can('edit_post', $post->ID)) {
        echo '<div class="wrap"><h1>'.esc_html__('Fehler: Keine gültigen Parameter angegeben.', 'jinx-translate').'</h1></div>';
        return;
      }

      $targetLang = isset($_GET['lang']) ? sanitize_title(wp_unslash($_GET['lang'])) : '';
      $translation = $targetLang ? self::findTranslation($post->ID, $targetLang) : null;
      ?>
      <div class="wrap jinx-translate-wrap">
        <h1 class="wp-heading-inline"><?php echo esc_html__('Übersetzen:', 'jinx-translate').' '.esc_html(get_the_title($post) ?: __('(ohne Titel)', 'jinx-translate')); ?></h1>
        <a class="page-title-action" href="<?php echo esc_url(get_edit_post_link($post->ID)); ?>"><?php echo esc_html__('Original bearbeiten', 'jinx-translate'); ?></a>
        <?php if ($translation) : ?>
          <a class="page-title-action" href="<?php echo esc_url(get_edit_post_link($translation->ID)); ?>"><?php echo esc_html__('Übersetzung im Block-Editor öffnen', 'jinx-translate'); ?></a>
        <?php endif; ?>
        <a class="page-title-action" href="<?php echo esc_url(self::editorUrl(0)); ?>"><?php echo esc_html__('Andere Seite wählen', 'jinx-translate'); ?></a>
        <hr class="wp-header-end">

        <?php if (count(Language::all()) < 2) : ?>
          <p><?php echo esc_html__('Please create languages first.', 'jinx-translate'); ?></p>
        <?php else : ?>
          <?php TranslationEditor::render('content', ['post_id' => $post->ID, 'lang' => $targetLang], [
            'save_label' => __('Übersetzung speichern', 'jinx-translate'),
          ]); ?>
        <?php endif; ?>
      </div>
      <?php
    }

    private function renderPicker(): void
    {
      $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
      // Not 'post_type': on admin.php WordPress would look this page up in that post type's menu and refuse it
      $type = isset($_GET['jinx_type']) ? sanitize_key(wp_unslash($_GET['jinx_type'])) : '';
      $paged = max(1, intval($_GET['paged'] ?? 1));
      $types = array_filter($this->postTypes(), 'post_type_exists');

      $query = new \WP_Query([
        'post_type'      => $type && in_array($type, $types, true) ? $type : $types,
        'post_status'    => ['publish', 'draft', 'pending', 'private', 'future'],
        'posts_per_page' => 20,
        'paged'          => $paged,
        's'              => $search,
        'orderby'        => 'modified',
        'meta_query'     => [['key' => '_jinx_translation_of', 'compare' => 'NOT EXISTS']],
      ]);
      ?>
      <div class="wrap jinx-translate-wrap">
        <h1><?php echo esc_html__('Inhalte übersetzen', 'jinx-translate'); ?></h1>

        <form method="get" class="jinx-picker-filter">
          <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE); ?>">
          <select name="jinx_type">
            <option value=""><?php echo esc_html__('Alle Inhaltstypen', 'jinx-translate'); ?></option>
            <?php foreach ($types as $postType) : ?>
              <option value="<?php echo esc_attr($postType); ?>" <?php echo selected($type, $postType, false); ?>><?php echo esc_html(get_post_type_object($postType)->labels->name); ?></option>
            <?php endforeach; ?>
          </select>
          <input type="search" name="s" value="<?php echo esc_attr($search); ?>" placeholder="<?php echo esc_attr__('Suchen…', 'jinx-translate'); ?>">
          <?php submit_button(__('Filtern', 'jinx-translate'), 'secondary', '', false); ?>
        </form>

        <table class="wp-list-table widefat fixed striped">
          <thead>
            <tr>
              <th><?php echo esc_html__('Titel', 'jinx-translate'); ?></th>
              <th style="width:120px"><?php echo esc_html__('Typ', 'jinx-translate'); ?></th>
              <th><?php echo esc_html__('Übersetzungen', 'jinx-translate'); ?></th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$query->posts) : ?>
              <tr><td colspan="3"><?php echo esc_html__('Keine Einträge gefunden.', 'jinx-translate'); ?></td></tr>
            <?php endif; ?>
            <?php foreach ($query->posts as $post) : ?>
              <?php if (!current_user_can('edit_post', $post->ID)) continue; ?>
              <tr>
                <td><strong><?php echo esc_html(get_the_title($post) ?: __('(ohne Titel)', 'jinx-translate')); ?></strong> <span class="post-state">&ndash; <?php echo esc_html(get_post_status_object($post->post_status)->label); ?></span></td>
                <td><?php echo esc_html(get_post_type_object($post->post_type)->labels->singular_name); ?></td>
                <td class="jinx-picker-langs">
                  <?php foreach ($this->translationLinks($post) as $link) : ?>
                    <a class="button button-small<?php echo $link['translation'] ? ' is-translated' : ''; ?>" href="<?php echo esc_url($link['url']); ?>">
                      <?php echo esc_html($link['lang']->name); ?><?php echo $link['translation'] ? ' ✓' : ' +'; ?>
                    </a>
                  <?php endforeach; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>

        <?php
        $pagination = paginate_links([
          'base'    => add_query_arg('paged', '%#%'),
          'format'  => '',
          'current' => $paged,
          'total'   => $query->max_num_pages,
        ]);
        if ($pagination) {
          echo '<div class="tablenav"><div class="tablenav-pages">'.wp_kses_post($pagination).'</div></div>';
        }
        ?>
      </div>
      <?php
    }

    /* ---------- Segments ---------- */

    /**
     * All translatable segments of a post: id => [ text, context, html, group, mode ]
     * Groups: post (title, slug, excerpt), content (blocks), meta (further fields)
     */
    private function getSegments(\WP_Post $post)
    {
      $segments = [];
      $general = ['group' => 'post'];

      if (trim($post->post_title) !== '') {
        $segments['post:title'] = ['text' => $post->post_title, 'context' => __('Titel', 'jinx-translate'), 'html' => false] + $general;
      }
      if ($post->post_name !== '') {
        $segments['post:slug'] = ['text' => urldecode($post->post_name), 'context' => __('Slug (URL)', 'jinx-translate'), 'html' => false] + $general;
      }
      if (trim($post->post_excerpt) !== '') {
        $segments['post:excerpt'] = ['text' => $post->post_excerpt, 'context' => __('Auszug', 'jinx-translate'), 'html' => false] + $general;
      }

      $segmenter = new ContentSegmenter();
      foreach ($segmenter->extract($post->post_content) as $id => $segment) {
        $segments[$id] = $segment + ['group' => 'content'];
      }

      foreach (MetaConfig::editableKeys($post->post_type) as $key => $mode) {
        $value = get_post_meta($post->ID, $key, true);
        if (is_string($value) && trim(wp_strip_all_tags($value)) !== '') {
          $segments['meta:'.$key] = [
            'text'    => $value,
            'context' => MetaConfig::label($post->post_type, $key).(MetaConfig::label($post->post_type, $key) !== $key ? ' · '.$key : ''),
            'html'    => $value !== wp_strip_all_tags($value),
            'group'   => 'meta',
            'mode'    => $mode,
          ];
        }
      }

      return apply_filters('jinx_translate_post_segments', $segments, $post);
    }

    /**
     * Translated meta fields get their translation, all other meta (prices, URLs, IDs,
     * featured image, template, "copy" fields, …) is copied from the original, so the
     * translation stays complete even without the live fallback of MetaConfig
     */
    private function syncMeta($sourceId, $translationId, array $map): void
    {
      $sourceMeta = get_post_meta($sourceId);

      // Fields removed from the original are removed from the translation (unless translated)
      $postType = get_post_type($sourceId);
      foreach (array_keys(get_post_meta($translationId)) as $key) {
        if (!isset($sourceMeta[$key]) && !isset($map['meta:'.$key]) && !MetaConfig::isInternal($key) && MetaConfig::mode($postType, $key) !== MetaConfig::TRANSLATE) {
          delete_post_meta($translationId, $key);
        }
      }

      foreach ($sourceMeta as $key => $values) {
        if (MetaConfig::isInternal($key)) {
          continue;
        }
        if (isset($map['meta:'.$key])) {
          update_post_meta($translationId, $key, wp_slash($map['meta:'.$key]));
          continue;
        }
        delete_post_meta($translationId, $key);
        foreach ($values as $value) {
          add_post_meta($translationId, $key, wp_slash(maybe_unserialize($value)));
        }
      }
    }

    /**
     * Categories, tags, product categories, … of the original also apply to the translation.
     * Filter jinx_translate_term_ids can map terms to translated terms.
     */
    private function syncTerms($sourceId, $translationId, $lang): void
    {
      $skip = apply_filters('jinx_translate_terms_not_synced', ['jinx_language']);
      foreach (get_object_taxonomies(get_post_type($sourceId)) as $taxonomy) {
        if (in_array($taxonomy, $skip, true)) {
          continue;
        }
        $ids = wp_get_object_terms($sourceId, $taxonomy, ['fields' => 'ids']);
        if (is_wp_error($ids)) {
          continue;
        }
        $ids = apply_filters('jinx_translate_term_ids', array_map('intval', $ids), $taxonomy, $lang, $sourceId, $translationId);
        wp_set_object_terms($translationId, $ids, $taxonomy);
      }
    }

    /**
     * When an original is saved, its translations get the current terms and "copy"/untranslated meta
     */
    public function resyncTranslations($postId, $post): void
    {
      static $running = false;
      if ($running || wp_is_post_revision($postId) || wp_is_post_autosave($postId) || !in_array($post->post_type, $this->postTypes(), true)) {
        return;
      }
      if (get_post_meta($postId, '_jinx_translation_of', true)) {
        return; // a translation itself
      }

      $translations = get_posts([
        'post_type'        => $post->post_type,
        'post_status'      => 'any',
        'numberposts'      => -1,
        'fields'           => 'ids',
        'meta_key'         => '_jinx_translation_of',
        'meta_value'       => $postId,
        'suppress_filters' => true,
      ]);
      if (!$translations) {
        return;
      }

      $running = true;
      foreach ($translations as $translationId) {
        $stored = get_post_meta($translationId, '_jinx_segments', true);
        $map = is_array($stored) ? wp_list_pluck($stored, 't') : [];
        $this->syncMeta($postId, $translationId, $map);
        $this->syncTerms($postId, $translationId, Language::ofPost($translationId));
        do_action('jinx_translate_translation_synced', $translationId, $postId);
      }
      $running = false;
    }

    /**
     * Status of a segment: new | outdated | done | copy (taken 1:1 from the original)
     */
    private function segmentStatus(array $segment, $entry)
    {
      $value = $entry['t'] ?? '';
      if ($value === '') {
        return ($segment['mode'] ?? '') === MetaConfig::COPY ? 'copy' : 'new';
      }
      return ($entry['h'] ?? '') !== $this->hash($segment['text']) ? 'outdated' : 'done';
    }

    private function stats(array $segments, array $stored)
    {
      $done = 0;
      foreach ($segments as $id => $segment) {
        if (in_array($this->segmentStatus($segment, $stored[$id] ?? null), ['done', 'copy'], true)) {
          $done++;
        }
      }
      return ['total' => count($segments), 'done' => $done];
    }

    private function getStored($translation)
    {
      $stored = $translation ? get_post_meta($translation->ID, '_jinx_segments', true) : [];
      return is_array($stored) ? $stored : [];
    }

    private function hash($text)
    {
      return md5($text);
    }

    /* ---------- EditorSource ---------- */

    public function editorCan(array $request)
    {
      $post = self::getSourcePost(intval($request['post_id'] ?? 0));
      return $post && current_user_can('edit_post', $post->ID);
    }

    public function editorSourceLang(array $request)
    {
      $post = self::getSourcePost(intval($request['post_id'] ?? 0));
      return $post ? Language::ofPost($post->ID) : Language::base();
    }

    public function editorAiArgs(array $request)
    {
      $post = get_post(intval($request['post_id'] ?? 0));
      return [
        'type'  => 'content',
        'title' => $post ? $post->post_title : '',
      ];
    }

    public function editorLoad(array $request)
    {
      $post = self::getSourcePost(intval($request['post_id']));
      $translation = self::findTranslation($post->ID, $request['lang']);
      $stored = $this->getStored($translation);
      $filter = $request['filter'] ?? '';
      $groups = [
        'post'    => __('Allgemein', 'jinx-translate'),
        'content' => __('Inhalt', 'jinx-translate'),
        'meta'    => __('Weitere Felder', 'jinx-translate'),
      ];

      $items = [];
      $segments = $this->getSegments($post);

      foreach ($segments as $id => $segment) {
        $entry = $stored[$id] ?? null;
        $status = $this->segmentStatus($segment, $entry);

        // "copy" counts as translated for the filter
        if ($filter && $filter !== $status && !($filter === 'done' && $status === 'copy')) {
          continue;
        }

        $items[] = [
          'id'          => $id,
          'source'      => $segment['text'],
          'source_html' => $segment['html'] ? wp_kses_post($segment['text']) : '',
          'translation' => $status === 'copy' ? $segment['text'] : ($entry['t'] ?? ''),
          'context'     => $segment['context'],
          'status'      => $status,
          'html'        => $segment['html'],
          'group'       => $groups[$segment['group'] ?? 'content'] ?? '',
          'mode'        => $segment['mode'] ?? '',
        ];
      }

      return [
        'items' => $items,
        'total' => count($items),
        'pages' => 1,
        'stats' => $this->stats($segments, $stored),
      ];
    }

    public function editorSave(array $request, array $translations)
    {
      $post = self::getSourcePost(intval($request['post_id']));
      $lang = $request['lang'];

      if ($lang === Language::ofPost($post->ID)) {
        return new \WP_Error('jinx_same_lang', __('Zielsprache entspricht der Originalsprache.', 'jinx-translate'));
      }

      $translation = self::findTranslation($post->ID, $lang);
      if ($translation && !current_user_can('edit_post', $translation->ID)) {
        return new \WP_Error('jinx_forbidden', __('Keine Berechtigung.', 'jinx-translate'));
      }

      $segments = $this->getSegments($post);
      $stored = $this->getStored($translation);
      $unfiltered = current_user_can('unfiltered_html');

      foreach ($translations as $id => $value) {
        if (!isset($segments[$id])) {
          continue;
        }
        // Empty, or a "copy" field left identical to the original: keep following the original
        if (trim($value) === '' || (($segments[$id]['mode'] ?? '') === MetaConfig::COPY && $value === $segments[$id]['text'])) {
          unset($stored[$id]);
          continue;
        }
        if (!$unfiltered) {
          $value = $segments[$id]['html'] ? wp_kses_post($value) : wp_strip_all_tags($value);
        }
        if ($id === 'post:slug') {
          $value = urldecode(sanitize_title($value));
        }
        $stored[$id] = [
          'h' => $this->hash($segments[$id]['text']),
          't' => $value,
        ];
      }

      // Drop segments that no longer exist in the original
      $stored = array_intersect_key($stored, $segments);
      $map = wp_list_pluck($stored, 't');

      $segmenter = new ContentSegmenter();
      $postarr = [
        'post_name'    => isset($map['post:slug']) ? sanitize_title($map['post:slug']) : ($translation ? $translation->post_name : ''),
        'post_title'   => $map['post:title'] ?? $post->post_title,
        'post_excerpt' => $map['post:excerpt'] ?? $post->post_excerpt,
        'post_content' => $segmenter->apply($post->post_content, $map),
      ];

      if ($translation) {
        $postarr['ID'] = $translation->ID;
        $translationId = wp_update_post(wp_slash($postarr), true);
      } else {
        $parent = $post->post_parent ? self::findTranslation($post->post_parent, $lang) : null;
        $postarr += [
          'post_status' => get_option('jinx_translate_auto_publish', '0') === '1' ? $post->post_status : 'draft',
          'post_type'   => $post->post_type,
          'post_author' => $post->post_author,
          'post_parent' => $parent ? $parent->ID : $post->post_parent,
          'menu_order'  => $post->menu_order,
        ];
        $translationId = wp_insert_post(wp_slash($postarr), true);
      }

      if (is_wp_error($translationId)) {
        return $translationId;
      }

      if (!$translation) {
        // Make sure the original carries its language, otherwise both would end up in the same language
        if (!has_term('', 'jinx_language', $post->ID) && Language::base()) {
          wp_set_object_terms($post->ID, Language::base(), 'jinx_language');
        }
        wp_set_object_terms($translationId, $lang, 'jinx_language');

        $group = get_post_meta($post->ID, '_jinx_translation_group', true);
        if (!$group) {
          $group = wp_generate_uuid4();
          update_post_meta($post->ID, '_jinx_translation_group', $group);
        }
        update_post_meta($translationId, '_jinx_translation_group', $group);
        update_post_meta($translationId, '_jinx_translation_of', $post->ID);

        // The slug could only be checked against other languages once the language is set
        if (!empty($postarr['post_name']) && get_post_field('post_name', $translationId) !== $postarr['post_name']) {
          wp_update_post(['ID' => $translationId, 'post_name' => $postarr['post_name']]);
        }
      }

      $this->syncMeta($post->ID, $translationId, $map);
      $this->syncTerms($post->ID, $translationId, $lang);

      update_post_meta($translationId, '_jinx_segments', wp_slash($stored));

      do_action('jinx_translate_post_saved', $translationId, $post->ID, $lang, $stored);

      $links = [['label' => __('Im Block-Editor öffnen', 'jinx-translate'), 'url' => get_edit_post_link($translationId, 'raw')]];
      $view = get_permalink($translationId);
      if ($view) {
        $links[] = ['label' => __('Ansehen', 'jinx-translate'), 'url' => get_post_status($translationId) === 'publish' ? $view : get_preview_post_link($translationId), 'target' => '_blank'];
      }

      return [
        'message' => $translation ? __('Übersetzung aktualisiert.', 'jinx-translate') : __('Übersetzung angelegt.', 'jinx-translate'),
        'links'   => $links,
        'stats'   => $this->stats($segments, $stored),
      ];
    }
  }
