/**
 * Jinx Translate – "Sprachen" panel for blocks in widget areas (attribute jinxLanguages, empty = all languages).
 * Languages come from window.JinxWidgetLanguages (see Core\WidgetLanguage::editorAssets).
 */
(function (hooks, compose, element, blockEditor, components, i18n, cfg) {
  'use strict';

  var el = element.createElement;
  var __ = i18n.__;
  // Legacy widgets keep their languages in the widget form, widget areas have none
  var skip = ['core/legacy-widget', 'core/widget-area'];

  hooks.addFilter('blocks.registerBlockType', 'jinx-translate/widget-languages', function (settings, name) {
    if (skip.indexOf(name) !== -1) {
      return settings;
    }
    settings.attributes = Object.assign({}, settings.attributes, {
      jinxLanguages: { type: 'array', items: { type: 'string' }, default: [] }
    });
    return settings;
  });

  hooks.addFilter('editor.BlockEdit', 'jinx-translate/widget-languages', compose.createHigherOrderComponent(function (BlockEdit) {
    return function (props) {
      if (skip.indexOf(props.name) !== -1) {
        return el(BlockEdit, props);
      }
      var selected = props.attributes.jinxLanguages || [];

      return el(element.Fragment, null,
        el(BlockEdit, props),
        el(blockEditor.InspectorControls, null,
          el(components.PanelBody, { title: __('Sprachen', 'jinx-translate'), initialOpen: selected.length > 0 },
            cfg.languages.map(function (language) {
              return el(components.CheckboxControl, {
                key: language.slug,
                label: language.name,
                checked: selected.indexOf(language.slug) !== -1,
                onChange: function (on) {
                  props.setAttributes({
                    jinxLanguages: on ? selected.concat(language.slug) : selected.filter(function (slug) { return slug !== language.slug; })
                  });
                }
              });
            }),
            el('p', { className: 'description' }, __('Keine Auswahl = alle Sprachen', 'jinx-translate'))
          )
        )
      );
    };
  }, 'withJinxLanguages'));
})(wp.hooks, wp.compose, wp.element, wp.blockEditor, wp.components, wp.i18n, window.JinxWidgetLanguages);
