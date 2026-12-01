'use strict';

const Vue = require( 'vue' );
const App = require( './App.vue' );

const container = document.querySelector( '.ext-requestimport-import' );
if ( container ) {
	Vue.createMwApp( App, { config: JSON.parse( container.dataset.config ) } ).mount( container );
}
