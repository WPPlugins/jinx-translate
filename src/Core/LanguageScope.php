<?php

  namespace Jinx\Translate\Core;

  /**
   * Languages an element (menu, widget) is shown in: a list of language slugs, empty = all languages.
   * Shared by MenuLanguage and WidgetLanguage.
   */
  class LanguageScope
  {

    public static function sanitize($value)
    {
      return array_values(array_intersect(Language::slugs(), array_map('sanitize_title', (array) $value)));
    }

    public static function matches($languages, $lang)
    {
      $languages = self::sanitize($languages);
      return !$languages || in_array($lang, $languages, true);
    }

    /**
     * Backend request (frontend ajax calls carry ?lang=)
     */
    public static function isBackend()
    {
      return is_admin() && !(wp_doing_ajax() && !empty($_REQUEST['lang']));
    }

    /**
     * Checkboxes per language, nothing checked = all languages
     */
    public static function field($name, $languages, $id = '')
    {
      $languages = self::sanitize($languages);
      $html = '';
      foreach (Language::all() as $term) {
        $html .= '<label style="margin-right:12px;display:inline-block"><input type="checkbox" name="'.esc_attr($name).'[]" value="'.esc_attr($term->slug).'" '
          .checked(in_array($term->slug, $languages, true), true, false).'> '.esc_html($term->name).'</label>';
      }
      return '<span'.($id ? ' id="'.esc_attr($id).'"' : '').'>'.$html.'</span>'
        .'<span class="description" style="display:block">'.esc_html__('Keine Auswahl = alle Sprachen', 'jinx-translate').'</span>';
    }

    /**
     * Short label, e.g. "DE, EN" or "Alle Sprachen"
     */
    public static function label($languages)
    {
      $languages = self::sanitize($languages);
      return $languages ? strtoupper(implode(', ', $languages)) : __('Alle Sprachen', 'jinx-translate');
    }
  }
