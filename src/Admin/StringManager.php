<?php

  namespace Jinx\Translate\Admin;

  use Jinx\Translate\Core\Language;
  use Jinx\Translate\Core\StringTranslator;

  class StringManager implements EditorSource
  {

    const PER_PAGE = 50;

    public function init(): void
    {
      add_action('admin_menu', [$this, 'addMenuPage']);
      add_action('admin_post_jinx_scan_strings', [$this, 'handleScan']);
      add_action('admin_post_jinx_flush_domain', [$this, 'handleFlush']);
      add_action('admin_post_jinx_save_domain_language', [$this, 'handleSaveDomainLanguage']);

      TranslationEditor::registerSource('strings', $this);
    }

    public function addMenuPage(): void
    {
      add_submenu_page(
        'jinx-translate',
        __('String Translation', 'jinx-translate'),
        __('String Translation', 'jinx-translate'),
        'manage_options',
        'jinx-translate-strings',
        [$this, 'renderPage']
      );
    }

    private function getDomains()
    {
      global $wpdb;
      $tableStrings = $wpdb->prefix.'jinx_strings';
      $rows = $wpdb->get_results("SELECT domain, COUNT(*) AS total FROM $tableStrings GROUP BY domain ORDER BY domain");
      return wp_list_pluck($rows, 'total', 'domain');
    }

    public static function getDomainLanguage($domain)
    {
      $domainLanguages = get_option('jinx_domain_languages', []);
      return !empty($domainLanguages[$domain]) ? $domainLanguages[$domain] : Language::base();
    }

    public function renderPage(): void
    {
      $dbDomains = $this->getDomains();

      // Get all plugins and themes for scanner
      $plugins = get_plugins();
      $themes = wp_get_themes();

      $selectedDomain = isset($_GET['domain']) ? sanitize_text_field(wp_unslash($_GET['domain'])) : '';
      if (!isset($dbDomains[$selectedDomain])) {
        $selectedDomain = $dbDomains ? array_key_first($dbDomains) : '';
      }

      $languages = Language::all();
      $domainLanguage = $selectedDomain ? self::getDomainLanguage($selectedDomain) : '';

      include JINX_TRANSLATE_PATH.'templates/admin/string-manager.php';
    }

    /* ---------- EditorSource ---------- */

    public function editorCan(array $request)
    {
      return current_user_can('manage_options');
    }

    public function editorSourceLang(array $request)
    {
      return self::getDomainLanguage($request['domain'] ?? '');
    }

    public function editorAiArgs(array $request)
    {
      return [
        'type'   => 'strings',
        'domain' => $request['domain'] ?? '',
      ];
    }

    public function editorLoad(array $request)
    {
      global $wpdb;
      $tableStrings = $wpdb->prefix.'jinx_strings';
      $tableTranslations = $wpdb->prefix.'jinx_string_translations';

      $domain = $request['domain'] ?? '';
      $lang = $request['lang'];
      $page = max(1, intval($request['page'] ?? 1));

      $where = $wpdb->prepare('s.domain = %s', $domain);
      if (($request['filter'] ?? '') === 'new') {
        $where .= " AND ( t.id IS NULL OR t.translated_value = '' )";
      } elseif (($request['filter'] ?? '') === 'done') {
        $where .= " AND t.translated_value <> ''";
      }
      if (!empty($request['search'])) {
        $like = '%'.$wpdb->esc_like($request['search']).'%';
        $where .= $wpdb->prepare(' AND ( s.original_value LIKE %s OR s.context LIKE %s OR t.translated_value LIKE %s )', $like, $like, $like);
      }

      $join = $wpdb->prepare("LEFT JOIN $tableTranslations t ON t.string_id = s.id AND t.language = %s", $lang);

      $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM $tableStrings s $join WHERE $where");
      $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT s.id, s.original_value, s.context, t.translated_value
			FROM $tableStrings s $join
			WHERE $where
			ORDER BY s.id
			LIMIT %d OFFSET %d",
        self::PER_PAGE,
        ($page - 1) * self::PER_PAGE
      ));

      $items = [];
      foreach ($rows as $row) {
        $translation = (string) $row->translated_value;
        $items[] = [
          'id'          => (string) $row->id,
          'source'      => $row->original_value,
          'translation' => $translation,
          'context'     => $row->context,
          'status'      => $translation !== '' ? 'done' : 'new',
          'html'        => false,
          'source_html' => preg_match('/<[a-z][^>]*>/i', $row->original_value) ? wp_kses_post($row->original_value) : '',
        ];
      }

      return [
        'items' => $items,
        'total' => $total,
        'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
        'stats' => $this->stats($domain, $lang),
      ];
    }

    private function stats($domain, $lang)
    {
      global $wpdb;
      $tableStrings = $wpdb->prefix.'jinx_strings';
      $tableTranslations = $wpdb->prefix.'jinx_string_translations';

      return [
        'total' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $tableStrings WHERE domain = %s", $domain)),
        'done'  => (int) $wpdb->get_var($wpdb->prepare(
          "SELECT COUNT(DISTINCT s.id) FROM $tableStrings s JOIN $tableTranslations t ON t.string_id = s.id
				WHERE s.domain = %s AND t.language = %s AND t.translated_value <> ''",
          $domain,
          $lang
        )),
      ];
    }

    public function editorSave(array $request, array $translations)
    {
      global $wpdb;
      $tableStrings = $wpdb->prefix.'jinx_strings';
      $tableTranslations = $wpdb->prefix.'jinx_string_translations';

      $domain = $request['domain'] ?? '';
      $lang = $request['lang'];

      $ids = array_filter(array_map('intval', array_keys($translations)));
      if (!$ids) {
        return ['message' => __('Nichts zu speichern.', 'jinx-translate')];
      }

      $in = implode(',', array_fill(0, count($ids), '%d'));

      // Only strings of the current domain
      $valid = $wpdb->get_col($wpdb->prepare(
        "SELECT id FROM $tableStrings WHERE domain = %s AND id IN ($in)",
        $domain,
        ...$ids
      ));

      $existing = $wpdb->get_results($wpdb->prepare(
        "SELECT id, string_id FROM $tableTranslations WHERE language = %s AND string_id IN ($in)",
        $lang,
        ...$ids
      ));
      $existing = wp_list_pluck($existing, 'id', 'string_id');

      $saved = 0;
      $unfiltered = current_user_can('unfiltered_html');
      foreach ($valid as $stringId) {
        $value = $translations[$stringId] ?? $translations[(string) $stringId] ?? null;
        if ($value === null) {
          continue;
        }
        // Strings end up in titles, options and markup: no scripts without unfiltered_html
        if (!$unfiltered) {
          $value = wp_kses_post($value);
        }

        if (isset($existing[$stringId])) {
          if (trim($value) === '') {
            $wpdb->delete($tableTranslations, ['id' => $existing[$stringId]]);
          } else {
            $wpdb->update($tableTranslations, ['translated_value' => $value], ['id' => $existing[$stringId]]);
          }
        } elseif (trim($value) !== '') {
          $wpdb->insert($tableTranslations, [
            'string_id'        => $stringId,
            'language'         => $lang,
            'translated_value' => $value,
          ]);
        }
        $saved++;
      }

      StringTranslator::flushCache($lang);
      do_action('jinx_translate_strings_saved', $domain, $lang);

      return [
        /* translators: %d: number of saved strings */
        'message' => sprintf(_n('%d String gespeichert.', '%d Strings gespeichert.', $saved, 'jinx-translate'), $saved),
        'stats'   => $this->stats($domain, $lang),
      ];
    }

    /* ---------- Domain management ---------- */

    public function handleScan(): void
    {
      if (!current_user_can('manage_options') || !isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'jinx_scan_strings_nonce')) {
        wp_die('Security check failed');
      }

      $scanPath = sanitize_text_field(wp_unslash($_POST['scan_path'] ?? ''));
      if (empty($scanPath) || strpos($scanPath, ':') === false) {
        wp_redirect(admin_url('admin.php?page=jinx-translate-strings'));
        exit;
      }

      list($type, $slug) = explode(':', $scanPath, 2);
      $slug = basename($slug);
      $dir = '';

      if ($type === 'plugin') {
        $dir = WP_PLUGIN_DIR.'/'.$slug;
      } elseif ($type === 'theme') {
        $dir = get_theme_root().'/'.$slug;
      }

      if (!$slug || $slug === '.' || !is_dir($dir)) {
        wp_die('Directory not found.');
      }

      $foundStrings = [];
      foreach ($this->getAllPhpFiles($dir) as $file) {
        $this->scanFile($file, $foundStrings);
      }

      global $wpdb;
      $tableStrings = $wpdb->prefix.'jinx_strings';
      $added = 0;
      $lastDomain = '';

      foreach ($foundStrings as $domain => $items) {
        $lastDomain = $domain;
        foreach ($items as $data) {
          $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM $tableStrings WHERE original_value = %s AND context = %s AND domain = %s", $data['text'], $data['context'], $domain));
          if (!$exists) {
            $wpdb->insert($tableStrings, [
              'domain'         => $domain,
              'name'           => wp_trim_words($data['text'], 5),
              'original_value' => $data['text'],
              'context'        => $data['context'],
            ]);
            $added++;
          }
        }
      }

      $redirect = admin_url('admin.php?page=jinx-translate-strings&scanned='.$added);
      if ($lastDomain) {
        $redirect .= '&domain='.rawurlencode(isset($foundStrings[$slug]) ? $slug : $lastDomain);
      }
      wp_redirect($redirect);
      exit;
    }

    /**
     * Find gettext calls in a PHP file
     */
    private function scanFile($file, array &$foundStrings): void
    {
      $funcs = ['__', '_e', '_x', '_ex', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e', 'esc_html_x', 'esc_attr_x'];
      $contextFuncs = ['_x', '_ex', 'esc_html_x', 'esc_attr_x'];

      $tokens = token_get_all(file_get_contents($file));
      $count = count($tokens);

      for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || $token[0] !== T_STRING || !in_array($token[1], $funcs, true)) {
          continue;
        }

        $j = $i + 1;
        while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
          $j++;
        }
        if ($j >= $count || $tokens[$j] !== '(') {
          continue;
        }

        // Collect literal arguments; non literal arguments (variables, calls) make the argument unusable
        $args = [];
        $current = '';
        $literal = true;
        $depth = 0;
        for ($j++; $j < $count; $j++) {
          $t = $tokens[$j];
          if ($t === '(' || $t === '[') {
            $depth++;
            $literal = false;
          } elseif (($t === ')' || $t === ']') && $depth > 0) {
            $depth--;
          } elseif ($t === ')') {
            break;
          } elseif ($t === ',' && $depth === 0) {
            $args[] = $literal ? $current : null;
            $current = '';
            $literal = true;
          } elseif (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
            $current .= $this->unquote($t[1]);
          } elseif (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT], true)) {
            continue;
          } elseif ($t !== '.') {
            $literal = false;
          }
        }
        $args[] = $literal ? $current : null;

        $text = $args[0] ?? null;
        if ($text === null || trim($text) === '') {
          continue;
        }

        $isContext = in_array($token[1], $contextFuncs, true);
        $context = $isContext ? (string) ($args[1] ?? '') : '';
        $domain = (string) ($isContext ? ($args[2] ?? '') : ($args[1] ?? ''));
        if (trim($domain) === '') {
          $domain = 'default';
        }

        $foundStrings[$domain][md5($text."\x04".$context)] = [
          'text'    => $text,
          'context' => $context,
        ];
      }
    }

    private function unquote($literal)
    {
      $quote = $literal[0];
      $inner = substr($literal, 1, -1);
      if ($quote === "'") {
        return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
      }
      return stripcslashes($inner);
    }

    public function handleFlush(): void
    {
      if (!current_user_can('manage_options') || !isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'jinx_flush_domain_nonce')) {
        wp_die('Security check failed');
      }

      $domain = sanitize_text_field(wp_unslash($_POST['domain'] ?? ''));
      if (!empty($domain)) {
        global $wpdb;
        $tableStrings = $wpdb->prefix.'jinx_strings';
        $tableTranslations = $wpdb->prefix.'jinx_string_translations';

        $wpdb->query($wpdb->prepare("
				DELETE t FROM $tableTranslations t
				INNER JOIN $tableStrings s ON t.string_id = s.id
				WHERE s.domain = %s
			", $domain));

        $wpdb->delete($tableStrings, ['domain' => $domain]);
        StringTranslator::flushCache();
      }

      wp_redirect(admin_url('admin.php?page=jinx-translate-strings&flushed=1'));
      exit;
    }

    public function handleSaveDomainLanguage(): void
    {
      if (!current_user_can('manage_options') || !isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'jinx_save_domain_language_nonce')) {
        wp_die('Security check failed');
      }

      $domain = sanitize_text_field(wp_unslash($_POST['domain'] ?? ''));
      $language = sanitize_text_field(wp_unslash($_POST['domain_language'] ?? ''));

      if (!empty($domain)) {
        $domainLanguages = get_option('jinx_domain_languages', []);
        $domainLanguages[$domain] = $language;
        update_option('jinx_domain_languages', $domainLanguages);
      }

      wp_redirect(admin_url('admin.php?page=jinx-translate-strings&domain='.rawurlencode($domain).'&lang_saved=1'));
      exit;
    }

    private function getAllPhpFiles($dir)
    {
      $files = [];
      $directory = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
      $filter = new \RecursiveCallbackFilterIterator($directory, function($current) {
        return !($current->isDir() && in_array($current->getFilename(), ['node_modules', 'vendor', '.git', 'tests'], true));
      });
      foreach (new \RecursiveIteratorIterator($filter) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
          $files[] = $file->getPathname();
        }
      }
      return $files;
    }
  }
