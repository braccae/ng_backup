<!--
  - SPDX-FileCopyrightText: 2026 Dillard Blom
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSettingsSection :name="t('ng_backup', 'Backups')"
		:description="t('ng_backup', 'Backups run in the background through Nextcloud\'s cron. Unchanged files are not read again; only new data is uploaded.')">
		<LocationScheduleRow v-for="target in status.targets" :key="target.id" :target="target" @changed="emit('changed')" @error="error = $event" />
		<NcCheckboxRadioSwitch :model-value="status.heavyJobs.enabled" @update:model-value="savePause">
			{{ t('ng_backup', 'Pause heavy background jobs (Memories, Recognize, Preview Generator, full text search, antivirus scan) while a backup runs, at most 6 hours in a row') }}
		</NcCheckboxRadioSwitch>
		<p v-if="status.heavyJobs.jobs.length" class="ngb-muted">{{ t('ng_backup', 'Paused now: {jobs}', { jobs: status.heavyJobs.jobs.join(', ') }) }}</p>
		<div class="ngb-row">
			<NcTextField v-model="label" class="ngb-label" :maxlength="100" :label="t('ng_backup', 'Label (optional)')"
				:placeholder="t('ng_backup', 'e.g. before the upgrade to Nextcloud 35')" />
			<NcButton v-for="target in status.targets" :key="target.id" :disabled="isRunning(target.id)" @click="start(target)">
				{{ isRunning(target.id) ? t('ng_backup', 'Backup to {name} running …', { name: target.name }) : t('ng_backup', 'Back up now to {name}', { name: target.name }) }}
			</NcButton>
		</div>
		<NcNoteCard v-if="error" type="error">{{ error }}</NcNoteCard>

		<div v-if="status.runs.length" class="ngb-table-wrap">
			<table class="ngb-table">
				<thead>
					<tr>
						<th>{{ t('ng_backup', 'Started') }}</th>
						<th>{{ t('ng_backup', 'Location') }}</th>
						<th>{{ t('ng_backup', 'Kind') }}</th>
						<th>{{ t('ng_backup', 'Restore point') }}</th>
						<th>{{ t('ng_backup', 'Status') }}</th>
						<th>{{ t('ng_backup', 'Files') }}</th>
						<th :title="t('ng_backup', 'Total size of the files in this backup, unchanged files included')">{{ t('ng_backup', 'Size') }}</th>
						<th>{{ t('ng_backup', 'Uploaded') }}</th>
						<th><span class="hidden-visually">{{ t('ng_backup', 'Actions') }}</span></th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="run in status.runs" :key="run.id" :title="run.error || ''">
						<td>{{ formatDateTime(run.startedAt) }}</td>
						<td>{{ targetName(run.targetId) }}</td>
						<td>{{ run.deep ? t('ng_backup', 'verify deep') : run.kind }}</td>
						<td class="ngb-point">{{ run.snapshot ? (run.snapshot.pinned ? '📌 ' : '') + formatDateTime(run.snapshot.createdAt) + (run.snapshot.label ? ' – ' + run.snapshot.label : '') + (run.snapshot.note ? ' – ' + run.snapshot.note : '') : '' }}</td>
						<td :class="'ngb-' + run.status">{{ runStatus(run) }}{{ run.error ? ': ' + run.error : '' }}</td>
						<td class="ngb-num">{{ run.stats?.files?.files ?? run.stats?.verify?.files ?? run.stats?.restored ?? '' }}</td>
						<td class="ngb-num">{{ run.stats?.files ? formatSize(run.stats.files.bytes) : '' }}</td>
						<td class="ngb-num">{{ run.stats?.files ? formatSize(run.stats.files.uploaded) : '' }}</td>
						<td>
							<div v-if="run.kind === 'full' && run.status === 'done' && run.snapshot" class="ngb-actions">
								<NcButton variant="tertiary" :disabled="isBusy(run.targetId)" :title="t('ng_backup', 'Check that all data of this restore point is on the location')" @click="verify(run, false)">
									{{ t('ng_backup', 'Verify') }}
								</NcButton>
								<NcButton variant="tertiary" :disabled="isBusy(run.targetId)" :title="t('ng_backup', 'Also download and decrypt all data of this restore point')" @click="verify(run, true)">
									{{ t('ng_backup', 'Verify deep') }}
								</NcButton>
							</div>
							<NcButton v-else-if="run.kind === 'verify' && run.status === 'running'" variant="tertiary" @click="cancelVerify(run)">{{ t('ng_backup', 'Stop') }}</NcButton>
						</td>
					</tr>
				</tbody>
			</table>
		</div>
		<p v-if="allRuns || status.olderRuns" class="ngb-muted">
			<template v-if="allRuns">
				{{ t('ng_backup', 'All runs.') }}
				<NcButton variant="tertiary" @click="emit('show-all-runs', false)">{{ n('ng_backup', 'Only the last day', 'Only the last %n days', status.recentDays) }}</NcButton>
			</template>
			<template v-else>
				{{ n('ng_backup', 'Runs of the last day.', 'Runs of the last %n days.', status.recentDays) }}
				<NcButton variant="tertiary" @click="emit('show-all-runs', true)">{{ n('ng_backup', 'Show %n older run', 'Show %n older runs', status.olderRuns) }}</NcButton>
			</template>
		</p>
	</NcSettingsSection>
</template>

<script setup>
import { ref } from 'vue'
import { n, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LocationScheduleRow from './LocationScheduleRow.vue'
import api from '../api.js'
import { formatDateTime, formatSize } from '../format.js'

const props = defineProps({ status: { type: Object, required: true }, allRuns: { type: Boolean, default: false } })
const emit = defineEmits(['changed', 'show-all-runs'])
const error = ref('')

const label = ref('')

// ": 47/183 tables" in the database phase; " 68%", or " ~68%" when the total is estimated from
// Nextcloud's file cache (first backup)
const percent = (run) => {
	if (!run.progress) {
		return ''
	}
	if (run.progress.totalTables) {
		return ': ' + t('ng_backup', '{done}/{total} tables', { done: run.progress.tables, total: run.progress.totalTables })
	}
	return ' ' + (run.progress.approximate ? '~' : '') + Math.floor(run.progress.fraction * 100) + '%'
}
// "running (db: 47/183 tables)", or "waiting for background jobs (…, last step 12 min ago)"
const runStatus = (run) => {
	if (run.status !== 'running') {
		return run.status
	}
	if (run.queued) {
		return run.kind === 'verify'
			? t('ng_backup', 'waiting for the backup or check that is running now')
			: t('ng_backup', 'queued, after the backup that is running now')
	}
	const detail = run.phase + percent(run)
	if (run.waitingFor) {
		return t('ng_backup', 'waiting for background jobs ({detail}, last step {minutes} min ago)', { detail, minutes: Math.floor(run.waitingFor / 60) })
	}
	return run.status + ' (' + detail + ')'
}
const isRunning = (targetId) => props.status.runs.some(r => r.targetId === targetId && r.kind === 'full' && r.status === 'running')
// A check starts when no backup or other check of that location runs
const isBusy = (targetId) => props.status.runs.some(r => r.targetId === targetId && ['full', 'verify'].includes(r.kind) && r.status === 'running')
const targetName = (id) => props.status.targets.find(tg => tg.id === id)?.name ?? '#' + id

async function savePause(enabled) {
	error.value = ''
	try {
		await api.setPauseHeavyJobs(enabled)
		emit('changed')
	} catch (e) {
		error.value = e.message
	}
}

async function verify(run, deep) {
	error.value = ''
	if (deep && !window.confirm(t('ng_backup', 'Download and decrypt all data of this restore point: up to about {size}, plus the database. This can take hours and your storage provider may charge for the traffic. Continue?', { size: formatSize(run.stats?.files?.bytes ?? 0) }))) {
		return
	}
	try {
		await api.startVerify(run.targetId, run.snapshotId, deep)
		emit('changed')
	} catch (e) {
		error.value = e.message
	}
}

async function cancelVerify(run) {
	error.value = ''
	try {
		await api.cancelVerify(run.id)
		emit('changed')
	} catch (e) {
		error.value = e.message
	}
}

async function start(target) {
	error.value = ''
	try {
		await api.startBackup(target.id, label.value.trim())
		label.value = ''
		emit('changed')
	} catch (e) {
		error.value = e.message
	}
}
</script>

<style scoped>
.ngb-row { display: flex; gap: 8px; align-items: flex-end; flex-wrap: wrap; margin-bottom: 12px; }
.ngb-label { max-width: 360px; }
.ngb-table-wrap { max-width: 90%; overflow-x: auto; } /* scrolls only on a really narrow screen */
.ngb-table { width: 100%; border-collapse: collapse; }
.ngb-table th, .ngb-table td { text-align: start; padding: 4px 8px; border-bottom: 1px solid var(--color-border); white-space: normal; overflow-wrap: break-word; }
/* Text wraps; numbers stay on one line, the restore point keeps room for its label and note */
.ngb-table td.ngb-num { white-space: nowrap; }
.ngb-table td.ngb-point { min-width: 9em; }
.ngb-actions { display: flex; flex-wrap: wrap; }
.ngb-failed { color: var(--color-error-text); }
.ngb-muted { color: var(--color-text-maxcontrast); }
.ngb-done { color: var(--color-success-text); }
</style>
