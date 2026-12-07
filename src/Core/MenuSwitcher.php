<?php

  namespace Jinx\Translate\Core;

  /**
   * Appends the language switcher to selected menus: classic menus (wp_nav_menu)
   * and navigation blocks (wp_navigation posts in block themes).
   */
  class MenuSwitcher
  {

    const OPTION = 'jinx_translate_menu_switcher';

    public function init(): void
    {
      add_filter('wp_nav_menu_objects', [$this, 'classicMenuItems'], 20, 2);
      add_filter('render_block_core/navigation', [$this, 'navigationBlock'], 10, 2);
    }

    public static function settings()
    {
      $settings = wp_parse_args((array) get_option(self::OPTION, []), [
        'menus'    => [],
        'position' => 'after',
      ] + Switcher::defaults());
      $settings['menus'] = array_filter((array) $settings['menus']);
      return $settings;
    }

    public static function sanitize($value)
    {
      $value = (array) $value;
      $clean = Switcher::normalize($value);
      unset($clean['class']);
      $clean['menus'] = array_values(array_filter(array_map('sanitize_text_field', (array) ($value['menus'] ?? [])), function($menu) {
        return preg_match('/^(classic|nav):\d+$/', $menu);
      }));
      $clean['position'] = ($value['position'] ?? '') === 'before' ? 'before' : 'after';
      return $clean;
    }

    /**
     * Menus that can be selected: [ 'classic:12' => 'Hauptmenü', 'nav:45' => 'Navigation (Block)' ]
     */
    public static function availableMenus()
    {
      $menus = [];
      foreach (wp_get_nav_menus() as $menu) {
        $menus['classic:'.$menu->term_id] = $menu->name.' '.__('(Menü)', 'jinx-translate');
      }
      $navigations = get_posts(['post_type' => 'wp_navigation', 'post_status' => 'publish', 'numberposts' => -1]);
      foreach ($navigations as $navigation) {
        $menus['nav:'.$navigation->ID] = ($navigation->post_title ?: __('Navigation', 'jinx-translate')).' '.__('(Navigations-Block)', 'jinx-translate')
          .($navigation->ID === self::fallbackNavigationId() ? ' – '.__('auch Standard-Navigation des Themes', 'jinx-translate') : '');
      }
      return $menus;
    }

    /**
     * A navigation block without "ref" (e.g. in theme patterns) renders the most recently
     * published wp_navigation, like WordPress' own fallback
     */
    public static function fallbackNavigationId()
    {
      static $id = null;
      if ($id === null) {
        $posts = get_posts(['post_type' => 'wp_navigation', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'date', 'order' => 'DESC', 'fields' => 'ids']);
        $id = $posts ? (int) $posts[0] : 0;
      }
      return $id;
    }

    private function isSelected($key)
    {
      return in_array($key, self::settings()['menus'], true);
    }

    /* ---------- Classic menus ---------- */

    private function makeItem($id, $parent, $title, $url, array $classes, $current = false)
    {
      $item = new \stdClass();
      $item->ID = $id;
      $item->db_id = $id;
      $item->menu_item_parent = (string) $parent;
      $item->object_id = $id;
      $item->object = 'custom';
      $item->type = 'custom';
      $item->type_label = 'Custom';
      $item->title = $title;
      $item->url = $url;
      $item->target = '';
      $item->attr_title = '';
      $item->description = '';
      $item->classes = array_merge(['menu-item', 'menu-item-type-custom', 'menu-item-object-custom'], $classes);
      $item->xfn = '';
      $item->status = 'publish';
      $item->current = $current;
      $item->current_item_ancestor = false;
      $item->current_item_parent = false;
      $item->menu_order = 0;
      $item->post_parent = 0;
      $item->post_type = 'nav_menu_item';
      return new \WP_Post($item);
    }

    public function classicMenuItems($items, $args)
    {
      $menu = $args->menu ?? null;
      $menuId = $menu instanceof \WP_Term ? $menu->term_id : (is_numeric($menu) ? (int) $menu : 0);
      if (!$menuId || !$this->isSelected('classic:'.$menuId) || is_admin()) {
        return $items;
      }

      $settings = self::settings();
      $languages = Switcher::items($settings);
      if (!$languages) {
        return $items;
      }
      Switcher::enqueueStyle();

      $added = [];
      $baseId = -1000000; // negative ids can't collide with real menu items
      if ($settings['style'] === 'dropdown') {
        $current = $this->currentEntry($settings);
        $parentId = $baseId--;
        $added[] = $this->makeItem($parentId, 0, Switcher::itemContent($current), '#', ['jinx-ls-menu', 'menu-item-has-children']);
        foreach ($languages as $language) {
          if ($language['current']) {
            continue;
          }
          $added[] = $this->makeItem($baseId--, $parentId, Switcher::itemContent($language), $language['url'], ['jinx-ls-menu__item', 'lang-'.$language['slug']]);
        }
      } else {
        foreach ($languages as $language) {
          $added[] = $this->makeItem($baseId--, 0, Switcher::itemContent($language), $language['url'], array_filter(['jinx-ls-menu', 'lang-'.$language['slug'], $language['current'] ? 'current-lang' : '']), $language['current']);
        }
      }

      $items = $settings['position'] === 'before' ? array_merge($added, $items) : array_merge($items, $added);
      foreach ($items as $index => $item) {
        $item->menu_order = $index + 1;
      }
      return $items;
    }

    /**
     * The entry shown as dropdown parent: always the current language (even if hidden in the list)
     */
    private function currentEntry(array $settings)
    {
      return Switcher::currentItem($settings);
    }

    /* ---------- Navigation block ---------- */

    public function navigationBlock($content, $block)
    {
      $ref = (int) ($block['attrs']['ref'] ?? 0);
      if (!$ref && empty($block['innerBlocks'])) {
        $ref = self::fallbackNavigationId();
      }
      if (!$ref || !$this->isSelected('nav:'.$ref)) {
        return $content;
      }

      $settings = self::settings();
      $languages = Switcher::items($settings);
      if (!$languages) {
        return $content;
      }
      Switcher::enqueueStyle();

      $item = function($language, $extraClass = '') {
        return sprintf(
          '<li class="wp-block-navigation-item jinx-ls-menu lang-%s%s%s"><a class="wp-block-navigation-item__content" href="%s" hreflang="%s"%s>%s</a></li>',
          esc_attr($language['slug']),
          $language['current'] ? ' current-lang' : '',
          $extraClass,
          esc_url($language['url']),
          esc_attr($language['slug']),
          $language['current'] ? ' aria-current="true"' : '',
          Switcher::itemContent($language)
        );
      };

      if ($settings['style'] === 'dropdown') {
        $current = $this->currentEntry($settings);
        $children = '';
        foreach ($languages as $language) {
          if (!$language['current']) {
            $children .= $item($language);
          }
        }
        $html = sprintf(
          '<li class="wp-block-navigation-item has-child open-on-hover-click wp-block-navigation-submenu jinx-ls-menu"><a class="wp-block-navigation-item__content" href="%s">%s</a><button aria-label="%s" class="wp-block-navigation__submenu-icon wp-block-navigation-submenu__toggle" aria-expanded="false"><svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true" focusable="false"><path d="M1.50002 4L6.00002 8L10.5 4" stroke-width="1.5"></path></svg></button><ul class="wp-block-navigation__submenu-container wp-block-navigation-submenu">%s</ul></li>',
          esc_url($current['url']),
          Switcher::itemContent($current),
          esc_attr__('Sprache wählen', 'jinx-translate'),
          $children
        );
      } else {
        $html = implode('', array_map($item, $languages));
      }

      // Insert into the top level list of the navigation (its closing tag is the last </ul>)
      if ($settings['position'] === 'before') {
        return preg_replace('#(<ul[^>]*class="[^"]*wp-block-navigation__container[^"]*"[^>]*>)#', '$1'.addcslashes($html, '\\$'), $content, 1);
      }
      $position = strrpos($content, '</ul>');
      return $position === false ? $content : substr_replace($content, $html, $position, 0);
    }
  }
