<?php

  namespace Jinx\Translate\Core;

  /**
   * Widgets for all or selected languages:
   * classic widgets get language checkboxes in their form, blocks in widget areas a "Sprachen" panel
   * (attribute jinxLanguages). Elements of other languages are not rendered in the frontend.
   */
  class WidgetLanguage
  {

    const KEY = 'jinx_languages';
    const ATTRIBUTE = 'jinxLanguages';

    public function init(): void
    {
      add_action('in_widget_form', [$this, 'form'], 10, 3);
      add_filter('widget_update_callback', [$this, 'update'], 10, 3);
      add_filter('widget_display_callback', [$this, 'display']);
      add_filter('register_block_type_args', [$this, 'blockAttribute']);
      add_filter('render_block', [$this, 'renderBlock'], 10, 2);
      add_action('enqueue_block_editor_assets', [$this, 'editorAssets']);
    }

    private static function enabled()
    {
      return count(Language::all()) > 1;
    }

    /**
     * Block widgets carry the languages as block attribute
     */
    private static function isClassic($widget)
    {
      return $widget->id_base !== 'block';
    }

    public function form($widget, $return, $instance): void
    {
      if (!self::enabled() || !self::isClassic($widget)) {
        return;
      }
      echo '<p><strong>'.esc_html__('Sprachen', 'jinx-translate').'</strong><br>'
        .LanguageScope::field($widget->get_field_name(self::KEY), $instance[self::KEY] ?? []).'</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in field()
    }

    public function update($instance, $new, $old)
    {
      if (is_array($instance) && !isset($new['content'])) {
        $instance[self::KEY] = LanguageScope::sanitize($new[self::KEY] ?? []);
      }
      return $instance;
    }

    public function display($instance)
    {
      if (is_array($instance) && !LanguageScope::isBackend() && !LanguageScope::matches($instance[self::KEY] ?? [], Language::current())) {
        return false;
      }
      return $instance;
    }

    /**
     * Known server side, so previews (ServerSideRender) accept the attribute
     */
    public function blockAttribute($args)
    {
      $args['attributes'][self::ATTRIBUTE] = ['type' => 'array', 'items' => ['type' => 'string'], 'default' => []];
      return $args;
    }

    public function renderBlock($content, $block)
    {
      if (empty($block['attrs'][self::ATTRIBUTE]) || LanguageScope::isBackend() || (defined('REST_REQUEST') && REST_REQUEST)) {
        return $content;
      }
      return LanguageScope::matches($block['attrs'][self::ATTRIBUTE], Language::current()) ? $content : '';
    }

    public function editorAssets(): void
    {
      $screen = function_exists('get_current_screen') ? get_current_screen() : null;
      if (!self::enabled() || !$screen || !in_array($screen->id, ['widgets', 'customize'], true)) {
        return;
      }
      wp_enqueue_script(
        'jinx-translate-widget-language',
        JINX_TRANSLATE_URL.'assets/js/widget-language.js',
        ['wp-hooks', 'wp-compose', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n'],
        filemtime(JINX_TRANSLATE_PATH.'assets/js/widget-language.js'),
        true
      );
      $languages = array_map(function($term) {
        return ['slug' => $term->slug, 'name' => $term->name];
      }, Language::all());
      wp_add_inline_script('jinx-translate-widget-language', 'window.JinxWidgetLanguages = '.wp_json_encode(['languages' => $languages]).';', 'before');
    }
  }
