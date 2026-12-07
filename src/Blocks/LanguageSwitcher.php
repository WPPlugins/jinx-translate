<?php

  namespace Jinx\Translate\Blocks;

  use Jinx\Translate\Core\Switcher;

  /**
   * Language switcher as block (usable in widget areas), shortcode, PHP function and classic widget
   */
  class LanguageSwitcher
  {

    public function init(): void
    {
      add_action('init', [$this, 'registerBlock']);
      add_action('widgets_init', function() {
        register_widget(LanguageSwitcherWidget::class);
      });
      add_shortcode('jinx_language_switcher', [$this, 'shortcode']);
    }

    public function registerBlock(): void
    {
      wp_register_script(
        'jinx-translate-block-js',
        JINX_TRANSLATE_URL.'assets/js/block.js',
        ['wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor', 'wp-components', 'wp-server-side-render'],
        filemtime(JINX_TRANSLATE_PATH.'assets/js/block.js')
      );

      register_block_type('jinx-translate/language-switcher', [
        'api_version'     => 2,
        'title'           => __('Language Switcher', 'jinx-translate'),
        'category'        => 'widgets',
        'icon'            => 'translation',
        'editor_script'   => 'jinx-translate-block-js',
        'supports'        => ['align' => true, 'className' => true],
        'attributes'      => [
          'displayType'      => ['type' => 'string', 'default' => 'list'], // list | select
          'showFlags'        => ['type' => 'boolean', 'default' => true],
          'nameDisplay'      => ['type' => 'string', 'default' => 'name'], // name | native | code | none
          'hideCurrent'      => ['type' => 'boolean', 'default' => false],
          'hideUntranslated' => ['type' => 'boolean', 'default' => false],
          'className'        => ['type' => 'string', 'default' => ''],
        ],
        'render_callback' => [$this, 'renderBlockCallback'],
      ]);
    }

    public function renderBlockCallback($attributes, $content = '')
    {
      Switcher::enqueueStyle();
      return Switcher::render([
        'style'             => $attributes['displayType'] ?? 'list',
        'flags'             => $attributes['showFlags'] ?? true,
        'name'              => $attributes['nameDisplay'] ?? 'name',
        'hide_current'      => $attributes['hideCurrent'] ?? false,
        'hide_untranslated' => $attributes['hideUntranslated'] ?? false,
        'class'             => 'wp-block-jinx-translate-language-switcher '.($attributes['className'] ?? ''),
      ]);
    }

    /**
     * [jinx_language_switcher style="dropdown" flags="0" name="native" hide_current="1" hide_untranslated="1"]
     */
    public function shortcode($atts)
    {
      Switcher::enqueueStyle();
      return Switcher::render(shortcode_atts(Switcher::defaults(), $atts, 'jinx_language_switcher'));
    }

    /**
     * Target URL for a language: the translation of the current post if published,
     * otherwise the current page in that language
     */
    public static function urlFor($langSlug)
    {
      $url = '';
      if (is_singular() && get_queried_object() instanceof \WP_Post) {
        $target = \Jinx\Translate\Core\LanguageRouter::translationFor(get_queried_object(), $langSlug);
        $url = \Jinx\Translate\Core\LanguageRouter::exactPermalink($target ?: \Jinx\Translate\Core\BlockTranslator::getSourcePost(get_queried_object_id()));
      }
      if (!$url) {
        $url = \Jinx\Translate\Core\LanguageRouter::currentUrl();
      }
      return \Jinx\Translate\Core\LanguageRouter::getLanguageUrl($url, $langSlug);
    }
  }

  /**
   * Classic widget for themes without block widgets
   */
  class LanguageSwitcherWidget extends \WP_Widget
  {

    public function __construct()
    {
      parent::__construct('jinx_language_switcher', __('Language Switcher (Jinx Translate)', 'jinx-translate'), [
        'description' => __('Links zu den Übersetzungen der aktuellen Seite.', 'jinx-translate'),
      ]);
    }

    public function widget($args, $instance): void
    {
      Switcher::enqueueStyle();
      $html = Switcher::render($instance);
      if (!$html) {
        return;
      }
      echo wp_kses_post($args['before_widget']);
      if (!empty($instance['title'])) {
        echo wp_kses_post($args['before_title']).esc_html(apply_filters('widget_title', $instance['title'], $instance, $this->id_base)).wp_kses_post($args['after_title']);
      }
      echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in Switcher::render()
      echo wp_kses_post($args['after_widget']);
    }

    public function form($instance): void
    {
      $instance = wp_parse_args($instance, Switcher::defaults() + ['title' => '']);
      ?>
      <p>
        <label for="<?php echo esc_attr($this->get_field_id('title')); ?>"><?php echo esc_html__('Titel:', 'jinx-translate'); ?></label>
        <input class="widefat" id="<?php echo esc_attr($this->get_field_id('title')); ?>" name="<?php echo esc_attr($this->get_field_name('title')); ?>" value="<?php echo esc_attr($instance['title']); ?>">
      </p>
      <?php \Jinx\Translate\Admin\Settings::renderSwitcherFields($instance, function($key) {
        return [$this->get_field_id($key), $this->get_field_name($key)];
      });
    }

    public function update($newInstance, $oldInstance)
    {
      $instance = Switcher::normalize($newInstance);
      $instance['title'] = sanitize_text_field($newInstance['title'] ?? '');
      return $instance;
    }
  }
