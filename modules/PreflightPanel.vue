<template>
	<div class="ext-requestimport-preflight">
		<cdx-button type="button" :disabled="checking" @click.prevent="check">
			{{ buttonLabel }}
		</cdx-button>
		<cdx-message v-if="failed" type="error" :inline="true">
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
		<cdx-message v-if="done && ok" type="success" :inline="true">
			{{ $i18n( 'requestimport-preflight-ok' ).text() }}
		</cdx-message>
		<p v-if="summary">
			{{ summary }}
		</p>
	</div>
</template>

<script>
const { defineComponent } = require( 'vue' );
const { CdxButton, CdxMessage } = require( './codex.js' );

// @vue/component
module.exports = exports = defineComponent( {
	name: 'PreflightPanel',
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
				const wiki = result.wiki;

				this.ok = result.ok;
				this.problems = result.problems.map( ( problem ) => problem.message );
				this.done = true;

				if ( wiki ) {
					this.summary = this.$i18n(
						'requestimport-preflight-summary',
						wiki.sitename,
						wiki.apiurl,
						wiki.pages,
						wiki.revisions,
						wiki.files
					).text();
				}
			} ).catch( () => {
				this.failed = true;
			} ).then( () => {
				this.checking = false;
			} );
		}
	}
} );
</script>
