<template>
	<div class="ext-requestimport-modes" role="tablist">
		<button
			v-for="tab in tabs"
			:key="tab.mode"
			type="button"
			role="tab"
			class="ext-requestimport-mode"
			:class="{ 'ext-requestimport-mode--selected': tab.mode === modelValue }"
			:aria-selected="tab.mode === modelValue ? 'true' : 'false'"
			@click="$emit( 'update:modelValue', tab.mode )"
		>
			{{ tab.label }}
		</button>
	</div>
</template>

<script>
const { defineComponent } = require( 'vue' );

// @vue/component
module.exports = exports = defineComponent( {
	name: 'ModeTabs',
	props: {
		/** The mode that is selected: xml, images or remote. */
		modelValue: {
			type: String,
			required: true
		},
		/** The modes that can be chosen, as the names of them. */
		modes: {
			type: Array,
			required: true
		}
	},
	emits: [ 'update:modelValue' ],
	computed: {
		tabs() {
			// Messages that can be used here:
			// * requestimport-mode-images
			// * requestimport-mode-remote
			// * requestimport-mode-xml
			return this.modes.map( ( mode ) => ( {
				mode,
				label: this.$i18n( 'requestimport-mode-' + mode ).text()
			} ) );
		}
	}
} );
</script>

<style lang="less">
.ext-requestimport-modes {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.ext-requestimport-mode {
	border: 1px solid #a2a9b1;
	border-radius: 16px;
	background: transparent;
	padding: 4px 16px;
	color: inherit;
	font: inherit;
	cursor: pointer;

	&--selected {
		border-color: #36c;
		background: rgba( 51, 102, 204, 0.15 );
		color: #36c;
	}
}
</style>
