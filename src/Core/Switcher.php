<?php

  namespace Jinx\Translate\Core;

  /**
   * Language switcher data and markup, shared by the block, the shortcode,
   * jinx_language_switcher() and the menu integration.
   */
  class Switcher
  {

    public static function defaults()
    {
      return [
        'style'             => 'list',  // list | dropdown
        'flags'             => true,
        'name'              => 'name',  // name | native | code | none
        'hide_current'      => false,
        'hide_untranslated' => false,
        'class'             => '',
      ];
    }

    public static function normalize($args)
    {
      $args = wp_parse_args((array) $args, self::defaults());
      foreach (['flags', 'hide_current', 'hide_untranslated'] as $key) {
        $args[$key] = filter_var($args[$key], FILTER_VALIDATE_BOOLEAN);
      }
      $args['style'] = in_array($args['style'], ['list', 'dropdown', 'select'], true) ? $args['style'] : 'list';
      if ($args['style'] === 'select') {
        $args['style'] = 'dropdown';
      }
      $args['name'] = in_array($args['name'], ['name', 'native', 'code', 'none'], true) ? $args['name'] : 'name';
      return $args;
    }

    /**
     * Languages to show with their target URL
     *
     * @return array[] slug, label, name, native, url, flag_html, flag_emoji, current, translated
     */
    public static function items($args = [])
    {
      $args = self::normalize($args);

      // Same args in the same request (hreflang, block, menu): compute once
      static $memo = [];
      $memoKey = md5(serialize($args).'|'.get_queried_object_id().'|'.Language::current());
      if (isset($memo[$memoKey])) {
        return $memo[$memoKey];
      }
      return $memo[$memoKey] = self::computeItems($args);
    }

    private static function computeItems(array $args)
    {
      $current = Language::current();
      $queried = is_singular() ? get_queried_object() : null;
      $items = [];

      foreach (Language::all() as $term) {
        $isCurrent = $term->slug === $current;
        $translated = true;
        if ($queried instanceof \WP_Post) {
          $translated = (bool) LanguageRouter::translationFor($queried, $term->slug);
        }

        if (($args['hide_current'] && $isCurrent) || ($args['hide_untranslated'] && !$translated && !$isCurrent)) {
          continue;
        }

        $native = get_term_meta($term->term_id, 'jinx_native_name', true) ?: $term->name;
        $preset = get_term_meta($term->term_id, 'jinx_flag_preset', true);
        $customId = get_term_meta($term->term_id, 'jinx_flag_custom_id', true);
        $emoji = ($preset && $preset !== 'none') ? $preset : '';

        $flagHtml = '';
        if ($customId) {
          $flagHtml = wp_get_attachment_image($customId, 'thumbnail', false, ['class' => 'jinx-ls__flag', 'alt' => '', 'loading' => 'lazy']);
        } elseif ($emoji) {
          $flagHtml = '<span class="jinx-ls__flag" aria-hidden="true">'.esc_html($emoji).'</span>';
        }

        switch ($args['name']) {
          case 'native':
            $label = $native;
            break;
          case 'code':
            $label = strtoupper($term->slug);
            break;
          case 'none':
            $label = '';
            break;
          default:
            $label = $term->name;
        }

        $items[] = [
          'slug'       => $term->slug,
          'label'      => $label,
          'name'       => $term->name,
          'native'     => $native,
          'url'        => \Jinx\Translate\Blocks\LanguageSwitcher::urlFor($term->slug),
          'flag_html'  => $args['flags'] ? $flagHtml : '',
          'flag_emoji' => $args['flags'] ? $emoji : '',
          'current'    => $isCurrent,
          'translated' => $translated,
        ];
      }

      return apply_filters('jinx_translate_switcher_items', $items, $args);
    }

    /**
     * Inner markup of one language (flag + label)
     */
    public static function itemContent(array $item)
    {
      $label = $item['label'] !== '' ? '<span class="jinx-ls__name">'.esc_html($item['label']).'</span>' : '';
      if ($label === '' && $item['flag_html'] === '') {
        $label = '<span class="jinx-ls__name">'.esc_html(strtoupper($item['slug'])).'</span>';
      }
      return $item['flag_html'].$label;
    }

    /**
     * The current language entry (also when it is hidden in the list), e.g. for dropdown toggles
     */
    public static function currentItem($args = [])
    {
      $all = self::items(['hide_current' => false, 'hide_untranslated' => false] + self::normalize($args));
      foreach ($all as $item) {
        if ($item['current']) {
          return $item;
        }
      }
      return $all ? $all[0] : null;
    }

    private static function link(array $item, $tag = 'li', $class = 'jinx-ls__item')
    {
      return sprintf(
        '<%1$s class="%2$s%3$s%4$s"><a href="%5$s" hreflang="%6$s" lang="%6$s"%7$s title="%8$s">%9$s</a></%1$s>',
        $tag,
        $class,
        $item['current'] ? ' is-current' : '',
        $item['translated'] ? '' : ' is-untranslated',
        esc_url($item['url']),
        esc_attr($item['slug']),
        $item['current'] ? ' aria-current="true"' : '',
        esc_attr($item['native']),
        self::itemContent($item)
      );
    }

    public static function render($args = [])
    {
      $args = self::normalize($args);
      $items = self::items($args);
      if (!$items) {
        return '';
      }

      $classes = trim('jinx-ls jinx-ls--'.$args['style'].' '.$args['class']);
      $output = '<div class="'.esc_attr($classes).'">';

      if ($args['style'] === 'dropdown') {
        // <details> instead of <select>: flag images are possible and it works without JS
        self::enqueueScript();
        $current = self::currentItem($args);
        $output .= '<details class="jinx-ls__dropdown">';
        $output .= '<summary class="jinx-ls__toggle" aria-label="'.esc_attr__('Sprache wählen', 'jinx-translate').'">'.($current ? self::itemContent($current) : '').'<span class="jinx-ls__caret" aria-hidden="true"></span></summary>';
        $output .= '<ul class="jinx-ls__menu">';
        foreach ($items as $item) {
          $output .= self::link($item);
        }
        $output .= '</ul></details>';
      } else {
        $output .= '<ul class="jinx-ls__list">';
        foreach ($items as $item) {
          $output .= self::link($item);
        }
        $output .= '</ul>';
      }

      return $output.'</div>';
    }

    /**
     * Close open dropdowns on outside click and Escape
     */
    public static function enqueueScript(): void
    {
      static $done = false;
      if ($done) {
        return;
      }
      $done = true;
      wp_register_script('jinx-language-switcher', false, [], JINX_TRANSLATE_VERSION, true);
      wp_enqueue_script('jinx-language-switcher');
      wp_add_inline_script('jinx-language-switcher', "document.addEventListener('click',function(e){document.querySelectorAll('.jinx-ls__dropdown[open]').forEach(function(d){if(!d.contains(e.target))d.removeAttribute('open');});});document.addEventListener('toggle',function(e){var d=e.target;if(!d.classList||!d.classList.contains('jinx-ls__dropdown')||!d.open)return;d.classList.remove('is-up');var m=d.querySelector('.jinx-ls__menu');if(m.getBoundingClientRect().bottom>window.innerHeight&&d.getBoundingClientRect().top>m.offsetHeight)d.classList.add('is-up');},true);document.addEventListener('keydown',function(e){if(e.key==='Escape'){document.querySelectorAll('.jinx-ls__dropdown[open]').forEach(function(d){d.removeAttribute('open');d.querySelector('summary').focus();});}});");
    }

    /**
     * Small default styling for the frontend
     */
    public static function enqueueStyle(): void
    {
      static $done = false;
      if ($done) {
        return;
      }
      $done = true;
      wp_register_style('jinx-language-switcher', false, [], JINX_TRANSLATE_VERSION);
      wp_enqueue_style('jinx-language-switcher');
      wp_add_inline_style('jinx-language-switcher', '
.jinx-ls__list{display:flex;flex-wrap:wrap;gap:.75em;margin:0;padding:0;list-style:none}
.jinx-ls__item a,.jinx-ls-menu a{display:inline-flex;align-items:center;text-decoration:none}
.jinx-ls__item.is-current a{font-weight:600}
.jinx-ls__item.is-untranslated a{opacity:.6}
.jinx-ls__flag{display:inline-block;line-height:1}
.jinx-ls__flag+.jinx-ls__name{margin-left:.4em}
img.jinx-ls__flag{width:1.25em;height:auto}
.jinx-ls__dropdown{position:relative;display:inline-block}
.jinx-ls__toggle{display:inline-flex;align-items:center;cursor:pointer;list-style:none;user-select:none}
.jinx-ls__toggle::-webkit-details-marker{display:none}
.jinx-ls__toggle:focus:not(:focus-visible){outline:none}
.jinx-ls__caret{width:.4em;height:.4em;margin-left:.5em;border-right:1.5px solid currentColor;border-bottom:1.5px solid currentColor;transform:translateY(-25%) rotate(45deg);transition:transform .15s}
.jinx-ls__dropdown[open] .jinx-ls__caret{transform:translateY(15%) rotate(-135deg)}
.jinx-ls__menu{position:absolute;top:calc(100% + .4em);left:0;z-index:100;min-width:100%;margin:0;padding:.35em 0;list-style:none;background:var(--wp--preset--color--base,#fff);color:var(--wp--preset--color--contrast,inherit);border:1px solid rgba(0,0,0,.12);border-radius:4px;box-shadow:0 6px 20px rgba(0,0,0,.12);white-space:nowrap}
.jinx-ls__dropdown.is-up .jinx-ls__menu{top:auto;bottom:calc(100% + .4em)}
.jinx-ls__menu a{display:flex;padding:.4em 1em;color:inherit}
.jinx-ls__menu a:hover,.jinx-ls__menu a:focus{background:rgba(0,0,0,.05)}
.jinx-ls__menu .is-current a{font-weight:600}
');
    }
  }
