'use strict';

const mountPoint = document.getElementById( 'ext-requestimport-preflight' );
const sourceInput = document.querySelector( 'input[name="wpsource"]' );
const targetInput = document.querySelector( 'input[name="wptarget"]' );
const usernameInput = document.querySelector( 'input[name="wpRemoteUsername"]' );
const passwordInput = document.querySelector( 'input[name="wpRemotePassword"]' );

if ( mountPoint && sourceInput && targetInput ) {
	const Vue = require( 'vue' );
	const { CdxButton, CdxMessage } = require( './codex.js' );
	const api = new mw.Api();

	Vue.createMwApp( {
		components: { CdxButton, CdxMessage },
		data() {
			return {
				checking: false,
				done: false,
				failed: false,
				ok: false,
				problems: [],
				summary: ''
			};
		},
		computed: {
			buttonLabel() {
				return this.checking ?
					mw.msg( 'requestimport-preflight-checking' ) :
					mw.msg( 'requestimport-preflight-check' );
			},
			failedText() {
				return mw.msg( 'requestimport-preflight-failed' );
			},
			okText() {
				return mw.msg( 'requestimport-preflight-ok' );
			}
		},
		methods: {
			check() {
				this.checking = true;
				this.done = false;
				this.failed = false;
				this.problems = [];
				this.summary = '';

				api.postWithToken( 'csrf', {
					action: 'requestimportpreflight',
					formatversion: 2,
					password: passwordInput ? passwordInput.value : '',
					target: targetInput.value,
					url: sourceInput.value,
					username: usernameInput ? usernameInput.value : ''
				} ).then( ( data ) => {
					const result = data.requestimportpreflight;
					const wiki = result.wiki;

					this.ok = result.ok;
					this.problems = result.problems.map( ( problem ) => problem.message );
					this.done = true;

					if ( wiki ) {
						this.summary = mw.msg(
							'requestimport-preflight-summary',
							wiki.sitename,
							wiki.apiurl,
							wiki.pages,
							wiki.revisions,
							wiki.files
						);
					}
				} ).catch( () => {
					this.failed = true;
				} ).then( () => {
					this.checking = false;
				} );
			}
		},
		template: `
			<div class="ext-requestimport-preflight">
				<cdx-button type="button" :disabled="checking" @click.prevent="check">
					{{ buttonLabel }}
				</cdx-button>
				<cdx-message v-if="failed" type="error" :inline="true">
					{{ failedText }}
				</cdx-message>
				<cdx-message
					v-for="( problem, index ) in problems"
					:key="index"
					type="error"
					:inline="true"
				>
					{{ problem }}
				</cdx-message>
				<cdx-message v-if="done && ok" type="success" :inline="true">
					{{ okText }}
				</cdx-message>
				<p v-if="summary">
					{{ summary }}
				</p>
			</div>
		`
	} ).mount( mountPoint );
}
