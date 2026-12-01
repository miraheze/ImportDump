<template>
	<mode-tabs v-model="mode" :modes="modes"></mode-tabs>
</template>

<script>
const { defineComponent } = require( 'vue' );
const ModeTabs = require( './ModeTabs.vue' );

// @vue/component
module.exports = exports = defineComponent( {
	name: 'Modes',
	components: { ModeTabs },
	props: {
		/** The form that the tabs change what is shown in. */
		form: {
			type: Object,
			required: true
		},
		/** The names of the modes that can be chosen. */
		modes: {
			type: Array,
			required: true
		},
		/** The checkbox that says that a wiki is imported from its address. */
		remote: {
			type: Object,
			default: null
		}
	},
	data() {
		return {
			mode: this.remote && this.remote.checked ? 'remote' : 'xml'
		};
	},
	watch: {
		mode: {
			immediate: true,
			handler( mode ) {
				this.modes.forEach( ( name ) => {
					this.form.classList.toggle( 'ext-requestimport-mode-' + name, name === mode );
				} );

				if ( this.remote && this.remote.checked !== ( mode === 'remote' ) ) {
					this.remote.checked = mode === 'remote';
					// The fields that depend on it listen for this.
					this.remote.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				}
			}
		}
	}
} );
</script>
