<template>
	<mode-tabs
		:selected="selected"
		:modes="modes"
		@toggle="toggle"
	></mode-tabs>
</template>

<script>
const { defineComponent } = require( 'vue' );
const ModeTabs = require( './ModeTabs.vue' );

// @vue/component
module.exports = exports = defineComponent( {
	name: 'ModeSwitcher',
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
	emits: [ 'remote-change' ],
	data() {
		return {
			selected: this.remote && this.remote.checked ? [ 'remote' ] : [ 'xml' ]
		};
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
	},
	watch: {
		selected: {
			immediate: true,
			deep: true,
			handler( selected ) {
				this.form.classList.add( 'ext-requestimport-modes-active' );
				this.modes.forEach( ( name ) => {
					// The following classes are used here:
					// * ext-requestimport-mode-xml
					// * ext-requestimport-mode-images
					// * ext-requestimport-mode-remote
					this.form.classList.toggle(
						'ext-requestimport-mode-' + name,
						selected.includes( name )
					);
				} );

				if ( this.remote && this.remote.checked !== selected.includes( 'remote' ) ) {
					// The page owns the checkbox, so it is told rather than changed here.
					this.$emit( 'remote-change', selected.includes( 'remote' ) );
				}
			}
		}
	}

} );
</script>
