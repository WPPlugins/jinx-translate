<?php

  namespace Jinx\Translate\Core;

  use Jinx\Translate\Admin\TranslationEditor;

  /**
   * XLIFF 1.2 export/import for translation agencies and CAT tools.
   *
   * Uses the data sources of the translation editor (content, strings, terms), so the
   * exported units are exactly the editor rows and imports are saved like editor input.
   * Every <file> carries its origin in "original", e.g. jinx-translate:content:88,
   * jinx-translate:strings:woocommerce or jinx-translate:terms:product_cat.
   */
  class XliffHandler
  {

    const PAGE = 'jinx-translate-xliff';
    const NS = 'urn:oasis:names:tc:xliff:document:1.2';
    const MAX_UPLOAD = 20 * MB_IN_BYTES;

    public function init(): void
    {
      add_action('admin_menu', [$this, 'addXliffPage']);
      add_action('admin_post_jinx_xliff_export', [$this, 'handleExport']);
      add_action('admin_post_jinx_xliff_import', [$this, 'handleImport']);
    }

    public function addXliffPage(): void
    {
      add_submenu_page(
        'jinx-translate',
        __('XLIFF Import/Export', 'jinx-translate'),
        __('XLIFF Import/Export', 'jinx-translate'),
        'edit_posts',
        self::PAGE,
        [$this, 'renderPage']
      );
    }

    /**
     * Export URL for one editor view (button in the translation editor)
     */
    public static function exportUrl($mode, $key, $lang)
    {
      return wp_nonce_url(add_query_arg([
        'action' => 'jinx_xliff_export',
        'mode'   => $mode,
        'keys'   => [$key],
        'lang'   => $lang,
      ], admin_url('admin-post.php')), 'jinx_xliff_export');
    }

    public function renderPage(): void
    {
      $languages = Language::all();
      $base = Language::base();
      $posts = get_posts([
        'post_type'        => array_diff((array) get_option('jinx_translate_post_types', ['post', 'page']), ['attachment']),
        'post_status'      => ['publish', 'draft', 'pending', 'private', 'future'],
        'numberposts'      => 300,
        'orderby'          => 'modified',
        'meta_query'       => [['key' => '_jinx_translation_of', 'compare' => 'NOT EXISTS']],
        'suppress_filters' => true,
      ]);
      global $wpdb;
      $domains = $wpdb->get_col("SELECT DISTINCT domain FROM {$wpdb->prefix}jinx_strings ORDER BY domain");
      $taxonomies = TermTranslator::taxonomies();
      $report = get_transient('jinx_xliff_report_'.get_current_user_id());
      delete_transient('jinx_xliff_report_'.get_current_user_id());

      include JINX_TRANSLATE_PATH.'templates/admin/xliff.php';
    }

    /* ---------- Export ---------- */

    /**
     * Request for a data source: content → post_id, strings/terms → domain
     */
    private function request($mode, $key, $lang)
    {
      return $mode === 'content' ? ['post_id' => (int) $key, 'lang' => $lang] : ['domain' => (string) $key, 'lang' => $lang];
    }

    /**
     * All editor rows of a source (all pages)
     */
    private function items($source, array $request)
    {
      $items = [];
      $page = 1;
      do {
        $result = $source->editorLoad($request + ['page' => $page, 'filter' => '', 'search' => '']);
        if (is_wp_error($result)) {
          break;
        }
        $items = array_merge($items, $result['items']);
        $pages = (int) ($result['pages'] ?? 1);
        $page++;
      } while ($page <= $pages);
      return $items;
    }

    public function handleExport(): void
    {
      check_admin_referer('jinx_xliff_export');

      $mode = sanitize_key($_REQUEST['mode'] ?? '');
      $lang = sanitize_title(wp_unslash($_REQUEST['lang'] ?? ''));
      $keys = array_filter(array_map('sanitize_text_field', (array) wp_unslash($_REQUEST['keys'] ?? [])));
      $onlyOpen = !empty($_REQUEST['only_open']);
      $source = TranslationEditor::getSource($mode);

      if (!$source || !$keys || !Language::get($lang)) {
        wp_die(esc_html__('Bitte Inhalt und Zielsprache wählen.', 'jinx-translate'));
      }

      $doc = new \DOMDocument('1.0', 'UTF-8');
      $doc->formatOutput = true;
      $xliff = $doc->appendChild($doc->createElementNS(self::NS, 'xliff'));
      $xliff->setAttribute('version', '1.2');

      $units = 0;
      $names = [];
      foreach ($keys as $key) {
        $request = $this->request($mode, $key, $lang);
        if (!$source->editorCan($request)) {
          continue;
        }
        $sourceLang = $source->editorSourceLang($request);
        if ($sourceLang === $lang) {
          continue;
        }

        $file = $xliff->appendChild($doc->createElementNS(self::NS, 'file'));
        $file->setAttribute('original', 'jinx-translate:'.$mode.':'.$key);
        $file->setAttribute('source-language', Language::hreflang($sourceLang));
        $file->setAttribute('target-language', Language::hreflang($lang));
        $file->setAttribute('datatype', $mode === 'strings' ? 'plaintext' : 'html');

        $title = $mode === 'content' ? get_the_title((int) $key) : $key;
        $names[] = sanitize_title($title);
        $header = $file->appendChild($doc->createElementNS(self::NS, 'header'));
        $header->appendChild($doc->createElementNS(self::NS, 'note'))->appendChild($doc->createTextNode($title));
        $body = $file->appendChild($doc->createElementNS(self::NS, 'body'));

        foreach ($this->items($source, $request) as $item) {
          if ($onlyOpen && in_array($item['status'], ['done', 'copy'], true)) {
            continue;
          }
          $unit = $body->appendChild($doc->createElementNS(self::NS, 'trans-unit'));
          $unit->setAttribute('id', $item['id']);
          if (!empty($item['context'])) {
            $unit->setAttribute('resname', $item['context']);
          }
          $unit->appendChild($doc->createElementNS(self::NS, 'source'))->appendChild($doc->createTextNode($item['source']));
          $target = $unit->appendChild($doc->createElementNS(self::NS, 'target'));
          $target->appendChild($doc->createTextNode($item['status'] === 'copy' ? '' : (string) $item['translation']));
          $states = ['done' => 'translated', 'outdated' => 'needs-review-translation', 'new' => 'needs-translation', 'copy' => 'needs-translation'];
          $target->setAttribute('state', $states[$item['status']] ?? 'needs-translation');
          if (!empty($item['context'])) {
            $unit->appendChild($doc->createElementNS(self::NS, 'note'))->appendChild($doc->createTextNode($item['context']));
          }
          $units++;
        }
      }

      if (!$units) {
        wp_die(esc_html__('Es gibt nichts zu exportieren.', 'jinx-translate'), '', ['back_link' => true]);
      }

      $filename = sprintf('jinx-translate-%s-%s-%s.xlf', $mode, count($names) === 1 ? substr($names[0], 0, 40) : count($names), $lang);
      nocache_headers();
      header('Content-Type: application/x-xliff+xml; charset=UTF-8');
      header('Content-Disposition: attachment; filename="'.$filename.'"');
      echo $doc->saveXML(); // phpcs:ignore WordPress.Security.EscapeOutput -- XML document
      exit;
    }

    /* ---------- Import ---------- */

    /**
     * Language slug for an XLIFF language code (en-GB, en_GB or en)
     */
    private function languageFor($code)
    {
      $code = strtolower(str_replace('_', '-', (string) $code));
      foreach (Language::all() as $term) {
        if (in_array($code, [strtolower(Language::hreflang($term->slug)), strtolower($term->slug)], true)) {
          return $term->slug;
        }
      }
      foreach (Language::all() as $term) {
        if (strtok($code, '-') === strtolower($term->slug)) {
          return $term->slug;
        }
      }
      return '';
    }

    /**
     * Text of an element (XLIFF inline markup like <g>/<x> is flattened to its text)
     */
    private function text(\DOMElement $element)
    {
      return $element->textContent;
    }

    public function handleImport(): void
    {
      check_admin_referer('jinx_xliff_import');
      $report = [];

      $file = $_FILES['xliff_file'] ?? null;
      if (!$file || !empty($file['error']) || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        $report[] = ['error', __('Bitte eine XLIFF-Datei auswählen.', 'jinx-translate')];
      } elseif ($file['size'] > self::MAX_UPLOAD) {
        $report[] = ['error', __('Die Datei ist zu groß.', 'jinx-translate')];
      } else {
        $report = $this->import(file_get_contents($file['tmp_name']));
      }

      set_transient('jinx_xliff_report_'.get_current_user_id(), $report, 5 * MINUTE_IN_SECONDS);
      wp_safe_redirect(admin_url('admin.php?page='.self::PAGE));
      exit;
    }

    /**
     * @return array [ [ type, message ] ]
     */
    public function import($xml)
    {
      $report = [];
      $doc = new \DOMDocument();
      $previous = libxml_use_internal_errors(true);
      $loaded = $doc->loadXML((string) $xml, LIBXML_NONET | LIBXML_NOCDATA);
      libxml_use_internal_errors($previous);
      if (!$loaded || $doc->documentElement->localName !== 'xliff') {
        return [['error', __('Ungültige XLIFF-Datei.', 'jinx-translate')]];
      }

      foreach ($doc->getElementsByTagNameNS('*', 'file') as $file) {
        $original = $file->getAttribute('original');
        if (!preg_match('/^jinx-translate:(content|strings|terms):(.+)$/', $original, $m)) {
          $report[] = ['warning', sprintf(/* translators: %s: content title or text domain */ __('Übersprungen: „%s“ stammt nicht aus Jinx Translate.', 'jinx-translate'), $original)];
          continue;
        }
        [, $mode, $key] = $m;
        $lang = $this->languageFor($file->getAttribute('target-language'));
        $source = TranslationEditor::getSource($mode);
        $request = $this->request($mode, $key, $lang);

        if (!$lang) {
          $report[] = ['error', sprintf(/* translators: 1: content title or text domain, 2: language code */ __('%1$s: Zielsprache „%2$s“ ist nicht angelegt.', 'jinx-translate'), $original, $file->getAttribute('target-language'))];
          continue;
        }
        if (!$source || !$source->editorCan($request)) {
          $report[] = ['error', sprintf(/* translators: %s: content title or text domain */ __('%s: nicht gefunden oder keine Berechtigung.', 'jinx-translate'), $original)];
          continue;
        }

        $translations = [];
        foreach ($file->getElementsByTagNameNS('*', 'trans-unit') as $unit) {
          $target = $unit->getElementsByTagNameNS('*', 'target')->item(0);
          $id = $unit->getAttribute('id');
          if ($id !== '' && $target && trim($this->text($target)) !== '') {
            $translations[$id] = $this->text($target);
          }
        }
        if (!$translations) {
          $report[] = ['warning', sprintf(/* translators: %s: content title or text domain */ __('%s: keine Übersetzungen enthalten.', 'jinx-translate'), $original)];
          continue;
        }

        $result = $source->editorSave($request, $translations);
        if (is_wp_error($result)) {
          $report[] = ['error', $original.': '.$result->get_error_message()];
          continue;
        }
        $label = $mode === 'content' ? '„'.get_the_title((int) $key).'“' : $key;
        $report[] = ['success', sprintf(
          /* translators: 1: content/domain, 2: language, 3: number of units */
          __('%1$s (%2$s): %3$d Einträge importiert.', 'jinx-translate'),
          $label,
          strtoupper($lang),
          count($translations)
        )];
      }

      if (!$report) {
        $report[] = ['warning', __('Die Datei enthält keine Einträge.', 'jinx-translate')];
      }
      return $report;
    }
  }
