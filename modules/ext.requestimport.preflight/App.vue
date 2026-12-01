<template>
	<div class="ext-requestimport-preflight">
		<cdx-button
			type="button"
			:disabled="checking"
			@click.prevent="check"
		>
			{{ buttonLabel }}
		</cdx-button>
		<div class="ext-requestimport-preflight-results">
			<cdx-message
				v-if="failed"
				type="error"
				:inline="true"
			>
				{{ $i18n( 'requestimport-preflight-failed' ).text() }}
			</cdx-message>
			<cdx-message
				v-for="( problem, index ) in problems"
				:key="index"
				type="error"
				:inline="true"
			>
				{{ problem }}
			</cdx-message>
			<cdx-message v-if="done && ok && summary" type="success">
				{{ summary }}
			</cdx-message>
			<cdx-message
				v-else-if="done && ok"
				type="success"
				:inline="true"
			>
				{{ $i18n( 'requestimport-preflight-ok' ).text() }}
			</cdx-message>
			<cdx-message
				v-else-if="done && summary"
				type="notice"
				:inline="true"
			>
				{{ summary }}
			</cdx-message>
		</div>
	</div>
</template>

<script>
const { defineComponent } = require( 'vue' );
const { CdxButton, CdxMessage } = require( '../codex.js' );

// @vue/component
module.exports = exports = defineComponent( {
	name: 'App',
	components: { CdxButton, CdxMessage },
	props: {
		/** The fields of the form that the check reads: source, target, username and password. */
		inputs: {
			type: Object,
			required: true
		}
	},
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
				this.$i18n( 'requestimport-preflight-checking' ).text() :
				this.$i18n( 'requestimport-preflight-check' ).text();
		}
	},
	methods: {
		check() {
			this.checking = true;
			this.done = false;
			this.failed = false;
			this.problems = [];
			this.summary = '';

			new mw.Api().postWithToken( 'csrf', {
				action: 'requestimportpreflight',
				formatversion: 2,
				password: this.inputs.password ? this.inputs.password.value : '',
				target: this.inputs.target.value,
				url: this.inputs.source.value,
				username: this.inputs.username ? this.inputs.username.value : ''
			} ).then( ( data ) => {
				const result = data.requestimportpreflight;

				this.ok = result.ok;
				this.problems = result.problems.map( ( problem ) => problem.message );
				this.summary = result.wiki ? this.describe( result.wiki ) : '';
				this.done = true;
			} ).catch( () => {
				this.failed = true;
			} ).then( () => {
				this.checking = false;
			} );
		},

		/**
		 * @param {Object} wiki What the check found out about the wiki
		 * @return {string}
		 */
		describe( wiki ) {
			const summary = this.$i18n(
				'requestimport-preflight-summary',
				wiki.sitename,
				wiki.apiurl,
				wiki.pages,
				wiki.revisions,
				wiki.files
			).text();

			const license = wiki.license.text || wiki.license.url;
			if ( !license ) {
				return summary;
			}

			return summary + ' ' + this.$i18n( 'requestimport-preflight-license', license ).text();
		}
	}
} );
</script>

<style lang="less">
// The field of the source address lays out the button and the results, and moves this into it.
.ext-requestimport-preflight {
	display: contents;
}

.ext-requestimport-preflight-results {
	flex-basis: 100%;

	.cdx-message {
		margin-top: 8px;
	}
}
</style>
