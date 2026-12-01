'use strict';

const mountPoint = document.getElementById( 'ext-requestimport-preflight' );
const source = document.querySelector( 'input[name="wpsource"]' );
const target = document.querySelector( 'input[name="wptarget"]' );

if ( mountPoint && source && target ) {
	const Vue = require( 'vue' );
	const App = require( './App.vue' );

	Vue.createMwApp( App, {
		inputs: {
			password: document.querySelector( 'input[name="wpRemotePassword"]' ),
			source,
			target,
			username: document.querySelector( 'input[name="wpRemoteUsername"]' )
		}
	} ).mount( mountPoint );
}
