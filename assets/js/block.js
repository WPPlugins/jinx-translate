(function (blocks, element, i18n, blockEditor, components, serverSideRender) {
  var el = element.createElement;
  var __ = i18n.__;
  var InspectorControls = blockEditor.InspectorControls;
  var useBlockProps = blockEditor.useBlockProps;
  var PanelBody = components.PanelBody;
  var SelectControl = components.SelectControl;
  var ToggleControl = components.ToggleControl;
  var ServerSideRender = serverSideRender;

  blocks.registerBlockType('jinx-translate/language-switcher', {
    apiVersion: 2,
    title: __('Language Switcher', 'jinx-translate'),
    description: __('Links zu den Übersetzungen der aktuellen Seite.', 'jinx-translate'),
    icon: 'translation',
    category: 'widgets',
    keywords: ['sprache', 'language', 'translate', 'switcher'],
    supports: { align: true, className: true },
    attributes: {
      displayType: { type: 'string', default: 'list' },
      showFlags: { type: 'boolean', default: true },
      nameDisplay: { type: 'string', default: 'name' },
      hideCurrent: { type: 'boolean', default: false },
      hideUntranslated: { type: 'boolean', default: false }
    },
    edit: function (props) {
      var attributes = props.attributes;
      var setAttributes = props.setAttributes;
      var blockProps = useBlockProps ? useBlockProps() : {};

      return el('div', blockProps,
        el(InspectorControls, null,
          el(PanelBody, { title: __('Einstellungen', 'jinx-translate'), initialOpen: true },
            el(SelectControl, {
              label: __('Darstellung', 'jinx-translate'),
              value: attributes.displayType,
              options: [
                { label: __('Liste', 'jinx-translate'), value: 'list' },
                { label: __('Dropdown', 'jinx-translate'), value: 'select' }
              ],
              onChange: function (value) { setAttributes({ displayType: value }); }
            }),
            el(SelectControl, {
              label: __('Name der Sprache', 'jinx-translate'),
              value: attributes.nameDisplay,
              options: [
                { label: __('Name (z. B. Englisch)', 'jinx-translate'), value: 'name' },
                { label: __('Nativer Name (z. B. English)', 'jinx-translate'), value: 'native' },
                { label: __('Kürzel (z. B. EN)', 'jinx-translate'), value: 'code' },
                { label: __('Kein Name (nur Flagge)', 'jinx-translate'), value: 'none' }
              ],
              onChange: function (value) { setAttributes({ nameDisplay: value }); }
            }),
            el(ToggleControl, {
              label: __('Flaggen anzeigen', 'jinx-translate'),
              checked: attributes.showFlags,
              onChange: function (value) { setAttributes({ showFlags: value }); }
            }),
            el(ToggleControl, {
              label: __('Aktuelle Sprache ausblenden', 'jinx-translate'),
              checked: attributes.hideCurrent,
              onChange: function (value) { setAttributes({ hideCurrent: value }); }
            }),
            el(ToggleControl, {
              label: __('Sprachen ohne Übersetzung ausblenden', 'jinx-translate'),
              help: __('Wirkt auf Seiten und Beiträgen, für die keine veröffentlichte Übersetzung existiert.', 'jinx-translate'),
              checked: attributes.hideUntranslated,
              onChange: function (value) { setAttributes({ hideUntranslated: value }); }
            })
          )
        ),
        el(ServerSideRender, {
          block: 'jinx-translate/language-switcher',
          attributes: attributes,
          EmptyResponsePlaceholder: function () {
            return el('p', { style: { opacity: 0.6 } }, __('Language Switcher (keine Sprachen anzuzeigen)', 'jinx-translate'));
          }
        })
      );
    },
    save: function () {
      // Rendered dynamically via PHP
      return null;
    }
  });
})(
  window.wp.blocks,
  window.wp.element,
  window.wp.i18n,
  window.wp.blockEditor,
  window.wp.components,
  window.wp.serverSideRender
);
