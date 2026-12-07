<?php

  namespace Jinx\Translate\Admin;

  use Jinx\Translate\Core\ApiClient;
  use Jinx\Translate\Core\Language;

  /**
   * Shared side-by-side translation editor used for strings and content.
   * The UI lives in assets/js/editor.js, data comes from registered EditorSource instances.
   */
  class TranslationEditor
  {

    /**
     * @var EditorSource[]
     */
    private static $sources = [];

    public static function registerSource($mode, EditorSource $source): void
    {
      self::$sources[$mode] = $source;
    }

    /**
     * @return EditorSource|null
     */
    public static function getSource($mode)
    {
      return self::$sources[$mode] ?? null;
    }

    public function init(): void
    {
      add_action('wp_ajax_jinx_editor_load', [$this, 'ajaxLoad']);
      add_action('wp_ajax_jinx_editor_save', [$this, 'ajaxSave']);
      add_action('wp_ajax_jinx_editor_ai', [$this, 'ajaxAi']);
    }

    /**
     * Render the editor
     *
     * @param string $mode    Registered source mode
     * @param array  $request Parameters sent with every request (domain, post_id, lang, …)
     * @param array  $view    Template variables (title, back_url, domains, …)
     */
    public static function render($mode, array $request, array $view = []): void
    {
      $source = self::$sources[$mode] ?? null;
      if (!$source) {
        return;
      }

      $api = new ApiClient();
      $languages = Language::all();
      $sourceLang = $source->editorSourceLang($request);

      $targetLang = $request['lang'] ?? '';
      if (!$targetLang || $targetLang === $sourceLang) {
        foreach ($languages as $language) {
          if ($language->slug !== $sourceLang) {
            $targetLang = $language->slug;
            break;
          }
        }
        $request['lang'] = $targetLang;
      }

      wp_enqueue_script('jinx-translate-editor', JINX_TRANSLATE_URL.'assets/js/editor.js', [], filemtime(JINX_TRANSLATE_PATH.'assets/js/editor.js'), true);
      wp_add_inline_script('jinx-translate-editor', 'window.JinxTranslateEditor = '.wp_json_encode([
        'mode'       => $mode,
        'ajaxUrl'    => admin_url('admin-ajax.php'),
        'nonce'      => wp_create_nonce('jinx_translate_editor'),
        'request'    => $request,
        'sourceLang' => $sourceLang,
        'aiEnabled'  => $api->isConfigured(),
        'aiProvider' => $api->getProvider(),
        // Characters and items per machine translation request
        'perPage'    => StringManager::PER_PAGE,
        'metaSettingsUrl' => admin_url('admin.php?page=jinx-translate#jinx-meta-config'),
        'aiBatch'    => (int) apply_filters('jinx_translate_ai_batch_size', $mode === 'strings' ? 40 : 15, $mode),
        'aiChars'    => (int) apply_filters('jinx_translate_ai_batch_chars', 6000, $mode),
        'i18n'       => [
          'loading'      => __('Lade…', 'jinx-translate'),
          'empty'        => __('Keine Einträge gefunden.', 'jinx-translate'),
          'saved'        => __('Gespeichert.', 'jinx-translate'),
          'saving'       => __('Speichere…', 'jinx-translate'),
          'error'        => __('Fehler:', 'jinx-translate'),
          'unsaved'      => __('Es gibt ungespeicherte Änderungen.', 'jinx-translate'),
          'translating'  => /* translators: 1: current entry, 2: total entries */ __('Übersetze %1$d von %2$d…', 'jinx-translate'),
          'translated'   => /* translators: %d: number of entries */ __('%d Einträge übersetzt. Bitte prüfen und speichern.', 'jinx-translate'),
          'nothing'      => __('Nichts zu übersetzen.', 'jinx-translate'),
          'domainPage'   => /* translators: 1: current page, 2: total pages */ __('Seite %1$d von %2$d wird übersetzt…', 'jinx-translate'),
          'domainDone'   => /* translators: %d: number of entries */ __('Domain übersetzt: %d Einträge gespeichert.', 'jinx-translate'),
          'confirmAll'   => __('Alle unübersetzten Strings dieser Domain mit der KI übersetzen und direkt speichern?', 'jinx-translate'),
          'cancelled'    => __('Abgebrochen.', 'jinx-translate'),
          'aiRow'        => __('KI', 'jinx-translate'),
          'aiRowTitle'   => __('Diese Zeile mit KI übersetzen (⌘/Strg + ⇧ + Enter)', 'jinx-translate'),
          'aiBadge'      => __('KI-Vorschlag', 'jinx-translate'),
          'copyRow'      => __('Original', 'jinx-translate'),
          'copyRowTitle' => __('Original in die Übersetzung kopieren', 'jinx-translate'),
          'saveRow'      => __('Speichern', 'jinx-translate'),
          'saveRowTitle' => __('Nur diese Zeile speichern (⌘/Strg + ⇧ + S)', 'jinx-translate'),
          'saveAll'      => /* translators: %d: number of entries */ __('Alle speichern (%d)', 'jinx-translate'),
          'restored'     => /* translators: %d: number of changes */ __('%d ungespeicherte Änderungen aus dem Zwischenspeicher wiederhergestellt.', 'jinx-translate'),
          'stillBuffered' => /* translators: %d: number of changes */ __('%d weitere Änderungen im Zwischenspeicher', 'jinx-translate'),
          'discard'      => __('Verwerfen', 'jinx-translate'),
          'revert'       => __('Zurücksetzen', 'jinx-translate'),
          'revertTitle'  => __('Ungespeicherte Änderung verwerfen', 'jinx-translate'),
          'fromOriginal' => __('Aus dem Original:', 'jinx-translate'),
          'fmtBold'      => __('Fett', 'jinx-translate'),
          'fmtItalic'    => __('Kursiv', 'jinx-translate'),
          'fmtLink'      => __('Link', 'jinx-translate'),
          'fmtClear'     => __('Formatierung entfernen', 'jinx-translate'),
          'fmtBreak'     => __('Zeilenumbruch', 'jinx-translate'),
          'fmtMark'      => __('Markierung', 'jinx-translate'),
          'fmtImage'     => __('Bild', 'jinx-translate'),
          'linkPrompt'   => __('Link-Adresse:', 'jinx-translate'),
          'missingFormats' => __('Fehlende Formatierung:', 'jinx-translate'),
          'applyFormat'  => __('Markierten Text so formatieren', 'jinx-translate'),
          'insert'       => __('Einfügen', 'jinx-translate'),
          'missingPlaceholders' => __('Fehlende Platzhalter:', 'jinx-translate'),
          'unknownTags'  => __('Unbekannte Tags:', 'jinx-translate'),
          'unbalanced'   => __('Tags sind falsch verschachtelt.', 'jinx-translate'),
          'confirmIssues' => /* translators: %d: number of translations */ __('%d Übersetzungen haben Probleme mit Tags oder Platzhaltern. Trotzdem speichern?', 'jinx-translate'),
          'outdated'     => __('Original geändert', 'jinx-translate'),
          'copyBadge'    => __('Kopie vom Original', 'jinx-translate'),
          'copyHint'     => __('Wird 1:1 vom Original übernommen, solange du nichts änderst.', 'jinx-translate'),
          'metaSettings' => __('Felder verwalten', 'jinx-translate'),
          'context'      => __('Kontext', 'jinx-translate'),
          'page'         => /* translators: 1: current page, 2: total pages, 3: number of entries */ __('Seite %1$d von %2$d (%3$d Einträge)', 'jinx-translate'),
          'count'        => /* translators: 1: translated entries, 2: total entries */ __('%1$d von %2$d übersetzt', 'jinx-translate'),
        ],
      ]).';', 'before');

      include JINX_TRANSLATE_PATH.'templates/admin/editor.php';
    }

    /**
     * Validate the AJAX request and return [ source, request ]
     */
    private function bootstrap()
    {
      check_ajax_referer('jinx_translate_editor', 'nonce');

      $mode = sanitize_key(wp_unslash($_POST['mode'] ?? ''));
      $source = self::$sources[$mode] ?? null;
      if (!$source) {
        wp_send_json_error(__('Unbekannter Editor-Modus.', 'jinx-translate'));
      }

      $request = isset($_POST['request']) && is_array($_POST['request']) ? wp_unslash($_POST['request']) : [];
      $request = array_map(function($value) {
        return is_scalar($value) ? sanitize_text_field((string) $value) : '';
      }, $request);
      $request['lang'] = sanitize_title($request['lang'] ?? '');

      if (!$request['lang'] || !Language::get($request['lang'])) {
        wp_send_json_error(__('Ungültige Zielsprache.', 'jinx-translate'));
      }

      if (!$source->editorCan($request)) {
        wp_send_json_error(__('Keine Berechtigung.', 'jinx-translate'));
      }

      return [$source, $request];
    }

    /**
     * Translations may hold HTML: unfiltered only for users who may post unfiltered HTML anyway
     */
    private static function sanitizeText(string $value): string
    {
      return current_user_can('unfiltered_html') ? $value : wp_kses_post($value);
    }

    public function ajaxLoad(): void
    {
      list($source, $request) = $this->bootstrap();

      $result = $source->editorLoad($request);
      if (is_wp_error($result)) {
        wp_send_json_error($result->get_error_message());
      }
      wp_send_json_success($result);
    }

    public function ajaxSave(): void
    {
      list($source, $request) = $this->bootstrap();

      // JSON of HTML/text values: decoded first, every value is sanitized below
      $translations = isset($_POST['translations']) ? json_decode(wp_unslash($_POST['translations']), true) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
      if (!is_array($translations)) {
        wp_send_json_error(__('Ungültige Daten.', 'jinx-translate'));
      }
      $translations = array_map([self::class, 'sanitizeText'], array_filter($translations, 'is_string'));

      $result = $source->editorSave($request, $translations);
      if (is_wp_error($result)) {
        wp_send_json_error($result->get_error_message());
      }
      wp_send_json_success($result);
    }

    public function ajaxAi(): void
    {
      list($source, $request) = $this->bootstrap();

      // JSON of HTML/text values: decoded first, every value is sanitized below
      $items = isset($_POST['items']) ? json_decode(wp_unslash($_POST['items']), true) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
      if (!is_array($items) || !$items) {
        wp_send_json_error(__('Keine Texte übergeben.', 'jinx-translate'));
      }

      $batch = [];
      foreach ($items as $item) {
        if (isset($item['id'], $item['text']) && is_scalar($item['id']) && is_string($item['text'])) {
          $batch[sanitize_text_field((string) $item['id'])] = [
            'text'    => self::sanitizeText($item['text']),
            'context' => isset($item['context']) && is_string($item['context']) ? sanitize_textarea_field($item['context']) : '',
          ];
        }
      }

      $api = new ApiClient();
      $translations = $api->translateBatch($batch, $source->editorSourceLang($request), $request['lang'], $source->editorAiArgs($request));
      if (is_wp_error($translations)) {
        wp_send_json_error($translations->get_error_message());
      }

      wp_send_json_success(['translations' => (object) $translations]);
    }
  }
