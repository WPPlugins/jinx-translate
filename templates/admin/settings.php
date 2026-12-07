<?php
if (!defined('ABSPATH')) {
  exit;
}
?>
<div class="wrap">
  <h1><?php echo esc_html__('Jinx Translate Settings', 'jinx-translate'); ?></h1>
  <?php settings_errors(); ?>
  <form action="options.php" method="post">
    <?php settings_fields('jinx_translate_options'); ?>

    <nav class="nav-tab-wrapper jinx-tabs" aria-label="<?php echo esc_attr__('Einstellungsbereiche', 'jinx-translate'); ?>">
      <a href="#general" class="nav-tab" data-tab="general"><?php echo esc_html__('Allgemein', 'jinx-translate'); ?></a>
      <a href="#meta" class="nav-tab" data-tab="meta"><?php echo esc_html__('Metadaten', 'jinx-translate'); ?></a>
      <a href="#ai" class="nav-tab" data-tab="ai"><?php echo esc_html__('Übersetzung & KI', 'jinx-translate'); ?></a>
      <a href="#switcher" class="nav-tab" data-tab="switcher"><?php echo esc_html__('Sprachumschalter', 'jinx-translate'); ?></a>
    </nav>

    <div class="jinx-tab" data-tab="general">
    <h2><?php echo esc_html__('General Settings', 'jinx-translate'); ?></h2>
    <table class="form-table">
      <tr>
        <th scope="row"><?php echo esc_html__('Automatic Language Detection', 'jinx-translate'); ?></th>
        <td>
          <label>
            <input type="checkbox" name="jinx_translate_auto_detect" value="1" <?php echo checked($autoDetect, '1', false); ?>>
            <?php echo esc_html__('Automatically detect the user\'s language based on the browser and redirect them (fallback is the base language).', 'jinx-translate'); ?>
          </label>
        </td>
      </tr>
      <tr>
        <th scope="row"><?php echo esc_html__('Language URL Format', 'jinx-translate'); ?></th>
        <td>
          <label style="display:block; margin-bottom: 5px;">
            <input type="radio" name="jinx_translate_url_format" value="param" <?php echo checked($urlFormat, 'param', false); ?>>
            <?php echo esc_html__('Parameter (?lang=en)', 'jinx-translate'); ?>
          </label>
          <label style="display:block;">
            <input type="radio" name="jinx_translate_url_format" value="prefix" <?php echo checked($urlFormat, 'prefix', false); ?>>
            <?php echo esc_html__('Directory Prefix (/en/)', 'jinx-translate'); ?>
          </label>
          <p class="description"><?php echo esc_html__('Choose how the language is represented in the URL.', 'jinx-translate'); ?></p>
        </td>
      </tr>
    </table>

    <h2><?php echo esc_html__('Translatable Post Types', 'jinx-translate'); ?></h2>
    <table class="form-table">
      <tr>
        <th scope="row"><?php echo esc_html__('Select Post Types', 'jinx-translate'); ?></th>
        <td>
          <?php
          $postTypes = get_post_types(['public' => true], 'objects');
          $savedTypes = get_option('jinx_translate_post_types', []);
          foreach ($postTypes as $pt) {
            echo '<label><input type="checkbox" name="jinx_translate_post_types[]" value="'.esc_attr($pt->name).'" '.checked(in_array($pt->name, (array) $savedTypes), true, false).'> '.esc_html($pt->label).'</label><br>';
          }
          ?>
        </td>
      </tr>
    </table>

    <h2><?php echo esc_html__('Translatable Taxonomies', 'jinx-translate'); ?></h2>
    <table class="form-table">
      <tr>
        <th scope="row"><?php echo esc_html__('Select Taxonomies', 'jinx-translate'); ?></th>
        <td>
          <?php
          $taxonomies = get_taxonomies(['public' => true], 'objects');
          $savedTax = get_option('jinx_translate_taxonomies', []);
          foreach ($taxonomies as $tax) {
            if ($tax->name === 'jinx_language') continue;
            echo '<label><input type="checkbox" name="jinx_translate_taxonomies[]" value="'.esc_attr($tax->name).'" '.checked(in_array($tax->name, (array) $savedTax), true, false).'> '.esc_html($tax->label).'</label><br>';
          }
          ?>
        </td>
      </tr>
    </table>

    </div>

    <div class="jinx-tab" data-tab="meta">
    <h2 id="jinx-meta-config"><?php echo esc_html__('Metadaten', 'jinx-translate'); ?></h2>
    <p class="description" style="max-width:780px">
      <?php echo esc_html__('Lege pro Inhaltstyp fest, welche Meta-Felder übersetzbar sind. Nicht übersetzbare Felder werden in Übersetzungen immer live vom Original gelesen. Übersetzbare Felder erscheinen im Übersetzungs-Editor unter „Weitere Felder“: „Kopieren“ übernimmt den Wert 1:1 vom Original, solange er nicht überschrieben wird; „Übersetzen“ muss übersetzt werden und wird von der KI mit übersetzt.', 'jinx-translate'); ?>
    </p>
    <?php if (!$metaTypes) : ?>
      <p><?php echo esc_html__('Bitte zuerst übersetzbare Inhaltstypen auswählen.', 'jinx-translate'); ?></p>
    <?php endif; ?>
    <?php foreach ($metaTypes as $postType => $fields) : ?>
      <?php $typeObject = get_post_type_object($postType); ?>
      <?php $active = count(array_filter($fields, function($field) { return $field['mode'] !== 'original'; })); ?>
      <details class="jinx-meta-type" <?php echo $active ? 'open' : ''; ?>>
        <summary>
          <strong><?php echo esc_html($typeObject ? $typeObject->labels->name : $postType); ?></strong>
          <span class="description">(<?php echo esc_html(sprintf(/* translators: 1: number of fields, 2: number of translatable fields */ __('%1$d Felder, %2$d übersetzbar', 'jinx-translate'), count($fields), $active)); ?>)</span>
        </summary>
        <?php if (!$fields) : ?>
          <p class="description"><?php echo esc_html__('Für diesen Inhaltstyp wurden keine Meta-Felder gefunden.', 'jinx-translate'); ?></p>
        <?php else : ?>
          <table class="widefat striped jinx-meta-table">
            <thead>
              <tr>
                <th><?php echo esc_html__('Feld', 'jinx-translate'); ?></th>
                <th><?php echo esc_html__('Beispielwert', 'jinx-translate'); ?></th>
                <th style="width:120px"><?php echo esc_html__('Übersetzbar', 'jinx-translate'); ?></th>
                <th style="width:230px"><?php echo esc_html__('Verhalten', 'jinx-translate'); ?></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($fields as $key => $field) : ?>
                <?php $name = 'jinx_translate_meta_config['.$postType.']['.$key.']'; ?>
                <?php $translatable = $field['mode'] !== 'original'; ?>
                <tr>
                  <td>
                    <strong><?php echo esc_html($field['label']); ?></strong>
                    <?php if ($field['label'] !== $key) : ?><br><code><?php echo esc_html($key); ?></code><?php endif; ?>
                    <?php if ($field['suggest'] && !$translatable) : ?><span class="jinx-meta-hint" title="<?php echo esc_attr__('Der Wert sieht nach Text aus.', 'jinx-translate'); ?>"><?php echo esc_html__('Text', 'jinx-translate'); ?></span><?php endif; ?>
                  </td>
                  <td class="jinx-meta-example"><?php echo esc_html($field['example']); ?></td>
                  <td>
                    <input type="hidden" name="<?php echo esc_attr($name); ?>[on]" value="0">
                    <label><input type="checkbox" class="jinx-meta-toggle" name="<?php echo esc_attr($name); ?>[on]" value="1" <?php echo checked($translatable, true, false); ?>> <?php echo esc_html__('Ja', 'jinx-translate'); ?></label>
                  </td>
                  <td class="jinx-meta-mode" <?php echo $translatable ? '' : 'data-disabled'; ?>>
                    <label><input type="radio" name="<?php echo esc_attr($name); ?>[mode]" value="copy" <?php echo checked($field['mode'], 'copy', false); ?> <?php echo disabled(!$translatable, true, false); ?>> <?php echo esc_html__('Immer kopieren', 'jinx-translate'); ?></label><br>
                    <label><input type="radio" name="<?php echo esc_attr($name); ?>[mode]" value="translate" <?php echo checked(in_array($field['mode'], ['translate', 'original'], true), true, false); ?> <?php echo disabled(!$translatable, true, false); ?>> <?php echo esc_html__('Immer übersetzen', 'jinx-translate'); ?></label>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </details>
    <?php endforeach; ?>

    </div>

    <div class="jinx-tab" data-tab="ai">
    <h2><?php echo esc_html__('API Integration', 'jinx-translate'); ?></h2>
    <table class="form-table">
      <tr>
        <th scope="row"><label for="jinx_translate_api_provider"><?php echo esc_html__('Translation Provider', 'jinx-translate'); ?></label></th>
        <td>
          <select name="jinx_translate_api_provider" id="jinx_translate_api_provider">
            <option value="none" <?php echo selected($apiProvider, 'none', false); ?>><?php echo esc_html__('None', 'jinx-translate'); ?></option>
            <option value="ai" <?php echo selected($apiProvider, 'ai', false); ?> <?php echo disabled(!$aiAvailable, true, false); ?>><?php echo esc_html__('KI (WordPress AI Client)', 'jinx-translate'); ?></option>
            <option value="deepl" <?php echo selected($apiProvider, 'deepl', false); ?>><?php echo esc_html__('DeepL', 'jinx-translate'); ?></option>
            <option value="google" <?php echo selected($apiProvider, 'google', false); ?>><?php echo esc_html__('Google Translate', 'jinx-translate'); ?></option>
          </select>
          <p class="description"><?php echo esc_html__('Wird im Übersetzungs-Editor für Strings und Inhalte verwendet.', 'jinx-translate'); ?></p>
        </td>
      </tr>
      <tr class="jinx-provider-row" data-provider="deepl google">
        <th scope="row"><label for="jinx_translate_api_key"><?php echo esc_html__('API Key', 'jinx-translate'); ?></label></th>
        <td>
          <input type="password" name="jinx_translate_api_key" id="jinx_translate_api_key" value="<?php echo esc_attr($apiKey); ?>" class="regular-text" autocomplete="off">
        </td>
      </tr>
      <tr class="jinx-provider-row" data-provider="ai">
        <th scope="row"><label for="jinx_translate_ai_provider"><?php echo esc_html__('KI-Anbieter', 'jinx-translate'); ?></label></th>
        <td>
          <select name="jinx_translate_ai_provider" id="jinx_translate_ai_provider">
            <option value=""><?php echo esc_html__('Automatisch (erster konfigurierter Anbieter)', 'jinx-translate'); ?></option>
            <?php foreach ($aiProviders as $providerId => $label) : ?>
              <option value="<?php echo esc_attr($providerId); ?>" <?php echo selected($aiProvider, $providerId, false); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
          </select>
          <p class="description">
            <?php printf(
              /* translators: %s: URL of the Connectors settings page */
              wp_kses_post(__('API-Schlüssel werden zentral unter <a href="%s">Einstellungen &rarr; Connectors</a> verwaltet.', 'jinx-translate')),
              esc_url(admin_url('options-connectors.php'))
            ); ?>
          </p>
        </td>
      </tr>
      <tr class="jinx-provider-row" data-provider="ai">
        <th scope="row"><label for="jinx_translate_ai_model"><?php echo esc_html__('KI-Modell (optional)', 'jinx-translate'); ?></label></th>
        <td>
          <input type="text" name="jinx_translate_ai_model" id="jinx_translate_ai_model" value="<?php echo esc_attr($aiModel); ?>" class="regular-text">
          <p class="description"><?php echo esc_html__('Leer lassen, damit WordPress ein passendes Modell wählt.', 'jinx-translate'); ?></p>
        </td>
      </tr>
      <tr class="jinx-provider-row" data-provider="ai">
        <th scope="row"><label for="jinx_translate_ai_instructions"><?php echo esc_html__('Zusätzliche Anweisungen', 'jinx-translate'); ?></label></th>
        <td>
          <textarea name="jinx_translate_ai_instructions" id="jinx_translate_ai_instructions" rows="4" class="large-text" placeholder="<?php echo esc_attr__('z. B. Tonalität: „du“ statt „Sie“. Glossar: Flintenevent = Flintenevent (nicht übersetzen).', 'jinx-translate'); ?>"><?php echo esc_textarea($aiInstructions); ?></textarea>
          <p class="description"><?php echo esc_html__('Tonalität, Glossar oder Begriffe, die nicht übersetzt werden sollen.', 'jinx-translate'); ?></p>
        </td>
      </tr>
      <tr>
        <th scope="row"><?php echo esc_html__('Auto Publish', 'jinx-translate'); ?></th>
        <td>
          <label>
            <input type="checkbox" name="jinx_translate_auto_publish" value="1" <?php echo checked($autoPublish, '1', false); ?>>
            <?php echo esc_html__('Automatically publish automatically translated content instead of saving it as a draft.', 'jinx-translate'); ?>
          </label>
        </td>
      </tr>
    </table>

    </div>

    <div class="jinx-tab" data-tab="switcher">
    <h2><?php echo esc_html__('Sprachumschalter', 'jinx-translate'); ?></h2>
    <p class="description">
      <?php echo esc_html__('Der Umschalter kann als Block „Language Switcher“ (auch in Widget-Bereichen), als klassisches Widget, per Shortcode [jinx_language_switcher] oder per PHP mit jinx_language_switcher() eingebunden werden. Zusätzlich lässt er sich hier an Menüs anhängen.', 'jinx-translate'); ?>
    </p>
    <table class="form-table">
      <tr>
        <th scope="row"><?php echo esc_html__('An Menüs anhängen', 'jinx-translate'); ?></th>
        <td>
          <input type="hidden" name="jinx_translate_menu_switcher[menus][]" value="">
          <?php if (!$availableMenus) : ?>
            <p class="description"><?php echo esc_html__('Keine Menüs gefunden.', 'jinx-translate'); ?></p>
          <?php endif; ?>
          <?php foreach ($availableMenus as $menuKey => $menuLabel) : ?>
            <label style="display:block;margin-bottom:4px">
              <input type="checkbox" name="jinx_translate_menu_switcher[menus][]" value="<?php echo esc_attr($menuKey); ?>" <?php echo checked(in_array($menuKey, $menuSwitcher['menus'], true), true, false); ?>>
              <?php echo esc_html($menuLabel); ?>
            </label>
          <?php endforeach; ?>
        </td>
      </tr>
      <tr>
        <th scope="row"><label for="jinx-menu-position"><?php echo esc_html__('Position', 'jinx-translate'); ?></label></th>
        <td>
          <select id="jinx-menu-position" name="jinx_translate_menu_switcher[position]">
            <option value="after" <?php echo selected($menuSwitcher['position'], 'after', false); ?>><?php echo esc_html__('Nach den Menüpunkten', 'jinx-translate'); ?></option>
            <option value="before" <?php echo selected($menuSwitcher['position'], 'before', false); ?>><?php echo esc_html__('Vor den Menüpunkten', 'jinx-translate'); ?></option>
          </select>
        </td>
      </tr>
      <tr>
        <th scope="row"><?php echo esc_html__('Darstellung im Menü', 'jinx-translate'); ?></th>
        <td class="jinx-switcher-fields">
          <?php \Jinx\Translate\Admin\Settings::renderSwitcherFields($menuSwitcher, function($key) {
            return ['jinx-menu-'.$key, 'jinx_translate_menu_switcher['.$key.']'];
          }); ?>
          <p class="description"><?php echo esc_html__('Dropdown im Menü: Die aktuelle Sprache ist der Menüpunkt, die anderen Sprachen das Untermenü.', 'jinx-translate'); ?></p>
        </td>
      </tr>
    </table>

    </div>

    <?php submit_button(); ?>
  </form>
</div>
