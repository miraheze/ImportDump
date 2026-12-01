'use strict';

const Vue = require( 'vue' );

const source = document.querySelector( 'input[name="wpsource"]' );
const target = document.querySelector( 'input[name="wptarget"]' );
const remote = document.querySelector( 'input[name="wpRemoteImport"]' );

const modesMount = document.getElementById( 'ext-requestimport-modes' );
if ( modesMount ) {
	const modes = [ 'xml' ];
	if ( modesMount.dataset.images === '1' ) {
		modes.push( 'images' );
	}
	if ( modesMount.dataset.remote === '1' && remote ) {
		modes.push( 'remote' );
	}

	const form = modesMount.closest( 'form' );
	if ( form && modes.length > 1 ) {
		Vue.createMwApp( require( './ModeSwitcher.vue' ), {
			form,
			modes,
			remote,
			onRemoteChange: ( checked ) => {
				remote.checked = checked;
				// The fields that depend on it listen for this.
				remote.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		} ).mount( modesMount );
	}
}

const mountPoint = document.getElementById( 'ext-requestimport-preflight' );
if ( mountPoint && source && target ) {
	// The button goes beside the address, and what it finds out goes under it.
	const sourceField = source.closest( '.oo-ui-fieldLayout-field' );
	if ( sourceField ) {
		sourceField.classList.add( 'ext-requestimport-source-field' );
		sourceField.appendChild( mountPoint );
	}

	Vue.createMwApp( require( './App.vue' ), {
		inputs: {
			password: document.querySelector( 'input[name="wpRemotePassword"]' ),
			source,
			target,
			username: document.querySelector( 'input[name="wpRemoteUsername"]' )
		}
	} ).mount( mountPoint );
}
