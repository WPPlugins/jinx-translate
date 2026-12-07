<?php

  namespace Jinx\Translate\Core;

  /**
   * Machine translation backend: WordPress AI Client, DeepL or Google.
   * All providers translate in batches: [ id => text ] in, [ id => translation ] out.
   */
  class ApiClient
  {

    private $provider;
    private $apiKey;

    public function __construct()
    {
      $this->provider = get_option('jinx_translate_api_provider', 'none');
      $this->apiKey  = get_option('jinx_translate_api_key', '');
    }

    public static function aiAvailable()
    {
      return function_exists('wp_ai_client_prompt') && (!function_exists('wp_supports_ai') || wp_supports_ai());
    }

    /**
     * Whether a usable provider is configured
     */
    public function isConfigured()
    {
      if ($this->provider === 'ai') {
        return self::aiAvailable();
      }
      return in_array($this->provider, ['deepl', 'google'], true) && !empty($this->apiKey);
    }

    public function getProvider()
    {
      return $this->provider;
    }

    /**
     * Translate a single text, returns the original on failure (backwards compatible)
     */
    public function translateText($text, $sourceLang, $targetLang)
    {
      $result = $this->translateBatch(['x' => $text], $sourceLang, $targetLang);
      if (is_wp_error($result) || !isset($result['x'])) {
        return $text;
      }
      return $result['x'];
    }

    /**
     * Translate many texts at once
     *
     * @param array  $items       [ id => text ] or [ id => [ 'text' => ..., 'context' => ... ] ]
     * @param string $sourceLang Language slug
     * @param string $targetLang Language slug
     * @param array  $args        'type' => 'strings'|'content', 'domain' => textdomain, 'title' => post title
     * @return array|\WP_Error    [ id => translation ] — entries the provider could not translate are omitted
     */
    public function translateBatch(array $items, $sourceLang, $targetLang, array $args = [])
    {
      if (!$this->isConfigured()) {
        return new \WP_Error('jinx_no_provider', __('Es ist kein Übersetzungsanbieter konfiguriert.', 'jinx-translate'));
      }

      $normalized = [];
      foreach ($items as $id => $item) {
        $text = is_array($item) ? (string) ($item['text'] ?? '') : (string) $item;
        if (trim(wp_strip_all_tags($text)) === '') {
          continue;
        }
        $normalized[(string) $id] = [
          'text'    => $text,
          'context' => is_array($item) ? (string) ($item['context'] ?? '') : '',
        ];
      }

      if (!$normalized) {
        return [];
      }

      switch ($this->provider) {
        case 'ai':
          return $this->translateAi($normalized, $sourceLang, $targetLang, $args);
        case 'deepl':
          return $this->translateDeepl($normalized, $sourceLang, $targetLang);
        case 'google':
          return $this->translateGoogle($normalized, $sourceLang, $targetLang);
      }

      return [];
    }

    private function translateAi(array $items, $sourceLang, $targetLang, array $args)
    {
      $sourceLabel = Language::label($sourceLang);
      $targetLabel = Language::label($targetLang);

      $type = $args['type'] ?? 'content';
      if ($type === 'strings') {
        $about = sprintf(
          'The entries are user interface strings (gettext) of the WordPress text domain "%s". Translate them as concise UI texts. The "context" field is the gettext context and is only a hint.',
          $args['domain'] ?? ''
        );
      } else {
        $about = sprintf(
          'The entries are text segments of the page "%s". They belong together, so keep terminology consistent. The "context" field names the block or field the segment comes from and is only a hint.',
          $args['title'] ?? ''
        );
      }

      $system = implode("\n", array_filter([
        'You are a professional translator for the WordPress website "'.get_bloginfo('name').'" ('.get_bloginfo('description').').',
        "Translate every entry from {$sourceLabel} into {$targetLabel}.",
        $about,
        'Rules:',
        '- Answer with JSON only, exactly in the form {"translations":[{"id":"<id>","text":"<translation>"}]}, one item for every entry, with unchanged ids.',
        '- Numbered tags like <1>…</1> and <2/> stand for formatting and links: keep every one of them exactly once and place them around the words they belong to in the translation.',
        '- Keep any other HTML tags and their attributes unchanged; only translate the human readable text between them.',
        '- Keep placeholders and code unchanged, e.g. %s, %d, %1$s, {name}, {{var}}, [shortcode], URLs, e-mail addresses and HTML entities.',
        '- Keep leading and trailing whitespace, line breaks and the capitalization style of labels.',
        '- Do not translate brand or product names. Do not add explanations or notes.',
        '- Entries with the context "Slug (URL)" are URL slugs: translate the meaning and answer in lowercase words joined by hyphens, without special characters.',
        get_option('jinx_translate_ai_instructions', '') ? "Additional instructions from the site owner:\n".get_option('jinx_translate_ai_instructions', '') : '',
      ]));

      $entries = [];
      foreach ($items as $id => $item) {
        $entry = ['id' => (string) $id, 'text' => $item['text']];
        if ($item['context'] !== '') {
          $entry['context'] = $item['context'];
        }
        $entries[] = $entry;
      }

      $builder = wp_ai_client_prompt(wp_json_encode(['entries' => $entries], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
        ->using_system_instruction($system)
        ->using_temperature(0.2);

      $providerId = (string) get_option('jinx_translate_ai_provider', '');
      if ($providerId !== '') {
        $builder->using_provider($providerId);
      }

      $model = (string) get_option('jinx_translate_ai_model', '');
      if ($model !== '') {
        $builder->using_model_preference($model);
      }

      $builder = apply_filters('jinx_translate_ai_prompt_builder', $builder, $items, $sourceLang, $targetLang, $args);

      $result = $builder->generate_text();
      if (is_wp_error($result)) {
        return $result;
      }

      $data = $this->parseJson((string) $result);
      if (!isset($data['translations']) || !is_array($data['translations'])) {
        return new \WP_Error('jinx_ai_invalid', __('Die KI hat keine gültige Antwort geliefert.', 'jinx-translate'));
      }

      $translations = [];
      foreach ($data['translations'] as $row) {
        if (!isset($row['id'], $row['text']) || !is_string($row['text'])) {
          continue;
        }
        $id = (string) $row['id'];
        if (isset($items[$id])) {
          $translations[$id] = $row['text'];
        }
      }

      return $translations;
    }

    /**
     * Decode JSON from a model answer, tolerating code fences and surrounding text
     */
    private function parseJson($text)
    {
      $text = trim(preg_replace('/^```(?:json)?|```$/m', '', trim($text)));
      $data = json_decode($text, true);
      if (is_array($data)) {
        return $data;
      }
      $start = strpos($text, '{');
      $end = strrpos($text, '}');
      if ($start !== false && $end > $start) {
        $data = json_decode(substr($text, $start, $end - $start + 1), true);
      }
      return is_array($data) ? $data : null;
    }

    private function deeplLang($lang, $isTarget)
    {
      $lang = strtoupper($lang);
      if ($isTarget) {
        // DeepL requires a variant for these target languages
        $map = ['EN' => 'EN-GB', 'PT' => 'PT-PT'];
        $lang = $map[$lang] ?? $lang;
      } else {
        $lang = substr($lang, 0, 2);
      }
      return $lang;
    }

    private function translateDeepl(array $items, $sourceLang, $targetLang)
    {
      // Keys of the free API end with ":fx"
      $endpoint = substr($this->apiKey, -3) === ':fx' ? 'https://api-free.deepl.com/v2/translate' : 'https://api.deepl.com/v2/translate';

      $translations = [];
      foreach (array_chunk($items, 50, true) as $chunk) {
        $response = wp_remote_post($endpoint, [
          'headers' => [
            'Authorization' => 'DeepL-Auth-Key '.$this->apiKey,
            'Content-Type'  => 'application/json',
          ],
          'body'    => wp_json_encode([
            'text'         => array_values(wp_list_pluck($chunk, 'text')),
            'source_lang'  => $this->deeplLang($sourceLang, false),
            'target_lang'  => $this->deeplLang($targetLang, true),
            'tag_handling' => 'html',
          ]),
          'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
          return $response;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($body['translations'])) {
          return new \WP_Error('jinx_deepl', $body['message'] ?? __('DeepL-Fehler.', 'jinx-translate'));
        }

        $ids = array_keys($chunk);
        foreach ($body['translations'] as $i => $row) {
          $translations[$ids[$i]] = $row['text'];
        }
      }

      return $translations;
    }

    private function translateGoogle(array $items, $sourceLang, $targetLang)
    {
      $endpoint = 'https://translation.googleapis.com/language/translate/v2?key='.rawurlencode($this->apiKey);

      $translations = [];
      foreach (array_chunk($items, 100, true) as $chunk) {
        $response = wp_remote_post($endpoint, [
          'headers' => ['Content-Type' => 'application/json'],
          'body'    => wp_json_encode([
            'q'      => array_values(wp_list_pluck($chunk, 'text')),
            'source' => $sourceLang,
            'target' => $targetLang,
            'format' => 'html',
          ]),
          'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
          return $response;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($body['data']['translations'])) {
          return new \WP_Error('jinx_google', $body['error']['message'] ?? __('Google-Translate-Fehler.', 'jinx-translate'));
        }

        $ids = array_keys($chunk);
        foreach ($body['data']['translations'] as $i => $row) {
          // Google escapes HTML entities
          $translations[$ids[$i]] = html_entity_decode($row['translatedText'], ENT_QUOTES, 'UTF-8');
        }
      }

      return $translations;
    }
  }
