/**
 * Editor side of the Camille button block. Plain script, no build step: it uses the wp globals.
 */
( function ( blocks, element, blockEditor, components, i18n ) {
	'use strict';

	var el = element.createElement;
	var __ = i18n.__;

	blocks.registerBlockType( 'camille-personal-shopper/button', {
		edit: function ( props ) {
			var attributes = props.attributes;
			var fallback = attributes.mode === 'chat'
				? __( 'Ask Camille', 'pinci-fashion-shopping-assistant' )
				: __( 'Try with Camille', 'pinci-fashion-shopping-assistant' );
			return el(
				element.Fragment,
				null,
				el(
					blockEditor.InspectorControls,
					null,
					el(
						components.PanelBody,
						{ title: __( 'Camille button', 'pinci-fashion-shopping-assistant' ) },
						el( components.TextControl, {
							label: __( 'Text', 'pinci-fashion-shopping-assistant' ),
							help: __( 'Leave empty for the default text in the language of the page.', 'pinci-fashion-shopping-assistant' ),
							value: attributes.label,
							onChange: function ( value ) {
								props.setAttributes( { label: value } );
							},
						} ),
						el( components.SelectControl, {
							label: __( 'What it opens', 'pinci-fashion-shopping-assistant' ),
							value: attributes.mode,
							options: [
								{ value: 'tryon', label: __( 'Camille with this product (on product pages)', 'pinci-fashion-shopping-assistant' ) },
								{ value: 'chat', label: __( 'The chat with Camille', 'pinci-fashion-shopping-assistant' ) },
							],
							onChange: function ( value ) {
								props.setAttributes( { mode: value } );
							},
						} )
					)
				),
				el(
					'div',
					blockEditor.useBlockProps(),
					el( 'span', { className: 'wp-element-button' }, attributes.label || fallback )
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n );
