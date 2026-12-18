( function ( blocks, element, blockEditor ) {
	blocks.registerBlockType( 'hexablock/swatch', {
		edit: function () {
			return element.createElement( 'div', blockEditor.useBlockProps(), 'HexaBlock swatch' );
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor );
