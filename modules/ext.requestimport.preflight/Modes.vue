<template>
	<mode-tabs :selected="selected" :modes="modes" @toggle="toggle"></mode-tabs>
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
			selected: this.remote && this.remote.checked ? [ 'remote' ] : [ 'xml' ]
		};
	},
	watch: {
		selected: {
			immediate: true,
			deep: true,
			handler( selected ) {
				this.form.classList.add( 'ext-requestimport-modes-active' );
				this.modes.forEach( ( name ) => {
					this.form.classList.toggle( 'ext-requestimport-mode-' + name, selected.includes( name ) );
				} );

				if ( this.remote && this.remote.checked !== selected.includes( 'remote' ) ) {
					this.remote.checked = selected.includes( 'remote' );
					// The fields that depend on it listen for this.
					this.remote.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				}
			}
		}
	},
	methods: {
		/**
		 * A file and images can be sent together, so those two can both be on. A wiki from its
		 * address is on its own, as everything else is ignored when it is chosen.
		 *
		 * @param {string} mode
		 */
		toggle( mode ) {
			if ( mode === 'remote' || this.selected.includes( 'remote' ) ) {
				this.selected = [ mode ];
				return;
			}

			if ( !this.selected.includes( mode ) ) {
				this.selected = [ ...this.selected, mode ];
			} else if ( this.selected.length > 1 ) {
				this.selected = this.selected.filter( ( name ) => name !== mode );
			}
		}
	}
} );
</script>
