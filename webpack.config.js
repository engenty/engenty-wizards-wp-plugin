const path = require( 'path' );
const defaults = require( '@wordpress/scripts/config/webpack.config' );

// Three bundles: the admin app (its pages under "engenty"), the block's editor, and the runner a
// standalone wizard runs with on the site. The runner's components come from the open repository's
// package @engenty-wizards/runner (MIT), vendored as built under vendor-runner/ (bin/sync-runner.sh).
const site = {
	...defaults,
	entry: {
		app: './src/admin/index.js', // not "admin": wp-cli's make-json mangles a built file whose name holds "min" (its .min.js regex), and the JSON of translations is named by this path
		block: './src/block/index.js',
		runner: './src/runner/index.js',
	},
	resolve: {
		...defaults.resolve,
		alias: {
			...( defaults.resolve && defaults.resolve.alias ),
			'@engenty-wizards/runner/check': path.resolve(
				__dirname,
				'vendor-runner/check.js'
			),
			'@engenty-wizards/runner/runner.css': path.resolve(
				__dirname,
				'vendor-runner/runner.css'
			),
			'@engenty-wizards/runner': path.resolve(
				__dirname,
				'vendor-runner/index.js'
			),
		},
	},
};

// The wizard as an MCP App in an agent's answer (includes/class-agent-apps.php): one file inlined in a page
// that runs in the host's frame, so React comes along. What the runner loads only when needed (the PDF
// writer and its fonts, the QR scanner) stays in files of their own, loaded from the site
// (`__webpack_public_path__` in src/agent-app).
const app = {
	...site,
	entry: { 'agent-app': './src/agent-app/index.js' },
	output: {
		...site.output,
		chunkFilename: 'agent-app.[id].js?ver=[chunkhash]',
		publicPath: '',
		clean: false,
	},
	optimization: {
		...site.optimization,
		splitChunks: false,
		runtimeChunk: false,
	},
	plugins: site.plugins.filter(
		( plugin ) =>
			plugin &&
			! [
				'DependencyExtractionWebpackPlugin',
				'CopyPlugin',
				'RtlCssPlugin',
			].includes( plugin.constructor.name )
	),
};

module.exports = [ site, app ];
