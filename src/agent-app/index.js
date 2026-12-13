/**
 * A wizard in an agent's answer (includes/class-agent-apps.php): the site's runner in the host's frame.
 * The frame cannot reach the site, so the runner's requests to its routes go as the app's tool
 * `wizard_call`; what the agent filled in comes along with the start of the run.
 */
import { App } from '@modelcontextprotocol/ext-apps';
import './app.css';

const app = new App( { name: 'engenty wizards', version: '1' } );
let rest = '';
let values = {};
let mounted = false;

const reply = ( status, body ) =>
	new window.Response( JSON.stringify( body ?? {} ), {
		status,
		headers: { 'Content-Type': 'application/json' },
	} );

const own = window.fetch.bind( window );
window.fetch = async ( input, init = {} ) => {
	const url = typeof input === 'string' ? input : input.url;
	if ( ! rest || ! String( url ).startsWith( rest ) ) {
		return own( input, init );
	}
	if ( init.body instanceof window.FormData ) {
		return reply( 422, {
			error:
				document.documentElement.lang === 'en'
					? 'Uploads do not work in the chat: open the wizard on the website.'
					: 'Hochladen geht im Chat nicht: Öffnen Sie den Assistenten auf der Website.',
		} );
	}
	const path = String( url ).slice( rest.length ).split( '?' )[ 0 ];
	let body = init.body ? JSON.parse( init.body ) : undefined;
	if ( /\/runs$/.test( path ) && Object.keys( values ).length ) {
		body = { ...( body || {} ), values };
	}
	try {
		const result = await app.callServerTool( {
			name: 'wizard_call',
			arguments: { method: init.method || 'GET', path, body },
		} );
		const data = result.structuredContent || {};
		if ( result.isError || ! data.status ) {
			return reply( 502, {
				error: result.content?.[ 0 ]?.text || 'Error',
			} );
		}
		return reply( data.status, data.body );
	} catch ( problem ) {
		return reply( 502, { error: problem.message } );
	}
};

// Links (a download, a page of the site) open through the host.
document.addEventListener( 'click', ( event ) => {
	const link = event.target.closest?.( 'a[href]' );
	if ( link && /^https?:/.test( link.href ) ) {
		event.preventDefault();
		app.openLink( { url: link.href } ).catch( () => {} );
	}
} );

const mount = async ( data ) => {
	if ( mounted || ! data.wizard ) {
		return;
	}
	mounted = true;
	window.engentyRunner = data.boot || {};
	rest = String( window.engentyRunner.rest || '' ).replace( /\/+$/, '' );
	document.documentElement.lang = window.engentyRunner.lang || 'de';
	values = { ...values, ...( data.values || {} ) };
	const node = document.getElementById( 'wizard' );
	node.className = 'engenty-runner engenty-runner--inline';
	node.dataset.engentyLocal = data.wizard.token;
	node.dataset.mode = 'inline';
	node.dataset.title = data.wizard.title;
	node.dataset.page = window.engentyRunner.page || '';
	// eslint-disable-next-line camelcase, no-undef -- webpack's address of the files loaded later.
	__webpack_public_path__ = window.engentyRunner.chunks || '';
	await import( /* webpackMode: "eager" */ '../runner/index.js' );
};

app.ontoolinput = ( params ) => {
	values = params.arguments || {};
};
app.ontoolresult = ( result ) => {
	mount( result.structuredContent || {} );
};
app.connect();
