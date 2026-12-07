<?php

  namespace Jinx\Translate\Core;

  /**
   * Splits block content into translatable segments and writes translations back.
   *
   * Segments are runs of text and inline markup between block level tags, translatable
   * HTML attributes (alt, title, …) and whitelisted block attributes. Everything else of
   * the markup is kept byte for byte, so blocks stay valid in the block editor.
   * Segment ids are derived from the position in the original content and are stable
   * as long as the original does not change structurally.
   */
  class ContentSegmenter
  {

    const INLINE_TAGS = ['a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'i', 'ins', 'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr'];
    const VOID_TAGS = ['br', 'wbr', 'img', 'input', 'hr', 'source', 'meta', 'link', 'col', 'area', 'embed', 'track'];
    const SKIP_TAGS = ['script', 'style', 'svg', 'pre', 'textarea'];
    const HTML_ATTRIBUTES = ['alt', 'title', 'placeholder', 'aria-label'];

    /**
     * Collected segments during extraction: id => [ text, context, html ]
     */
    private $segments = [];

    /**
     * Translations to apply: id => text
     */
    private $translations = [];

    private $mode = 'extract';

    /**
     * @return array id => [ 'text' => string, 'context' => string, 'html' => bool ]
     */
    public function extract($content)
    {
      $this->mode = 'extract';
      $this->segments = [];
      $this->walkBlocks(parse_blocks($content), '');
      return $this->segments;
    }

    /**
     * Returns the content with all given translations applied
     */
    public function apply($content, array $translations)
    {
      $this->mode = 'apply';
      $this->translations = $translations;
      $blocks = $this->walkBlocks(parse_blocks($content), '');
      return serialize_blocks($blocks);
    }

    private function walkBlocks(array $blocks, $path)
    {
      foreach ($blocks as $i => &$block) {
        $blockPath = $path === '' ? (string) $i : $path.'.'.$i;
        $label = $block['blockName'] ?: 'html';

        // Block attributes stored in the block comment
        $keys = $this->attributeKeys($block['blockName']);
        foreach ($block['attrs'] as $key => $value) {
          if (!in_array($key, $keys, true) || !is_string($value) || !$this->isTranslatable($value)) {
            continue;
          }
          $id = "b{$blockPath}:attr:{$key}";
          $block['attrs'][$key] = $this->handle($id, $value, $label.' › '.$key, false);
        }

        foreach ($block['innerContent'] as $c => &$chunk) {
          if (is_string($chunk) && $chunk !== '') {
            $chunk = $this->processHtml($chunk, "b{$blockPath}:c{$c}", $label);
          }
        }
        unset($chunk);

        if (!empty($block['innerBlocks'])) {
          $block['innerBlocks'] = $this->walkBlocks($block['innerBlocks'], $blockPath);
        }

        $block['innerHTML'] = implode('', array_filter($block['innerContent'], 'is_string'));
      }
      unset($block);
      return $blocks;
    }

    /**
     * Block attribute keys that contain human readable text
     */
    private function attributeKeys($blockName)
    {
      $keys = ['alt', 'caption', 'title', 'label', 'placeholder', 'buttonText', 'heading', 'subtitle', 'description', 'linkLabel', 'submitButtonText', 'text'];
      return apply_filters('jinx_translate_block_attribute_keys', $keys, $blockName);
    }

    private function processHtml($html, $prefix, $label)
    {
      $tokens = preg_split('/(<!--.*?-->|<[^>]*>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE);

      $run = [];
      $skipDepth = 0;
      $runIndex = 0;
      $currentBlockTag = '';

      $flush = function() use (&$tokens, &$run, &$runIndex, $prefix, $label, &$currentBlockTag) {
        if ($run) {
          $this->processRun($tokens, $run, "{$prefix}:s".$runIndex++, $label.($currentBlockTag ? ' › '.$currentBlockTag : ''));
        }
        $run = [];
      };

      foreach ($tokens as $t => $token) {
        if ($token === '') {
          continue;
        }

        if ($token[0] !== '<' || strpos($token, '<!--') === 0) {
          if ($token[0] === '<') {
            $flush(); // HTML comment
          } elseif (!$skipDepth) {
            $run[] = $t;
          }
          continue;
        }

        if (!preg_match('#^<(/?)([a-zA-Z][a-zA-Z0-9-]*)#', $token, $m)) {
          $flush();
          continue;
        }

        $closing = $m[1] === '/';
        $tag = strtolower($m[2]);

        // Translatable attributes on any tag
        if (!$closing && !$skipDepth) {
          $tokens[$t] = $this->processTagAttributes($token, "{$prefix}:t{$t}", $label.' › '.$tag);
        }

        if (in_array($tag, self::SKIP_TAGS, true)) {
          $flush();
          if (substr($token, -2) !== '/>') {
            $skipDepth += $closing ? -1 : 1;
            $skipDepth = max(0, $skipDepth);
          }
          continue;
        }

        if ($skipDepth) {
          continue;
        }

        if (in_array($tag, self::INLINE_TAGS, true)) {
          $run[] = $t;
          continue;
        }

        // Block level tag ends the current run
        $flush();
        if (!$closing && !in_array($tag, self::VOID_TAGS, true)) {
          $currentBlockTag = $tag;
        }
      }
      $flush();

      return implode('', $tokens);
    }

    /**
     * Handle a run of text/inline tokens: trim edges and translate the inner part
     */
    private function processRun(array &$tokens, array $run, $id, $label): void
    {
      // Move unbalanced edge tags and whitespace out of the segment
      while ($run) {
        $first = $tokens[$run[0]];
        if ($first[0] === '<' && (strpos($first, '</') === 0 || preg_match('#^<(br|wbr)\b#i', $first))) {
          array_shift($run);
        } elseif ($first[0] !== '<' && trim($first) === '') {
          array_shift($run);
        } else {
          break;
        }
      }
      while ($run) {
        $last = $tokens[end($run)];
        if ($last[0] === '<' && (strpos($last, '</') !== 0 || preg_match('#^<(br|wbr)\b#i', $last))) {
          array_pop($run);
        } elseif ($last[0] !== '<' && trim($last) === '') {
          array_pop($run);
        } else {
          break;
        }
      }

      // Strip wrapping inline elements, e.g. the <a> of a button, so the translator only sees the text
      while (count($run) > 2 && $this->isWrapper($tokens, $run)) {
        array_shift($run);
        array_pop($run);
      }

      if (!$run) {
        return;
      }

      $firstIndex = $run[0];
      $lastIndex = end($run);
      $html = implode('', array_slice($tokens, $firstIndex, $lastIndex - $firstIndex + 1));

      // Keep surrounding whitespace of the edge text tokens outside of the segment
      $leading = '';
      $trailing = '';
      if (preg_match('/^\s+/u', $html, $m)) {
        $leading = $m[0];
      }
      if (preg_match('/\s+$/u', $html, $m)) {
        $trailing = $m[0];
      }
      $inner = substr($html, strlen($leading), strlen($html) - strlen($leading) - strlen($trailing));

      if (!$this->isTranslatable(wp_strip_all_tags($inner))) {
        return;
      }

      // Text runs are always HTML (entity encoded, formatting may be added in the translation)
      $translated = $this->handle($id, $inner, $label, true);
      if ($translated === $inner) {
        return;
      }

      $tokens[$firstIndex] = $leading.$translated.$trailing;
      for ($i = $firstIndex + 1; $i <= $lastIndex; $i++) {
        $tokens[$i] = '';
      }
    }

    /**
     * Whether the first token opens an element that is closed by the last token
     */
    private function isWrapper(array $tokens, array $run)
    {
      $first = $tokens[$run[0]];
      $last = $tokens[end($run)];
      if (!preg_match('#^<([a-zA-Z][a-zA-Z0-9-]*)#', $first, $open) || !preg_match('#^</([a-zA-Z][a-zA-Z0-9-]*)#', $last, $close)) {
        return false;
      }
      if (strtolower($open[1]) !== strtolower($close[1]) || in_array(strtolower($open[1]), self::VOID_TAGS, true)) {
        return false;
      }

      $depth = 0;
      $count = count($run);
      foreach ($run as $n => $index) {
        $token = $tokens[$index];
        if ($token === '' || $token[0] !== '<' || !preg_match('#^<(/?)([a-zA-Z][a-zA-Z0-9-]*)#', $token, $m) || in_array(strtolower($m[2]), self::VOID_TAGS, true) || substr($token, -2) === '/>') {
          continue;
        }
        $depth += $m[1] === '/' ? -1 : 1;
        if ($depth === 0 && $n < $count - 1) {
          return false;
        }
      }
      return $depth === 0;
    }

    private function processTagAttributes($tag, $prefix, $label)
    {
      $attrs = apply_filters('jinx_translate_html_attributes', self::HTML_ATTRIBUTES);
      $pattern = '/(\s('.implode('|', array_map('preg_quote', $attrs)).')=)("([^"]*)"|\'([^\']*)\')/i';

      return preg_replace_callback($pattern, function($m) use ($prefix, $label) {
        $raw = isset($m[5]) ? $m[5] : $m[4];
        $value = html_entity_decode($raw, ENT_QUOTES, 'UTF-8');
        if (!$this->isTranslatable($value)) {
          return $m[0];
        }
        $name = strtolower($m[2]);
        $translated = $this->handle("{$prefix}:{$name}", $value, $label.' ['.$name.']', false);
        if ($translated === $value) {
          return $m[0];
        }
        return $m[1].'"'.esc_attr($translated).'"';
      }, $tag);
    }

    private function handle($id, $text, $context, $isHtml)
    {
      if ($this->mode === 'extract') {
        $this->segments[$id] = [
          'text'    => $text,
          'context' => $context,
          'html'    => $isHtml,
        ];
        return $text;
      }

      if (isset($this->translations[$id]) && trim($this->translations[$id]) !== '') {
        return $this->translations[$id];
      }
      return $text;
    }

    /**
     * Contains at least one letter and does not look like a URL, path or identifier
     */
    private function isTranslatable($text)
    {
      $text = trim(html_entity_decode($text, ENT_QUOTES, 'UTF-8'));
      if ($text === '' || !preg_match('/\p{L}/u', $text)) {
        return false;
      }
      if (preg_match('#^(https?:|mailto:|tel:|/|\#|www\.)#i', $text)) {
        return false;
      }
      return true;
    }
  }
