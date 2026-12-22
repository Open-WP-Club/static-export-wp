module.exports = {
	presets: [ require.resolve( '@wordpress/babel-preset-default' ) ],
	plugins: [
		[
			require.resolve( '@babel/plugin-transform-react-jsx' ),
			{
				runtime: 'classic',
				pragma: 'wp.element.createElement',
				pragmaFrag: 'wp.element.Fragment',
			},
		],
	],
};
