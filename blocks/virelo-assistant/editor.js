(function (wp) {
  var registerBlockType = wp.blocks.registerBlockType;
  var el = wp.element.createElement;
  var Fragment = wp.element.Fragment;
  var useBlockProps = wp.blockEditor.useBlockProps;
  var InspectorControls = wp.blockEditor.InspectorControls;
  var PanelBody = wp.components.PanelBody;
  var SelectControl = wp.components.SelectControl;
  var TextControl = wp.components.TextControl;
  var __ = wp.i18n.__;

  registerBlockType('virelo/assistant', {
    edit: function (props) {
      var attributes = props.attributes || {};
      var setAttributes = props.setAttributes;
      var type = attributes.type || 'panel';
      var label = attributes.label || '';
      var blockProps = useBlockProps({ className: 'virelo-block-preview' });

      var typeLabels = {
        search: __('Virelo search bar — great in hero or header', 'virelo-shopping-assistant'),
        button: __('Ask Virelo button — opens the assistant', 'virelo-shopping-assistant'),
        panel: __('Full chat panel — embed on any page', 'virelo-shopping-assistant'),
        floating: __('Floating bubble — page-local launcher', 'virelo-shopping-assistant'),
      };

      return el(
        Fragment,
        null,
        el(
          InspectorControls,
          null,
          el(
            PanelBody,
            { title: __('Widget layout', 'virelo-shopping-assistant'), initialOpen: true },
            el(SelectControl, {
              label: __('Type', 'virelo-shopping-assistant'),
              value: type,
              options: [
                { label: __('Search bar', 'virelo-shopping-assistant'), value: 'search' },
                { label: __('Button', 'virelo-shopping-assistant'), value: 'button' },
                { label: __('Chat panel', 'virelo-shopping-assistant'), value: 'panel' },
                { label: __('Floating', 'virelo-shopping-assistant'), value: 'floating' },
              ],
              onChange: function (v) {
                setAttributes({ type: v });
              },
            }),
            el(TextControl, {
              label: __('Custom label (button / search)', 'virelo-shopping-assistant'),
              value: label,
              onChange: function (v) {
                setAttributes({ label: v });
              },
            })
          )
        ),
        el(
          'div',
          blockProps,
          el('strong', null, __('Virelo', 'virelo-shopping-assistant')),
          el('p', null, typeLabels[type] || typeLabels.panel),
          el('p', null, el('code', null, '[virelo type="' + type + '"]'))
        )
      );
    },
    save: function () {
      return null;
    },
  });
})(window.wp);
