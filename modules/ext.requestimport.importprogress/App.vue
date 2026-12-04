<template>
	<section class="ext-requestimport-panel">
		<header class="ext-requestimport-panel-header">
			<h3>{{ config.title }}</h3>
			<span
				class="ext-requestimport-chip"
				:class="'ext-requestimport-chip--' + status"
			>
				{{ statusLabel }}
			</span>
		</header>
		<ul class="ext-requestimport-steps">
			<li
				v-for="step in steps"
				:key="step.key"
				class="ext-requestimport-step"
				:class="'ext-requestimport-step--' + step.state"
			>
				<span class="ext-requestimport-step-icon" aria-hidden="true">
					<cdx-icon
						v-if="step.state === 'done'"
						:icon="cdxIconCheck"
						size="small"
					></cdx-icon>
					<cdx-icon
						v-else-if="step.state === 'stopped'"
						:icon="cdxIconClose"
						size="small"
					></cdx-icon>
				</span>
				<span class="ext-requestimport-step-label">{{ step.label }}</span>
				<span class="ext-requestimport-step-state">{{ step.text }}</span>
				<template v-if="step.state === 'active' && step.percent !== null">
					<cdx-progress-bar
						class="ext-requestimport-step-bar"
						:aria-label="step.label"
						:value="step.percent"
					></cdx-progress-bar>
					<span v-if="step.count" class="ext-requestimport-step-count">
						{{ step.count }}
					</span>
				</template>
			</li>
		</ul>
		<p v-if="finished" class="ext-requestimport-panel-note">
			<a href="#" @click.prevent="reload">
				{{ $i18n( 'requestimport-verification-reload' ).text() }}
			</a>
		</p>
		<footer v-if="config.syncUrl || config.outputUrl" class="ext-requestimport-panel-actions">
			<cdx-button
				v-if="config.syncUrl"
				:disabled="running"
				@click="go( config.syncUrl )"
			>
				{{ $i18n( 'requestimport-panel-sync' ).text() }}
			</cdx-button>
			<cdx-button v-if="config.outputUrl" @click="go( config.outputUrl )">
				{{ $i18n( 'requestimport-panel-output' ).text() }}
			</cdx-button>
		</footer>
	</section>
</template>

<script>
const { defineComponent } = require( 'vue' );
const { CdxButton, CdxIcon, CdxProgressBar } = require( '../codex.js' );
const { cdxIconCheck, cdxIconClose } = require( '../icons.json' );

const POLL_INTERVAL = 3000;
const MAX_FAILURES = 5;

// @vue/component
module.exports = exports = defineComponent( {
	name: 'App',
	components: { CdxButton, CdxIcon, CdxProgressBar },
	props: {
		/** What the server knew when it made the page: the request, its stages and progress. */
		config: {
			type: Object,
			required: true
		}
	},
	data() {
		return {
			cdxIconCheck,
			cdxIconClose,
			status: this.config.status,
			statusLabel: this.config.statusLabel,
			stage: this.config.stage,
			percent: this.config.percent,
			done: this.config.done,
			total: this.config.total,
			finished: false
		};
	},
	computed: {
		running() {
			return this.status === 'starting' || this.status === 'inprogress';
		},
		steps() {
			const steps = [];

			if ( this.config.preflight ) {
				steps.push( {
					key: 'preflight',
					label: this.$i18n( 'requestimport-panel-preflight' ).text(),
					state: 'done',
					text: this.$i18n( 'requestimport-panel-done' ).text(),
					percent: null,
					count: ''
				} );
			}

			const current = this.config.stages.findIndex( ( stage ) => stage.key === this.stage );
			this.config.stages.forEach( ( stage, index ) => {
				steps.push( this.getStep( stage, index, current ) );
			} );

			return steps;
		}
	},
	methods: {
		getStep( stage, index, current ) {
			let state = 'queued';
			if ( this.status === 'complete' ) {
				state = 'done';
			} else if ( current === -1 ) {
				// Before the first stage there is nothing to show as done or active.
				state = 'queued';
			} else if ( index < current ) {
				state = 'done';
			} else if ( index === current ) {
				state = this.running ? 'active' : 'stopped';
			}

			const step = {
				key: stage.key,
				label: stage.label,
				state,
				percent: null,
				count: ''
			};

			// Messages that can be used here:
			// * requestimport-panel-done
			// * requestimport-panel-queued
			// * requestimport-panel-stopped
			step.text = state === 'active' ?
				'' :
				this.$i18n( 'requestimport-panel-' + state ).text();

			if ( state === 'active' && this.percent !== null ) {
				step.percent = this.percent;
				step.text = mw.language.convertNumber( this.percent ) + '%';
				if ( this.done !== null && this.total !== null ) {
					step.count = this.$i18n(
						'requestimport-panel-count',
						mw.language.convertNumber( this.done ),
						mw.language.convertNumber( this.total )
					).text();
				}
			}

			return step;
		},

		go( url ) {
			window.location.href = url;
		},

		reload() {
			window.location.reload();
		},

		poll( failures ) {
			if ( document.hidden ) {
				setTimeout( () => this.poll( failures ), POLL_INTERVAL );
				return;
			}

			new mw.Api().get( {
				action: 'requestimportprogress',
				requestid: this.config.requestId,
				formatversion: 2
			} ).then( ( data ) => {
				const result = data.requestimportprogress;
				this.status = result.status;

				if ( !this.running ) {
					// The server makes the rest of the page, so it only changes after a reload.
					this.statusLabel = this.$i18n( 'requestimport-panel-finished' ).text();
					this.finished = true;
					return;
				}

				this.stage = result.stage || null;
				this.percent = result.percent;
				this.done = result.done;
				this.total = result.total;
				setTimeout( () => this.poll( 0 ), POLL_INTERVAL );
			}, () => {
				if ( failures + 1 < MAX_FAILURES ) {
					setTimeout( () => this.poll( failures + 1 ), POLL_INTERVAL * 2 );
				}
			} );
		}
	},
	mounted() {
		if ( this.running ) {
			setTimeout( () => this.poll( 0 ), POLL_INTERVAL );
		}
	}
} );
</script>

<style lang="less">
.ext-requestimport-panel {
	border: 1px solid #c8ccd1;
	border-radius: 8px;
	padding: 16px;
}

.ext-requestimport-panel-header {
	display: flex;
	justify-content: space-between;
	align-items: center;

	h3 {
		margin: 0;
		padding: 0;
	}
}

.ext-requestimport-chip {
	border-radius: 16px;
	background: rgba( 51, 102, 204, 0.15 );
	padding: 2px 12px;
	color: #36c;

	&--complete {
		background: rgba( 20, 134, 109, 0.15 );
		color: #14866d;
	}

	&--failed,
	&--partial {
		background: rgba( 221, 51, 51, 0.15 );
		color: #d33;
	}
}

.ext-requestimport-steps {
	margin: 16px 0;
	padding: 0;
	list-style: none;
}

.ext-requestimport-step {
	display: grid;
	grid-template-columns: 24px 1fr auto;
	column-gap: 12px;
	align-items: center;
	margin: 0 0 12px;

	&-icon {
		display: flex;
		align-items: center;
		justify-content: center;
		box-sizing: border-box;
		width: 22px;
		height: 22px;
		border: 2px solid #a2a9b1;
		border-radius: 50%;

		.cdx-icon {
			color: inherit;
			width: 14px;
			min-width: 14px;
			height: 14px;
		}
	}

	&-state,
	&-count {
		opacity: 0.7;
	}

	&-bar,
	&-count {
		grid-column: 2 / 4;
	}

	&--done &-icon {
		border-color: #14866d;
		background: #14866d;
		color: #fff;
	}

	&--active &-icon {
		border-color: #36c transparent #36c #36c;
		animation: ext-requestimport-spin 0.9s linear infinite;
	}

	&--stopped &-icon {
		border-color: #d33;
		color: #d33;
	}
}

@keyframes ext-requestimport-spin {
	to {
		transform: rotate( 360deg );
	}
}

@media ( prefers-reduced-motion: reduce ) {
	.ext-requestimport-step--active .ext-requestimport-step-icon {
		animation: none;
	}
}

.ext-requestimport-panel-actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	border-top: 1px solid #c8ccd1;
	padding-top: 16px;
}
</style>
