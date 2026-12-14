<!--
  - SPDX-FileCopyrightText: 2026 Dillard Blom
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ng-backup">
		<NcSettingsSection :name="t('ng_backup', 'NG Backup')"
			:description="t('ng_backup', 'Encrypted, incremental backups of this Nextcloud (database, configuration and data). Backup locations are never mounted and are not visible in Files.')">
			<NcLoadingIcon v-if="!status" :size="32" />
			<NcNoteCard v-if="error" type="error">{{ error }}</NcNoteCard>
			<NcNoteCard v-if="status && !status.cron.ok" type="warning">
				<p>
					{{ status.cron.stopped
						? t('ng_backup', 'Background jobs are set to system cron, but cron has not run since {time}.', { time: lastCron })
						: t('ng_backup', 'Background jobs do not run on a system cron (they are set to "{mode}").', { mode: status.cron.mode === 'webcron' ? 'Webcron' : 'AJAX' }) }}
					{{ t('ng_backup', 'Backups need a system cron that runs every 5 minutes, also the scheduled ones.') }}
					<a :href="status.cron.docs" target="_blank" rel="noopener noreferrer">{{ t('ng_backup', 'How to set up cron ↗') }}</a>
				</p>
				<p>{{ t('ng_backup', 'Until then, a backup started with "Back up now" only moves on while this page is open.') }}</p>
			</NcNoteCard>
		</NcSettingsSection>

		<template v-if="status">
			<div class="ngb-tabs">
				<NcButton :variant="tab === 'backup' ? 'primary' : 'secondary'" @click="tab = 'backup'">{{ t('ng_backup', 'Backup and restore') }}</NcButton>
				<NcButton v-if="status.key.everConfirmed && status.targets.length" :variant="tab === 'bin' ? 'primary' : 'secondary'" @click="tab = 'bin'">{{ t('ng_backup', 'Bin') }}</NcButton>
				<NcButton :variant="tab === 'settings' ? 'primary' : 'secondary'" @click="tab = 'settings'">{{ t('ng_backup', 'Settings') }}</NcButton>
				<NcButton :variant="tab === 'docs' ? 'primary' : 'secondary'" @click="tab = 'docs'">{{ t('ng_backup', 'Docs') }}</NcButton>
				<NcButton :variant="tab === 'support' ? 'primary' : 'secondary'" @click="tab = 'support'">{{ t('ng_backup', 'Support') }}</NcButton>
			</div>

			<NcSettingsSection v-if="tab === 'docs'" :name="t('ng_backup', 'Documentation')">
				<ul class="ngb-docs">
					<li v-for="doc in docs" :key="doc.url">
						<a :href="doc.url" target="_blank" rel="noopener noreferrer">{{ doc.name }} ↗</a>
						<span>{{ doc.description }}</span>
					</li>
				</ul>
			</NcSettingsSection>
			<Support v-else-if="tab === 'support'" />
			<Bin v-else-if="tab === 'bin' && status.key.everConfirmed && status.targets.length" :status="status" @changed="refresh" />
			<template v-else-if="tab === 'settings'">
				<KeySetup :status="status" @changed="refresh" />
				<Locations v-if="status.key.everConfirmed" :status="status" @changed="refresh" />
			</template>
			<template v-else-if="status.key.everConfirmed">
				<template v-if="status.targets.length">
					<Backups :status="status" :all-runs="allRuns" @changed="refresh" @show-all-runs="showAllRuns" />
					<RestoreBrowser :status="status" @changed="refresh" />
				</template>
				<NcNoteCard v-else type="info">{{ t('ng_backup', 'Add a backup location under "Settings" first.') }}</NcNoteCard>
			</template>
			<NcNoteCard v-else type="warning">{{ t('ng_backup', 'Set up the backup key under "Settings" first.') }}</NcNoteCard>
			<!-- Kept while another tab is shown: a new key that arrives meanwhile is shown once only -->
			<Monitoring v-if="status.key.everConfirmed" v-show="tab === 'settings'" :status="status" @changed="refresh" />
		</template>
	</div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import api from './api.js'
import Backups from './components/Backups.vue'
import Bin from './components/Bin.vue'
import KeySetup from './components/KeySetup.vue'
import Locations from './components/Locations.vue'
import Monitoring from './components/Monitoring.vue'
import RestoreBrowser from './components/RestoreBrowser.vue'
import Support from './components/Support.vue'

const repoUrl = 'https://github.com/dillardblom/ng_backup'
const docs = [
	{
		name: t('ng_backup', 'How-to'),
		description: t('ng_backup', 'Step by step: from first install to a tested restore.'),
		url: repoUrl + '/blob/main/docs/HOWTO.md',
	},
	{
		name: t('ng_backup', 'Disaster recovery'),
		description: t('ng_backup', 'Your server is gone: get Nextcloud back on a new server from a backup location.'),
		url: repoUrl + '/blob/main/docs/DISASTER-RECOVERY.md',
	},
	{
		name: t('ng_backup', 'Roadmap'),
		description: t('ng_backup', 'What is planned for the next versions.'),
		url: repoUrl + '#roadmap',
	},
]

const status = ref(null)
const allRuns = ref(false) // runs older than the last days too
const error = ref('')
const tab = ref('settings')
let tabInitialized = false
let timer = null

function showAllRuns(all) {
	allRuns.value = all
	refresh()
}

async function refresh() {
	try {
		status.value = await api.status(allRuns.value)
		error.value = ''
		// Default to the daily-use tab once the key is set up; stay on Settings otherwise.
		// Only decided on first load, so switching tabs ourselves isn't undone by polling.
		if (!tabInitialized) {
			tab.value = status.value.key.everConfirmed ? 'backup' : 'settings'
			tabInitialized = true
		}
	} catch (e) {
		error.value = e.message
	}
	// Poll while something runs, so progress shows up without reloading. Without a working
	// system cron, each poll also lets a running backup or check take a short step (see tick()).
	clearTimeout(timer)
	if (status.value?.runs.some(r => r.status === 'running')) {
		timer = setTimeout(tickAndRefresh, 4000)
	}
}

async function tickAndRefresh() {
	if (status.value && !status.value.cron.ok && status.value.runs.some(r => r.status === 'running' && ['full', 'verify'].includes(r.kind))) {
		try {
			await api.tick()
		} catch (e) {
			// The next poll tries again; the error of a failed step shows on its run.
		}
	}
	await refresh()
}

const lastCron = computed(() => status.value?.cron.lastRun ? new Date(status.value.cron.lastRun * 1000).toLocaleString() : '')

onMounted(refresh)
onBeforeUnmount(() => clearTimeout(timer))
</script>

<style scoped>
/* NcSettingsSection sets its own width (at most 900px): the runs table needs more */
.ng-backup :deep(.settings-section) {
	width: min(1400px, 100% - var(--default-grid-baseline) * 7 * 2);
	max-width: none;
}
.ngb-docs li {
	margin-bottom: 8px;
}
.ngb-docs a {
	color: var(--color-primary-element);
	text-decoration: underline;
	margin-right: 8px;
}
.ngb-docs span {
	color: var(--color-text-maxcontrast);
}
.ngb-tabs {
	display: flex;
	gap: 8px;
	/* Same inline margin as NcSettingsSection, so the tabs line up with the section content */
	margin: 0 calc(var(--default-grid-baseline) * 7) 12px;
}
</style>
